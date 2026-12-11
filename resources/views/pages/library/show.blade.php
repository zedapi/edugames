@extends('layouts.app')

@push('head')
    @auth
        @vite('resources/js/library-save.js')
    @endauth
@endpush

@section('content')
    @php
        $locale = app()->getLocale();
    @endphp

    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="library" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ $book->title }}</h1>
                        </div>
                    </div>
                    @if ($card['authors'] !== [])
                        <p class="dashboard-page-subtitle">{{ implode(', ', $card['authors']) }}</p>
                    @endif
                </div>
            </div>

            <div class="dashboard-surface-body">
                <div class="library-detail">
                    <div class="library-detail__aside">
                        <div class="library-detail__cover">
                            @if ($card['coverUrl'])
                                <img src="{{ $card['coverUrl'] }}" alt="" loading="lazy" decoding="async"
                                    width="210" height="297" class="library-card__image">
                            @else
                                <span class="library-card__placeholder"
                                    @if ($card['subject']['color'] ?? null) style="--library-card-tint: {{ $card['subject']['color'] }}" @endif>
                                    <x-menu.icon name="library" class="h-8 w-8" aria-hidden="true" />
                                    <span class="sr-only">{{ __('library.card.no_cover') }}</span>
                                </span>
                            @endif
                        </div>

                        {{-- The book stays discoverable and indexable; only the bytes are gated. --}}
                        @if ($card['isEntitled'])
                            <a href="{{ $card['readUrl'] }}" class="library-button library-button--primary library-detail__action">
                                <x-menu.icon name="book-open" class="h-4 w-4" aria-hidden="true" />
                                {{ __('library.card.read') }}
                            </a>
                        @elseif (! empty($card['previewPages']))
                            <a href="{{ $card['readUrl'] }}" class="library-button library-button--primary library-detail__action">
                                <x-menu.icon name="book-open" class="h-4 w-4" aria-hidden="true" />
                                {{ __('library.card.read_preview') }}
                            </a>
                            <p class="library-paywall__text library-detail__preview-note">
                                {{ __('library.detail.preview_note', ['pages' => $card['previewPages']]) }}
                            </p>
                        @elseif (auth()->check())
                            <div class="library-paywall">
                                <p class="library-paywall__text">{{ __('library.detail.locked') }}</p>
                                <a href="{{ \App\Support\Localization::path('/pricing', $locale) }}"
                                    class="library-button library-button--primary library-detail__action">
                                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('library.detail.locked_action') }}
                                </a>
                            </div>
                        @else
                            <div class="library-paywall">
                                <p class="library-paywall__text">{{ __('library.detail.sign_in') }}</p>
                                <a href="{{ \App\Support\Localization::path('/login', $locale) }}"
                                    class="library-button library-button--primary library-detail__action">
                                    <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('library.detail.sign_in_action') }}
                                </a>
                            </div>
                        @endif

                        @auth
                            <button type="button" class="library-button library-detail__action"
                                data-library-save
                                data-url="{{ route('api.library.save', ['book' => $card['id']]) }}"
                                data-label-save="{{ __('library.detail.save') }}"
                                data-label-saved="{{ __('library.detail.saved') }}"
                                aria-pressed="{{ $isSaved ? 'true' : 'false' }}">
                                <x-menu.icon name="bookmark" class="h-4 w-4" aria-hidden="true" />
                                <span data-library-save-text>{{ $isSaved ? __('library.detail.saved') : __('library.detail.save') }}</span>
                            </button>
                        @endauth
                    </div>

                    <div class="library-detail__main">
                        <div class="library-card__chips">
                            <span class="library-chip library-chip--type">{{ $card['typeLabel'] }}</span>
                            @foreach ($card['grades'] as $grade)
                                <span class="library-chip">{{ $grade['label'] }}</span>
                            @endforeach
                            @if ($card['subject'])
                                <span class="library-chip">{{ $card['subject']['name'] }}</span>
                            @endif
                        </div>

                        @if (filled($book->description))
                            <h2 class="library-detail__heading">{{ __('library.detail.about') }}</h2>
                            <p class="library-detail__description">{{ $book->description }}</p>
                        @endif

                        <dl class="library-meta">
                            @if (filled($book->publisher))
                                <div class="library-meta__row">
                                    <dt>{{ __('library.detail.publisher') }}</dt>
                                    <dd>{{ $book->publisher }}</dd>
                                </div>
                            @endif
                            @if ($book->publish_year)
                                <div class="library-meta__row">
                                    <dt>{{ __('library.detail.year') }}</dt>
                                    <dd>{{ $book->publish_year }}</dd>
                                </div>
                            @endif
                            @if (filled($book->isbn))
                                <div class="library-meta__row">
                                    <dt>{{ __('library.detail.isbn') }}</dt>
                                    <dd class="library-meta__isbn">{{ $book->isbn }}</dd>
                                </div>
                            @endif
                            {{-- Omitted, never rendered as 0. --}}
                            @if ($card['pagesCount'] !== null)
                                <div class="library-meta__row">
                                    <dt>{{ __('library.detail.pages') }}</dt>
                                    <dd>{{ number_format($card['pagesCount'], 0, '.', ' ') }}</dd>
                                </div>
                            @endif
                            <div class="library-meta__row">
                                <dt>{{ __('library.detail.language') }}</dt>
                                <dd>{{ strtoupper($card['language']) }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                @if ($related !== [])
                    <h2 class="library-detail__heading library-detail__heading--related">
                        {{ __('library.detail.related') }}
                    </h2>
                    <div class="library-grid">
                        @foreach ($related as $card)
                            @include('pages.library.partials.book-card', ['card' => $card])
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
    </div>
@endsection
