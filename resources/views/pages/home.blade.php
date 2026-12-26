@php
    use App\Support\Localization;

    $locale = app()->getLocale();
    $contactEmail = __('legal.contact_email');
    $registrationEnabled = app(\App\Services\Auth\RegistrationAvailability::class)->enabled();
    $registrationTargetUrl = $registrationEnabled
        ? route('register', ['locale' => $locale])
        : route('login', ['locale' => $locale]);
    $heroPrimaryLabel = __('home.hero.material_cta');
    $heroGamesLabel = __('home.hero.games_cta');
    $heroPrimaryUrl = auth()->check()
        ? route('materials.crossword.create', ['locale' => $locale])
        : $registrationTargetUrl;
    $heroSecondaryUrl = route('games.index', ['locale' => $locale]);
    $homepageImage = static function (string $path): array {
        $normalizedPath = ltrim(trim($path), '/');

        if ($normalizedPath === '' || preg_match('/^https?:\/\//i', $normalizedPath) === 1) {
            return ['src' => $path, 'width' => null, 'height' => null];
        }

        $extension = strtolower(pathinfo($normalizedPath, PATHINFO_EXTENSION));

        if ($extension !== 'svg' && $extension !== 'webp') {
            $webpPath = preg_replace('/\.(png|jpe?g)$/i', '.webp', $normalizedPath);

            if (is_string($webpPath) && $webpPath !== $normalizedPath && is_file(public_path($webpPath))) {
                $normalizedPath = $webpPath;
            }
        }

        $size = $extension === 'svg' ? false : @getimagesize(public_path($normalizedPath));

        return [
            'src' => asset($normalizedPath),
            'width' => is_array($size) ? $size[0] : null,
            'height' => is_array($size) ? $size[1] : null,
        ];
    };
    $gameCatalog = collect((array) config('games.catalog', []));
    $featuredGames = $gameCatalog
        ->except(['online_tug_of_war'])
        ->map(fn (array $game): array => [
            'title' => __((string) ($game['label'] ?? 'games.page_title')),
            'description' => __((string) ($game['description'] ?? 'games.page_subtitle')),
            'image' => $homepageImage((string) ($game['image'] ?? 'images/games/b12d909c-863c-54ce-8bbb-5a06231abc40.webp')),
            'url' => route(
                (string) ($game['route_name'] ?? 'games.index'),
                ['locale' => $locale, ...((array) ($game['route_params'] ?? []))],
            ),
        ])
        ->values()
        ->all();
    $materialsUrl = auth()->check()
        ? Localization::path('/materials', $locale)
        : $registrationTargetUrl;
    $cardTitleClass = 'min-w-0 hyphens-auto break-words text-lg font-semibold leading-7 text-gray-900 dark:text-white';
    $cardTextClass = 'mt-3 min-h-12 flex-1 text-sm leading-6 text-gray-500 dark:text-gray-400';
    $cardActionClass = 'mt-5 inline-flex min-h-10 w-full items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-4 text-center text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900';
    $mediaCardBaseClass = 'group flex h-full flex-col overflow-hidden rounded-[10px] border border-gray-200 bg-gray-50/70 transition hover:-translate-y-0.5 hover:border-brand-200 hover:bg-white hover:shadow-theme-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-800 dark:bg-white/[0.03] dark:hover:border-brand-500/30 dark:hover:bg-white/[0.06]';
    $sectionHeaderClass = 'dashboard-page-heading';
    $sectionTextClass = 'dashboard-page-subtitle';
    $iconToneClass = 'bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20';
    $materialUrl = static fn (string $routeName): string => auth()->check()
        ? route($routeName, ['locale' => $locale])
        : $registrationTargetUrl;
    $materialTools = [
        [
            'title' => __('home.materials.crossword_title'),
            'text' => __('home.materials.crossword_text'),
            'image' => $homepageImage('images/materials/44a7fd34-6158-5c4d-b0c9-f973de214462.webp'),
            'url' => $materialUrl('materials.crossword.create'),
            'action' => __('home.materials.crossword_action'),
        ],
        [
            'title' => __('home.materials.worksheet_title'),
            'text' => __('home.materials.worksheet_text'),
            'image' => $homepageImage('images/materials/93f7ff3d-9d50-5707-b00c-06be1ac540f0.webp'),
            'url' => $materialUrl('materials.worksheet.create'),
            'action' => __('home.materials.worksheet_action'),
        ],
        [
            'title' => __('home.materials.topic_title'),
            'text' => __('home.materials.topic_text'),
            'image' => $homepageImage('images/materials/3acdbf63-7b09-5c5b-8560-ec66e399a760.webp'),
            'url' => $materialUrl('materials.topic.create'),
            'action' => __('home.materials.topic_action'),
        ],
    ];
    $productCards = [
        ['key' => 'games', 'image' => $homepageImage('images/home/products/7a1ab5b7-bbb6-5354-b773-cc826b378eba.webp'), 'url' => route('games.index', ['locale' => $locale])],
        ['key' => 'materials', 'image' => $homepageImage('images/home/products/0e4a1082-eef8-58a3-83b3-d32f59f9ef4a.webp'), 'url' => $materialsUrl],
        ['key' => 'quiz', 'image' => $homepageImage('images/home/products/035057a5-7222-58d8-bf04-8dd2c46cb62a.webp'), 'url' => route('games.online-quiz.hub', ['locale' => $locale])],
        ['key' => 'videos', 'image' => $homepageImage('images/home/products/e05e4bff-71c6-5a7c-9187-22980e44209e.webp'), 'url' => route('videos.index', ['locale' => $locale])],
        ['key' => 'blog', 'image' => $homepageImage('images/home/products/ef605c16-f943-598b-bc80-5306fa08d43f.webp'), 'url' => route('blog.index', ['locale' => $locale])],
        ['key' => 'pricing', 'image' => $homepageImage('images/home/products/e66f544d-c76e-5ae9-abbe-2f1c246084dd.webp'), 'url' => route('pricing.index', ['locale' => $locale])],
    ];
    $howSteps = [
        ['key' => 'choose', 'image' => $homepageImage('images/home/how/37ebc405-1156-5cb0-9e17-d7193eead098.webp')],
        ['key' => 'create', 'image' => $homepageImage('images/home/how/9e4c9d06-a476-535e-b790-395f8dcd6e18.webp')],
        ['key' => 'share', 'image' => $homepageImage('images/home/how/df03bdf5-6cab-5c9a-918f-047f054115a9.webp')],
    ];
    $proofItems = [
        ['key' => 'reinforce', 'image' => $homepageImage('images/home/proof/37de3d28-79aa-59ea-82c2-bad82a05961a.webp')],
        ['key' => 'assess', 'image' => $homepageImage('images/home/proof/7efbd7d3-5f33-56a0-b668-9238e601295b.webp')],
        ['key' => 'connect', 'image' => $homepageImage('images/home/how/df03bdf5-6cab-5c9a-918f-047f054115a9.webp')],
    ];
    $resourceCards = [
        ['key' => 'videos', 'image' => $homepageImage('images/home/resources/6cfa2d9c-9bc6-5a06-921e-e1a7fa3e9b79.webp'), 'url' => route('videos.index', ['locale' => $locale])],
        ['key' => 'blog', 'image' => $homepageImage('images/home/resources/a2925ccc-547c-57cf-b974-6892c97d1f9a.webp'), 'url' => route('blog.index', ['locale' => $locale])],
        ['key' => 'faq', 'image' => $homepageImage('images/home/resources/5f762d0f-c576-5843-a7ad-2b49badf746d.webp'), 'url' => Localization::path('/', $locale).'#faq'],
    ];
    $faqItems = collect(['audience', 'difference', 'start', 'pricing', 'devices'])
        ->map(fn (string $key): array => [
            'question' => __('home.faq.items.'.$key.'.question'),
            'answer' => __('home.faq.items.'.$key.'.answer'),
        ])
        ->all();
    $platformLinks = [
        ['label' => __('home.footer.columns.platform.links.about'), 'href' => route('about.show', ['locale' => $locale])],
        ['label' => __('home.footer.columns.platform.links.free_games'), 'href' => Localization::path('/games', $locale)],
        ['label' => __('home.footer.columns.platform.links.materials'), 'href' => Localization::path('/materials', $locale)],
        ['label' => __('home.footer.columns.platform.links.pricing'), 'href' => route('pricing.index', ['locale' => $locale])],
    ];
    $supportLinks = [
        ['label' => __('home.footer.columns.support.links.contact'), 'href' => route('contact.show', ['locale' => $locale])],
        ['label' => __('home.footer.columns.support.links.blog'), 'href' => route('blog.index', ['locale' => $locale])],
        ['label' => __('home.footer.columns.support.links.videos'), 'href' => route('videos.index', ['locale' => $locale])],
        ['label' => __('home.footer.columns.support.links.helpdesk'), 'href' => Localization::path('/support', $locale)],
        ['label' => __('home.footer.columns.support.links.faq'), 'href' => route('faq.show', ['locale' => $locale])],
    ];
    $socialLinks = collect(['telegram', 'instagram', 'facebook', 'youtube', 'x'])
        ->map(function (string $name): ?array {
            $href = trim((string) data_get(config('edugames.social_links'), $name.'.href', ''));

            if ($href === '') {
                return null;
            }

            return [
                'name' => $name,
                'icon' => $name === 'x' ? 'brand-x' : $name,
                'label' => __('home.footer.social.'.$name),
                'href' => $href,
            ];
        })
        ->filter()
        ->values()
        ->all();
    $onlineGameUrl = route('games.tug-of-war.hub', ['locale' => $locale]);
    $onlineIllustration = $homepageImage('images/home/a439c9a9-8313-5770-99ae-8474940e5701.webp');
    $onlinePreviewVideo = \App\Support\MediaAsset::url('home/online-preview.mp4');
    $onlinePreviewPoster = asset('images/home/online-preview-poster.webp');
    $onlineScore = ['blue' => 3, 'red' => 3, 'seconds' => 267, 'time' => '04:27'];
    $testimonials = collect([
        ['key' => 'nazokat', 'reactions' => 4],
        ['key' => 'aliya', 'reactions' => 5],
        ['key' => 'ozodaxon', 'reactions' => 3],
        ['key' => 'saida', 'reactions' => 4],
        ['key' => 'mamura', 'reactions' => 2],
        ['key' => 'history', 'reactions' => 3, 'anonymous' => true],
        ['key' => 'parent', 'reactions' => 2, 'anonymous' => true],
    ])
        ->map(function (array $testimonial): array {
            $name = __("home.testimonials.items.{$testimonial['key']}.name");

            return $testimonial + [
                'anonymous' => false,
                'name' => $name,
                'role' => __("home.testimonials.items.{$testimonial['key']}.role"),
                'quote' => __("home.testimonials.items.{$testimonial['key']}.quote"),
                'initials' => collect(preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [])
                    ->take(2)
                    ->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))
                    ->implode(''),
            ];
        })
        ->all();
    $legalLinks = [
        ['label' => __('home.footer.legal.offer'), 'href' => route('legal.offer', ['locale' => $locale])],
        ['label' => __('home.footer.legal.terms'), 'href' => route('legal.terms', ['locale' => $locale])],
        ['label' => __('home.footer.legal.privacy'), 'href' => route('legal.privacy', ['locale' => $locale])],
        ['label' => __('home.footer.legal.cookies'), 'href' => route('legal.cookies', ['locale' => $locale])],
        ['label' => __('home.footer.legal.refund'), 'href' => route('legal.refund', ['locale' => $locale])],
    ];
@endphp

@extends('layouts.app')

@push('head')
<script type="application/ld+json">
{!! json_encode([
    '@'.'context' => 'https://schema.org',
    '@type'    => 'WebSite',
    'name'     => __('seo.site_name'),
    'alternateName' => config('edugames.seo.alternate_names', []),
    'url'      => rtrim(\App\Support\Localization::configuredAbsoluteUrl('/'), '/'),
    'inLanguage' => \App\Support\Localization::enabledLocales(),
    'potentialAction' => [
        '@type'  => 'SearchAction',
        'target' => [
            '@type'       => 'EntryPoint',
            'urlTemplate' => rtrim(\App\Support\Localization::configuredAbsoluteUrl(\App\Support\Localization::path('/search', $locale)), '/').'?q={search_term_string}',
        ],
        'query-input' => 'required name=search_term_string',
    ],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) !!}
</script>
<script type="application/ld+json">
{!! json_encode([
    '@'.'context' => 'https://schema.org',
    '@type'    => 'Organization',
    'name'     => __('seo.site_name'),
    'alternateName' => config('edugames.seo.alternate_names', []),
    'url'      => rtrim(\App\Support\Localization::configuredAbsoluteUrl('/'), '/'),
    'logo'     => [
        '@type' => 'ImageObject',
        'url'   => \App\Support\BrandAssets::logoBlackUrl(),
    ],
    'sameAs' => array_values(array_filter([
        trim((string) data_get(config('edugames.social_links'), 'telegram.href', '')),
        trim((string) data_get(config('edugames.social_links'), 'instagram.href', '')),
        trim((string) data_get(config('edugames.social_links'), 'facebook.href', '')),
        trim((string) data_get(config('edugames.social_links'), 'youtube.href', '')),
        trim((string) data_get(config('edugames.social_links'), 'x.href', '')),
    ])),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) !!}
</script>
@if ($homeCards['context'] !== null)
@vite('resources/js/home-cards.js')
@endif
@endpush

@section('content')
    <main id="main" class="space-y-6" data-landing-scroll-restore>

        {{-- HERO --}}
        <section aria-labelledby="home-hero-title" data-home-hero>
            <article class="relative isolate overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-9 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8 sm:py-11 lg:py-12">
                <div class="relative mx-auto flex max-w-3xl flex-col items-center text-center">
                    <span class="inline-flex items-center gap-2 rounded-full border border-brand-100 bg-brand-50 px-3.5 py-1.5 text-xs font-semibold text-brand-700 dark:border-brand-500/20 dark:bg-brand-500/10 dark:text-brand-200">
                        <x-menu.icon name="sparkles" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        {{ __('home.hero.badge') }}
                    </span>

                    <h1 id="home-hero-title" class="mt-6 hyphens-auto break-words text-[clamp(1.6rem,4vw,3.25rem)] font-bold leading-[1.1] tracking-[-0.03em] text-gray-950 dark:text-white">
                        {{ __('home.hero.title') }}
                    </h1>

                    <p class="mt-5 max-w-2xl text-base leading-7 text-gray-600 dark:text-gray-300 sm:text-lg sm:leading-8">
                        {{ __('home.hero.description') }}
                    </p>

                    <div class="mt-8 flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center sm:justify-center">
                        <a href="{{ $heroPrimaryUrl }}" class="inline-flex min-h-12 items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-6 py-3 text-sm font-semibold text-white shadow-theme-md transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900">
                            {{ $heroPrimaryLabel }}
                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                        </a>
                        <a href="{{ $heroSecondaryUrl }}" class="inline-flex min-h-12 items-center justify-center gap-2 rounded-[10px] border border-gray-200 bg-white/80 px-6 py-3 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:bg-white hover:text-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30 dark:hover:bg-white/[0.08] dark:hover:text-brand-200 dark:focus-visible:ring-offset-gray-900">
                            <x-menu.icon name="game" class="h-4 w-4" aria-hidden="true" />
                            {{ $heroGamesLabel }}
                        </a>
                    </div>

                    <p class="mt-5 inline-flex items-center justify-center gap-2 text-sm font-medium text-gray-500 dark:text-gray-400">
                        <x-menu.icon name="check" class="h-4 w-4 shrink-0 text-success-500" aria-hidden="true" />
                        {{ __('home.hero.reassurance') }}
                    </p>
                </div>
            </article>
        </section>

        {{-- SUBJECTS --}}
        <section aria-labelledby="home-subjects-title" class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8"@if ($homeCards['context'] !== null) data-home-cards="{{ $homeCards['context'] }}" data-home-cards-day="{{ $homeCards['day'] }}" data-home-cards-url="{{ route('api.home-cards.events.store') }}"@endif>
            <div class="{{ $sectionHeaderClass }}">
                <span class="dashboard-page-icon">
                    <x-menu.icon :name="$homeCards['daily'] ? 'game' : 'book-open'" class="h-6 w-6" aria-hidden="true" />
                </span>
                <h2 id="home-subjects-title" class="dashboard-page-title">{{ $homeCards['daily'] ? __('home.cards.title') : __('home.subjects.title') }}</h2>
            </div>
            <p class="{{ $sectionTextClass }}">{{ $homeCards['daily'] ? __('home.cards.subtitle') : __('home.subjects.subtitle') }}</p>
            <div class="mt-7 grid grid-cols-1 gap-4 sm:grid-cols-2 md:grid-cols-3">
                @foreach ($homeCards['cards'] as $card)
                    @php($cardName = $card['name'])
                    <a href="{{ $card['url'] }}"@if ($homeCards['context'] !== null) data-home-card-slot="{{ $loop->iteration }}"@endif class="group flex flex-col overflow-hidden rounded-[10px] border border-gray-200 bg-gray-50/60 transition hover:-translate-y-0.5 hover:border-brand-200 hover:bg-white hover:shadow-theme-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-800 dark:bg-white/[0.03] dark:hover:border-brand-500/30 dark:hover:bg-white/[0.06]">
                        @if ($card['image'])
                            <div class="aspect-[16/9] w-full overflow-hidden border-b border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
                                <img src="{{ $card['image']['src'] }}" @if ($card['image']['srcset'] !== '') srcset="{{ $card['image']['srcset'] }}" sizes="{{ $card['image']['sizes'] }}" @endif width="{{ $card['image']['width'] }}" height="{{ $card['image']['height'] }}" alt="{{ $card['label'] !== null ? '' : $cardName }}" class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]" loading="lazy" decoding="async">
                            </div>
                        @endif
                        <div class="flex flex-1 flex-col p-4">
                            @if ($card['label'] !== null)
                                <p class="mb-1 text-sm font-semibold leading-5 text-brand-600 dark:text-brand-400">{{ $card['label'] }}</p>
                            @endif
                            <h3 class="{{ $card['label'] !== null ? 'line-clamp-5 text-balance text-base font-semibold leading-6 lg:text-lg lg:leading-7' : 'text-lg font-semibold leading-7' }} text-gray-900 dark:text-white">{{ $cardName }}</h3>
                            <p class="mt-1 mb-4 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $card['text'] }}</p>
                            <span class="mt-auto inline-flex h-11 w-full items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-4 text-center text-sm font-semibold text-white shadow-theme-sm transition group-hover:bg-brand-600 group-hover:shadow-theme-md">
                                <x-menu.icon name="play-circle" class="h-4 w-4" aria-hidden="true" />
                                {{ $card['button'] }}
                            </span>
                        </div>
                    </a>
                @endforeach
            </div>
            @if ($homeCards['subjects'] !== [])
                <nav aria-labelledby="home-more-subjects-title" class="mt-6 text-center">
                    <h3 id="home-more-subjects-title" class="text-base font-semibold text-gray-900 dark:text-white">{{ __('home.cards.more_subjects') }}</h3>
                    <ul class="mt-2 flex flex-wrap justify-center gap-x-4 gap-y-1">
                        @foreach ($homeCards['subjects'] as $subject)
                            <li>
                                <a href="{{ $subject['url'] }}" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-[10px] px-1 text-base font-medium text-brand-600 transition hover:text-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-brand-400 dark:hover:text-brand-300">{{ $subject['name'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                </nav>
            @endif
            <div class="mt-6 flex justify-center">
                <a href="{{ $homeCards['daily'] ? $heroSecondaryUrl : $onlineGameUrl }}" class="inline-flex{{ $homeCards['daily'] ? ' min-h-11' : '' }} items-center gap-2 rounded-[10px] bg-brand-500 px-5 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900">
                    {{ $homeCards['daily'] ? __('home.cards.all_games') : __('home.subjects.cta') }}
                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                </a>
            </div>
        </section>

        {{-- PRODUCT OVERVIEW --}}
        <section aria-labelledby="home-products-title" class="overflow-hidden rounded-[10px] border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="border-b border-gray-100 px-6 py-5 dark:border-gray-800 sm:px-8">
                <div class="{{ $sectionHeaderClass }}">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="layout-grid" class="h-6 w-6" aria-hidden="true" />
                    </span>
                    <h2 id="home-products-title" class="min-w-0 dashboard-page-title">{{ __('home.products.title') }}</h2>
                </div>
                <p class="{{ $sectionTextClass }}">{{ __('home.products.subtitle') }}</p>
            </div>
            <div class="grid gap-4 px-6 py-6 sm:grid-cols-2 sm:px-8 md:grid-cols-3">
                @foreach ($productCards as $product)
                    <article class="{{ $mediaCardBaseClass }}">
                        <div class="aspect-[16/9] overflow-hidden border-b border-gray-100 bg-brand-50/60 dark:border-gray-800 dark:bg-gray-900/80">
                            <img
                                src="{{ $product['image']['src'] }}"
                                @if ($product['image']['width']) width="{{ $product['image']['width'] }}" height="{{ $product['image']['height'] }}" @endif
                                alt=""
                                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                                loading="lazy"
                                decoding="async"
                                aria-hidden="true"
                            >
                        </div>
                        <div class="flex flex-1 flex-col p-5">
                            <h3 class="{{ $cardTitleClass }}">{{ __('home.products.cards.'.$product['key'].'.title') }}</h3>
                            <p class="{{ $cardTextClass }}">{{ __('home.products.cards.'.$product['key'].'.text') }}</p>
                            <a href="{{ $product['url'] }}" class="{{ $cardActionClass }}">
                                {{ __('home.products.cards.'.$product['key'].'.action') }}
                                <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                            </a>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        {{-- GAMES --}}
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="flex flex-col gap-4 border-b border-gray-100 px-6 py-5 dark:border-gray-800 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:px-8">
                <div class="min-w-0 flex-1">
                    <div class="{{ $sectionHeaderClass }}">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                            <x-menu.icon name="game" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <h2 class="min-w-0 dashboard-page-title">{{ __('home.games.section_title') }}</h2>
                    </div>
                    <p class="{{ $sectionTextClass }}">{{ __('home.games.section_subtitle') }}</p>
                </div>
                <a href="{{ route('games.index', ['locale' => $locale]) }}" class="inline-flex shrink-0 self-start items-center gap-2 rounded-[10px] bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 sm:self-auto">
                    {{ __('home.games.section_cta') }}
                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                </a>
            </div>
            <div class="px-6 py-6 sm:px-8">
                <div class="grid gap-4 sm:grid-cols-2 md:grid-cols-3">
                    @foreach ($featuredGames as $game)
                        <article class="group relative flex flex-col overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30">
                            <a href="{{ $game['url'] }}" class="absolute inset-0 z-10 rounded-[10px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900" aria-label="{{ $game['title'] }}"></a>
                            <div class="aspect-[16/10] w-full overflow-hidden bg-gray-50 dark:bg-gray-900">
                                <img src="{{ $game['image']['src'] }}" @if ($game['image']['width']) width="{{ $game['image']['width'] }}" height="{{ $game['image']['height'] }}" @endif alt="{{ $game['title'] }}" class="h-full w-full object-cover" loading="lazy">
                            </div>
                            <div class="flex flex-1 flex-col p-4">
                                <h3 class="text-lg font-semibold tracking-tight text-gray-900 hyphens-auto break-words dark:text-white/90">{{ $game['title'] }}</h3>
                                <p class="mt-1.5 min-h-12 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $game['description'] }}</p>
                                <span class="mt-4 inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-4 py-2 text-center text-sm font-semibold text-white shadow-theme-sm transition group-hover:bg-brand-600 group-hover:shadow-theme-md">
                                    <x-menu.icon name="play-circle" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('games.start_game') }}
                                </span>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ONLINE GAME --}}
        <section aria-labelledby="home-online-title" class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8 sm:py-10">
            <div class="flex flex-col gap-4 border-b border-gray-100 pb-5 dark:border-gray-800 sm:flex-row sm:flex-wrap sm:items-start sm:justify-between">
                <div class="min-w-0 flex-1">
                    <div class="{{ $sectionHeaderClass }}">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="play-circle" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <h2 id="home-online-title" class="min-w-0 dashboard-page-title">{{ __('home.online.title') }}</h2>
                    </div>
                    <p class="{{ $sectionTextClass }}">{{ __('home.online.subtitle') }}</p>
                </div>
                <a href="{{ $onlineGameUrl }}" class="inline-flex shrink-0 self-start items-center gap-2 rounded-[10px] bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 sm:self-auto">
                    <x-menu.icon name="play-circle" class="h-4 w-4" aria-hidden="true" />
                    {{ __('home.online.cta') }}
                </a>
            </div>

            <div class="grid items-start gap-5 pt-6 lg:grid-cols-2 lg:gap-7">
                <figure class="overflow-hidden rounded-[10px] border border-gray-200 bg-brand-50/60 dark:border-gray-800 dark:bg-gray-900/80 lg:mt-8">
                    <img
                        src="{{ $onlineIllustration['src'] }}"
                        alt="{{ __('home.online.illustration_alt') }}"
                        class="block aspect-[600/202] h-full w-full object-cover"
                        loading="lazy"
                        decoding="async"
                        width="{{ $onlineIllustration['width'] ?? 1800 }}"
                        height="{{ $onlineIllustration['height'] ?? 606 }}"
                    >
                </figure>

                <figure class="m-0">
                    <figcaption class="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 px-1 pb-3">
                        <span class="flex min-w-0 items-baseline justify-start gap-1 whitespace-nowrap text-[11px] font-bold text-brand-600 dark:text-brand-300 xsm:text-xs sm:text-sm">
                            <span>{{ __('home.online.score.blue') }}</span>
                            <span class="shrink-0 tabular-nums">&mdash;&nbsp;{{ $onlineScore['blue'] }}</span>
                        </span>
                        <span class="inline-flex shrink-0 items-center justify-center gap-1.5 text-[11px] font-bold tabular-nums text-gray-700 dark:text-gray-200 xsm:text-xs sm:text-sm">
                            <x-menu.icon name="clock" class="h-3.5 w-3.5 sm:h-4 sm:w-4" aria-hidden="true" />
                            <span data-home-match-clock="{{ $onlineScore['seconds'] }}" role="timer" aria-live="off">{{ $onlineScore['time'] }}</span>
                        </span>
                        <span class="flex min-w-0 items-baseline justify-end gap-1 whitespace-nowrap text-[11px] font-bold text-error-600 dark:text-error-300 xsm:text-xs sm:text-sm">
                            <span>{{ __('home.online.score.red') }}</span>
                            <span class="shrink-0 tabular-nums">&mdash;&nbsp;{{ $onlineScore['red'] }}</span>
                        </span>
                    </figcaption>
                    <div
                        role="img"
                        aria-label="{{ __('home.online.preview_alt') }}"
                        class="aspect-[600/202] overflow-hidden rounded-[10px] border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900/80"
                    >
                        <video
                            data-home-preview-video
                            poster="{{ $onlinePreviewPoster }}"
                            class="block h-full w-full object-cover"
                            width="600"
                            height="202"
                            muted
                            loop
                            playsinline
                            preload="none"
                        >
                            <source src="{{ $onlinePreviewVideo }}" type="video/mp4">
                        </video>
                    </div>
                </figure>
            </div>
        </section>

        {{-- MATERIALS --}}
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="flex flex-col gap-4 border-b border-gray-100 px-6 py-5 dark:border-gray-800 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:px-8">
                <div class="min-w-0 flex-1">
                    <div class="{{ $sectionHeaderClass }}">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                            <x-menu.icon name="sparkles" class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <h2 class="min-w-0 dashboard-page-title">{{ __('home.materials.section_title') }}</h2>
                    </div>
                    <p class="{{ $sectionTextClass }}">{{ __('home.materials.section_subtitle') }}</p>
                </div>
                <a href="{{ $materialsUrl }}" class="inline-flex shrink-0 self-start items-center gap-2 rounded-[10px] bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 sm:self-auto">
                    {{ __('home.materials.section_cta') }}
                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                </a>
            </div>
            <div class="px-6 py-6 sm:px-8">
                <div class="grid gap-4 sm:grid-cols-2 md:grid-cols-3">
                    @foreach ($materialTools as $tool)
                        <article class="{{ $mediaCardBaseClass }}">
                            <div class="aspect-[16/10] overflow-hidden border-b border-gray-100 bg-brand-50/60 dark:border-gray-800 dark:bg-gray-900/80">
                                <img
                                    src="{{ $tool['image']['src'] }}"
                                    @if ($tool['image']['width']) width="{{ $tool['image']['width'] }}" height="{{ $tool['image']['height'] }}" @endif
                                    alt=""
                                    class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                                    loading="lazy"
                                    decoding="async"
                                    aria-hidden="true"
                                >
                            </div>
                            <div class="flex flex-1 flex-col p-5">
                                <h3 class="{{ $cardTitleClass }}">{{ $tool['title'] }}</h3>
                                <p class="{{ $cardTextClass }}">{{ $tool['text'] }}</p>
                                <a href="{{ $tool['url'] }}" class="{{ $cardActionClass }}">
                                    {{ $tool['action'] }}
                                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                </a>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- HOW IT WORKS --}}
        <section aria-labelledby="home-how-title" class="rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <div class="border-b border-gray-100 pb-5 dark:border-gray-800">
                <div class="{{ $sectionHeaderClass }}">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="arrow-right" class="h-6 w-6" aria-hidden="true" />
                    </span>
                    <h2 id="home-how-title" class="min-w-0 dashboard-page-title">{{ __('home.how.title') }}</h2>
                </div>
                <p class="{{ $sectionTextClass }}">{{ __('home.how.subtitle') }}</p>
            </div>
            <ol class="pt-6 grid gap-4 sm:grid-cols-2 md:grid-cols-3">
                @foreach ($howSteps as $step)
                    <li class="{{ $mediaCardBaseClass }}">
                        <div class="aspect-[16/10] overflow-hidden border-b border-gray-100 bg-brand-50/60 dark:border-gray-800 dark:bg-gray-900/80">
                            <img
                                src="{{ $step['image']['src'] }}"
                                @if ($step['image']['width']) width="{{ $step['image']['width'] }}" height="{{ $step['image']['height'] }}" @endif
                                alt=""
                                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                                loading="lazy"
                                decoding="async"
                                aria-hidden="true"
                            >
                        </div>
                        <div class="flex flex-1 flex-col p-5">
                            <h3 class="{{ $cardTitleClass }}">{{ __('home.how.steps.'.$step['key'].'.title') }}</h3>
                            <p class="{{ $cardTextClass }}">{{ __('home.how.steps.'.$step['key'].'.text') }}</p>
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>

        {{-- VERIFIED BENEFITS --}}
        <section aria-labelledby="home-proof-title" class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <div class="border-b border-gray-100 pb-5 dark:border-gray-800">
                <div class="{{ $sectionHeaderClass }}">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="clipboard-list" class="h-6 w-6" aria-hidden="true" />
                    </span>
                    <h2 id="home-proof-title" class="min-w-0 dashboard-page-title">{{ __('home.proof.title') }}</h2>
                </div>
                <p class="{{ $sectionTextClass }}">{{ __('home.proof.subtitle') }}</p>
            </div>
            <div class="pt-6 grid gap-4 sm:grid-cols-2 md:grid-cols-3">
                @foreach ($proofItems as $item)
                    <article class="{{ $mediaCardBaseClass }}">
                        <div class="aspect-[16/10] overflow-hidden border-b border-gray-100 bg-brand-50/60 dark:border-gray-800 dark:bg-gray-900/80">
                            <img
                                src="{{ $item['image']['src'] }}"
                                @if ($item['image']['width']) width="{{ $item['image']['width'] }}" height="{{ $item['image']['height'] }}" @endif
                                alt=""
                                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                                loading="lazy"
                                decoding="async"
                                aria-hidden="true"
                            >
                        </div>
                        <div class="flex flex-1 flex-col p-5">
                            <h3 class="{{ $cardTitleClass }}">{{ __('home.proof.items.'.$item['key'].'.title') }}</h3>
                            <p class="{{ $cardTextClass }}">{{ __('home.proof.items.'.$item['key'].'.text') }}</p>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        {{-- TESTIMONIALS --}}
        <section aria-labelledby="home-testimonials-title" class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <div class="border-b border-gray-100 pb-5 dark:border-gray-800">
                <div class="{{ $sectionHeaderClass }}">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="support" class="h-6 w-6" aria-hidden="true" />
                    </span>
                    <h2 id="home-testimonials-title" class="min-w-0 dashboard-page-title">{{ __('home.testimonials.title') }}</h2>
                </div>
                <p class="{{ $sectionTextClass }}">{{ __('home.testimonials.subtitle') }}</p>
            </div>
            <div class="pt-6">
                <div class="home-testimonial-marquee" data-home-testimonial-marquee>
                    <div class="home-testimonial-track" data-home-testimonial-track>
                        @for ($duplicate = 0; $duplicate < 2; $duplicate++)
                            <div class="home-testimonial-group" @if ($duplicate === 1) aria-hidden="true" @endif>
                                @foreach ($testimonials as $testimonial)
                                    <figure class="home-testimonial-card">
                                        <div class="home-testimonial-head">
                                            <span class="home-testimonial-avatar" aria-hidden="true">
                                                @if ($testimonial['anonymous'])
                                                    <x-menu.icon name="user" class="h-5 w-5" />
                                                @else
                                                    {{ $testimonial['initials'] }}
                                                @endif
                                            </span>
                                            <span class="home-testimonial-identity">
                                                <span class="home-testimonial-name">{{ $testimonial['name'] }}</span>
                                                <span class="home-testimonial-role">{{ $testimonial['role'] }}</span>
                                            </span>
                                        </div>
                                        <blockquote class="home-testimonial-quote">{{ $testimonial['quote'] }}</blockquote>
                                        <figcaption class="home-testimonial-meta">
                                            <span class="home-testimonial-badge">
                                                <x-menu.icon name="telegram" class="h-4 w-4" aria-hidden="true" />
                                                {{ __('home.testimonials.source') }}
                                            </span>
                                            <span role="img" class="home-testimonial-badge" aria-label="{{ __('home.testimonials.reactions', ['count' => $testimonial['reactions']]) }}">
                                                <x-menu.icon name="fire" class="h-4 w-4" aria-hidden="true" />
                                                <span aria-hidden="true">{{ $testimonial['reactions'] }}</span>
                                            </span>
                                        </figcaption>
                                    </figure>
                                @endforeach
                            </div>
                        @endfor
                    </div>
                </div>
            </div>
        </section>

        {{-- PRICING --}}
        @include('pages.pricing.partials.pricing-card', [
            'facts' => $facts,
            'activePlanCode' => $activePlanCode,
            'headingLevel' => 'h2',
        ])

        {{-- LEARNING RESOURCES --}}
        <section aria-labelledby="home-resources-title" class="overflow-hidden rounded-[10px] border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="border-b border-gray-100 px-6 py-5 dark:border-gray-800 sm:px-8">
                <div class="{{ $sectionHeaderClass }}">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="book-open" class="h-6 w-6" aria-hidden="true" />
                    </span>
                    <h2 id="home-resources-title" class="min-w-0 dashboard-page-title">{{ __('home.resources.title') }}</h2>
                </div>
                <p class="{{ $sectionTextClass }}">{{ __('home.resources.subtitle') }}</p>
            </div>
            <div class="grid gap-4 px-6 py-6 sm:grid-cols-2 sm:px-8 md:grid-cols-3">
                @foreach ($resourceCards as $resource)
                    <article class="{{ $mediaCardBaseClass }}">
                        <div class="aspect-[16/10] overflow-hidden border-b border-gray-100 bg-brand-50/60 dark:border-gray-800 dark:bg-gray-900/80">
                            <img
                                src="{{ $resource['image']['src'] }}"
                                @if ($resource['image']['width']) width="{{ $resource['image']['width'] }}" height="{{ $resource['image']['height'] }}" @endif
                                alt=""
                                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                                loading="lazy"
                                decoding="async"
                                aria-hidden="true"
                            >
                        </div>
                        <div class="flex flex-1 flex-col p-5">
                            <h3 class="{{ $cardTitleClass }}">{{ __('home.resources.cards.'.$resource['key'].'.title') }}</h3>
                            <p class="{{ $cardTextClass }}">{{ __('home.resources.cards.'.$resource['key'].'.text') }}</p>
                            <a href="{{ $resource['url'] }}" class="{{ $cardActionClass }}">
                                {{ __('home.resources.cards.'.$resource['key'].'.action') }}
                                <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                            </a>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        {{-- FAQ --}}
        <section id="faq" aria-labelledby="home-faq-title" class="scroll-mt-24 rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <div class="border-b border-gray-100 pb-5 dark:border-gray-800">
                <div class="{{ $sectionHeaderClass }}">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="support" class="h-6 w-6" aria-hidden="true" />
                    </span>
                    <h2 id="home-faq-title" class="min-w-0 dashboard-page-title">{{ __('home.faq.title') }}</h2>
                </div>
                <p class="{{ $sectionTextClass }}">{{ __('home.faq.subtitle') }}</p>
            </div>
            <div class="pt-6 space-y-3">
                @foreach ($faqItems as $faq)
                    <details class="group rounded-[10px] border border-gray-200 bg-gray-50/70 px-5 py-4 dark:border-gray-800 dark:bg-white/[0.03]">
                        <summary class="grid cursor-pointer list-none grid-cols-[minmax(0,1fr)_auto] items-center gap-3 text-left text-sm font-semibold text-gray-900 outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-white sm:grid-cols-[auto_minmax(0,1fr)_auto] sm:text-base">
                            <span class="hidden h-10 w-10 shrink-0 items-center justify-center rounded-[10px] sm:inline-flex {{ $iconToneClass }}">
                                <x-menu.icon name="info" class="h-4 w-4" aria-hidden="true" />
                            </span>
                            <span class="min-w-0 hyphens-auto break-words leading-6 sm:leading-7">{{ $faq['question'] }}</span>
                            <span class="flex h-10 w-10 items-center justify-center">
                                <x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0 transition group-open:rotate-180" aria-hidden="true" />
                            </span>
                        </summary>
                        <p class="mt-4 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $faq['answer'] }}</p>
                    </details>
                @endforeach
            </div>
            <a href="{{ route('faq.show', ['locale' => $locale]) }}" class="mt-6 inline-flex min-h-10 items-center gap-2 text-sm font-semibold text-brand-600 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300">
                {{ __('home.faq.all_link') }}
                <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
            </a>
        </section>

        {{-- FINAL CTA --}}
        <section aria-labelledby="home-final-cta-title" class="overflow-hidden rounded-[10px] bg-brand-600 bg-gradient-to-br from-brand-700 via-brand-600 to-blue-light-500 px-6 py-12 text-center shadow-theme-lg dark:from-brand-800 dark:via-brand-700 dark:to-blue-light-600 sm:px-8 sm:py-16">
            <div class="mx-auto max-w-2xl">
                <h2 id="home-final-cta-title" class="text-3xl font-bold tracking-tight text-white sm:text-4xl">{{ __('home.final_cta.title') }}</h2>
                <p class="mx-auto mt-4 max-w-xl text-sm leading-7 text-white/80 sm:text-base">{{ __('home.final_cta.text') }}</p>
                <div class="mt-8 flex flex-col items-center justify-center gap-3 sm:flex-row">
                    <a href="{{ $heroPrimaryUrl }}" class="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-full bg-white px-6 py-3 text-sm font-semibold text-brand-700 shadow-theme-sm transition hover:bg-brand-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-brand-600 sm:w-auto">
                        {{ $heroPrimaryLabel }}
                        <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                    </a>
                    <a href="{{ Localization::path('/games', $locale) }}" class="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-full bg-white/10 px-6 py-3 text-sm font-semibold text-white transition hover:bg-white/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-brand-600 sm:w-auto">
                        {{ $heroGamesLabel }}
                        <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                    </a>
                </div>
            </div>
        </section>
    </main>

    <footer id="footer" class="mt-6 overflow-hidden rounded-[10px] border border-gray-200 bg-white text-gray-700 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300">
            <div class="grid gap-x-10 gap-y-7 px-6 py-6 sm:grid-cols-2 sm:px-8 lg:grid-cols-[1.25fr_repeat(3,minmax(0,1fr))] lg:gap-x-12 xl:gap-x-14">
                <div>
                    <a href="{{ Localization::path('/') }}" class="inline-flex">
                        <img src="/images/logo/logo-b.svg" alt="EduGames.uz" width="3840" height="769" class="h-10 w-auto dark:hidden sm:h-11" loading="lazy">
                        <img src="/images/logo/logo-w.svg" alt="EduGames.uz" width="3840" height="769" class="hidden h-10 w-auto dark:block sm:h-11" loading="lazy">
                    </a>
                    <p class="mt-3 max-w-xs text-sm leading-6 text-gray-600 dark:text-gray-400">{{ __('home.footer.mission') }}</p>
                    <p class="mt-3 flex min-w-0 items-center gap-1.5 text-sm text-gray-600 dark:text-gray-400">
                        <x-menu.icon name="mail" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span class="shrink-0">{{ __('home.footer.contact_label') }}</span>
                        <a href="mailto:{{ $contactEmail }}" class="inline-flex min-h-10 min-w-0 items-center truncate font-medium text-gray-700 underline-offset-4 transition hover:text-brand-600 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-gray-200 dark:hover:text-white">{{ $contactEmail }}</a>
                    </p>
                    <div class="mt-4 flex flex-wrap gap-2.5">
                        @foreach ($socialLinks as $social)
                            <a href="{{ $social['href'] }}" target="_blank" rel="noopener noreferrer" aria-label="{{ $social['label'] }}" class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-700 ring-1 ring-gray-200 transition duration-150 hover:-translate-y-0.5 hover:bg-brand-50 hover:text-brand-600 hover:ring-brand-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 motion-reduce:hover:translate-y-0 dark:bg-white/[0.08] dark:text-gray-200 dark:ring-gray-700 dark:hover:bg-brand-500/20 dark:hover:text-brand-200 dark:hover:ring-brand-500/40">
                                <x-menu.icon :name="$social['icon']" class="h-5 w-5" aria-hidden="true" />
                            </a>
                        @endforeach
                    </div>
                </div>

                <nav aria-label="{{ __('home.footer.columns.platform.title') }}">
                    <h2 class="inline-flex items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">
                        <x-menu.icon name="layout-grid" class="h-4 w-4 text-brand-500 dark:text-brand-300" aria-hidden="true" />
                        {{ __('home.footer.columns.platform.title') }}
                    </h2>
                    <ul class="mt-2.5 space-y-0.5 text-sm">
                        @foreach ($platformLinks as $link)
                            <li>
                                <a href="{{ $link['href'] }}" class="inline-flex min-h-10 min-w-10 items-center text-gray-600 transition hover:text-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-gray-400 dark:hover:text-white">{{ $link['label'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                </nav>

                <nav aria-label="{{ __('home.footer.columns.support.title') }}">
                    <h2 class="inline-flex items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">
                        <x-menu.icon name="support" class="h-4 w-4 text-brand-500 dark:text-brand-300" aria-hidden="true" />
                        {{ __('home.footer.columns.support.title') }}
                    </h2>
                    <ul class="mt-2.5 space-y-0.5 text-sm">
                        @foreach ($supportLinks as $link)
                            <li>
                                <a href="{{ $link['href'] }}" class="inline-flex min-h-10 min-w-10 items-center text-gray-600 transition hover:text-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-gray-400 dark:hover:text-white">{{ $link['label'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                </nav>

                <nav aria-label="{{ __('home.footer.columns.legal.title') }}">
                    <h2 class="inline-flex items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">
                        <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500 dark:text-brand-300" aria-hidden="true" />
                        {{ __('home.footer.columns.legal.title') }}
                    </h2>
                    <ul class="mt-2.5 space-y-0.5 text-sm">
                        @foreach ($legalLinks as $link)
                            <li>
                                <a href="{{ $link['href'] }}" class="inline-flex min-h-10 min-w-10 items-center text-gray-600 transition hover:text-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-gray-400 dark:hover:text-white">{{ $link['label'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                </nav>
            </div>

            <div class="border-t border-gray-200 bg-gray-50/[0.7] px-5 py-3.5 dark:border-white/[0.1] dark:bg-white/[0.02] sm:px-8 lg:px-10">
                <div class="flex flex-col items-center gap-3 text-center text-sm text-gray-500 dark:text-gray-400 lg:flex-row lg:items-center lg:justify-between lg:text-left">
                    <p>&copy; {{ now()->year }} {{ __('home.footer.copyright') }}</p>
                    <div class="flex flex-wrap items-center justify-center gap-x-5 gap-y-3 lg:justify-end">
                        <span class="inline-flex items-center gap-2 text-gray-600 dark:text-gray-400">
                            <x-header.language-flag code="uz" />
                            {{ __('home.footer.country') }}
                        </span>
                    </div>
                </div>
        </div>
    </footer>
@endsection
