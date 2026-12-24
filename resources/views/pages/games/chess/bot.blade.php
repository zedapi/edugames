@extends('layouts.fullscreen-layout')

@push('head')
    @vite('resources/chess/bot.js')
    @include('partials.home-cards-play', ['game' => 'chess'])
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')

    <div data-chess-page="bot"></div>
@endsection
