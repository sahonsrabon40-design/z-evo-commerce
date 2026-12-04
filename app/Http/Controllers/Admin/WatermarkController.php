<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MediaItem;
use App\Models\WatermarkSetting;
use App\Services\MediaStoreService;
use App\Services\WatermarkService;
use Illuminate\Http\Request;
use Toastr;

/**
 * Watermark settings, stored in columns and rendered from those columns.
 *
 * The page has no "render preview" button: the browser polls
 * POST /admin/watermark/preview every three seconds with the form values,
 * the controller saves them (only when they changed) and returns the URL of
 * the real GD render. `type` is one column, so text and image can never be
 * active together.
 */
class WatermarkController extends Controller
{
    private const SAMPLES = [
        'white' => 'admin/assets/images/wm-sample-white.png',
        'photo' => 'admin/assets/images/wm-sample-photo.png',
        'dark' => 'admin/assets/images/wm-sample-dark.png',
    ];

    public function __construct(private WatermarkService $watermark) {}

    public function edit()
    {
        $settings = WatermarkSetting::current();
        $gdReady = extension_loaded('gd');
        $samples = [
            'photo' => 'Photo background',
            'white' => 'White background',
            'dark' => 'Dark background',
        ];
        $latest = MediaItem::query()->orderByDesc('id')->first();
        $previewUrl = $this->previewUrl($settings, 'photo');

        return view('backEnd.watermark.edit', compact('settings', 'gdReady', 'samples', 'latest', 'previewUrl'));
    }

    public function update(Request $request, MediaStoreService $store)
    {
        $data = $this->validated($request);
        $settings = WatermarkSetting::current();

        $this->fill($settings, $request, $data);

        if ($request->hasFile('watermark_image')) {
            $this->attachImage($settings, $request->file('watermark_image'), $store);
        }

        $settings->save();

        Toastr::success('Watermark settings saved', 'Success');

        return redirect()->route('admin.watermark.edit');
    }

    /**
     * Polled by the page. Saves the posted columns (only when they differ)
     * and returns the real render URL for the chosen sample.
     */
    public function preview(Request $request)
    {
        $data = $this->validated($request);
        $settings = WatermarkSetting::current();

        $this->fill($settings, $request, $data);

        if ($settings->getDirty() !== []) {
            $settings->save();
        }

        $sample = (string) $request->input('sample', 'photo');
        $url = $this->previewUrl($settings, $sample);

        return response()->json([
            'url' => $url,
            'type' => $settings->type,
            'applied' => $url !== null,
            'time' => now()->format('H:i:s'),
            'message' => $url !== null
                ? 'Preview updated ' . now()->format('H:i:s')
                : 'GD is unavailable or nothing is configured yet.',
        ]);
    }

    /** Store the chosen watermark image in the library and select it. */
    public function image(Request $request, MediaStoreService $store)
    {
        $request->validate([
            'watermark_image' => 'required|file|mimes:png,webp,gif|max:4096',
        ]);

        $settings = WatermarkSetting::current();
        $item = $store->store($request->file('watermark_image'));

        $settings->fill([
            'type' => 'image',
            'use_text' => false,
            'use_image' => true,
            'image_path' => $item->path,
            'watermark_media_id' => $item->id,
        ])->save();

        return response()->json([
            'id' => $item->id,
            'name' => $item->original_name,
            'url' => $item->url(),
        ]);
    }

    /** The type column decides which layer is active; never both. */
    private function fill(WatermarkSetting $settings, Request $request, array $data): void
    {
        $type = $data['type'] ?? ($settings->type ?: ($request->boolean('use_image') ? 'image' : 'text'));

        $applyTypes = array_values(array_intersect(
            WatermarkSetting::DEFAULT_APPLY_TYPES,
            array_map('strtolower', (array) $request->input('apply_types', WatermarkSetting::DEFAULT_APPLY_TYPES))
        ));

        $settings->fill([
            'type' => $type,
            'use_text' => $type === 'text',
            'use_image' => $type === 'image',
            'text' => $data['text'] ?? $settings->text,
            'position' => $data['position'] ?? $settings->position,
            'size_percent' => $data['size_percent'] ?? $settings->size_percent,
            'opacity' => $data['opacity'] ?? $settings->opacity,
            'offset_x' => $data['offset_x'] ?? $settings->offset_x,
            'offset_y' => $data['offset_y'] ?? $settings->offset_y,
            'scaling_mode' => $data['scaling_mode'] ?? $settings->scaling_mode,
            'jpeg_quality' => $data['jpeg_quality'] ?? $settings->jpeg_quality,
            'backup_original' => $request->boolean('backup_original'),
            'auto_apply' => $request->boolean('auto_apply'),
            'apply_types' => $applyTypes ?: WatermarkSetting::DEFAULT_APPLY_TYPES,
        ]);
    }

    private function attachImage(WatermarkSetting $settings, $file, MediaStoreService $store): void
    {
        $item = $store->store($file);

        $settings->fill([
            'type' => 'image',
            'use_text' => false,
            'use_image' => true,
            'image_path' => $item->path,
            'watermark_media_id' => $item->id,
        ]);
    }

    private function previewUrl(WatermarkSetting $settings, string $sample): ?string
    {
        if (! $settings->isEnabled()) {
            return null;
        }

        if ($sample === 'latest') {
            $latest = MediaItem::query()->orderByDesc('id')->first();
            $source = $latest ? $latest->absolutePath() : public_path(self::SAMPLES['photo']);
        } else {
            $source = public_path(self::SAMPLES[$sample] ?? self::SAMPLES['photo']);
        }

        if (! is_file($source)) {
            return null;
        }

        $relative = $this->watermark->preview($source, $settings);

        return $relative ? asset($relative) : null;
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'type' => 'nullable|in:' . implode(',', WatermarkSetting::TYPES),
            'text' => 'nullable|string|max:120',
            'position' => 'nullable|in:' . implode(',', WatermarkSetting::POSITIONS),
            'size_percent' => 'nullable|integer|min:1|max:100',
            'opacity' => 'nullable|integer|min:1|max:100',
            'offset_x' => 'nullable|integer|min:0|max:4000',
            'offset_y' => 'nullable|integer|min:0|max:4000',
            'scaling_mode' => 'nullable|in:' . implode(',', WatermarkSetting::SCALING_MODES),
            'jpeg_quality' => 'nullable|integer|min:10|max:100',
            'backup_original' => 'nullable|boolean',
            'auto_apply' => 'nullable|boolean',
            'apply_types' => 'nullable|array',
            'apply_types.*' => 'in:' . implode(',', WatermarkSetting::DEFAULT_APPLY_TYPES),
            'sample' => 'nullable|in:white,photo,dark,latest',
        ]);
    }
}
