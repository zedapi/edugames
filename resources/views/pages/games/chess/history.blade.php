@extends('layouts.app')

@php
    $outcomeIcon = ['win' => 'trophy', 'loss' => 'x', 'draw' => 'minus', 'aborted' => 'info'];
@endphp

@push('head')
    @vite('resources/chess/history.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')
    @include('pages.games.chess.partials.online-icons')

    <section class="dashboard-surface">
        @include('pages.games.chess.partials.header', ['active' => 'history'])
        <div class="dashboard-surface-body">
            <div class="chess-history">
                <h2 class="chess-section-title">{{ __('chess.history.heading') }}</h2>

                @if ($games->isEmpty())
                    <div class="chess-empty">
                        <span class="chess-empty__tile"><x-menu.icon name="clock" class="h-5 w-5" aria-hidden="true" /></span>
                        <div class="chess-empty__body">
                            <p class="chess-empty__title">{{ __('chess.history.empty_title') }}</p>
                            <p>{{ __('chess.history.empty_text') }}</p>
                            <a class="chess-btn chess-btn--primary" href="{{ route('games.chess.hub', ['locale' => app()->getLocale()]) }}">
                                <x-menu.icon name="play-circle" class="h-4 w-4" aria-hidden="true" />
                                {{ __('chess.history.play') }}
                            </a>
                        </div>
                    </div>
                @else
                    <ul class="chess-games">
                        @foreach ($games as $game)
                            <li class="chess-games__item">
                                <span class="chess-outcome chess-outcome--{{ $game['outcome'] }}">
                                    <x-menu.icon :name="$outcomeIcon[$game['outcome']]" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    {{ __('chess.history.outcome_'.$game['outcome']) }}
                                </span>
                                <span class="chess-games__who">
                                    <span class="chess-games__name">{{ $game['opponent']['handle'] ?? __('chess.history.deleted_player') }}</span>
                                    <span class="chess-games__meta">
                                        {{ __('chess.history.mode_'.$game['mode']) }}, {{ $game['control'] === 'none' ? __('chess.controls.none') : $game['control'] }}
                                        &middot; {{ __('chess.reason_plain.'.$game['reason']) }}
                                    </span>
                                </span>
                                <span class="chess-games__rating">
                                    @if ($game['delta'] !== null)
                                        <strong class="chess-delta chess-delta--{{ $game['delta'] > 0 ? 'up' : ($game['delta'] < 0 ? 'down' : 'flat') }}">{{ $game['delta'] > 0 ? '+' : '' }}{{ $game['delta'] }}</strong>
                                        <span class="chess-games__meta">{{ $game['note'] && $game['delta'] === 0 ? __('chess.result.note_'.$game['note']) : $game['ratingAfter'] }}</span>
                                    @elseif ($game['note'])
                                        <span class="chess-games__meta">{{ __('chess.result.note_'.$game['note']) }}</span>
                                    @elseif (! $game['rated'])
                                        <span class="chess-games__meta">{{ __('chess.history.casual') }}</span>
                                    @endif
                                </span>
                                <span class="chess-games__when">
                                    @if ($game['endedAt'])
                                        <time data-chess-when datetime="{{ \Illuminate\Support\Carbon::createFromTimestampMs($game['endedAt'])->toIso8601String() }}">{{ \Illuminate\Support\Carbon::createFromTimestampMs($game['endedAt'])->locale(app()->getLocale())->setTimezone('Asia/Tashkent')->format('d.m, H:i') }}</time>
                                    @endif
                                </span>
                                <a class="chess-btn chess-btn--soft chess-btn--compact" href="{{ $game['url'] }}">{{ __('chess.history.open') }}</a>
                            </li>
                        @endforeach
                    </ul>
                    <div class="chess-pager">{{ $games->links() }}</div>
                @endif

                <section class="chess-blocks" data-chess-blocks></section>
            </div>
        </div>
    </section>
@endsection
