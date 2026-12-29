@extends('layouts.app')

@php
    $locale = app()->getLocale();
    $noticeCode = session('online_game_notice');
    $notice = is_string($noticeCode) ? __('online-game.errors.'.$noticeCode) : '';
    $realtime = app(\App\Services\Games\OnlineGameService::class);
    $publicRoomsEnabled = (bool) config('edugames.game_online.public_rooms_enabled', false);
    $text = static fn (string $key): string => __('online-game.screens.entry.'.$key);
    $createUrl = route('games.online.create', ['locale' => $locale]);
@endphp

@push('head')
    @vite('resources/game-online/entry-lobby.js')
@endpush

@push('modals')
<div class="og-dialog" data-scan hidden>
    <div class="og-dialog__backdrop" data-scan-close aria-hidden="true"></div>
    <div class="og-dialog__panel" role="dialog" aria-modal="true" aria-labelledby="onlineScanTitle" tabindex="-1" data-scan-panel>
        <h2 class="og-dialog__title" id="onlineScanTitle">{{ $text('scan_title') }}</h2>
        <p class="og-dialog__text">{{ $text('scan_hint') }}</p>
        <div class="og-scan">
            <video data-scan-video playsinline muted></video>
        </div>
        <p class="og-scan__state" role="status" data-scan-state="starting">{{ $text('scan_starting') }}</p>
        @foreach (['denied', 'missing', 'failed', 'foreign'] as $state)
            <p class="og-scan__state og-scan__state--error" role="alert" data-scan-state="{{ $state }}" hidden>{{ $text('scan_'.$state) }}</p>
        @endforeach
        <button type="button" class="og-button og-button--outline" data-scan-close data-scan-dismiss>
            <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
            <span>{{ $text('scan_close') }}</span>
        </button>
    </div>
</div>
@endpush

@section('content')
    <div
        class="dashboard-page og-entry"
        data-online-entry
        data-socket-url="{{ $realtime->socketUrl() }}"
        data-socket-path="{{ $realtime->socketPath() }}"
        data-token-url="{{ route('games.online.token', ['locale' => $locale]) }}"
        data-room-url="{{ str_replace('000000', '__CODE__', route('games.online.room', ['locale' => $locale, 'code' => '000000'])) }}"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <x-page-header
                    :title="$text('title')"
                    :description="$text('subtitle')"
                    :back-url="\App\Support\Localization::path('/games')"
                    :back-label="__('games.back_to_games')"
                    whole-description
                />
            </div>

            <div class="dashboard-surface-body">
                <div class="og-open" data-open-room hidden>
                    <p class="og-open__text">
                        <x-menu.icon name="clock" class="h-5 w-5" aria-hidden="true" />
                        <span>{!! str_replace(':code', '<strong data-open-code></strong>', e($text('open_room'))) !!}</span>
                    </p>
                    <div class="og-open__actions">
                        <a class="og-button og-button--outline" data-open-return data-press href="#">
                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ $text('open_return') }}</span>
                        </a>
                        <button type="button" class="og-button og-button--quiet" data-open-close>
                            <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ $text('open_close') }}</span>
                        </button>
                    </div>
                    <p class="og-open__error" role="alert" data-open-error hidden>{{ $text('open_failed') }}</p>
                    <p class="og-open__text" role="status" data-open-running data-message="{{ __('online-game.errors.match_in_progress') }}" hidden></p>
                </div>

                <div class="og-entry__panels">
                    <section class="og-panel og-panel--code" aria-labelledby="onlineCodeTitle">
                        <div class="og-panel__body">
                            <h2 class="og-panel__title" id="onlineCodeTitle">{{ $text('code_title') }}</h2>
                            <p class="og-panel__text" id="onlineCodeText">{{ $text('code_text') }}</p>
                            <form class="og-code" method="get" action="{{ route('games.online', ['locale' => $locale]) }}" data-code-form novalidate>
                                <label class="sr-only" for="onlineTypedCode">{{ $text('code_label') }}</label>
                                <input
                                    id="onlineTypedCode"
                                    name="typed_code"
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="off"
                                    placeholder="000000"
                                    class="og-code__field ym-disable-keys"
                                    aria-describedby="onlineCodeText onlineCodeNotice"
                                    @if ($notice !== '') aria-invalid="true" @endif
                                >
                                <p class="og-code__error" id="onlineCodeNotice" role="alert" data-code-error data-invalid="{{ __('online-game.errors.room_code_invalid') }}" @if ($notice === '') hidden @endif>{{ $notice }}</p>
                                <div class="og-code__row">
                                    <button type="submit" class="og-button og-button--outline">
                                        <x-menu.icon name="login" class="h-4 w-4" aria-hidden="true" />
                                        <span>{{ $text('join') }}</span>
                                    </button>
                                    <button type="button" class="og-button og-button--quiet" aria-label="{{ $text('scan') }}" data-scan-open hidden>
                                        <x-menu.icon name="qr-code" class="h-4 w-4" aria-hidden="true" />
                                        <span class="sm:hidden">{{ $text('scan_short') }}</span>
                                        <span class="hidden sm:inline">{{ $text('scan') }}</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </section>

                    <section class="og-panel og-panel--new" aria-labelledby="onlineNewTitle">
                        <div class="og-panel__art">
                            <x-online-game.arena :live="false" :text="$text('art')" />
                        </div>
                        <div class="og-panel__body">
                            <h2 class="og-panel__title" id="onlineNewTitle">{{ $text('new_title') }}</h2>
                            <p class="og-panel__text">{{ $text('new_text') }}</p>
                            <a href="{{ $createUrl }}" class="og-button og-button--solid" data-create data-press>
                                <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                <span>{{ $text('create') }}</span>
                            </a>
                            @guest
                                <p class="og-panel__text og-panel__gate">{{ $text('gate') }}</p>
                            @endguest
                            <a href="{{ $createUrl }}?opponent=bot" class="og-button og-button--quiet" data-create-bot data-press>
                                <x-menu.icon name="robot" class="h-4 w-4" aria-hidden="true" />
                                <span>{{ $text('bot') }}</span>
                            </a>
                        </div>
                    </section>
                </div>
            </div>
        </section>

        @if ($publicRoomsEnabled)
            @include('pages.games.online.partials.public-rooms')
        @endif
    </div>
@endsection
