@extends('layouts.fullscreen-layout')

@php
    $chessResultFacts = [
        'rating' => ['label' => __('chess.ratings.col_rating'), 'icon' => 'bar-chart'],
        'change' => ['label' => __('chess.result.rating_change'), 'icon' => 'trending-up'],
    ];
@endphp

@push('head')
    @vite('resources/chess/game.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')
    @include('pages.games.chess.partials.online-icons')
    <div data-chess-page="game" data-guest-gate-seal></div>

    <x-game.result-window id="chessResult" :eyebrow="__('game_shell.result_over')" :facts="$chessResultFacts" :detail-label="__('chess_learning.shell.more')" :close-label="__('chess.game.close')">
        <x-slot:detail>
            <div class="chess-end" data-chess-end="main">
                <div class="chess-end__notes" role="status">
                    @foreach (['connection' => 'warning', 'counting' => 'hourglass', 'rating' => 'info', 'rematch' => 'info', 'block' => 'user-minus'] as $note => $icon)
                        <p class="chess-end__note" data-chess-note="{{ $note }}" hidden><x-menu.icon :name="$icon" aria-hidden="true" /><span></span></p>
                    @endforeach
                </div>
                <div class="chess-end__buttons" data-chess-safety hidden>
                    <button class="game-result__link" type="button" data-chess-report>
                        <x-menu.icon name="flag" aria-hidden="true" />
                        <span>{{ __('chess.result.report') }}</span>
                    </button>
                    <button class="game-result__link" type="button" data-chess-block>
                        <x-menu.icon name="user-minus" aria-hidden="true" />
                        <span></span>
                    </button>
                </div>
            </div>
            <div class="chess-end" data-chess-end="report" hidden>
                <div class="chess-end__notes" role="status">
                    <p class="chess-end__note" data-chess-note="report" hidden><x-menu.icon name="info" aria-hidden="true" /><span></span></p>
                </div>
                <div class="chess-end__reasons" data-chess-reasons role="radiogroup" aria-labelledby="chessResultMessage">
                    @foreach (config('chess.report_reasons') as $reason)
                        <label class="chess-choice chess-choice--line">
                            <input class="chess-choice__input" type="radio" name="chess-report" value="{{ $reason }}" @checked($loop->first)>
                            <span class="chess-choice__face">{{ __('chess.result.report_'.$reason) }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        </x-slot:detail>
        <x-slot:actions>
            <a class="game-result__action game-result__action--main" href="{{ $boot['urls']['hub'] }}" data-result-main data-chess-next>
                <x-menu.icon name="play-circle" aria-hidden="true" />
                <span>{{ __('chess.game.new_game') }}</span>
            </a>
            <button class="game-result__action" type="button" data-chess-decline hidden>
                <x-menu.icon name="x" aria-hidden="true" />
                <span>{{ __('chess.result.rematch_decline') }}</span>
            </button>
            <button class="game-result__action" type="button" data-chess-rematch hidden>
                <x-menu.icon name="refresh" aria-hidden="true" />
                <span></span>
            </button>
            <button class="game-result__action" type="button" data-chess-review hidden>
                <x-menu.icon name="ranking-star" aria-hidden="true" />
                <span>{{ __('chess.result.review') }}</span>
            </button>
            <button class="game-result__action game-result__action--main" type="button" data-chess-send hidden>
                <x-menu.icon name="flag" aria-hidden="true" />
                <span></span>
            </button>
            <button class="game-result__action" type="button" data-chess-back hidden>
                <x-menu.icon name="arrow-left" aria-hidden="true" />
                <span>{{ __('chess.result.back') }}</span>
            </button>
        </x-slot:actions>
    </x-game.result-window>
@endsection
