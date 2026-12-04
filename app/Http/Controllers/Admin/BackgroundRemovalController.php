<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackgroundRemovalSetting;
use App\Models\MediaItem;
use App\Services\BackgroundRemovalService;
use App\Services\MediaStoreService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Toastr;

/**
 * Background removal: settings, a one-image test screen and an in-place apply
 * on an existing library image.
 *
 * The test screen is the verification tool: it shows the before/after pair,
 * the route that ran (php/provider) and the removed percentage. Applying to a
 * library row keeps the authentic original in original_path unless the admin
 * turns that off.
 */
class BackgroundRemovalController extends Controller
{
    private const PREVIEW_ROOT = 'uploads/background-removal/previews';

    public function __construct(
        private BackgroundRemovalService $remover,
        private MediaStoreService $store
    ) {}

    public function index(Request $request)
    {
        $settings = BackgroundRemovalSetting::current();

        $recent = MediaItem::query()
            ->where('bg_removed', true)
            ->orderByDesc('id')
            ->limit(12)
            ->get();

        $library = MediaItem::query()
            ->where('mime', 'like', 'image/%')
            ->orderByDesc('id')
            ->limit(12)
            ->get();

        return view('backEnd.background-removal.index', [
            'settings' => $settings,
            'gdReady' => extension_loaded('gd'),
            'gdVersion' => extension_loaded('gd') ? (defined('GD_VERSION') ? GD_VERSION : 'loaded') : null,
            'recent' => $recent,
            'library' => $library,
            'preview' => session('bgremove_preview'),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'enabled' => 'nullable|boolean',
            'auto_apply' => 'nullable|boolean',
            'php_threshold' => 'required|integer|min:30|max:95',
            'provider' => 'required|in:' . implode(',', BackgroundRemovalSetting::PROVIDERS),
            'provider_key' => 'nullable|string|max:2000',
            'provider_endpoint' => 'nullable|url|max:255',
            'provider_header' => 'nullable|string|max:48',
            'keep_original' => 'nullable|boolean',
        ]);

        $settings = BackgroundRemovalSetting::current();
        $settings->enabled = $request->boolean('enabled');
        $settings->auto_apply = $request->boolean('auto_apply');
        $settings->php_threshold = (int) $data['php_threshold'];
        $settings->provider = $data['provider'];
        $settings->provider_endpoint = $data['provider_endpoint'] ?? null;
        $settings->provider_header = $data['provider_header'] ?: 'x-api-key';
        $settings->keep_original = $request->boolean('keep_original');

        if (! empty($data['provider_key'])) {
            $settings->provider_key = $data['provider_key'];
        }

        $settings->save();

        Toastr::success('Background removal settings saved', 'Success');

        return redirect()->route('admin.background-removal.index');
    }

    /** Upload one image, run the best route and show the pair. Nothing is stored. */
    public function test(Request $request)
    {
        $request->validate([
            'image' => 'required|file|mimes:jpeg,png,jpg,webp|max:8192',
        ]);

        $settings = BackgroundRemovalSetting::current();
        $file = $request->file('image');
        $folder = self::PREVIEW_ROOT . '/' . now()->format('Y/m');
        File::ensureDirectoryExists(public_path($folder), 0755, true);

        $name = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'image';
        $source = $folder . '/' . $name . '-source-' . Str::lower(Str::random(8)) . '.' . $file->getClientOriginalExtension();
        $target = $folder . '/' . $name . '-result-' . Str::lower(Str::random(8)) . '.png';

        $file->move(public_path($folder), basename($source));

        $result = $settings->isActive()
            ? $this->remover->process(public_path($source), public_path($target), $settings)
            : null;

        $payload = [
            'ok' => $result !== null,
            'percent' => $result['percent'] ?? null,
            'route' => $result['route'] ?? null,
            'threshold' => $settings->php_threshold,
            'before_url' => asset($source),
            'after_url' => $result !== null ? asset($target) : asset($source),
            'message' => $result !== null
                ? 'Background removed by the ' . $result['route'] . ' route.'
                : 'No route produced a clean enough result, so the authentic original is kept.',
        ];

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return redirect()->route('admin.background-removal.index')->with('bgremove_preview', $payload);
    }

    /** Upload one image, remove its background and store it in the library. */
    public function import(Request $request)
    {
        $request->validate([
            'image' => 'required|file|mimes:jpeg,png,jpg,webp|max:8192',
            'watermark' => 'nullable|boolean',
        ]);

        $settings = BackgroundRemovalSetting::current();

        if (! $settings->isActive()) {
            Toastr::warning('Background removal is switched off, so the image was stored untouched.', 'Service off');

            return redirect()->route('admin.background-removal.index');
        }

        $item = $this->store->store($request->file('image'), [
            'remove_bg' => true,
            'watermark' => $request->boolean('watermark'),
        ]);

        if ($item->bg_removed) {
            Toastr::success('Image stored in the library with the background removed.', 'Stored');
        } else {
            Toastr::warning('Removal was too weak, so the authentic original image was stored.', 'Original kept');
        }

        return redirect()->route('admin.background-removal.index');
    }

    /** Remove the background of an existing library image, in place. */
    public function apply(Request $request, MediaItem $media)
    {
        $settings = BackgroundRemovalSetting::current();

        if (! $settings->isActive()) {
            return $this->applyResponse($request, false, 'Background removal is switched off.');
        }

        $sourceAbsolute = public_path($media->path);

        if (! is_file($sourceAbsolute)) {
            return $this->applyResponse($request, false, 'The stored file is missing on disk.');
        }

        $folder = MediaStoreService::UPLOAD_ROOT . '/' . now()->format('Y/m');
        $targetRelative = $folder . '/' . (Str::slug(pathinfo($media->path, PATHINFO_FILENAME)) ?: 'image')
            . '-bg-' . Str::lower(Str::random(8)) . '.png';
        File::ensureDirectoryExists(public_path($folder), 0755, true);

        $result = $this->remover->process($sourceAbsolute, public_path($targetRelative), $settings);

        if ($result === null) {
            return $this->applyResponse($request, false, 'Every route was too weak, so the authentic original was kept.');
        }

        $originalPath = $media->original_path;

        if ($settings->keep_original) {
            $backupRelative = 'uploads/originals/' . now()->format('Y/m') . '/' . basename($media->path);
            File::ensureDirectoryExists(dirname(public_path($backupRelative)), 0755, true);

            if (File::copy($sourceAbsolute, public_path($backupRelative))) {
                $originalPath = $backupRelative;
            }
        }

        $info = @getimagesize(public_path($targetRelative));

        $oldPath = $media->path;

        $media->fill([
            'path' => $targetRelative,
            'mime' => 'image/png',
            'size' => @filesize(public_path($targetRelative)) ?: 0,
            'width' => $info ? (int) $info[0] : null,
            'height' => $info ? (int) $info[1] : null,
            'hash' => @hash_file('sha256', public_path($targetRelative)) ?: null,
            'original_path' => $originalPath,
            'bg_removed' => true,
            'bg_removed_percent' => $result['percent'],
            'bg_route' => $result['route'],
        ])->save();

        if ($oldPath !== $targetRelative) {
            File::delete(public_path($oldPath));
        }

        return $this->applyResponse($request, true, 'Background removed and stored; original kept.');
    }

    private function applyResponse(Request $request, bool $ok, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message], $ok ? 200 : 422);
        }

        $ok ? Toastr::success($message, 'Background removal') : Toastr::warning($message, 'Original kept');

        return redirect()->back();
    }
}
