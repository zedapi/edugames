@extends('layouts.fullscreen-layout')

@push('head')
    @include('pages.games.online.partials.boot')
@endpush

@section('content')
    <main id="online-game" data-screen="{{ $screen }}"></main>
@endsection
