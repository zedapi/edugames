@extends('layouts.app')

@php
    $seo = [
        'title' => __('chess.meta.title').' - EduGames.uz',
        'description' => __('chess.meta.description'),
        'canonical' => url()->current(),
        'robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
    ];

    $chessSetupTabs = [
        ['key' => 'online', 'label' => __('chess.setup.tab_online'), 'icon' => 'search'],
        ['key' => 'friend', 'label' => __('chess.setup.tab_friend'), 'icon' => 'users'],
        ['key' => 'computer', 'label' => __('chess.setup.tab_computer'), 'icon' => 'robot'],
    ];
    $chessSetupInitial = in_array($setupTab = (string) request()->query('setup'), ['online', 'friend', 'computer'], true)
        ? $setupTab
        : 'online';
@endphp

@push('head')
    @vite('resources/chess/hub.js')
@endpush

@push('modals')
    <div
        x-data="{
            tab: @js($chessSetupInitial),
            setTab(key) {
                this.tab = key;
                window.dispatchEvent(new CustomEvent('chess-setup:tab', { detail: { tab: key } }));
            },
        }"
        x-on:chess-setup:open.window="tab = $event.detail?.tab || tab"
    >
        <x-ui.modal
            title-id="chess-setup-title"
            initial-focus="[data-chess-setup-focus]"
            class="chess-setup-dialog"
            x-on:chess-setup:open.window="open = true"
            x-init="$watch('open', value => window.dispatchEvent(new CustomEvent('chess-setup:state', { detail: { open: value, tab } })))"
        >
            <div class="chess-setup-dialog__head">
                <h2 class="chess-setup-dialog__title" id="chess-setup-title">{{ __('chess.setup.title') }}</h2>
                <x-ui.tabs
                    :items="$chessSetupTabs"
                    panel-prefix="chess-setup-"
                    state="tab"
                    select="setTab(:key)"
                    :initial="$chessSetupInitial"
                    scroll
                    :aria-label="__('chess.setup.tabs_aria')"
                />
            </div>
            <div class="chess-setup-dialog__body">
                @foreach ($chessSetupTabs as $chessSetupTab)
                    <div
                        id="chess-setup-{{ $chessSetupTab['key'] }}"
                        role="tabpanel"
                        aria-labelledby="chess-setup-tab-{{ $chessSetupTab['key'] }}"
                        x-show="tab === @js($chessSetupTab['key'])"
                        x-cloak
                    >
                        <div data-chess-panel="{{ $chessSetupTab['key'] }}"></div>
                    </div>
                @endforeach
            </div>
        </x-ui.modal>
    </div>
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
