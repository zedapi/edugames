@extends('layouts.app')

@php
    $currentUser = $currentUser ?? null;
    $isAuthenticated = (bool) $currentUser;
    $wsAuthToken = (string) ($wsAuthToken ?? '');
    $wsSocketUrl = (string) ($wsSocketUrl ?? '');
    $wsSocketPath = (string) ($wsSocketPath ?? '/socket.io');
    $bootError = trim((string) ($bootError ?? ''));
    $isSpectatorMode = (bool) ($spectatorMode ?? false);
    $watchToken = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($watchToken ?? request()->query('token', request()->query('watch', ''))));
    $inviteToken = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($inviteToken ?? request()->query('invite', '')));
    $mainUrl = route('games.online', ['locale' => app()->getLocale()]);
    $watchPageUrl = route('games.online.watch', ['locale' => app()->getLocale()]);
    $loginUrl = route('login', ['locale' => app()->getLocale()]);
    $onlineJsTranslations = \Illuminate\Support\Facades\Lang::get('online-game.js');
    $publicRoomsEnabled = (bool) config('edugames.game_online.public_rooms_enabled', false);
    $publicRoomsCopy = [];
    $setVisibilityUrl = '';
    $botVisibilityHint = '';
    if ($publicRoomsEnabled) {
        $publicRoomsGroup = \Illuminate\Support\Facades\Lang::get('online-game.public_rooms');
        $publicRoomsCopy = is_array($publicRoomsGroup) ? $publicRoomsGroup : [];
        $setVisibilityUrl = route('games.tug-of-war.hub', ['locale' => app()->getLocale(), 'tab' => 'me']);
        $botVisibilityHint = (string) ($onlineJsTranslations['Ochiq roomda raqib sifatida bot tanlanmaydi.'] ?? '');
    }
    $flagMap = [
        'uz' => 'uz',
        'ru' => 'ru',
        'en' => 'gb',
        'de' => 'de',
        'es' => 'es',
        'fr' => 'fr',
        'ar' => 'sa',
        'zh' => 'cn',
        'pt' => 'pt',
    ];
    $currentLocale = app()->getLocale();
    $localeOptions = collect(config('localization.enabled', []))
        ->map(function (array $language, string $locale) use ($flagMap): array {
            return [
                'code' => $locale,
                'label' => $language['native'] ?? strtoupper($locale),
                'flag' => $flagMap[$locale] ?? $locale,
                'url' => \App\Support\Localization::currentUrlFor($locale),
            ];
        })
        ->values()
        ->all();
    $currentLocaleOption = collect($localeOptions)->firstWhere('code', $currentLocale);
    $musicTracks = [
        [
            'id' => 'classic',
            'label' => __('online-game.music.track_classic'),
            'src' => \App\Support\MediaAsset::url('tug-of-war/audio.mp3'),
        ],
        [
            'id' => 'dynamic',
            'label' => __('online-game.music.track_dynamic'),
            'src' => \App\Support\MediaAsset::url('tug-of-war/audio-1.mp3'),
        ],
    ];
@endphp

@push('head')
    @vite('resources/game-online/entry.js')
    <script nonce="{{ $cspNonce }}">
        window.__GAME_ONLINE__ = {
            authToken: @json($wsAuthToken, \App\Support\Json::SCRIPT),
            socketUrl: @json($wsSocketUrl, \App\Support\Json::SCRIPT),
            socketPath: @json($wsSocketPath, \App\Support\Json::SCRIPT),
            bootError: @json($bootError, \App\Support\Json::SCRIPT),
            tokenRefreshUrl: @json(route('games.online.token', ['locale' => app()->getLocale()]), \App\Support\Json::SCRIPT),
            translationsUrlTemplate: @json(route('games.online.translations', ['locale' => '__LOCALE__']), \App\Support\Json::SCRIPT),
            csrfToken: @json(csrf_token(), \App\Support\Json::SCRIPT),
            isAuthenticated: @json($isAuthenticated),
            username: @json((string) ($currentUser['username'] ?? $currentUser['name'] ?? ''), \App\Support\Json::SCRIPT),
            loginUrl: @json($loginUrl, \App\Support\Json::SCRIPT),
            publicRoomsEnabled: @json($publicRoomsEnabled),
@if ($publicRoomsEnabled)
            publicRooms: @json($publicRoomsCopy, \App\Support\Json::SCRIPT),
            setVisibilityUrl: @json($setVisibilityUrl, \App\Support\Json::SCRIPT),
@endif
            mainUrl: @json($mainUrl, \App\Support\Json::SCRIPT),
            backUrl: @json($mainUrl, \App\Support\Json::SCRIPT),
            watchPageUrl: @json($watchPageUrl, \App\Support\Json::SCRIPT),
            badWordsUrl: @json(route('games.free.bad-words', ['locale' => app()->getLocale()]), \App\Support\Json::SCRIPT),
            soundBaseUrl: @json(asset('assets/game-online/sound'), \App\Support\Json::SCRIPT),
            musicTracks: @json($musicTracks, \App\Support\Json::SCRIPT),
            localeOptions: @json($localeOptions, \App\Support\Json::SCRIPT),
            currentLocale: @json($currentLocale, \App\Support\Json::SCRIPT),
            inviteToken: @json($inviteToken, \App\Support\Json::SCRIPT),
            spectatorMode: @json($isSpectatorMode),
            watchToken: @json($watchToken, \App\Support\Json::SCRIPT),
            translations: @json($onlineJsTranslations, \App\Support\Json::SCRIPT)
        };
    </script>
@endpush

@section('content')
    <main class="online-game-main">
        <template data-icon-template="eye"><x-menu.icon name="eye" aria-hidden="true" /></template>
        <template data-icon-template="check"><x-menu.icon name="check" aria-hidden="true" /></template>
        <template data-icon-template="copy"><x-menu.icon name="copy" aria-hidden="true" /></template>
        <template data-icon-template="status-idle"><x-menu.icon name="circle" aria-hidden="true" /></template>
        <template data-icon-template="status-pending"><x-menu.icon name="clock" aria-hidden="true" /></template>
        <template data-icon-template="status-correct"><x-menu.icon name="check" aria-hidden="true" /></template>
        <template data-icon-template="status-wrong"><x-menu.icon name="x" aria-hidden="true" /></template>
        <template data-icon-template="mic-on"><x-menu.icon name="microphone" aria-hidden="true" /></template>
        <template data-icon-template="mic-off"><x-menu.icon name="microphone-off" aria-hidden="true" /></template>
        <template data-icon-template="mic-busy"><x-menu.icon name="refresh" class="icon-spin" aria-hidden="true" /></template>
        <template data-icon-template="arena-info"><x-menu.icon name="info" aria-hidden="true" /></template>
        <template data-icon-template="subject-math"><x-menu.icon name="calculator" aria-hidden="true" /></template>
        <template data-icon-template="subject-book"><x-menu.icon name="book-open" aria-hidden="true" /></template>
        <template data-icon-template="avatar-bot"><x-menu.icon name="robot" aria-hidden="true" /></template>
        <template data-icon-template="avatar-user"><x-menu.icon name="user" aria-hidden="true" /></template>
        <div class="dashboard-page" id="lobbyShell">
            <section class="dashboard-surface">
                <div class="dashboard-surface-header">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="dashboard-page-icon">
                                <x-menu.icon name="users" class="h-6 w-6" />
                            </span>
                            <div class="dashboard-page-copy">
                                @if ($isSpectatorMode)
                                    <h1 class="dashboard-page-title">{{ __('online-game.lobby.spectator_title') }}</h1>
                                @else
                                    <h1 class="dashboard-page-title">{{ __('online-game.lobby.player_title') }}</h1>
                                @endif
                            </div>
                        </div>
                        @if ($isSpectatorMode)
                            <p class="dashboard-page-subtitle">{{ __('online-game.lobby.spectator_subtitle') }}</p>
                        @else
                            <p class="dashboard-page-subtitle">{{ __('online-game.lobby.player_subtitle') }}</p>
                        @endif
                    </div>
                </div>

                <div class="dashboard-surface-body">
                    @if ($isSpectatorMode)
                        <div class="auth-note lobby-spectator-note">
                            <x-menu.icon name="eye" aria-hidden="true" />
                            {{ __('online-game.lobby.spectator_checking') }}
                        </div>
                    @else
                        <div class="material-hub-grid">
                            <article class="material-hub-card" data-online-lobby-card="create">
                                <a href="{{ $mainUrl }}" class="material-hub-card-link" id="openCreateModal" aria-label="{{ __('online-game.lobby.create_title') }}"></a>
                                <div class="material-hub-card-media">
                                    <img src="{{ asset('images/games/c545d98f-daf5-54c5-9ae5-242f9104753b.webp') }}" alt="{{ __('online-game.lobby.create_title') }}" loading="lazy">
                                </div>
                                <div class="material-hub-card-content">
                                    <div class="material-hub-card-body">
                                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white" data-online-lobby-title="create">{{ __('online-game.lobby.create_title') }}</h2>
                                        <p class="text-sm leading-6 text-gray-500 dark:text-gray-400" data-online-lobby-description="create">{{ __('online-game.lobby.create_subtitle') }}</p>
                                    </div>
                                    <span class="material-hub-card-cta">
                                        <x-menu.icon name="edit" class="h-4 w-4" />
                                        <span data-online-lobby-cta="create">{{ __('online-game.lobby.create_cta') }}</span>
                                    </span>
                                </div>
                            </article>

                            <article class="material-hub-card" data-online-lobby-card="join">
                                <a href="{{ $mainUrl }}" class="material-hub-card-link" id="openJoinModal" aria-label="{{ __('online-game.lobby.join_title') }}"></a>
                                <div class="material-hub-card-media">
                                    <img src="{{ asset('images/games/13a179b2-a9e7-51d6-a963-e720c87783c1.webp') }}" alt="{{ __('online-game.lobby.join_title') }}" loading="lazy">
                                </div>
                                <div class="material-hub-card-content">
                                    <div class="material-hub-card-body">
                                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white" data-online-lobby-title="join">{{ __('online-game.lobby.join_title') }}</h2>
                                        <p class="text-sm leading-6 text-gray-500 dark:text-gray-400" data-online-lobby-description="join">{{ __('online-game.lobby.join_subtitle') }}</p>
                                    </div>
                                    <span class="material-hub-card-cta">
                                        <x-menu.icon name="edit" class="h-4 w-4" />
                                        <span data-online-lobby-cta="join">{{ __('online-game.lobby.join_cta') }}</span>
                                    </span>
                                </div>
                            </article>
                        </div>
                    @endif
                </div>
            </section>
            @if ($publicRoomsEnabled && ! $isSpectatorMode)
                <section class="dashboard-surface" id="publicRoomsSection">
                    <div class="dashboard-surface-header">
                        <div class="dashboard-page-header">
                            <div class="dashboard-page-heading">
                                <span class="dashboard-page-icon">
                                    <x-menu.icon aria-hidden="true" name="globe" class="h-6 w-6" />
                                </span>
                                <div class="dashboard-page-copy">
                                    <h2 class="dashboard-page-title">{{ __('online-game.public_rooms.section_title') }}</h2>
                                </div>
                            </div>
                            <p class="dashboard-page-subtitle">{{ __('online-game.public_rooms.section_subtitle') }}</p>
                        </div>
                        <div class="dashboard-page-actions">
                            <p class="dashboard-meta-pill" id="publicRoomsCount" aria-live="polite" aria-atomic="true">
                                <x-menu.icon aria-hidden="true" name="list" class="h-4 w-4 shrink-0 text-brand-500" />
                                <span id="publicRoomsCountText">{{ __('online-game.public_rooms.loading') }}</span>
                            </p>
                        </div>
                    </div>

                    <div class="dashboard-surface-body">
                        <div class="grid gap-3 sm:grid-cols-3" id="publicRoomsFilters">
                            <label class="min-w-0">
                                <span class="mb-1 flex items-center gap-1.5 text-xs font-semibold text-gray-600 dark:text-gray-300">
                                    <x-menu.icon aria-hidden="true" name="layer-group" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                                    {{ __('online-game.public_rooms.filter_mode') }}
                                </span>
                                <select class="h-11 w-full rounded-xl border border-gray-200 bg-white px-3 text-sm text-gray-800 transition outline-hidden focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" data-public-rooms-filter="mode">
                                    <option value="">{{ __('online-game.public_rooms.filter_any') }}</option>
                                    <option value="math">{{ __('online-game.create.mode_math') }}</option>
                                    <option value="subject">{{ __('online-game.create.mode_subject') }}</option>
                                </select>
                            </label>

                            <label class="min-w-0">
                                <span class="mb-1 flex items-center gap-1.5 text-xs font-semibold text-gray-600 dark:text-gray-300">
                                    <x-menu.icon aria-hidden="true" name="clock" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                                    {{ __('online-game.public_rooms.filter_time') }}
                                </span>
                                <select class="h-11 w-full rounded-xl border border-gray-200 bg-white px-3 text-sm text-gray-800 transition outline-hidden focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" data-public-rooms-filter="time">
                                    <option value="">{{ __('online-game.public_rooms.filter_any') }}</option>
                                    <option value="60">{{ __('online-game.create.time_1') }}</option>
                                    <option value="180">{{ __('online-game.create.time_3') }}</option>
                                    <option value="300">{{ __('online-game.create.time_5') }}</option>
                                    <option value="600">{{ __('online-game.create.time_10') }}</option>
                                    <option value="0">{{ __('online-game.create.time_infinite') }}</option>
                                </select>
                            </label>

                            <label class="min-w-0">
                                <span class="mb-1 flex items-center gap-1.5 text-xs font-semibold text-gray-600 dark:text-gray-300">
                                    <x-menu.icon aria-hidden="true" name="sparkles" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                                    {{ __('online-game.public_rooms.filter_language') }}
                                </span>
                                <select class="h-11 w-full rounded-xl border border-gray-200 bg-white px-3 text-sm text-gray-800 transition outline-hidden focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" data-public-rooms-filter="language">
                                    <option value="">{{ __('online-game.public_rooms.filter_any') }}</option>
                                </select>
                            </label>
                        </div>

                        <div class="mt-4 hidden" data-public-rooms-state="offline">
                            <p class="flex items-start gap-2 rounded-xl border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-300">
                                <x-menu.icon aria-hidden="true" name="warning" class="mt-0.5 h-4 w-4 shrink-0" />
                                <span data-public-rooms-offline-text>{{ __('online-game.public_rooms.offline') }}</span>
                            </p>
                        </div>

                        <div class="mt-4" data-public-rooms-state="loading">
                            <p class="sr-only">{{ __('online-game.public_rooms.loading') }}</p>
                            <ul class="grid gap-3">
                                @for ($skeletonRow = 0; $skeletonRow < 3; $skeletonRow++)
                                    <li class="animate-pulse rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900/40" aria-hidden="true">
                                        <span class="block h-4 w-40 max-w-full rounded-xl bg-gray-100 dark:bg-white/[0.06]"></span>
                                        <span class="mt-2 block h-4 w-56 max-w-full rounded-xl bg-gray-100 dark:bg-white/[0.06]"></span>
                                        <span class="mt-3 block h-6 w-64 max-w-full rounded-xl bg-gray-100 dark:bg-white/[0.06]"></span>
                                    </li>
                                @endfor
                            </ul>
                        </div>

                        <div class="mt-4 hidden" data-public-rooms-state="list">
                            <div class="mb-3 hidden" data-public-rooms-guest-note>
                                <p class="flex items-start gap-2 rounded-xl border border-gray-200 bg-gray-50 p-3 text-sm text-gray-600 dark:border-gray-800 dark:bg-white/[0.04] dark:text-gray-300">
                                    <x-menu.icon aria-hidden="true" name="lock" class="mt-0.5 h-4 w-4 shrink-0 text-brand-500" />
                                    <span>{{ __('online-game.public_rooms.sign_in_body') }}</span>
                                </p>
                            </div>
                            <ul class="grid gap-3" id="publicRoomsList"></ul>
                            <div class="mt-3 hidden" id="publicRoomsMore">
                                <button type="button" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:text-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 disabled:cursor-not-allowed disabled:text-gray-400 disabled:shadow-none dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30 dark:disabled:text-gray-500 sm:w-auto" id="publicRoomsMoreBtn">
                                    <x-menu.icon aria-hidden="true" name="chevron-down" class="h-4 w-4" />
                                    {{ __('online-game.public_rooms.load_more') }}
                                </button>
                            </div>
                        </div>

                        <div class="mt-4 hidden" data-public-rooms-state="empty">
                            <div class="dashboard-empty-state">
                                <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                                    <x-menu.icon aria-hidden="true" name="game" class="h-7 w-7 text-brand-500" />
                                </div>
                                <h3 class="text-lg font-semibold text-gray-900 dark:text-white/90">{{ __('online-game.public_rooms.empty_title') }}</h3>
                                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('online-game.public_rooms.empty_body') }}</p>
                                <button type="button" class="mt-2 inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-transparent bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500" id="publicRoomsCreateBtn">
                                    <x-menu.icon aria-hidden="true" name="plus" class="h-4 w-4" />
                                    {{ __('online-game.public_rooms.empty_cta') }}
                                </button>
                            </div>
                        </div>

                        <div class="mt-4 hidden" data-public-rooms-state="empty-filtered">
                            <div class="dashboard-empty-state">
                                <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                                    <x-menu.icon aria-hidden="true" name="filter" class="h-7 w-7 text-brand-500" />
                                </div>
                                <h3 class="text-lg font-semibold text-gray-900 dark:text-white/90">{{ __('online-game.public_rooms.empty_filtered_title') }}</h3>
                                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('online-game.public_rooms.empty_filtered_body') }}</p>
                                <button type="button" class="mt-2 inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:text-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30" id="publicRoomsClearFiltersBtn">
                                    <x-menu.icon aria-hidden="true" name="refresh" class="h-4 w-4" />
                                    {{ __('online-game.public_rooms.clear_filters') }}
                                </button>
                            </div>
                        </div>

                    </div>
                </section>

                <template id="publicRoomCardTemplate">
                    <li class="min-w-0">
                        <article class="flex h-full min-w-0 flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-theme-xs transition hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30 sm:flex-row sm:items-center sm:justify-between" data-public-room-card>
                            <div class="min-w-0 flex-1">
                                <p class="flex min-w-0 items-center gap-2 text-sm font-semibold text-gray-900 dark:text-white/90">
                                    <x-menu.icon aria-hidden="true" name="user-profile" class="h-4 w-4 shrink-0 text-brand-500" />
                                    <span class="truncate" data-public-room-host></span>
                                </p>
                                <p class="mt-1 flex min-w-0 items-center gap-2 text-sm text-gray-500 dark:text-gray-400">
                                    <x-menu.icon aria-hidden="true" name="book-open" class="h-3.5 w-3.5 shrink-0 text-brand-500" data-public-room-icon="subject" />
                                    <x-menu.icon aria-hidden="true" name="calculator" class="h-3.5 w-3.5 shrink-0 text-brand-500" data-public-room-icon="math" />
                                    <span class="truncate" data-public-room-subject></span>
                                </p>
                                <div class="mt-3 flex flex-wrap gap-2 text-[11px] font-medium text-gray-500 dark:text-gray-400">
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                        <x-menu.icon aria-hidden="true" name="article" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                                        <span data-public-room-questions></span>
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                        <x-menu.icon aria-hidden="true" name="clock" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                                        <span data-public-room-time></span>
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800" data-public-room-language-chip>
                                        <x-menu.icon aria-hidden="true" name="sparkles" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                                        <span data-public-room-language></span>
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                        <x-menu.icon aria-hidden="true" name="hourglass" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                                        <span data-public-room-waiting></span>
                                    </span>
                                    <span class="hidden items-center gap-1.5 rounded-full bg-warning-50 px-2.5 py-1 text-warning-700 ring-1 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20" data-public-room-expiring>
                                        <x-menu.icon aria-hidden="true" name="warning" class="h-3.5 w-3.5 shrink-0" />
                                        {{ __('online-game.public_rooms.expiring') }}
                                    </span>
                                </div>
                            </div>
                            <div class="flex shrink-0 items-center">
                                <button type="button" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-transparent bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500 disabled:shadow-none dark:disabled:bg-gray-700 dark:disabled:text-gray-500 sm:w-auto" data-public-room-join>
                                    <x-menu.icon aria-hidden="true" name="login" class="h-4 w-4" />
                                    {{ __('online-game.public_rooms.join') }}
                                </button>
                                <a href="{{ $loginUrl }}" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:text-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30 sm:w-auto" data-public-room-signin>
                                    <x-menu.icon aria-hidden="true" name="login" class="h-4 w-4" />
                                    {{ __('online-game.public_rooms.sign_in_to_join') }}
                                </a>
                            </div>
                        </article>
                    </li>
                </template>
            @endif
        </div>

        <div class="online-page-shell">
            <div class="online-page">
        <div class="modal-overlay hidden" id="createModal" aria-hidden="true" inert>
            <div class="modal-box gm-modal gm-modal--create" role="dialog" aria-modal="true" aria-labelledby="create-room-title" tabindex="-1">
                <div class="gm-header">
                    <div class="gm-header-left">
                        <div class="gm-header-icon"><x-menu.icon name="plus" aria-hidden="true" /></div>
                        <div>
                            <h2 id="create-room-title">{{ __('online-game.create.modal_title') }}</h2>
                            <p>{{ __('online-game.create.modal_subtitle') }}</p>
                        </div>
                    </div>
                    <button type="button" class="modal-close" id="closeCreateModal" aria-label="{{ __('navigation.close') }}"><x-menu.icon name="x" aria-hidden="true" /></button>
                </div>
                <div class="modal-body gm-body">
                    <div class="alert-box" id="alertBox" role="alert" hidden></div>
                    @if (! $isAuthenticated)
                        <div class="auth-note" id="hostAuthNote">
                            <x-menu.icon name="warning" aria-hidden="true" />
                            {{ __('online-game.create.auth_required') }}
                            <a id="loginLink" href="{{ $loginUrl }}">{{ __('online-game.create.login') }} <x-menu.icon name="arrow-right" aria-hidden="true" /></a>
                        </div>
                    @endif

                    <label class="field">
                        <span><x-menu.icon name="user" aria-hidden="true" /> {{ __('online-game.create.player_name') }}</span>
                        <input type="text" class="ym-disable-keys" id="hostTeamInput" maxlength="32" placeholder="{{ __('online-game.create.player_name_placeholder') }}">
                    </label>

                    <div class="field">
                        <span><x-menu.icon name="users" aria-hidden="true" /> {{ __('online-game.create.opponent') }}</span>
                        <div class="gm-mode-row" id="opponentButtons" role="group" aria-label="{{ __('online-game.create.opponent') }}">
                            <button type="button" class="gm-mode active" data-opponent="human">
                                <x-menu.icon name="users" aria-hidden="true" />
                                <strong>{{ __('online-game.create.opponent_human') }}</strong>
                            </button>
                            <button type="button" class="gm-mode" data-opponent="bot">
                                <x-menu.icon name="robot" aria-hidden="true" />
                                <strong>{{ __('online-game.create.opponent_bot') }}</strong>
                            </button>
                        </div>
                    </div>

                    @if ($publicRoomsEnabled)
                        <div class="field" id="roomVisibilityField">
                            <span><x-menu.icon name="shield-check" aria-hidden="true" /> {{ __('online-game.public_rooms.visibility_label') }}</span>
                            <div class="gm-mode-row" id="roomVisibilityButtons" role="group" aria-label="{{ __('online-game.public_rooms.visibility_label') }}">
                                <button type="button" class="gm-mode gm-mode--flat active" data-visibility="private" aria-pressed="true">
                                    <x-menu.icon name="lock" aria-hidden="true" />
                                    <strong>{{ __('online-game.public_rooms.visibility_private') }}</strong>
                                </button>
                                <button type="button" class="gm-mode gm-mode--flat" data-visibility="public" aria-pressed="false">
                                    <x-menu.icon name="globe" aria-hidden="true" />
                                    <strong>{{ __('online-game.public_rooms.visibility_public') }}</strong>
                                </button>
                            </div>
                            <small class="field-hint">{{ __('online-game.public_rooms.visibility_hint') }}</small>
                            <small class="field-hint hidden" id="roomVisibilityVoiceHint">{{ __('online-game.public_rooms.voice_disabled_hint') }}</small>
                            <small class="field-hint hidden" id="roomVisibilityBotHint">{{ $botVisibilityHint }}</small>
                            <div class="auth-note hidden" id="roomVisibilitySetNote">
                                <x-menu.icon name="warning" aria-hidden="true" />
                                <span>{!! __('online-game.public_rooms.set_must_be_public', ['link' => '<a href="'.e($setVisibilityUrl).'">'.e(__('online-game.public_rooms.set_visibility_link')).'</a>']) !!}</span>
                            </div>
                        </div>
                    @endif

                    <div class="field hidden" id="botSettingsField">
                        <span><x-menu.icon name="robot" aria-hidden="true" /> {{ __('online-game.create.bot_difficulty') }}</span>
                        <div class="difficulty-buttons-inline" id="botDifficultyButtons" role="group" aria-label="{{ __('online-game.create.bot_difficulty') }}">
                            <button type="button" class="diff-btn" data-bot-diff="easy">
                                <span>{{ __('online-game.create.bot_easy') }}</span>
                            </button>
                            <button type="button" class="diff-btn active" data-bot-diff="medium">
                                <span>{{ __('online-game.create.bot_medium') }}</span>
                            </button>
                            <button type="button" class="diff-btn" data-bot-diff="hard">
                                <span>{{ __('online-game.create.bot_hard') }}</span>
                            </button>
                        </div>
                        <button type="button" class="bot-advanced-toggle" id="botAdvancedToggle" aria-expanded="false" aria-controls="botAdvancedPanel">
                            <x-menu.icon name="settings" aria-hidden="true" /> {{ __('online-game.create.bot_advanced') }}
                        </button>
                        <div class="bot-advanced-panel hidden" id="botAdvancedPanel">
                            <label class="bot-range-field">
                                <span class="bot-range-label">
                                    <span>{{ __('online-game.create.bot_accuracy') }}</span>
                                    <strong id="botAccuracyValue">75%</strong>
                                </span>
                                <input type="range" id="botAccuracyRange" min="20" max="100" step="5" value="75">
                            </label>
                            <label class="bot-range-field">
                                <span class="bot-range-label">
                                    <span>{{ __('online-game.create.bot_reaction') }}</span>
                                    <strong id="botReactionValue">{{ __('online-game.create.bot_reaction_medium') }}</strong>
                                </span>
                                <input type="range" id="botReactionRange" min="0" max="100" step="5" value="50">
                            </label>
                            <small class="field-hint">{{ __('online-game.create.bot_hint') }}</small>
                        </div>
                    </div>

                    <div class="field">
                        <span><x-menu.icon name="layer-group" aria-hidden="true" /> {{ __('online-game.create.game_type') }}</span>
                        <div class="gm-mode-row" id="modeButtons" role="group" aria-label="{{ __('online-game.create.game_type') }}">
                            <button type="button" class="gm-mode active" data-mode="math">
                                <x-menu.icon name="calculator" aria-hidden="true" />
                                <strong>{{ __('online-game.create.mode_math') }}</strong>
                            </button>
                            <button type="button" class="gm-mode" data-mode="subject">
                                <x-menu.icon name="book-open" aria-hidden="true" />
                                <strong>{{ __('online-game.create.mode_subject') }}</strong>
                            </button>
                        </div>
                    </div>

                    <label class="field hidden" id="subjectField">
                        <span><x-menu.icon name="book-open" aria-hidden="true" /> {{ __('online-game.create.subject') }}</span>
                        <select id="subjectSelect">
                            <option value="">{{ __('online-game.create.subject_placeholder') }}</option>
                        </select>
                    </label>

                    <div class="field" id="mathOperationsField">
                        <span><x-menu.icon name="calculator" aria-hidden="true" /> {{ __('online-game.create.operations') }}</span>
                        <div class="operation-buttons" id="mathOperationButtons" role="group" aria-label="{{ __('online-game.create.operations') }}">
                            <button type="button" class="operation-btn active" data-op="+">
                                <span class="op-symbol">+</span>
                                <span class="op-text">{{ __('online-game.create.op_add') }}</span>
                            </button>
                            <button type="button" class="operation-btn" data-op="-">
                                <span class="op-symbol">-</span>
                                <span class="op-text">{{ __('online-game.create.op_subtract') }}</span>
                            </button>
                            <button type="button" class="operation-btn" data-op="*">
                                <span class="op-symbol">&times;</span>
                                <span class="op-text">{{ __('online-game.create.op_multiply') }}</span>
                            </button>
                            <button type="button" class="operation-btn" data-op="/">
                                <span class="op-symbol">&divide;</span>
                                <span class="op-text">{{ __('online-game.create.op_divide') }}</span>
                            </button>
                            <button type="button" class="operation-btn" data-op="compare">
                                <span class="op-symbol">&lt;=&gt;</span>
                                <span class="op-text">{{ __('online-game.create.op_compare') }}</span>
                            </button>
                        </div>
                        <small class="field-hint">{{ __('online-game.create.operations_hint') }}</small>
                    </div>

                    <div class="field" id="mathDifficultyField">
                        <span><x-menu.icon name="bar-chart" aria-hidden="true" /> {{ __('online-game.create.difficulty') }}</span>
                        <div class="difficulty-buttons-inline" id="mathDifficultyButtons" role="group" aria-label="{{ __('online-game.create.difficulty') }}">
                            <button type="button" class="diff-btn active" data-level="1">
                                <span class="diff-btn-digit">1</span>
                                <span>{{ __('online-game.create.digit_1') }}</span>
                            </button>
                            <button type="button" class="diff-btn" data-level="2">
                                <span class="diff-btn-digit">2</span>
                                <span>{{ __('online-game.create.digit_2') }}</span>
                            </button>
                            <button type="button" class="diff-btn" data-level="3">
                                <span class="diff-btn-digit">3</span>
                                <span>{{ __('online-game.create.digit_3') }}</span>
                            </button>
                        </div>
                    </div>

                    <div class="field">
                        <span><x-menu.icon name="clock" aria-hidden="true" /> {{ __('online-game.create.time') }}</span>
                        <div class="gm-time-row" id="timeButtons">
                            <button type="button" data-time="60" class="gm-time active">{{ __('online-game.create.time_1') }}</button>
                            <button type="button" data-time="180" class="gm-time">{{ __('online-game.create.time_3') }}</button>
                            <button type="button" data-time="300" class="gm-time">{{ __('online-game.create.time_5') }}</button>
                            <button type="button" data-time="600" class="gm-time">{{ __('online-game.create.time_10') }}</button>
                            <button type="button" data-time="0" class="gm-time">{{ __('online-game.create.time_infinite') }}</button>
                        </div>
                    </div>
                </div>
                <div class="modal-footer gm-footer">
                    <button type="button" class="btn-secondary" id="cancelCreateModal">{{ __('online-game.create.cancel') }}</button>
                    <button type="button" class="btn-primary gm-submit" id="createRoomBtn"><x-menu.icon name="play" aria-hidden="true" /> {{ __('online-game.create.submit') }}</button>
                </div>
            </div>
        </div>

        <div class="modal-overlay hidden" id="joinModal" aria-hidden="true" inert>
            <div class="modal-box gm-modal gm-modal--join" role="dialog" aria-modal="true" aria-labelledby="join-room-title" tabindex="-1">
                <div class="gm-header">
                    <div class="gm-header-left">
                        <div class="gm-header-icon"><x-menu.icon name="login" aria-hidden="true" /></div>
                        <div>
                            <h2 id="join-room-title">{{ __('online-game.join.modal_title') }}</h2>
                            <p>{{ __('online-game.join.modal_subtitle') }}</p>
                        </div>
                    </div>
                    <button type="button" class="modal-close" id="closeJoinModal" aria-label="{{ __('navigation.close') }}"><x-menu.icon name="x" aria-hidden="true" /></button>
                </div>
                <div class="modal-body gm-body">
                    <div class="alert-box" id="joinAlertBox" role="alert" hidden></div>
                    <label class="field">
                        <span><x-menu.icon name="key" aria-hidden="true" /> {{ __('online-game.join.room_code') }}</span>
                        <input type="text" id="joinCodeInput" maxlength="6" inputmode="numeric" placeholder="{{ __('online-game.join.room_code_placeholder') }}">
                    </label>
                    <div class="qr-scan-tools">
                        <button type="button" class="btn-secondary join-scan-btn" id="openQrScannerBtn">
                            <x-menu.icon name="camera" aria-hidden="true" /> {{ __('online-game.join.scan') }}
                        </button>
                    </div>
                    <div class="qr-scan-panel hidden" id="qrScanPanel">
                        <div class="qr-scan-frame">
                            <video id="qrScannerVideo" playsinline muted></video>
                        </div>
                        <p class="qr-scan-status" id="qrScannerStatus">{{ __('online-game.join.scan_status') }}</p>
                        <button type="button" class="btn-secondary qr-scan-stop-btn" id="closeQrScannerBtn">
                            <x-menu.icon name="x" aria-hidden="true" /> {{ __('online-game.join.scan_close') }}
                        </button>
                    </div>
                    <label class="field">
                        <span><x-menu.icon name="user" aria-hidden="true" /> {{ __('online-game.join.player_name') }}</span>
                        <input type="text" class="ym-disable-keys" id="guestTeamInput" maxlength="32" placeholder="{{ __('online-game.join.player_name_placeholder') }}">
                    </label>
                </div>
                <div class="modal-footer gm-footer">
                    <button type="button" class="btn-secondary" id="cancelJoinModal">{{ __('online-game.join.cancel') }}</button>
                    <button type="button" class="btn-primary gm-submit" id="joinRoomBtn"><x-menu.icon name="arrow-right" aria-hidden="true" /> {{ __('online-game.join.submit') }}</button>
                </div>
            </div>
        </div>

            <section class="room-shell hidden" id="roomShell">
                <div class="room-stage" id="roomStage">
                <div class="room-topbar" id="roomTopbar">
                    <div class="room-topbar-main">
                        <span class="room-brand" aria-hidden="true">
                            <img class="room-brand-logo room-brand-logo--light" src="/images/logo/logo-b.svg" alt="EduGames.uz" width="120" height="28" loading="lazy" decoding="async">
                            <img class="room-brand-logo room-brand-logo--dark" src="/images/logo/logo-w.svg" alt="EduGames.uz" width="120" height="28" loading="lazy" decoding="async">
                        </span>
                        <div class="room-code-box" id="roomCodeBox">
                            <span class="room-code-label">{{ __('online-game.room.pin') }}</span>
                            <strong id="roomCodeValue">------</strong>
                            <button type="button" class="copy-btn" id="qrCodeBtn" aria-label="{{ __('online-game.room.qr_title') }}" title="{{ __('online-game.room.qr_title') }}"><x-menu.icon name="qr-code" aria-hidden="true" /></button>
                            <button type="button" class="copy-btn" id="shareInviteBtn" aria-label="{{ __('online-game.room.invite_link_title') }}" title="{{ __('online-game.room.invite_link_title') }}"><x-menu.icon name="share" aria-hidden="true" /></button>
                            <button type="button" class="copy-btn" id="spectatorLinkBtn" aria-label="{{ __('online-game.room.spectator_link_title') }}" title="{{ __('online-game.room.spectator_link_title') }}"><x-menu.icon name="eye" aria-hidden="true" /></button>
                            <div class="voice-inline-controls hidden" id="voiceControls">
                                <button type="button" class="copy-btn voice-top-btn" id="voiceToggleBtn" aria-label="{{ __('online-game.room.voice_off') }}" title="{{ __('online-game.room.voice_off') }}">
                                    <x-menu.icon name="microphone-off" aria-hidden="true" />
                                </button>
                                <span class="voice-status-text" id="voiceStatusText">{{ __('online-game.room.voice_off') }}</span>
                            </div>
                            <button type="button" class="copy-btn" id="copyCodeBtn" aria-label="{{ __('online-game.room.copy_pin_title') }}" title="{{ __('online-game.room.copy_pin_title') }}"><x-menu.icon name="copy" aria-hidden="true" /></button>
                        </div>
                        @if ($publicRoomsEnabled)
                            <button type="button" class="leave-btn leave-btn--report hidden" id="reportBtn" aria-label="{{ __('online-game.public_rooms.report') }}" title="{{ __('online-game.public_rooms.report') }}">
                                <x-menu.icon name="warning" aria-hidden="true" /> <span>{{ __('online-game.public_rooms.report') }}</span>
                            </button>
                        @endif
                        <button type="button" class="leave-btn" id="leaveBtn">
                            <x-menu.icon name="logout" aria-hidden="true" /> <span>{{ __('online-game.room.leave') }}</span>
                        </button>
                        <div class="room-timer">
                            <x-menu.icon name="clock" aria-hidden="true" />
                            <strong id="timeValue">00:00</strong>
                        </div>
                        <div class="room-status">
                            <span class="status-dot"></span>
                            <span id="stateValue">{{ __('online-game.room.status_waiting') }}</span>
                        </div>
                        <div class="room-spectators hidden" id="spectatorBadge" title="{{ __('online-game.room.spectators_title') }}">
                            <x-menu.icon name="eye" aria-hidden="true" />
                            <span id="spectatorCountValue">0</span>
                        </div>
                    </div>
                </div>

                <div class="scoreboard" id="scoreboard">
                    <div class="sb-side sb-host" id="hostCard">
                        <div class="team-avatar host-avatar"><x-menu.icon name="crown" aria-hidden="true" /></div>
                        <div class="sb-player-info">
                            <span class="sb-role">{{ __('online-game.room.owner_role') }}</span>
                            <span class="sb-name" id="hostTeamName">{{ __('online-game.room.default_user') }}</span>
                            <span class="spectator-answer-pill hidden" id="hostAnswerPill"></span>
                        </div>
                        <span class="conn-badge" id="hostConn">offline</span>
                    </div>
                    <div class="sb-center">
                        <span class="sb-score sb-score-host" id="hostScore">0</span>
                        <span class="sb-vs-sep">:</span>
                        <span class="sb-score sb-score-guest" id="guestScore">0</span>
                    </div>
                    <div class="sb-side sb-guest" id="guestCard">
                        <div class="team-avatar guest-avatar" id="guestAvatar"><x-menu.icon name="user" aria-hidden="true" /></div>
                        <div class="sb-player-info">
                            <span class="sb-role" id="guestRoleLabel">{{ __('online-game.room.guest_role') }}</span>
                            <span class="sb-name" id="guestTeamName">{{ __('online-game.room.default_user') }}</span>
                            <span class="spectator-answer-pill hidden" id="guestAnswerPill"></span>
                        </div>
                        <span class="conn-badge" id="guestConn">offline</span>
                    </div>
                </div>

                <div class="a11y-live" id="gameA11yStatus" role="status" aria-live="polite" aria-atomic="true"></div>

                <div class="room-actions hidden" id="roomActions">
                    <button type="button" class="btn-action btn-start hidden" id="startBtn"><x-menu.icon name="play-circle" aria-hidden="true" /> {{ __('online-game.room.start') }}</button>
                    <button type="button" class="btn-action btn-resume hidden" id="resumeBtn"><x-menu.icon name="refresh" aria-hidden="true" /> {{ __('online-game.room.resume') }}</button>
                </div>

                <div class="play-area">
                    <section class="arena-card">
                        <p class="arena-status" id="arenaStatusText"><x-menu.icon name="info" aria-hidden="true" /> {{ __('online-game.room.waiting_status') }}</p>
                        <div class="arena-board" id="arenaBoard">
                            <video class="arena-video" id="arenaMainVideo" autoplay muted loop playsinline preload="metadata" aria-hidden="true">
                                <source src="{{ \App\Support\MediaAsset::url('tug-of-war/main.mp4') }}" type="video/mp4">
                            </video>
                            <div class="arena-idle-layer hidden" id="arenaIdleLayer" aria-hidden="true">
                                <span class="arena-idle-pill" id="arenaIdleLabel">{{ __('online-game.room.waiting_status') }}</span>
                            </div>
                            <div class="arena-center-line"></div>
                            <div id="win-video" class="win-video-wrap hidden" aria-hidden="true">
                                <video id="blueWinVideo" class="win-video hidden" loop muted playsinline preload="none">
                                    <source src="{{ \App\Support\MediaAsset::url('tug-of-war/win_blue.mp4') }}" type="video/mp4">
                                </video>
                                <video id="redWinVideo" class="win-video hidden" loop muted playsinline preload="none">
                                    <source src="{{ \App\Support\MediaAsset::url('tug-of-war/win_red.mp4') }}" type="video/mp4">
                                </video>
                            </div>
                        </div>
                    </section>

                    <section class="question-card" id="questionCard">
                        <div class="question-head">
                            <span class="subject-tag" id="subjectName"><x-menu.icon name="book-open" aria-hidden="true" /> -</span>
                            <div class="spectator-follow-controls hidden" id="spectatorFollowControls" role="group" aria-label="{{ __('online-game.spectator.follow_controls') }}">
                                <button type="button" class="spectator-follow-btn" id="followAutoBtn" data-follow-side="auto" aria-label="{{ __('online-game.spectator.follow_auto') }}" title="{{ __('online-game.spectator.follow_auto') }}">
                                    <x-menu.icon name="sparkles" aria-hidden="true" />
                                </button>
                                <button type="button" class="spectator-follow-btn" id="followHostBtn" data-follow-side="host" aria-label="{{ __('online-game.spectator.follow_host') }}" title="{{ __('online-game.spectator.follow_host') }}">
                                    <x-menu.icon name="crown" aria-hidden="true" />
                                </button>
                                <button type="button" class="spectator-follow-btn" id="followGuestBtn" data-follow-side="guest" aria-label="{{ __('online-game.spectator.follow_guest') }}" title="{{ __('online-game.spectator.follow_guest') }}">
                                    <x-menu.icon name="user" aria-hidden="true" />
                                </button>
                            </div>
                            <span class="result-tag" id="resultText"></span>
                        </div>
                        <div class="spectator-feedback-row hidden" id="spectatorFeedbackRow">
                            <span class="spectator-feedback-tag" id="spectatorFeedbackTag"></span>
                        </div>
                        <div class="winner-hud hidden" id="winnerModal">
                            <div class="winner-hud-card">
                                <div class="winner-hud-header" id="winnerModalHeader">
                                    <div class="winner-icon-badge"><x-menu.icon name="trophy" aria-hidden="true" /></div>
                                    <p class="winner-modal-caption" id="winnerCaptionText">{{ __('online-game.room.winner_caption') }}</p>
                                    <h2 id="winnerNameText">{{ __('online-game.room.winner_name') }}</h2>
                                </div>
                                <div class="winner-hud-body">
                                    <div class="winner-score-row">
                                        <div class="winner-score-col winner-score-col-host" id="winnerHostCol">
                                            <span class="winner-score-name" id="winnerHostName">{{ __('online-game.room.owner_role') }}</span>
                                            <strong class="winner-score-value" id="winnerHostScore">0</strong>
                                        </div>
                                        <div class="winner-score-divider">VS</div>
                                        <div class="winner-score-col winner-score-col-guest" id="winnerGuestCol">
                                            <span class="winner-score-name" id="winnerGuestName">{{ __('online-game.room.guest_role') }}</span>
                                            <strong class="winner-score-value" id="winnerGuestScore">0</strong>
                                        </div>
                                    </div>
                                    <div class="winner-actions">
                                        <button type="button" class="winner-btn winner-btn-primary" id="winnerRematchBtn">
                                            <x-menu.icon name="refresh" aria-hidden="true" /> {{ __('online-game.winner.rematch') }}
                                        </button>
                                        <button type="button" class="winner-btn winner-btn-secondary" id="winnerCloseBtn">
                                            <x-menu.icon name="x" aria-hidden="true" /> {{ __('online-game.winner.close') }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="question-body" id="questionBody">
                            <div class="waiting-state" id="waitingState">
                                <div class="waiting-icon"><x-menu.icon name="hourglass" aria-hidden="true" /></div>
                                <p class="waiting-text" id="waitingText">{{ __('online-game.room.waiting_text') }}</p>
                                @if ($publicRoomsEnabled)
                                    <p class="waiting-note hidden" id="publicRoomWaitingNote">
                                        <x-menu.icon name="globe" aria-hidden="true" />
                                        {{ __('online-game.public_rooms.host_waiting_listed') }}
                                    </p>
                                @endif
                            </div>
                        </div>
                        <h3 class="question-text hidden" id="questionText"></h3>
                        <img class="question-image hidden" id="questionImage" alt="{{ __('online-game.room.question_image_alt') }}" loading="lazy">
                        <p class="question-image-unavailable hidden" id="questionImageUnavailable" role="status">{{ __('uploads.image_unavailable') }}</p>
                        <div class="answers-grid" id="answersGrid"></div>
                    </section>
                </div>
            </div>

            <div class="view-controls is-collapsed hidden" id="viewControls" role="group" aria-label="{{ __('online-game.view.controls') }}">
                <div class="view-group view-group--primary">
                    <button class="view-collapse-btn view-settings-btn" id="viewCollapseBtn" type="button" aria-expanded="false" aria-controls="viewControlsPanel" aria-label="{{ __('online-game.view.toggle_panel') }}" title="{{ __('online-game.view.toggle_panel') }}">
                        <x-menu.icon name="settings" aria-hidden="true" />
                    </button>
                </div>

                <div class="view-group view-group--language" role="group" aria-label="{{ __('navigation.change_language') }}">
                    <div class="language-selector">
                        <button
                            class="lang-toggle"
                            id="languageMenuBtn"
                            type="button"
                            aria-haspopup="true"
                            aria-expanded="false"
                            aria-controls="languageMenu"
                            aria-label="{{ __('navigation.change_language') }}"
                            title="{{ $currentLocaleOption['label'] ?? strtoupper($currentLocale) }}"
                        >
                            <span class="lang-flag">
                                <img
                                    src="{{ \App\Support\FlagIcon::url(code: $currentLocaleOption['flag'] ?? 'uz') }}"
                                    alt="{{ $currentLocaleOption['label'] ?? strtoupper($currentLocale) }}"
                                    loading="lazy"
                                    decoding="async"
                                >
                            </span>
                        </button>
                        <div class="view-inline-menu view-inline-menu--locale hidden" id="languageMenu" data-placement="up" role="menu" aria-hidden="true" aria-labelledby="languageMenuBtn">
                            @foreach ($localeOptions as $locale)
                                <a
                                    href="{{ $locale['url'] }}"
                                    class="view-inline-option view-inline-option--locale{{ $locale['code'] === $currentLocale ? ' is-active' : '' }}"
                                    role="menuitem"
                                    data-lang-code="{{ $locale['code'] }}"
                                >
                                    <span class="view-inline-flag">
                                        <img
                                            src="{{ \App\Support\FlagIcon::url(code: $locale['flag']) }}"
                                            alt="{{ $locale['label'] }}"
                                            loading="lazy"
                                            decoding="async"
                                        >
                                    </span>
                                    <span class="view-inline-copy">
                                        <strong>{{ $locale['label'] }}</strong>
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div class="view-controls-panel" id="viewControlsPanel" aria-hidden="true" hidden>
                    <button class="view-btn view-drag-handle" id="viewDragHandle" type="button" aria-label="{{ __('online-game.view.drag') }}" title="{{ __('online-game.view.drag') }}">
                        <x-menu.icon name="dots-horizontal" aria-hidden="true" />
                    </button>
                    <div class="view-group view-group--audio" role="group" aria-label="{{ __('online-game.view.audio_controls') }}">
                        <button class="view-btn" id="audioToggleBtn" type="button" aria-label="{{ __('online-game.view.mute') }}" data-audio-state="on">
                            <x-menu.icon name="volume-high" class="audio-icon audio-icon--on" aria-hidden="true" />
                            <x-menu.icon name="volume-off" class="audio-icon audio-icon--off" aria-hidden="true" />
                        </button>
                        <button class="view-btn" id="volumeDownBtn" type="button" aria-label="{{ __('online-game.view.volume_down') }}">
                            <x-menu.icon name="minus" aria-hidden="true" />
                        </button>
                        <span class="view-label" id="volumeLabel">50%</span>
                        <button class="view-btn" id="volumeUpBtn" type="button" aria-label="{{ __('online-game.view.volume_up') }}">
                            <x-menu.icon name="plus" aria-hidden="true" />
                        </button>
                    </div>
                    <span class="view-divider" aria-hidden="true"></span>
                    <div class="view-group view-group--music" role="group" aria-label="{{ __('online-game.music.controls') }}">
                        <button class="view-btn" id="musicMenuBtn" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="musicMenu" aria-label="{{ __('online-game.music.controls') }}" title="{{ __('online-game.music.controls') }}">
                            <x-menu.icon name="music" aria-hidden="true" />
                        </button>
                        <div class="view-inline-menu hidden" id="musicMenu" role="menu" aria-hidden="true" aria-labelledby="musicMenuBtn">
                            @foreach ($musicTracks as $track)
                                <button type="button" class="view-inline-option" role="menuitem" data-music-track="{{ $track['id'] }}">
                                    {{ $track['label'] }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                    <span class="view-divider" aria-hidden="true"></span>
                    <div class="view-group view-group--zoom" role="group" aria-label="{{ __('online-game.view.card_controls') }}">
                        <button class="view-btn" id="zoomOutBtn" type="button" aria-label="{{ __('online-game.view.zoom_out') }}">
                            <x-menu.icon name="minus" aria-hidden="true" />
                        </button>
                        <span class="view-label" id="zoomLabel">90%</span>
                        <button class="view-btn" id="zoomInBtn" type="button" aria-label="{{ __('online-game.view.zoom_in') }}">
                            <x-menu.icon name="plus" aria-hidden="true" />
                        </button>
                        <button class="view-btn" id="fullscreenBtn" type="button" aria-label="{{ __('online-game.view.fullscreen') }}" data-fullscreen-state="enter">
                            <x-menu.icon name="fullscreen-enter" class="fullscreen-icon fullscreen-icon--enter" aria-hidden="true" />
                            <x-menu.icon name="fullscreen-exit" class="fullscreen-icon fullscreen-icon--exit" aria-hidden="true" />
                        </button>
                    </div>
                    <span class="view-divider" aria-hidden="true"></span>
                    <div class="view-group view-group--position" role="group" aria-label="{{ __('online-game.view.position_controls') }}">
                        <button class="view-btn view-btn-reset" id="viewResetPositionBtn" type="button" aria-label="{{ __('online-game.view.reset_position') }}" title="{{ __('online-game.view.reset_position') }}">
                            <x-menu.icon name="refresh" aria-hidden="true" />
                        </button>
                    </div>
                </div>
            </div>

                <div class="modal-overlay hidden" id="inviteQrModal" aria-hidden="true" inert>
                    <div class="modal-box qr-modal-box gm-modal" role="dialog" aria-modal="true" aria-labelledby="invite-qr-modal-title" tabindex="-1">
                        <div class="gm-header">
                            <div class="gm-header-left">
                                <div class="gm-header-icon"><x-menu.icon name="qr-code" aria-hidden="true" /></div>
                                <div>
                                    <h2 id="invite-qr-modal-title">{{ __('online-game.invite.modal_title') }}</h2>
                                </div>
                            </div>
                            <button type="button" class="modal-close" id="closeInviteQrModal" aria-label="{{ __('navigation.close') }}"><x-menu.icon name="x" aria-hidden="true" /></button>
                        </div>
                        <div class="modal-body qr-modal-body">
                            <div class="qr-canvas-wrap">
                                <canvas id="inviteQrCanvas" width="240" height="240"></canvas>
                            </div>
                            <p class="qr-expire-text" id="inviteQrExpire">{{ __('online-game.invite.preparing') }}</p>
                            <div class="field">
                                <span><x-menu.icon name="link" aria-hidden="true" /> {{ __('online-game.invite.one_time_link') }}</span>
                                <div class="invite-link-row">
                                    <input type="text" id="inviteLinkInput" readonly>
                                    <button type="button" class="copy-btn" id="copyInviteLinkBtn" aria-label="{{ __('online-game.invite.copy_title') }}" title="{{ __('online-game.invite.copy_title') }}"><x-menu.icon name="copy" aria-hidden="true" /></button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-overlay hidden" id="leaveConfirmModal" aria-hidden="true" inert>
                    <div class="modal-box gm-modal gm-modal--confirm" role="dialog" aria-modal="true" aria-labelledby="leave-confirm-modal-title" tabindex="-1">
                        <div class="gm-header">
                            <div class="gm-header-left">
                                <div class="gm-header-icon"><x-menu.icon name="logout" aria-hidden="true" /></div>
                                <div>
                                    <h2 id="leave-confirm-modal-title">{{ __('online-game.room.leave_confirm_title') }}</h2>
                                </div>
                            </div>
                            <button type="button" class="modal-close" id="closeLeaveConfirmModal" aria-label="{{ __('navigation.close') }}"><x-menu.icon name="x" aria-hidden="true" /></button>
                        </div>
                        <div class="modal-body gm-body">
                            <p class="leave-confirm-text">{{ __('online-game.room.leave_confirm_text') }}</p>
                        </div>
                        <div class="modal-footer gm-footer">
                            <button type="button" class="btn-secondary" id="cancelLeaveBtn">{{ __('online-game.room.leave_confirm_no') }}</button>
                            <button type="button" class="btn-primary gm-submit" id="confirmLeaveBtn"><x-menu.icon name="logout" aria-hidden="true" /> {{ __('online-game.room.leave_confirm_yes') }}</button>
                        </div>
                    </div>
                </div>

                @if ($publicRoomsEnabled)
                    <div class="modal-overlay hidden" id="reportModal" aria-hidden="true" inert>
                        <div class="modal-box gm-modal gm-modal--confirm" role="dialog" aria-modal="true" aria-labelledby="report-modal-title" tabindex="-1">
                            <div class="gm-header">
                                <div class="gm-header-left">
                                    <div class="gm-header-icon"><x-menu.icon name="warning" aria-hidden="true" /></div>
                                    <div>
                                        <h2 id="report-modal-title">{{ __('online-game.public_rooms.report_title') }}</h2>
                                    </div>
                                </div>
                                <button type="button" class="modal-close" id="closeReportModal" aria-label="{{ __('navigation.close') }}"><x-menu.icon name="x" aria-hidden="true" /></button>
                            </div>
                            <div class="modal-body gm-body">
                                <p class="leave-confirm-text">{{ __('online-game.public_rooms.report_body') }}</p>
                                <fieldset class="report-reason-list" id="reportReasonList">
                                    <legend class="sr-only">{{ __('online-game.public_rooms.report_title') }}</legend>
                                    @foreach ([
                                        'inappropriate_name',
                                        'inappropriate_behaviour',
                                        'harassment',
                                        'griefing',
                                        'other',
                                    ] as $reasonCode)
                                        <label class="report-reason-option">
                                            <input type="radio" name="reportReason" value="{{ $reasonCode }}" @checked($loop->first)>
                                            <span>{{ __('online-game.public_rooms.report_reasons.'.$reasonCode) }}</span>
                                        </label>
                                    @endforeach
                                </fieldset>
                            </div>
                            <div class="modal-footer gm-footer">
                                <button type="button" class="btn-secondary" id="cancelReportBtn">{{ __('online-game.public_rooms.report_cancel') }}</button>
                                <button type="button" class="btn-primary gm-submit" id="confirmReportBtn"><x-menu.icon name="warning" aria-hidden="true" /> {{ __('online-game.public_rooms.report_submit') }}</button>
                            </div>
                        </div>
                    </div>
                @endif

                <audio id="backgroundMusic" src="{{ \App\Support\MediaAsset::url('tug-of-war/audio.mp3') }}" loop preload="none"></audio>
                <audio id="voiceRemoteAudio" autoplay playsinline></audio>
            </section>
            </div>
        </div>
    </main>

    <script nonce="{{ $cspNonce }}">
        (function () {
            function init() {
                var live = document.getElementById('gameA11yStatus');
                if (!live) return;
                var hostScoreEl = document.getElementById('hostScore');
                var guestScoreEl = document.getElementById('guestScore');
                var hostNameEl = document.getElementById('hostTeamName');
                var guestNameEl = document.getElementById('guestTeamName');
                var stateEl = document.getElementById('stateValue');
                var scoreTimer = null;
                var lastScoreMsg = '';
                var lastStateMsg = '';

                function readText(el) {
                    return el ? String(el.textContent || '').replace(/\s+/g, ' ').trim() : '';
                }

                function announceScore() {
                    scoreTimer = null;
                    var msg = readText(hostNameEl) + ': ' + readText(hostScoreEl)
                        + ', ' + readText(guestNameEl) + ': ' + readText(guestScoreEl);
                    if (msg !== lastScoreMsg) {
                        lastScoreMsg = msg;
                        live.textContent = msg;
                    }
                }

                function scheduleScore() {
                    if (scoreTimer) { clearTimeout(scoreTimer); }
                    scoreTimer = setTimeout(announceScore, 250);
                }

                function announceState() {
                    var msg = readText(stateEl);
                    if (msg && msg !== lastStateMsg) {
                        lastStateMsg = msg;
                        live.textContent = msg;
                    }
                }

                var scoreObserver = new MutationObserver(scheduleScore);
                [hostScoreEl, guestScoreEl].forEach(function (el) {
                    if (el) { scoreObserver.observe(el, { childList: true, characterData: true, subtree: true }); }
                });

                if (stateEl) {
                    new MutationObserver(announceState).observe(stateEl, { childList: true, characterData: true, subtree: true });
                }
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', init);
            } else {
                init();
            }
        })();
    </script>
@endsection
