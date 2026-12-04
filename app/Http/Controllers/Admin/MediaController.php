<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\MediaItem;
use App\Services\MediaStoreService;
use Illuminate\Http\Request;
use Toastr;

/**
 * The admin Media Library.
 *
 * WordPress-shaped: one toolbar (grid/list, type, date, bulk select, search),
 * a thumbnail grid, an attachment-details panel, and an upload box that can
 * stamp the saved watermark at store time. Watermark settings themselves live
 * on their own page.
 */
class MediaController extends Controller
{
    public function __construct(private MediaStoreService $store) {}

    public function index(Request $request)
    {
        $items = $this->filtered($request)->paginate(24)->withQueryString();

        $stats = [
            'total' => MediaItem::query()->count(),
            'month' => MediaItem::query()->where('created_at', '>=', now()->startOfMonth())->count(),
            'bytes' => (int) MediaItem::query()->sum('size'),
        ];

        $view = $request->input('view') === 'list' ? 'list' : 'grid';

        return view('backEnd.media.index', compact('items', 'stats', 'view'));
    }

    /** The one upload page; the library itself no longer hosts an upload form. */
    public function create()
    {
        return view('backEnd.media.create', [
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function picker(Request $request)
    {
        // The shared picker shows the newest 15 by default; callers may ask
        // for more, never more than the 60 row page the grid was built for.
        $limit = (int) $request->input('limit', 15);
        $limit = max(1, min(60, $limit));

        $query = $this->filtered($request);
        $total = (clone $query)->count();
        $items = $query->limit($limit)->get();

        return response()->json([
            'items' => $items->map(fn (MediaItem $item) => [
                'id' => $item->id,
                'name' => $item->original_name,
                'path' => $item->path,
                'url' => $item->url(),
                'category_id' => $item->category_id,
                'width' => $item->width,
                'height' => $item->height,
                'size' => $item->size,
                'human_size' => $item->humanSize(),
                'mime' => $item->mime,
            ])->values(),
            'has_more' => $total > $limit,
        ]);
    }

    public function preview(MediaItem $media)
    {
        $path = public_path($media->path);

        abort_unless(is_file($path), 404);

        return response()->file($path);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'files' => 'required|array|min:1',
            'files.*' => 'required|file|mimes:jpeg,png,jpg,gif,webp,svg|max:8192',
            'watermark' => 'nullable|boolean',
            'remove_bg' => 'nullable|boolean',
            'category_id' => 'nullable|integer|exists:categories,id',
        ]);

        $created = [];

        foreach ($data['files'] as $file) {
            $created[] = $this->store->store($file, [
                'watermark' => $request->boolean('watermark'),
                'remove_bg' => $request->boolean('remove_bg'),
                'category_id' => $data['category_id'] ?? null,
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'items' => array_map(fn (MediaItem $item) => [
                    'id' => $item->id,
                    'name' => $item->original_name,
                    'path' => $item->path,
                    'url' => $item->url(),
                    'category_id' => $item->category_id,
                    'bg_removed' => $item->bg_removed,
                    'bg_removed_percent' => $item->bg_removed_percent,
                ], $created),
                'message' => count($created) . ' image(s) uploaded',
            ], 201);
        }

        Toastr::success(count($created) . ' image(s) uploaded to the library', 'Success');

        return redirect()->route('admin.media.index');
    }

    /** Attachment details: the WordPress fields the panel edits. */
    public function details(Request $request, MediaItem $media)
    {
        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'alt_text' => 'nullable|string|max:255',
            'caption' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
        ]);

        $media->update($data);

        if ($request->expectsJson()) {
            return response()->json(['updated' => true, 'item' => $media]);
        }

        Toastr::success('Attachment details saved', 'Success');

        return redirect()->back();
    }

    public function destroy(Request $request, MediaItem $media)
    {
        $force = $request->boolean('force');
        $result = $this->store->destroy($media, $force);

        if ($request->expectsJson()) {
            return response()->json($result, $result['deleted'] ? 200 : 409);
        }

        if (! $result['deleted']) {
            $list = collect($result['usages'])
                ->map(fn ($usage) => $usage['label'] . ' (' . $usage['count'] . ')')
                ->implode(', ');

            Toastr::warning(
                'This image is still used by: ' . $list . '. Send the same delete with force=1 to remove it anyway.',
                'Image in use'
            );

            return redirect()->back();
        }

        Toastr::success('Image deleted from the library', 'Success');

        return redirect()->back();
    }

    public function bulkDestroy(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'force' => 'nullable|boolean',
        ]);

        $deleted = 0;
        $blocked = [];

        foreach (MediaItem::query()->whereIn('id', $data['ids'])->get() as $item) {
            $result = $this->store->destroy($item, $request->boolean('force'));

            if ($result['deleted']) {
                $deleted++;
            } else {
                $blocked[] = $item->original_name;
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'deleted' => $deleted,
                'blocked' => $blocked,
            ]);
        }

        if ($deleted > 0) {
            Toastr::success($deleted . ' image(s) deleted', 'Success');
        }

        if ($blocked !== []) {
            Toastr::warning(
                'Still used, so kept: ' . implode(', ', $blocked) . '. Delete them one by one with "Delete anyway".',
                'Some images were not deleted'
            );
        }

        return redirect()->back();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<MediaItem>
     */
    private function filtered(Request $request)
    {
        $query = MediaItem::query();

        if (($search = trim((string) $request->input('q'))) !== '') {
            $query->where(function ($inner) use ($search) {
                $inner->where('original_name', 'like', '%' . $search . '%')
                    ->orWhere('path', 'like', '%' . $search . '%')
                    ->orWhere('title', 'like', '%' . $search . '%');
            });
        }

        $mimeMap = [
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
        ];

        if (($type = (string) $request->input('type')) !== '' && isset($mimeMap[$type])) {
            $query->where('mime', $mimeMap[$type]);
        }

        // A product picker sends its category: matching rows come first,
        // uncategorised library rows stay available as a fallback, and rows
        // tagged with another category are left out of this picker.
        $categoryId = (int) $request->input('category_id', 0);

        if ($categoryId > 0) {
            $query->where(function ($inner) use ($categoryId) {
                $inner->whereNull('category_id')->orWhere('category_id', $categoryId);
            });

            $query->orderByRaw('CASE WHEN category_id = ? THEN 0 ELSE 1 END', [$categoryId]);
        }

        switch ((string) $request->input('date', '')) {
            case 'month':
                $query->where('created_at', '>=', now()->startOfMonth());
                break;
            case 'last-month':
                $query->whereBetween('created_at', [now()->subMonthNoOverflow()->startOfMonth(), now()->startOfMonth()]);
                break;
            case 'year':
                $query->where('created_at', '>=', now()->startOfYear());
                break;
        }

        return $query->orderByDesc('id');
    }
}
