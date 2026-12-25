<?php

use App\Jobs\ProcessTelegramUpdateJob;
use App\Models\TelegramConnection;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Notifications\TelegramBotApiClient;
use App\Services\Notifications\TelegramLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', 'EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 32));
    config()->set('app.locale', 'en');
    $GLOBALS['telegramFakeStatus'] = 200;
    Http::fake(['api.telegram.org/*' => fn () => Http::response(
        ['ok' => $GLOBALS['telegramFakeStatus'] === 200, 'result' => true],
        $GLOBALS['telegramFakeStatus'],
    )]);
});

function botUpdate(string $updateId, string $text, string $chatId = '501', ?string $languageCode = null): void
{
    TelegramUpdate::query()->create([
        'update_id' => $updateId,
        'state' => TelegramUpdate::STATE_QUEUED,
        'payload' => null,
        'queued_at' => now(),
        'dispatch_attempts' => 1,
    ]);

    $from = ['id' => $chatId];

    if ($languageCode !== null) {
        $from['language_code'] = $languageCode;
    }

    (new ProcessTelegramUpdateJob($updateId, [
        'message' => [
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => $from,
            'text' => $text,
        ],
    ]))->handle(app(TelegramLinkService::class), app(TelegramBotApiClient::class));
}

function botReplies(): array
{
    $sent = [];

    foreach (Http::recorded() as [$request]) {
        if (str_ends_with($request->url(), '/sendMessage')) {
            $sent[] = (string) ($request->data()['text'] ?? '');
        }
    }

    return $sent;
}

function botResult(string $updateId): string
{
    return (string) TelegramUpdate::query()->where('update_id', $updateId)->sole()->result_code;
}

it('answers a bare /start with the welcome message instead of an invalid-code refusal', function (): void {
    botUpdate('7001', '/start');

    expect(botResult('7001'))->toBe('welcome')
        ->and(botReplies())->toHaveCount(1)
        ->and(botReplies()[0])->toContain(__('telegram.bot.welcome', [], 'en'))
        ->and(botReplies()[0])->toContain(__('telegram.bot.status_unlinked', [], 'en'))
        ->and(botReplies()[0])->toContain('/status — '.__('telegram.commands.status', [], 'en'))
        ->and(botReplies()[0])->not->toContain(__('telegram.bot.invalid_or_expired', [], 'en'));
});

it('still links a pasted code after five chat messages that cannot be codes', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $code = app(TelegramLinkService::class)->issue($user)['manual_code'];

    foreach (['salom', 'how do i connect?', 'where is the code', 'hello there', 'help me please'] as $index => $text) {
        botUpdate('7100'.$index, $text, '502');
    }

    botUpdate('7110', $code, '502');

    expect(botResult('7110'))->toBe(TelegramLinkService::RESULT_LINKED)
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();
});

it('still links a pasted code after five taps of Start, which needs both guards together', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $code = app(TelegramLinkService::class)->issue($user)['manual_code'];

    foreach (range(0, 4) as $index) {
        botUpdate('7120'.$index, '/start', '509');
    }

    botUpdate('7130', $code, '509');

    expect(botResult('7130'))->toBe(TelegramLinkService::RESULT_LINKED)
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();
});

it('spends the guessing budget only on strings shaped like a code', function (): void {
    $limiterKey = 'telegram:manual-code:'.sha1('503');

    foreach (['thank you', 'good luck', 'Salom bot', 'password', 'ABCD0123', 'ha', 'please connect me now'] as $index => $text) {
        botUpdate('720'.$index, $text, '503');

        expect(botResult('720'.$index))->toBe(TelegramLinkService::RESULT_NOT_A_CODE);
    }

    botUpdate('7215', '/help', '503');

    expect(RateLimiter::attempts($limiterKey))->toBe(0)
        ->and(botResult('7215'))->toBe('help')
        ->and(botReplies()[7])->toContain(__('telegram.bot.help', [], 'en'));

    botUpdate('7216', 'ABCDEFGH', '503');

    expect(RateLimiter::attempts($limiterKey))->toBe(1)
        ->and(botResult('7216'))->toBe(TelegramLinkService::RESULT_INVALID);
});

it('answers a linked Russian account in Russian and an unlinked chat in the language Telegram reports', function (): void {
    $user = User::factory()->create(['locale' => 'ru', 'name' => 'Nodira']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '504', '504', 'private');

    botUpdate('7301', '/status', '504');

    expect(botReplies()[0])->toBe(__('telegram.bot.status_linked', ['account' => 'Nodira'], 'ru'));

    botUpdate('7302', '/status', '505', 'de-DE');

    expect(botReplies()[1])->toBe(__('telegram.bot.status_unlinked', [], 'de'));

    botUpdate('7303', '/start', '504');

    expect(botReplies()[2])->toContain(__('telegram.bot.status_linked', ['account' => 'Nodira'], 'ru'))
        ->and(botReplies()[2])->not->toContain(__('telegram.bot.status_unlinked', [], 'ru'));
});

it('never names an email, a user id or a link token in a reply', function (): void {
    $user = User::factory()->create(['locale' => 'en', 'name' => 'Dilshod', 'email' => 'teacher@example.test']);
    $service = app(TelegramLinkService::class);
    $challenge = $service->issue($user);
    parse_str((string) parse_url((string) $challenge['deep_link'], PHP_URL_QUERY), $query);
    $token = (string) $query['start'];
    $service->consumeStartPayload($token, '506', '506', 'private');

    botUpdate('7401', '/status', '506');
    botUpdate('7402', '/help', '506');
    botUpdate('7403', '/start', '506');

    foreach (botReplies() as $reply) {
        expect($reply)->not->toContain('teacher@example.test')
            ->and($reply)->not->toContain($token)
            ->and($reply)->not->toContain($challenge['manual_code'])
            ->and($reply)->not->toContain((string) $user->getKey());
    }
});

it('disconnects only when /stop is confirmed', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '507', '507', 'private');

    botUpdate('7501', '/stop', '507');

    expect(botResult('7501'))->toBe('stop_confirm_requested')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();

    botUpdate('7502', '/stop', '507');

    expect(botResult('7502'))->toBe('unlinked')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeFalse();
});

it('carries the reported language through the webhook payload the job reads', function (): void {
    Queue::fake();

    $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => str_repeat('s', 32)])
        ->postJson('/webhooks/telegram', [
            'update_id' => 7600,
            'message' => [
                'chat' => ['id' => 508, 'type' => 'private'],
                'from' => ['id' => 508, 'language_code' => 'ru-RU', 'username' => 'someone'],
                'text' => '/help',
            ],
        ])->assertOk();

    $stored = TelegramUpdate::query()->where('update_id', '7600')->sole()->payload;

    expect($stored['message']['from']['language_code'])->toBe('ru-RU')
        ->and($stored['message']['from'])->not->toHaveKey('username');
});

it('publishes a command list, a description and a short description for every locale', function (): void {
    $this->artisan('telegram:publish-profile')->assertSuccessful();

    $calls = [];

    foreach (Http::recorded() as [$request]) {
        $endpoint = (string) parse_url($request->url(), PHP_URL_PATH);
        $calls[] = [basename($endpoint), (string) ($request->data()['language_code'] ?? '(default)')];
    }

    expect($calls)->toContain(['setMyCommands', '(default)'])
        ->and($calls)->toContain(['setMyCommands', 'uz'])
        ->and($calls)->toContain(['setMyDescription', 'ru'])
        ->and($calls)->toContain(['setMyShortDescription', 'es'])
        ->and($calls)->toContain(['setMyCommands', 'de'])
        ->and($calls)->toContain(['setMyCommands', 'en']);
});

it('answers the same way when a command carries the bot name or odd casing', function (): void {
    botUpdate('7701', '/start@EduGamesTestBot', '510');
    botUpdate('7702', '/START', '510');
    botUpdate('7703', '/Help@EduGamesTestBot', '510');

    expect(botResult('7701'))->toBe('welcome')
        ->and(botResult('7702'))->toBe('welcome')
        ->and(botResult('7703'))->toBe('help')
        ->and(RateLimiter::attempts('telegram:manual-code:'.sha1('510')))->toBe(0);
});

it('tells a chat that was never linked that there is nothing to disconnect', function (): void {
    botUpdate('7801', '/stop', '511');

    expect(botResult('7801'))->toBe('stop_not_linked')
        ->and(botReplies()[0])->toBe(__('telegram.bot.status_unlinked', [], 'en'));
});

it('does not arm the confirmation when its reply never reached the user', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '512', '512', 'private');

    $GLOBALS['telegramFakeStatus'] = 500;
    botUpdate('7901', '/stop', '512');
    $GLOBALS['telegramFakeStatus'] = 200;

    expect(botResult('7901'))->toBe('stop_confirm_requested');

    botUpdate('7902', '/stop', '512');

    expect(botResult('7902'))->toBe('stop_confirm_requested')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();

    botUpdate('7903', '/stop', '512');

    expect(botResult('7903'))->toBe('unlinked')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeFalse();
});

it('reports a disabled connection as not connected', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '513', '513', 'private');
    TelegramConnection::query()->where('user_id', $user->getKey())->update(['disabled_at' => now()]);

    botUpdate('7950', '/status', '513');
    botUpdate('7951', '/stop', '513');

    expect(botReplies()[0])->toBe(__('telegram.bot.status_unlinked', [], 'en'))
        ->and(botResult('7951'))->toBe('stop_not_linked');
});

it('does not treat its own retry as the user confirming /stop', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '514', '514', 'private');

    botUpdate('7960', '/stop', '514');

    TelegramUpdate::query()->where('update_id', '7960')->update([
        'state' => TelegramUpdate::STATE_QUEUED,
        'processed_at' => null,
    ]);

    (new ProcessTelegramUpdateJob('7960', [
        'message' => [
            'chat' => ['id' => '514', 'type' => 'private'],
            'from' => ['id' => '514'],
            'text' => '/stop',
        ],
    ]))->handle(app(TelegramLinkService::class), app(TelegramBotApiClient::class));

    expect(botResult('7960'))->toBe('stop_confirm_requested')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();

    botUpdate('7961', '/stop', '514');

    expect(botResult('7961'))->toBe('unlinked')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeFalse();
});

it('keeps answering a command that carries trailing words', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '515', '515', 'private');

    botUpdate('7970', '/help me please', '515');
    botUpdate('7971', '/stop now', '515');

    expect(botResult('7970'))->toBe('help')
        ->and(botResult('7971'))->toBe('stop_confirm_requested');
});

it('does not accept an edited message as the confirmation of /stop', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '516', '516', 'private');

    botUpdate('7980', '/stop', '516');

    TelegramUpdate::query()->create([
        'update_id' => '7981',
        'state' => TelegramUpdate::STATE_QUEUED,
        'queued_at' => now(),
        'dispatch_attempts' => 1,
    ]);

    (new ProcessTelegramUpdateJob('7981', [
        'edited' => true,
        'message' => [
            'chat' => ['id' => '516', 'type' => 'private'],
            'from' => ['id' => '516'],
            'text' => '/stop now',
        ],
    ]))->handle(app(TelegramLinkService::class), app(TelegramBotApiClient::class));

    expect(botResult('7981'))->toBe('stop_confirm_requested')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();
});

it('does not let a confirmation armed before a re-link revoke the new binding', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $first);
    $service->consumeStartPayload((string) $first['start'], '517', '517', 'private');

    botUpdate('7990', '/stop', '517');

    TelegramConnection::query()
        ->where('user_id', $user->getKey())
        ->update(['revoked_at' => now(), 'active_identity' => null]);

    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $second);
    $service->consumeStartPayload((string) $second['start'], '517', '517', 'private');

    botUpdate('7991', '/stop', '517');

    expect(botResult('7991'))->toBe('stop_confirm_requested')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();
});

it('reports a partly published profile as a failure', function (): void {
    $GLOBALS['telegramFakeStatus'] = 500;

    $this->artisan('telegram:publish-profile')->assertFailed();

    $GLOBALS['telegramFakeStatus'] = 200;
});

it('answers a successful link in the locale of the account that was just linked', function (): void {
    $user = User::factory()->create(['locale' => 'ru']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);

    botUpdate('8101', '/start '.$query['start'], '601', 'en');

    expect(botResult('8101'))->toBe(TelegramLinkService::RESULT_LINKED)
        ->and(botReplies()[0])->toBe(__('telegram.bot.linked', [], 'ru'));
});

it('tells the chat it is linked when only the reply had failed', function (string $field): void {
    $user = User::factory()->create(['locale' => 'en']);
    $challenge = app(TelegramLinkService::class)->issue($user);
    parse_str((string) parse_url((string) $challenge['deep_link'], PHP_URL_QUERY), $query);
    $text = $field === 'code' ? $challenge['manual_code'] : '/start '.$query['start'];

    $failing = Mockery::mock(TelegramBotApiClient::class);
    $failing->shouldReceive('sendMessage')->once()->andThrow(new RuntimeException('telegram_bot_api_request_failed'));
    TelegramUpdate::query()->create(['update_id' => '7901', 'state' => TelegramUpdate::STATE_QUEUED, 'queued_at' => now(), 'dispatch_attempts' => 1]);
    $job = new ProcessTelegramUpdateJob('7901', ['message' => [
        'chat' => ['id' => '590', 'type' => 'private'],
        'from' => ['id' => '590'],
        'text' => $text,
    ]]);

    expect(fn () => $job->handle(app(TelegramLinkService::class), $failing))->toThrow(RuntimeException::class);

    $job->handle(app(TelegramLinkService::class), app(TelegramBotApiClient::class));

    expect(botResult('7901'))->toBe('linked')
        ->and(botReplies())->toBe(['Your Telegram account is now connected to EduGames.uz.']);
})->with(['code', 'link']);

it('answers a manual code in the locale of the account that was just linked', function (): void {
    $user = User::factory()->create(['locale' => 'de']);
    $code = app(TelegramLinkService::class)->issue($user)['manual_code'];

    botUpdate('8102', $code, '602', 'en');

    expect(botResult('8102'))->toBe(TelegramLinkService::RESULT_LINKED)
        ->and(botReplies()[0])->toBe(__('telegram.bot.linked', [], 'de'));
});

it('cannot answer a confirmation armed against a binding that was replaced in the same second', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $first);
    $service->consumeStartPayload((string) $first['start'], '603', '603', 'private');

    botUpdate('8110', '/stop', '603');

    expect(TelegramConnection::query()->where('user_id', $user->getKey())->value('stop_confirm_update_id'))->toBe('8110');

    TelegramConnection::query()->where('user_id', $user->getKey())->update(['revoked_at' => now(), 'active_identity' => null]);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $second);
    $service->consumeStartPayload((string) $second['start'], '603', '603', 'private');

    expect(TelegramConnection::query()->where('user_id', $user->getKey())->value('stop_confirm_update_id'))->toBeNull();

    botUpdate('8111', '/stop', '603');

    expect(botResult('8111'))->toBe('stop_confirm_requested')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();
});

it('refuses a command shape that cannot be a code without spending an attempt', function (): void {
    $service = app(TelegramLinkService::class);

    expect($service->isPlausibleManualCode('/start'))->toBeFalse()
        ->and($service->consumeManualCode('/start', '604', '604', 'private'))->toBe(TelegramLinkService::RESULT_NOT_A_CODE)
        ->and(RateLimiter::attempts('telegram:manual-code:'.sha1('604')))->toBe(0);
});

it('marks an edited message as edited when it enters through the webhook', function (): void {
    Queue::fake();

    $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => str_repeat('s', 32)])
        ->postJson('/webhooks/telegram', [
            'update_id' => 8200,
            'edited_message' => [
                'chat' => ['id' => 605, 'type' => 'private'],
                'from' => ['id' => 605],
                'text' => '/stop',
            ],
        ])->assertOk();

    $stored = TelegramUpdate::query()->where('update_id', '8200')->sole()->payload;

    expect(data_get($stored, 'edited'))->toBeTrue()
        ->and(data_get($stored, 'message.text'))->toBe('/stop');
});

it('publishes the same copy to Telegram that the locale files hold', function (): void {
    $this->artisan('telegram:publish-profile')->assertSuccessful();

    $sent = [];

    foreach (Http::recorded() as [$request]) {
        $endpoint = basename((string) parse_url($request->url(), PHP_URL_PATH));
        $sent[$endpoint.'|'.($request->data()['language_code'] ?? '(default)')] = $request->data();
    }

    expect($sent)->toHaveCount(18);

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        expect($sent['setMyDescription|'.$locale]['description'])->toBe(__('telegram.profile.description', [], $locale))
            ->and($sent['setMyShortDescription|'.$locale]['short_description'])->toBe(__('telegram.profile.short_description', [], $locale))
            ->and($sent['setMyCommands|'.$locale]['commands'])->toHaveCount(4)
            ->and($sent['setMyCommands|'.$locale]['commands'][0]['description'])->toBe(__('telegram.commands.start', [], $locale));
    }
});

it('asks again when the armed question has expired', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '606', '606', 'private');

    botUpdate('8300', '/stop', '606');

    $this->travel((int) config('edugames.notifications.telegram.stop_confirm_ttl_seconds') + 60)->seconds();

    botUpdate('8301', '/stop', '606');

    expect(botResult('8301'))->toBe('stop_confirm_requested')
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();

    $this->travelBack();
});

it('clears an armed question when the account disconnects from its profile', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '607', '607', 'private');

    botUpdate('8310', '/stop', '607');
    $service->revokeByUser($user);

    expect(TelegramConnection::query()->where('user_id', $user->getKey())->value('stop_confirm_update_id'))->toBeNull();
});

it('does not arm a question against a binding that changed while the user was being asked', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '608', '608', 'private');

    $connection = $service->activeConnectionForIdentity('608', '608');

    TelegramConnection::query()->whereKey($connection->getKey())->update(['linked_at' => now()->addMinute()]);

    expect($service->armStopConfirmation($connection, '8400', 300))->toBeFalse()
        ->and(TelegramConnection::query()->whereKey($connection->getKey())->value('stop_confirm_update_id'))->toBeNull();
});

it('lets only one of two racing confirmations revoke', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '609', '609', 'private');

    $connection = $service->activeConnectionForIdentity('609', '609');
    $service->armStopConfirmation($connection, '8500', 300);
    $connection = $service->activeConnectionForIdentity('609', '609');

    expect($service->revokeConfirmedStop($connection, '8499'))->toBeFalse()
        ->and(TelegramConnection::query()->whereKey($connection->getKey())->whereNull('revoked_at')->exists())->toBeTrue()
        ->and($service->revokeConfirmedStop($connection, '8500'))->toBeTrue()
        ->and($service->revokeConfirmedStop($connection, '8500'))->toBeFalse();
});

it('clears an armed question when the chat itself revokes', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    parse_str((string) parse_url((string) $service->issue($user)['deep_link'], PHP_URL_QUERY), $query);
    $service->consumeStartPayload((string) $query['start'], '610', '610', 'private');

    $connection = $service->activeConnectionForIdentity('610', '610');
    $service->armStopConfirmation($connection, '8600', 300);
    $service->revokeByTelegramIdentity('610', '610');

    expect(TelegramConnection::query()->whereKey($connection->getKey())->value('stop_confirm_update_id'))->toBeNull();
});
