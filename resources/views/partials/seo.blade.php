@php
    $routeName = request()->route()?->getName();
    $pageKey = $routeName ? str_replace('.', '_', $routeName) : 'default';

    // A curated per-route SEO block wins. When none exists we fall back to the
    // page-provided $seo / $title (every controller passes a real $title) so each
    // screen gets its own title instead of the generic default entry.
    $pageSeo = trans('seo.pages.' . $pageKey);
    if (! is_array($pageSeo)) {
        $pageSeo = [];
    }

    $defaultSeo = trans('seo.pages.default');
    if (! is_array($defaultSeo)) {
        $defaultSeo = [];
    }

    $meta = isset($seo) && is_array($seo) ? $seo : [];
    $siteName = __('seo.site_name');

    $pageTitle = isset($title) && is_string($title) ? trim($title) : '';
    $suffixedTitle = $pageTitle !== ''
        ? (str_contains($pageTitle, $siteName) ? $pageTitle : $pageTitle . ' - ' . $siteName)
        : null;

    $metaTitle = $meta['title'] ?? ($pageSeo['title'] ?? null) ?? $suffixedTitle ?? ($defaultSeo['title'] ?? null) ?? $siteName;
    $description = $meta['description'] ?? ($pageSeo['description'] ?? null) ?? ($defaultSeo['description'] ?? null) ?? __('seo.default_description');
    $keywords = $meta['keywords'] ?? ($pageSeo['keywords'] ?? null);
    $canonical = \App\Support\Localization::configuredAbsoluteUrl((string) ($meta['canonical'] ?? \App\Support\Localization::contentSetCanonicalUrl() ?? url()->current()));
    $page = request()->integer('page');
    if ($page > 1) {
        $canonical .= (str_contains($canonical, '?') ? '&' : '?').'page='.$page;
    }
    // The alternates carry the same page as the canonical, so the hreflang cluster of page N
    // still contains page N's own canonical.
    $alternatePageSuffix = $page > 1 ? '?page='.$page : '';
    // A locale the page has no translation in gets no alternate: an index there never links
    // back, and one non-reciprocal pair voids the cluster (SEO-03).
    $alternateLinks = [];
    foreach (array_keys(config('localization.enabled', [])) as $alternateLocale) {
        $alternateUrl = \App\Support\Localization::alternateUrlFor((string) $alternateLocale);

        if ($alternateUrl !== null) {
            $alternateLinks[$alternateLocale] = \App\Support\Localization::configuredAbsoluteUrl($alternateUrl).$alternatePageSuffix;
        }
    }
    $defaultAlternateHref = $alternateLinks[\App\Support\Localization::siteDefaultLocale()] ?? $canonical;
    $robots = $meta['robots'] ?? ($pageSeo['robots'] ?? null);
    $currentLocale = app()->getLocale();
    $enabledLocales = config('localization.enabled', []);
    $regionalLocale = $enabledLocales[$currentLocale]['regional'] ?? str_replace('-', '_', $currentLocale);
    $noindexRoutes = config('edugames.seo.noindex_routes', []);

    if (! config('edugames.seo.index', false) || in_array($routeName, $noindexRoutes, true)) {
        $robots = 'noindex, nofollow, noarchive';
    }

    $robots = $robots ?: config('edugames.seo.robots', 'index, follow');
@endphp

<title>{{ $metaTitle }}</title>
<meta name="description" content="{{ $description }}">
@if (filled($keywords))
<meta name="keywords" content="{{ $keywords }}">
@endif
<meta name="robots" content="{{ $robots }}">
<meta name="author" content="{{ $siteName }}">
@include('partials.app-icons')
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="EduGames">
<link rel="canonical" href="{{ $canonical }}">
@foreach ($alternateLinks as $locale => $alternateHref)
    <link rel="alternate" hreflang="{{ $locale }}" href="{{ $alternateHref }}">
@endforeach
<link rel="alternate" hreflang="x-default" href="{{ $defaultAlternateHref }}">
<meta property="og:type" content="{{ $meta['type'] ?? 'website' }}">
<meta property="og:site_name" content="{{ $siteName }}">
<meta property="og:locale" content="{{ $regionalLocale }}">
@foreach ($enabledLocales as $locale => $localeConfig)
    @continue($locale === $currentLocale)
    <meta property="og:locale:alternate" content="{{ $localeConfig['regional'] ?? str_replace('-', '_', $locale) }}">
@endforeach
<meta property="og:url" content="{{ $canonical }}">
<meta property="og:title" content="{{ $meta['og_title'] ?? $metaTitle }}">
<meta property="og:description" content="{{ $meta['og_description'] ?? $description }}">
@if (! empty($meta['image']))
    <meta property="og:image" content="{{ $meta['image'] }}">
    <meta name="twitter:image" content="{{ $meta['image'] }}">
@endif
@if (($meta['type'] ?? 'website') === 'article')
    @if (! empty($meta['article_published_time']))
        <meta property="article:published_time" content="{{ $meta['article_published_time'] }}">
    @endif
    @if (! empty($meta['article_modified_time']))
        <meta property="article:modified_time" content="{{ $meta['article_modified_time'] }}">
    @endif
@endif
<meta name="twitter:card" content="{{ $meta['twitter_card'] ?? 'summary_large_image' }}">
<meta name="twitter:url" content="{{ $canonical }}">
<meta name="twitter:title" content="{{ $meta['twitter_title'] ?? $metaTitle }}">
<meta name="twitter:description" content="{{ $meta['twitter_description'] ?? $description }}">
@php
    $jsonLd = $meta['json_ld'] ?? null;
    $jsonLdItems = [];

    if (is_array($jsonLd)) {
        $jsonLdItems = array_is_list($jsonLd) && isset($jsonLd[0]) && is_array($jsonLd[0])
            ? $jsonLd
            : [$jsonLd];
    }
@endphp
@foreach ($jsonLdItems as $jsonLdItem)
    <script type="application/ld+json">
        {!! json_encode($jsonLdItem, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PRETTY_PRINT) !!}
    </script>
@endforeach
