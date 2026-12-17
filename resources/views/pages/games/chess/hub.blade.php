@extends('layouts.app')

@php
    $seo = [
        'title' => __('chess.meta.title').' - EduGames.uz',
        'description' => __('chess.meta.description'),
        'canonical' => url()->current(),
        'robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
    ];
@endphp

@push('head')
    @vite('resources/chess/hub.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')
    @include('pages.games.chess.partials.online-icons')

    <section class="dashboard-surface">
        @include('pages.games.chess.partials.header', ['active' => 'play'])
        <div class="dashboard-surface-body">
            <div data-chess-page="hub"></div>
        </div>
    </section>
@endsection
