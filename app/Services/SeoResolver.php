<?php

namespace App\Services;

use App\Models\GeneralSetting;
use App\Support\MetaText;
use Illuminate\Database\Eloquent\Model;

/**
 * Single source for the frontend <head>.
 *
 * Every public page resolves its title, description, image, canonical and
 * robots here. Precedence is deliberate:
 *
 *   per-record seo_meta_tags row  >  the model's own column  >  page section  >  site SEO
 *
 * A page that yields no model (listing, home, 404) still gets the site values,
 * and a page that passes a model gets the model's own SEO data without the view
 * having to remember which column this table spells differently.
 */
class SeoResolver
{
    /** Columns that hold a human description, in the order the shop fills them. */
    private const DESCRIPTION_COLUMNS = [
        'meta_description',
        'meta_decription', // the category family really spells it this way
        'short_description',
        'subtitle',
        'description',
        'content',
    ];

    /** Columns that may hold an image path, relation name or URL. */
    private const IMAGE_COLUMNS = [
        'image_url',
        'image',
        'thumbnail_image',
    ];

    private bool $siteLoaded = false;

    private ?GeneralSetting $site = null;

    /**
     * @return array{
     *     title: string, description: string, keywords: string, image: string,
     *     og_title: string, og_description: string, og_image: string,
     *     twitter_title: string, twitter_description: string, twitter_image: string,
     *     canonical: string, robots: string
     * }
     */
    public function forModel(
        ?Model $model = null,
        ?string $pageTitle = null,
        ?string $pageDescription = null,
        ?string $fallbackDescription = null,
        ?string $pageKeywords = null,
        ?string $pageCanonical = null
    ): array {
        $site = $this->site();
        $siteName = MetaText::plain($site?->name ?? config('app.name'));
        $meta = $this->meta($model);

        $title = MetaText::plain($meta?->meta_title ?? '');
        if ($title === '') {
            $title = $this->fieldTitle($model);
        }
        if ($title === '') {
            $title = MetaText::plain($pageTitle ?? '');
        }
        if ($title === '') {
            $title = $siteName;
        }

        if ($siteName !== '' && $title !== $siteName && ! str_contains(mb_strtolower($title), mb_strtolower($siteName))) {
            $title .= ' - ' . $siteName;
        }

        $description = MetaText::plain($meta?->meta_description ?? '');
        if ($description === '') {
            $description = $this->fieldDescription($model);
        }
        if ($description === '' && $pageDescription !== null) {
            $description = MetaText::plain($pageDescription);
        }
        if ($description === '') {
            $description = MetaText::plain($this->meta($site)?->meta_description ?? '');
        }
        if ($description === '' && $fallbackDescription !== null) {
            $description = MetaText::plain($fallbackDescription);
        }

        $image = MetaText::plain($meta?->meta_image ?? '');
        if ($image === '') {
            $image = $this->fieldImage($model);
        }
        if ($image === '') {
            $image = $this->siteImage($site);
        }

        $keywords = MetaText::plain($meta?->meta_keywords ?? '');
        if ($keywords === '') {
            $keywords = MetaText::plain($pageKeywords ?? '');
        }
        if ($keywords === '') {
            $keywords = MetaText::plain($this->meta($site)?->meta_keywords ?? '');
        }

        $canonical = MetaText::plain($meta?->canonical_url ?? '');
        if ($canonical === '') {
            $canonical = MetaText::plain($pageCanonical ?? '');
        }
        if ($canonical === '') {
            $canonical = url()->current();
        }

        $robots = MetaText::plain($meta?->robots ?? '') ?: 'index,follow';

        $ogTitle = MetaText::plain($meta?->og_title ?? '') ?: $title;
        $ogDescription = MetaText::plain($meta?->og_description ?? '') ?: $description;
        $ogImage = MetaText::plain($meta?->og_image ?? '') ?: $image;

        $twitterTitle = MetaText::plain($meta?->twitter_title ?? '') ?: $ogTitle;
        $twitterDescription = MetaText::plain($meta?->twitter_description ?? '') ?: $ogDescription;
        $twitterImage = MetaText::plain($meta?->twitter_image ?? '') ?: $ogImage;

        return [
            'title' => MetaText::limited($title, 65),
            'description' => MetaText::limited($description, 160),
            'keywords' => MetaText::limited($keywords, 255),
            'image' => $image,
            'og_title' => MetaText::limited($ogTitle, 65),
            'og_description' => MetaText::limited($ogDescription, 160),
            'og_image' => $ogImage,
            'twitter_title' => MetaText::limited($twitterTitle, 65),
            'twitter_description' => MetaText::limited($twitterDescription, 160),
            'twitter_image' => $twitterImage,
            'canonical' => $canonical,
            'robots' => $robots,
        ];
    }

    private function meta(?Model $model): mixed
    {
        if ($model === null || ! method_exists($model, 'seoMeta')) {
            return null;
        }

        return $model->seoMeta;
    }

    private function site(): ?GeneralSetting
    {
        if ($this->siteLoaded) {
            return $this->site;
        }

        $this->siteLoaded = true;
        $this->site = GeneralSetting::query()->where('status', 1)->first()
            ?? GeneralSetting::query()->first();

        return $this->site;
    }

    private function fieldTitle(?Model $model): string
    {
        if ($model === null) {
            return '';
        }

        foreach (['name', 'title', 'subcategoryName', 'childcategoryName'] as $column) {
            $value = MetaText::plain($model->getAttribute($column));

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function fieldDescription(?Model $model): string
    {
        if ($model === null) {
            return '';
        }

        foreach (self::DESCRIPTION_COLUMNS as $column) {
            $value = MetaText::plain($model->getAttribute($column));

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function fieldImage(?Model $model): string
    {
        if ($model === null) {
            return '';
        }

        foreach (self::IMAGE_COLUMNS as $column) {
            $value = $model->getAttribute($column);

            // Product::image is a hasOne relation; Category::image is a string.
            if (is_object($value)) {
                $value = $value->getAttribute('image') ?? $value->getAttribute('image_url') ?? null;
            }

            if (is_array($value)) {
                $value = $value['image'] ?? $value['image_url'] ?? null;
            }

            $path = MetaText::plain($value);

            if ($path !== '') {
                return $path;
            }
        }

        return '';
    }

    private function siteImage(?GeneralSetting $site): string
    {
        if ($site === null) {
            return '';
        }

        foreach (['white_logo', 'dark_logo', 'favicon'] as $column) {
            $path = MetaText::plain($site->getAttribute($column));

            if ($path !== '') {
                return $path;
            }
        }

        return '';
    }
}
