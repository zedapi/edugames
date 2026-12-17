@extends('layouts.app')

@push('head')
    @vite('resources/chess/arena.js')
@endpush

@section('content')
    @include('pages.games.chess.partials.boot')
    @include('pages.games.chess.partials.icons')
    @include('pages.games.chess.partials.online-icons')

    <section class="dashboard-surface">
        @include('pages.games.chess.partials.header', ['active' => 'arena'])
        <div class="dashboard-surface-body">
            <div data-chess-page="arena"></div>
        </div>
    </section>
@endsection
