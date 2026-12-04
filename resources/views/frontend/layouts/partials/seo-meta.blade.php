@php
    /*
     * One <title> and one set of meta tags for every public page.
     *
     * The values come from App\Services\SeoResolver. A page passes its model
     * through the `seoModel` view variable; pages without a model still get the
     * site SEO and their yielded sections. Both frontend layouts include this
     * partial and neither prints its own <title>, so the document can never
     * carry two titles that disagree.
     */
    $generalsetting = $generalsetting ?? \App\Models\GeneralSetting::first();
    $seoModel = $seoModel ?? null;

    /*
     * A layout may pass its own page title/description (landing templates keep
     * them in template fields); otherwise the page's yielded sections are used.
     * The model's own seo_meta_tags row still wins inside the resolver.
     */
    $seoPageTitle = isset($pageTitle)
        ? \App\Support\MetaText::plain($pageTitle)
        : \App\Support\MetaText::plain($__env->yieldContent('title', ''));
    $seoPageDescription = isset($pageDescription)
        ? \App\Support\MetaText::plain($pageDescription)
        : \App\Support\MetaText::plain($__env->yieldContent('meta_description', ''));

    $seoData = app(\App\Services\SeoResolver::class)->forModel(
        $seoModel,
        $seoPageTitle,
        $seoPageDescription,
        $fallbackDescription ?? null,
        \App\Support\MetaText::plain($__env->yieldContent('meta_keywords', '')),
        \App\Support\MetaText::plain($__env->yieldContent('canonical', ''))
    );

    /*
     * Media paths are stored with their "public/" prefix ("public/uploads/
     * settings/logo.png"), but asset() publishes from the document root, so the
     * prefix produced a URL one directory too deep and every og/twitter image
     * 404'd. The prefix is stripped here - once - for the admin's own uploads
     * and for the logo fallback alike.
     *
     * A social image that is not on disk is worse than none, so such a path
     * falls back to the logo, and a logo that is missing too leaves the tag out
     * entirely rather than pointing crawlers at a broken file.
     */
    $resolveImage = static function (?string $path): ?string {
        $path = trim((string) $path);

        if ($path === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }

        $path = ltrim((string) preg_replace('~^public/~', '', $path), '/');

        if (str_contains($path, '/') === false && ! \Illuminate\Support\Facades\File::exists(public_path($path))) {
            $path = 'uploads/product/' . $path;
        }

        return \Illuminate\Support\Facades\File::exists(public_path($path)) ? $path : null;
    };

    $fallbackImage = $generalsetting->white_logo ?? $generalsetting->dark_logo ?? $generalsetting->favicon ?? 'assets/images/logo_icon/logo.png';

    $finalOgImage = $resolveImage($seoData['og_image']) ?: $resolveImage($fallbackImage);
    $finalTwitterImage = $resolveImage($seoData['twitter_image']) ?: $finalOgImage;
@endphp

<title>{{ $seoData['title'] }}</title>
<meta name="title" content="{{ $seoData['title'] }}" />
@if($seoData['description'] !== '')
<meta name="description" content="{{ $seoData['description'] }}" />
@endif
@if($seoData['keywords'] !== '')
<meta name="keywords" content="{{ $seoData['keywords'] }}" />
@endif
<meta name="robots" content="{{ $seoData['robots'] }}" />
<link rel="canonical" href="{{ $seoData['canonical'] }}" />
<link rel="icon" href="{{ \App\Support\Favicon::url() }}" />

<meta property="og:type" content="website" />
<meta property="og:title" content="{{ $seoData['og_title'] }}" />
@if($seoData['og_description'] !== '')
<meta property="og:description" content="{{ $seoData['og_description'] }}" />
@endif
<meta property="og:url" content="{{ $seoData['canonical'] }}" />
@if($finalOgImage)
<meta property="og:image" content="{{ asset($finalOgImage) }}" />
@endif

<meta name="twitter:card" content="summary_large_image" />
<meta name="twitter:title" content="{{ $seoData['twitter_title'] }}" />
@if($seoData['twitter_description'] !== '')
<meta name="twitter:description" content="{{ $seoData['twitter_description'] }}" />
@endif
@if($finalTwitterImage)
<meta name="twitter:image" content="{{ asset($finalTwitterImage) }}" />
@endif
