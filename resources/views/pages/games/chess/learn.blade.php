@extends('layouts.app')

@push('head')
    @vite('resources/chess/learn.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')

    <section class="dashboard-surface">
        @include('pages.games.chess.partials.header', ['active' => 'learn'])
        <div class="dashboard-surface-body">
            <div data-chess-page="learn"></div>
        </div>
    </section>
@endsection
