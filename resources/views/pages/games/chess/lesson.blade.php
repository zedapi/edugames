@extends('layouts.fullscreen-layout')

@push('head')
    @vite('resources/chess/lesson.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')
    <div data-chess-page="lesson"></div>
@endsection
