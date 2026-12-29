@php
    $locale = app()->getLocale();
    $entryUrl = route('games.online', ['locale' => $locale]);
    $createUrl = route('games.online.create', ['locale' => $locale]);
    $returnPath = match ($screen) {
        'create' => route('games.online.create', ['locale' => $locale], false),
        'room' => route('games.online.room', ['locale' => $locale, 'code' => $roomCode], false),
        default => route('games.online', ['locale' => $locale], false),
    };
    $loginUrl = $screen === 'watch'
        ? route('login', ['locale' => $locale])
        : route('games.guest-gate.login', ['locale' => $locale, 'path' => $returnPath]);
    $group = static function (string $key): array {
        $lines = \Illuminate\Support\Facades\Lang::get('online-game.'.$key);

        return is_array($lines) ? $lines : [];
    };
    $publicRoomsEnabled = (bool) config('edugames.game_online.public_rooms_enabled', false);
    $messages = [
        'screens' => $group('screens'),
        'errors' => $group('errors'),
        'reasons' => $group('reasons'),
        'closed' => $group('closed'),
    ];
    $flagMap = ['uz' => 'uz', 'ru' => 'ru', 'en' => 'gb', 'de' => 'de', 'es' => 'es', 'fr' => 'fr', 'ar' => 'sa', 'zh' => 'cn', 'pt' => 'pt'];
    $localeOptions = collect(config('localization.enabled', []))
        ->map(fn (array $language, string $code): array => [
            'code' => $code,
            'label' => $language['native'] ?? strtoupper($code),
            'flag' => $flagMap[$code] ?? $code,
            'url' => \App\Support\Localization::currentUrlFor($code),
        ])
        ->values()
        ->all();
    $musicTracks = [
        ['id' => 'classic', 'label' => __('online-game.music.track_classic'), 'src' => \App\Support\MediaAsset::url('tug-of-war/audio.mp3')],
        ['id' => 'dynamic', 'label' => __('online-game.music.track_dynamic'), 'src' => \App\Support\MediaAsset::url('tug-of-war/audio-1.mp3')],
    ];
    $bootTokenRefreshUrl = route('games.online.token', ['locale' => $locale]);
    $bootTranslationsUrlTemplate = route('games.online.translations', ['locale' => '__LOCALE__']);
    $bootCsrfToken = csrf_token();
    $bootPublicRooms = $group('public_rooms');
    $bootSetVisibilityUrl = route('games.tug-of-war.hub', ['locale' => $locale, 'tab' => 'me']);
    $bootRoomUrlTemplate = str_replace('000000', '__CODE__', route('games.online.room', ['locale' => $locale, 'code' => '000000']));
    $bootInviteUrlTemplate = str_replace('__token__', '__TOKEN__', route('games.online.invite', ['locale' => $locale, 'token' => '__token__']));
    $bootWatchPageUrl = route('games.online.watch', ['locale' => $locale]);
    $bootBadWordsUrl = route('games.free.bad-words', ['locale' => $locale]);
    $bootSoundBaseUrl = asset('assets/game-online/sound');
    $bootTranslations = $group('js');
@endphp

<script nonce="{{ $cspNonce }}">
    window.__GAME_ONLINE__ = {
        screen: @json($screen, \App\Support\Json::SCRIPT),
        roomCode: @json($roomCode, \App\Support\Json::SCRIPT),
        inviteToken: @json($inviteToken, \App\Support\Json::SCRIPT),
        watchToken: @json($watchToken, \App\Support\Json::SCRIPT),
        authToken: @json($wsAuthToken, \App\Support\Json::SCRIPT),
        socketUrl: @json($wsSocketUrl, \App\Support\Json::SCRIPT),
        socketPath: @json($wsSocketPath, \App\Support\Json::SCRIPT),
        bootError: @json($bootError, \App\Support\Json::SCRIPT),
        tokenRefreshUrl: @json($bootTokenRefreshUrl, \App\Support\Json::SCRIPT),
        translationsUrlTemplate: @json($bootTranslationsUrlTemplate, \App\Support\Json::SCRIPT),
        csrfToken: @json($bootCsrfToken, \App\Support\Json::SCRIPT),
        isAuthenticated: @json($isAuthenticated),
        chosenName: @json($chosenName, \App\Support\Json::SCRIPT),
        loginUrl: @json($loginUrl, \App\Support\Json::SCRIPT),
        publicRoomsEnabled: @json($publicRoomsEnabled),
@if ($publicRoomsEnabled)
        publicRooms: @json($bootPublicRooms, \App\Support\Json::SCRIPT),
        setVisibilityUrl: @json($bootSetVisibilityUrl, \App\Support\Json::SCRIPT),
@endif
        entryUrl: @json($entryUrl, \App\Support\Json::SCRIPT),
        createUrl: @json($createUrl, \App\Support\Json::SCRIPT),
        roomUrlTemplate: @json($bootRoomUrlTemplate, \App\Support\Json::SCRIPT),
        inviteUrlTemplate: @json($bootInviteUrlTemplate, \App\Support\Json::SCRIPT),
        mainUrl: @json($entryUrl, \App\Support\Json::SCRIPT),
        backUrl: @json($entryUrl, \App\Support\Json::SCRIPT),
        watchPageUrl: @json($bootWatchPageUrl, \App\Support\Json::SCRIPT),
        badWordsUrl: @json($bootBadWordsUrl, \App\Support\Json::SCRIPT),
        soundBaseUrl: @json($bootSoundBaseUrl, \App\Support\Json::SCRIPT),
        musicTracks: @json($musicTracks, \App\Support\Json::SCRIPT),
        localeOptions: @json($localeOptions, \App\Support\Json::SCRIPT),
        currentLocale: @json($locale, \App\Support\Json::SCRIPT),
        translations: @json($bootTranslations, \App\Support\Json::SCRIPT),
        messages: @json($messages, \App\Support\Json::SCRIPT),
    };
</script>
