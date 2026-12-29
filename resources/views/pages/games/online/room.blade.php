@extends('layouts.fullscreen-layout')

@push('head')
    @include('pages.games.online.partials.boot')
    @vite('resources/game-online/entry-room.js')
@endpush

@section('content')
    <main id="online-game" data-screen="{{ $screen }}">
        <h1 class="sr-only" data-t="screens.entry.title">{{ __('online-game.screens.entry.title') }}</h1>
        @include('pages.games.online.partials.join')
        @include('pages.games.online.partials.lobby')
        @include('pages.games.online.partials.match')
        @include('pages.games.online.partials.result')
        @include('pages.games.online.partials.dialogs')
        @include('pages.games.online.partials.messages')
    </main>
@endsection
