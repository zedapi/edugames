@php
    $chessInGame = request()->filled('level');
@endphp
@extends($chessInGame ? 'layouts.fullscreen-layout' : 'layouts.app')

@push('head')
    @vite('resources/chess/bot.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')

    @if ($chessInGame)
        <div data-chess-page="bot" data-chess-mode="game"></div>
    @else
        <section class="dashboard-surface">
            @include('pages.games.chess.partials.header', ['active' => 'play'])
            <div class="dashboard-surface-body">
                <div data-chess-page="bot" data-chess-mode="setup"></div>
            </div>
        </section>
    @endif
@endsection
