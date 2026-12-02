@props(['brandHref' => null, 'heading' => null, 'tone' => null])

<header {{ $attributes->class(['game-play-topbar', 'game-play-topbar--'.$tone => $tone !== null]) }}>
    @if ($heading !== null)
        <h1 class="sr-only">{{ $heading }}</h1>
    @endif

    <div class="game-play-topbar__start">{{ $start ?? '' }}</div>

    @if ($brandHref !== null)
        <a href="{{ $brandHref }}" class="game-play-topbar__brand" aria-label="EduGames.uz">
    @else
        <span class="game-play-topbar__brand" aria-hidden="true">
    @endif
        <picture class="game-play-topbar__logo game-play-topbar__logo--light">
            <source media="(max-width: 639.98px)" srcset="{{ asset('images/logo/icon-b.svg') }}" width="816" height="793">
            <img src="{{ asset('images/logo/logo-horizontal-b.svg') }}" alt="" width="2204" height="355" fetchpriority="high">
        </picture>
        <picture class="game-play-topbar__logo game-play-topbar__logo--dark">
            <source media="(max-width: 639.98px)" srcset="{{ asset('images/logo/icon-w.svg') }}" width="816" height="793">
            <img src="{{ asset('images/logo/logo-horizontal-w.svg') }}" alt="" width="2204" height="355">
        </picture>
    @if ($brandHref !== null)
        </a>
    @else
        </span>
    @endif

    <div class="game-play-topbar__end">{{ $end ?? '' }}</div>
</header>
