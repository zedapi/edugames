@extends('layouts.fullscreen-layout')

@push('head')
    @vite('resources/chess/game.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')
    @include('pages.games.chess.partials.online-icons')
    <div data-chess-page="game"></div>
@endsection
