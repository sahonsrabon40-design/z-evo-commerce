<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Intervention\Image\Facades\Image;

/**
 * One writer for every admin SEO form.
 *
 * Forms post seo_meta[...] plus an optional meta_image file. This service
 * stores the image, keeps the media library row (title/alt/caption/description)
 * in step with the uploaded file name, and passes only real seo_meta_tags
 * columns to HasSeoMeta::updateSeoMeta().
 *
 * Before this existed, Category/Subcategory/Childcategory handed the raw
 * request array to updateSeoMeta(), so the uploaded file was cast to its
 * /tmp/phpXXXX temp path and stored as meta_image - a 404 on every page.
 */
class SeoMetaService
{
    /**
     * Image attribute inputs owned by this service, never by seo_meta_tags.
     *
     * @var array<string, string>
     */
    public const IMAGE_META_KEYS = [
        'image_title' => 'title',
        'image_alt' => 'alt_text',
        'image_caption' => 'caption',
        'image_description' => 'description',
    ];

    public function persist(Model $model, Request $request): void
    {
        $payload = (array) $request->input('seo_meta', []);
        $file = $request->file('seo_meta.meta_image');

        if ($file instanceof UploadedFile && $file->isValid()) {
            $payload['meta_image'] = $this->storeImage($file);
        }

        $imageMeta = [];

        foreach (self::IMAGE_META_KEYS as $key => $column) {
            $imageMeta[$column] = trim((string) ($payload[$key] ?? ''));
            unset($payload[$key]);
        }

        // A file object must never reach an Eloquent update: PHP casts it to
        // the uploaded file's temp path, which is deleted after the request.
        $payload = array_filter(
            $payload,
            static fn ($value) => ! $value instanceof UploadedFile && $value !== null && $value !== ''
        );

        $model->updateSeoMeta($payload);
        $model->unsetRelation('seoMeta');

        $path = $model->seoMeta?->meta_image;

        if (! $path) {
            return;
        }

        $originalName = $file instanceof UploadedFile ? $file->getClientOriginalName() : null;

        $this->syncLibraryItem((string) $path, $imageMeta, $originalName);
    }

    /**
     * The media library row that owns this path carries all four attachment
     * values. Blank form fields fall back to the file name, so the data the
     * admin sees in the library always matches the image it belongs to.
     */
    private function syncLibraryItem(string $path, array $imageMeta, ?string $originalName): void
    {
        $item = MediaStoreService::import($path, 'seo_meta');

        if (! $item) {
            return;
        }

        $fallback = MediaStoreService::titleFromFileName($originalName ?: basename($path));

        $fresh = $originalName !== null;
        $title = $imageMeta['title'] !== ''
            ? $imageMeta['title']
            : ($fresh ? $fallback : ($item->title ?: $fallback));

        // A fresh upload's media row was just created from the stored
        // (timestamped) file name, so the original client name wins for all
        // four values. An existing row keeps whatever the admin saved.
        $altDefault = $fresh ? $title : ($item->alt_text ?: $title);
        $captionDefault = $fresh ? $title : ($item->caption ?: $title);
        $descriptionDefault = $fresh ? $title : ($item->description ?: $title);

        $item->fill([
            'title' => $title,
            'alt_text' => $imageMeta['alt_text'] !== '' ? $imageMeta['alt_text'] : $altDefault,
            'caption' => $imageMeta['caption'] !== '' ? $imageMeta['caption'] : $captionDefault,
            'description' => $imageMeta['description'] !== '' ? $imageMeta['description'] : $descriptionDefault,
        ])->save();
    }

    /**
     * Store the social image as webp under uploads/seo and return its relative
     * path. SVG and any file GD cannot decode is kept in its original format
     * instead of failing the whole form.
     */
    private function storeImage(UploadedFile $file): string
    {
        $directory = public_path('uploads/seo');
        File::ensureDirectoryExists($directory, 0755, true);

        $base = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $base = $base !== '' ? Str::limit($base, 60, '') : 'seo-image';
        $name = now()->timestamp . '-' . $base . '-' . Str::lower(Str::random(6));

        try {
            $image = Image::make($file->getRealPath());
            $image->encode('webp', 90);
            $image->save($directory . '/' . $name . '.webp');

            return 'uploads/seo/' . $name . '.webp';
        } catch (\Throwable $e) {
            $extension = strtolower($file->getClientOriginalExtension() ?: 'png');
            $file->move($directory, $name . '.' . $extension);

            return 'uploads/seo/' . $name . '.' . $extension;
        }
    }
}
