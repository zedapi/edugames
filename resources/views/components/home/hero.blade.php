@props(['games', 'materials', 'gamesUrl', 'materialsUrl'])

@php
    $today = now('Asia/Tashkent')->toDateString();
    $firstDay = config('home.hero.season.first_day');
    $lastDay = config('home.hero.season.last_day');
    $inSeason = is_string($firstDay) && is_string($lastDay) && $today >= $firstDay && $today <= $lastDay;
    $countUntil = config('home.hero.count_until');
    $isCounted = is_string($countUntil)
        && now()->toDateString() <= $countUntil
        && app(\App\Services\Home\HomeCardExperiment::class)->enabled();
    $bell = static fn (int $width): string => asset("images/home/hero-bell-{$width}.webp");
@endphp

<section
    aria-labelledby="home-hero-title"
    {{ $attributes->class(['home-hero', 'home-hero--season' => $inSeason, 'home-hero--words' => $games === []]) }}
    data-home-hero
    @if ($isCounted) data-hero-count="{{ route('api.home-cards.events.store') }}" @endif
>
    @if ($inSeason)
        <div class="home-hero__garland" aria-hidden="true">@for ($swag = 0; $swag < 6; $swag++)<i></i>@endfor</div>
    @endif
    <div class="home-hero__inner">
        <div class="home-hero__words">
            @if ($inSeason)
                <div class="home-hero__tree" aria-hidden="true">
                    <img src="{{ asset('images/home/season-tree.webp') }}" width="290" height="486" alt="" loading="lazy" decoding="async" fetchpriority="low">
                    @foreach ([1, 2] as $lights)
                        <img class="home-hero__lights" src="{{ asset("images/home/season-tree-lights-{$lights}.webp") }}" width="290" height="486" alt="" loading="lazy" decoding="async" fetchpriority="low">
                    @endforeach
                </div>
            @endif
            <h1 id="home-hero-title" class="home-hero__title">{{ __('home.hero.title') }}</h1>
            <p class="home-hero__text">{{ __('home.hero.description') }}</p>
            <div class="home-hero__search">
                <x-header.global-search
                    id="home-hero-search"
                    size="large"
                    :label="__('home.hero.search_label')"
                    :placeholder="__('home.hero.search_placeholder')"
                    :debounce="600"
                />
            </div>
            <div class="home-hero__actions">
                <a href="{{ $gamesUrl }}" class="home-hero__button home-hero__button--main" data-hero-item="games">{{ __('home.hero.games_cta') }}</a>
                <a href="{{ $materialsUrl }}" class="home-hero__button home-hero__button--line" data-hero-item="materials">{{ __('home.hero.material_cta') }}</a>
            </div>
        </div>
        @if ($games !== [])
            <div class="home-hero__stage" data-turn-stage>
                <div class="home-hero__bell" data-turn-bell aria-hidden="true">
                    <img src="{{ $bell(320) }}" srcset="{{ $bell(256) }} 256w, {{ $bell(320) }} 320w, {{ $bell(440) }} 440w" sizes="(max-width: 511px) 84px, (max-width: 1727px) 156px, 214px" width="320" height="440" alt="" decoding="async" fetchpriority="low">
                </div>
                <x-home.card-row name="games" :title="__('navigation.games')" :cards="$games" pausable />
                <x-home.card-row name="materials" :title="__('navigation.materials')" :cards="$materials" />
            </div>
        @endif
    </div>
</section>
