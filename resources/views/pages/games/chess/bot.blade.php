@extends('layouts.fullscreen-layout')

@push('head')
    @vite('resources/chess/bot.js')
    @include('partials.home-cards-play', ['game' => 'chess'])
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')

    <div data-chess-page="bot" data-guest-gate-seal></div>

    <x-game.result-window id="chessResult" :eyebrow="__('game_shell.result_over')" :close-label="__('chess_learning.bot.close')" copy>
        <x-slot:actions>
            <button class="game-result__action game-result__action--main" type="button" data-result-main data-chess-new>
                <x-menu.icon name="play-circle" aria-hidden="true" />
                <span>{{ __('chess_learning.bot.new_game') }}</span>
            </button>
            <button class="game-result__action" type="button" data-chess-review>
                <x-menu.icon name="ranking-star" aria-hidden="true" />
                <span>{{ __('chess_learning.bot.review') }}</span>
            </button>
            <a class="game-result__action" href="{{ $boot['urls']['hub'] }}?setup=computer" data-chess-level>
                <x-menu.icon name="arrow-left" aria-hidden="true" />
                <span>{{ __('chess_learning.bot.change_level') }}</span>
            </a>
        </x-slot:actions>
    </x-game.result-window>
@endsection
