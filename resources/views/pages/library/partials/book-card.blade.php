@php
    $subjectColor = $card['subject']['color'] ?? null;
@endphp

<article class="library-card group">
    <a href="{{ $card['detailUrl'] }}" class="library-card__link" aria-label="{{ $card['title'] }}"></a>

    <div class="library-card__cover">
        @if ($card['coverUrl'])
            <img src="{{ $card['coverUrl'] }}" alt="" loading="lazy" decoding="async"
                width="210" height="297" class="library-card__image">
        @else
            <span class="library-card__placeholder"
                @if ($subjectColor) style="--library-card-tint: {{ $subjectColor }}" @endif>
                <x-menu.icon name="library" class="h-7 w-7" aria-hidden="true" />
                <span class="sr-only">{{ __('library.card.no_cover') }}</span>
            </span>
        @endif
    </div>

    <div class="library-card__body">
        <div class="library-card__chips">
            <span class="library-chip library-chip--type"><x-menu.icon name="book-open" class="h-4 w-4" aria-hidden="true" /> {{ $card['typeLabel'] }}</span>

            @foreach ($card['grades'] as $grade)
                <span class="library-chip"><x-menu.icon name="library" class="h-4 w-4" aria-hidden="true" /> {{ $grade['label'] }}</span>
            @endforeach

            @if ($showLanguage ?? false)
                <span class="library-chip" lang="{{ $card['language'] }}"><x-menu.icon name="globe" class="h-4 w-4" aria-hidden="true" /> {{ \App\Support\ContentLanguages::nativeName($card['language']) }}</span>
            @endif
        </div>

        <h3 class="library-card__title">{{ $card['title'] }}</h3>

        @if ($card['authors'] !== [])
            <p class="library-card__authors"><x-menu.icon name="user" class="h-4 w-4" aria-hidden="true" /> {{ implode(', ', $card['authors']) }}</p>
        @endif

        <div class="library-card__stats">
            <span class="library-stat">
                <x-menu.icon name="eye" class="h-4 w-4" aria-hidden="true" />
                <span class="sr-only">{{ __('library.sort.popular') }}: </span>{{ number_format($card['viewsCount'], 0, '.', ' ') }}
            </span>

            {{-- Omitted, never rendered as 0: an unknown page count is not a book of no length. --}}
            @if ($card['pagesCount'] !== null)
                <span class="library-stat">
                    <x-menu.icon name="article" class="h-4 w-4" aria-hidden="true" />
                    <span class="sr-only">{{ __('library.detail.pages') }}: </span>{{ number_format($card['pagesCount'], 0, '.', ' ') }}
                </span>
            @endif

            <span class="library-card__cta">
                {{ __('library.card.read') }}
                <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
            </span>
        </div>
    </div>
</article>
