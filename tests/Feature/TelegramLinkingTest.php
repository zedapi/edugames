<?php

use App\Models\TelegramConnection;
use App\Models\TelegramLinkChallenge;
use App\Models\User;
use App\Services\Notifications\TelegramLinkService;
use App\Support\UserProfileData;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function telegramBrowserHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/profile',
    ];
}

beforeEach(function (): void {
    config()->set('edugames.notifications.telegram.enabled', true);
    config()->set('edugames.notifications.telegram.bot_token', '123456:test-token');
    config()->set('edugames.notifications.telegram.bot_username', 'EduGamesTestBot');
    config()->set('edugames.notifications.telegram.webhook_secret', str_repeat('s', 32));
});

it('stores Telegram link challenges hashed at rest and consumes them once', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);

    $challenge = $service->issue($user);
    parse_str((string) parse_url((string) $challenge['deep_link'], PHP_URL_QUERY), $query);
    $token = (string) ($query['start'] ?? '');

    expect($token)->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and(TelegramLinkChallenge::query()->where('token_hash', hash('sha256', $token))->exists())->toBeTrue()
        ->and(TelegramLinkChallenge::query()->where('token_hash', $token)->exists())->toBeFalse()
        ->and(TelegramLinkChallenge::query()->where('code_hash', hash('sha256', $challenge['manual_code']))->exists())->toBeTrue()
        ->and(TelegramLinkChallenge::query()->where('code_hash', $challenge['manual_code'])->exists())->toBeFalse();

    expect($service->consumeStartPayload($token, '9001', '9001', 'private'))->toBe(TelegramLinkService::RESULT_LINKED)
        ->and(TelegramConnection::query()->where('user_id', $user->getKey())->where('telegram_user_id', '9001')->exists())->toBeTrue()
        ->and($service->consumeStartPayload($token, '9002', '9002', 'private'))->toBe(TelegramLinkService::RESULT_INVALID)
        ->and(TelegramConnection::query()->count())->toBe(1);
});

it('answers a repeated link request as linked while its own connection is active', function (bool $manual): void {
    $user = User::factory()->create(['locale' => 'en']);
    $service = app(TelegramLinkService::class);
    $challenge = $service->issue($user);
    parse_str((string) parse_url((string) $challenge['deep_link'], PHP_URL_QUERY), $query);
    $consume = fn (string $identity): string => $manual
        ? $service->consumeManualCode($challenge['manual_code'], $identity, $identity, 'private')
        : $service->consumeStartPayload((string) $query['start'], $identity, $identity, 'private');

    expect($consume('9101'))->toBe('linked');
    $linkedAt = TelegramConnection::query()->sole()->linked_at;

    $this->travel(20)->minutes();

    expect($consume('9101'))->toBe('linked')
        ->and($consume('9102'))->toBe('invalid_or_expired')
        ->and(TelegramConnection::query()->sole()->linked_at->equalTo($linkedAt))->toBeTrue();

    $service->revokeByUser($user);

    expect($consume('9101'))->toBe('invalid_or_expired')
        ->and(TelegramConnection::query()->whereNull('revoked_at')->exists())->toBeFalse();
})->with(['deep link' => [false], 'typed code' => [true]]);

it('does not answer a used link as linked for a chat that belongs to another account', function (): void {
    $service = app(TelegramLinkService::class);
    $used = $service->issue(User::factory()->create());
    $service->consumeManualCode($used['manual_code'], '9201', '9201', 'private');
    $other = $service->issue(User::factory()->create());
    $service->consumeManualCode($other['manual_code'], '9202', '9202', 'private');

    expect($service->consumeManualCode($used['manual_code'], '9202', '9202', 'private'))->toBe('invalid_or_expired');
});

it('does not answer a used link as linked while the connection is disabled', function (): void {
    $service = app(TelegramLinkService::class);
    $code = $service->issue(User::factory()->create())['manual_code'];
    $service->consumeManualCode($code, '9401', '9401', 'private');
    TelegramConnection::query()->update(['disabled_at' => now()]);

    expect($service->consumeManualCode($code, '9401', '9401', 'private'))->toBe('invalid_or_expired');
});

it('consumes a fresh link even when the chat is already connected', function (): void {
    $user = User::factory()->create();
    $service = app(TelegramLinkService::class);
    $service->consumeManualCode($service->issue($user)['manual_code'], '9501', '9501', 'private');

    expect($service->consumeManualCode($service->issue($user)['manual_code'], '9501', '9501', 'private'))->toBe('linked')
        ->and(TelegramLinkChallenge::query()->whereNull('consumed_at')->count())->toBe(0);
});

it('neither spends nor restores the guessing budget on a repeated code', function (): void {
    $service = app(TelegramLinkService::class);
    $code = $service->issue(User::factory()->create())['manual_code'];
    $guess = fn (string $value): string => $service->consumeManualCode($value, '9301', '9301', 'private');

    expect($guess($code))->toBe('linked');

    foreach (range(1, 4) as $ignored) {
        expect($guess('BADKEYAA'))->toBe('invalid_or_expired')
            ->and($guess($code))->toBe('linked');
    }

    expect($guess('BADKEYAA'))->toBe('invalid_or_expired')
        ->and($guess('BADKEYAA'))->toBe('too_many_attempts');
});

it('rejects group chats and refuses Telegram identity takeover', function (): void {
    $owner = User::factory()->create();
    $attacker = User::factory()->create();
    $service = app(TelegramLinkService::class);

    $first = $service->issue($owner);
    parse_str((string) parse_url((string) $first['deep_link'], PHP_URL_QUERY), $firstQuery);

    expect($service->consumeStartPayload((string) $firstQuery['start'], '42', '-10042', 'group'))
        ->toBe(TelegramLinkService::RESULT_PRIVATE_CHAT_REQUIRED);

    expect($service->consumeStartPayload((string) $firstQuery['start'], '42', '42', 'private'))
        ->toBe(TelegramLinkService::RESULT_LINKED);

    $second = $service->issue($attacker);
    parse_str((string) parse_url((string) $second['deep_link'], PHP_URL_QUERY), $secondQuery);

    expect($service->consumeStartPayload((string) $secondQuery['start'], '42', '42', 'private'))
        ->toBe(TelegramLinkService::RESULT_TAKEOVER_REFUSED);
});

it('lets a Telegram identity link to a new user after the previous one unlinked', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $service = app(TelegramLinkService::class);

    $firstChallenge = $service->issue($first);
    parse_str((string) parse_url((string) $firstChallenge['deep_link'], PHP_URL_QUERY), $firstQuery);

    expect($service->consumeStartPayload((string) $firstQuery['start'], '55', '55', 'private'))
        ->toBe(TelegramLinkService::RESULT_LINKED);

    $service->revokeByUser($first);

    $secondChallenge = $service->issue($second);
    parse_str((string) parse_url((string) $secondChallenge['deep_link'], PHP_URL_QUERY), $secondQuery);

    expect($service->consumeStartPayload((string) $secondQuery['start'], '55', '55', 'private'))
        ->toBe(TelegramLinkService::RESULT_LINKED);

    // The revoked row survives for audit but no longer holds the identity.
    expect(TelegramConnection::query()->where('user_id', $first->getKey())->sole())
        ->active_identity->toBeNull()
        ->telegram_user_id->toBe('55')
        ->and(TelegramConnection::query()->where('user_id', $second->getKey())->sole()->active_identity)
        ->toBe('55:55');
});

it('reports Telegram as unconfigured when the bot configuration is incomplete', function (): void {
    config()->set('edugames.notifications.telegram.webhook_secret', '');

    $user = User::factory()->create();

    expect(app(TelegramLinkService::class)->isConfigured())->toBeFalse()
        ->and(UserProfileData::telegramData($user)['configured'])->toBeFalse();

    actingAsRecently($this, $user)
        ->withHeaders(telegramBrowserHeaders())
        ->postJson('/api/v1/me/telegram/challenge')
        ->assertNotFound();
});

it('revokes older pending challenges when a new Telegram challenge is issued', function (): void {
    $user = User::factory()->create();
    $service = app(TelegramLinkService::class);

    $old = $service->issue($user);
    $new = $service->issue($user);
    parse_str((string) parse_url((string) $old['deep_link'], PHP_URL_QUERY), $oldQuery);
    parse_str((string) parse_url((string) $new['deep_link'], PHP_URL_QUERY), $newQuery);

    expect($service->consumeStartPayload((string) $oldQuery['start'], '101', '101', 'private'))
        ->toBe(TelegramLinkService::RESULT_INVALID)
        ->and($service->consumeStartPayload((string) $newQuery['start'], '101', '101', 'private'))
        ->toBe(TelegramLinkService::RESULT_LINKED);
});

/**
 * Regression: the manual-code limiter used to check a per-challenge counter that
 * only ever advanced on success, so a wrong code — which hashes to no challenge
 * at all — counted for nothing and the control could never fire. The route's IP
 * throttle cannot substitute: every webhook arrives from Telegram's own servers,
 * so all guesses share one IP.
 */
it('locks out manual code guessing per Telegram identity', function (): void {
    $user = User::factory()->create();
    $service = app(TelegramLinkService::class);
    $max = (int) config('edugames.notifications.telegram.manual_code_max_attempts');

    $challenge = $service->issue($user);

    for ($i = 0; $i < $max; $i++) {
        expect($service->consumeManualCode('BADKEY'.chr(50 + $i).'Z', '2001', '2001', 'private'))
            ->toBe(TelegramLinkService::RESULT_INVALID);
    }

    // Budget spent: even the correct code is refused now.
    expect($service->consumeManualCode('BADKEY99', '2001', '2001', 'private'))
        ->toBe(TelegramLinkService::RESULT_TOO_MANY_ATTEMPTS)
        ->and($service->consumeManualCode($challenge['manual_code'], '2001', '2001', 'private'))
        ->toBe(TelegramLinkService::RESULT_TOO_MANY_ATTEMPTS);
});

it('scopes the manual code lockout to the guessing Telegram account', function (): void {
    $victim = User::factory()->create();
    $other = User::factory()->create();
    $service = app(TelegramLinkService::class);
    $max = (int) config('edugames.notifications.telegram.manual_code_max_attempts');

    $victimChallenge = $service->issue($victim);
    $otherChallenge = $service->issue($other);

    for ($i = 0; $i < $max; $i++) {
        $service->consumeManualCode('BADKEY'.chr(50 + $i).'Z', '3001', '3001', 'private');
    }

    expect($service->consumeManualCode($victimChallenge['manual_code'], '3001', '3001', 'private'))
        ->toBe(TelegramLinkService::RESULT_TOO_MANY_ATTEMPTS);

    // An unrelated Telegram account keeps its own budget.
    expect($service->consumeManualCode($otherChallenge['manual_code'], '3002', '3002', 'private'))
        ->toBe(TelegramLinkService::RESULT_LINKED);
});

it('clears the manual code budget once a code succeeds', function (): void {
    $user = User::factory()->create();
    $service = app(TelegramLinkService::class);
    $max = (int) config('edugames.notifications.telegram.manual_code_max_attempts');

    $first = $service->issue($user);

    for ($i = 0; $i < $max - 1; $i++) {
        $service->consumeManualCode('BADKEY'.chr(50 + $i).'Z', '4001', '4001', 'private');
    }

    expect($service->consumeManualCode($first['manual_code'], '4001', '4001', 'private'))
        ->toBe(TelegramLinkService::RESULT_LINKED);

    // The successful link reset the counter, so guesses are accepted again.
    expect($service->consumeManualCode('BADKEYAA', '4001', '4001', 'private'))
        ->toBe(TelegramLinkService::RESULT_INVALID);
});

it('does not throttle the deep-link token path', function (): void {
    $user = User::factory()->create();
    $service = app(TelegramLinkService::class);
    $max = (int) config('edugames.notifications.telegram.manual_code_max_attempts');

    for ($i = 0; $i < $max + 2; $i++) {
        expect($service->consumeStartPayload('bogus-token-'.$i, '5001', '5001', 'private'))
            ->toBe(TelegramLinkService::RESULT_INVALID);
    }

    $challenge = $service->issue($user);
    parse_str((string) parse_url((string) $challenge['deep_link'], PHP_URL_QUERY), $query);

    expect($service->consumeStartPayload((string) $query['start'], '5001', '5001', 'private'))
        ->toBe(TelegramLinkService::RESULT_LINKED);
});

it('blocks Telegram identity binding changes from a stale session', function (): void {
    $user = User::factory()->create(['password_changed_at' => now()->subMonth()]);
    TelegramConnection::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => '9001',
        'telegram_chat_id' => '9001',
        'active_identity' => '9001:9001',
        'locale' => 'uz',
        'categories' => ['billing'],
        'linked_at' => now(),
    ]);

    $stale = now()->timestamp - \App\Support\RecentAuthentication::windowSeconds() - 1;

    $this->actingAs($user)
        ->withSession([\App\Support\RecentAuthentication::SESSION_KEY => $stale])
        ->withHeaders(telegramBrowserHeaders())
        ->postJson('/api/v1/me/telegram/challenge')
        ->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required');

    $this->actingAs($user)
        ->withSession([\App\Support\RecentAuthentication::SESSION_KEY => $stale])
        ->withHeaders(telegramBrowserHeaders())
        ->deleteJson('/api/v1/me/telegram')
        ->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required');

    expect(TelegramConnection::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->exists())->toBeTrue();
    expect(TelegramLinkChallenge::query()->count())->toBe(0);
});

it('allows Telegram identity binding changes from a recently authenticated session', function (): void {
    $user = User::factory()->create();

    actingAsRecently($this, $user)
        ->withHeaders(telegramBrowserHeaders())
        ->postJson('/api/v1/me/telegram/challenge')
        ->assertOk()
        ->assertJsonPath('code', 'telegram_challenge_created');

    expect(TelegramLinkChallenge::query()->count())->toBe(1);
});

it('refreshes the recent-auth window through password confirmation', function (): void {
    $user = User::factory()->create(['password_changed_at' => now()->subMonth()]);
    $stale = now()->timestamp - \App\Support\RecentAuthentication::windowSeconds() - 1;

    $this->actingAs($user)
        ->withSession([\App\Support\RecentAuthentication::SESSION_KEY => $stale])
        ->get('/uz/confirm-password')
        ->assertOk();

    $this->actingAs($user)
        ->withSession([\App\Support\RecentAuthentication::SESSION_KEY => $stale])
        ->post('/uz/confirm-password', ['password' => 'wrong-password'])
        ->assertSessionHasErrors('password');

    $this->actingAs($user)
        ->withSession([\App\Support\RecentAuthentication::SESSION_KEY => $stale])
        ->post('/uz/confirm-password', ['password' => 'password'])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('recent_auth_confirmed', true);

    expect(session(\App\Support\RecentAuthentication::SESSION_KEY))
        ->toBeGreaterThan($stale);
});

it('tells password-less Google accounts to sign in again instead of offering a password challenge', function (): void {
    $user = User::factory()->create(['password_changed_at' => null]);
    $stale = now()->timestamp - \App\Support\RecentAuthentication::windowSeconds() - 1;

    $this->actingAs($user)
        ->withSession([\App\Support\RecentAuthentication::SESSION_KEY => $stale])
        ->withHeaders(telegramBrowserHeaders())
        ->postJson('/api/v1/me/telegram/challenge')
        ->assertStatus(403)
        ->assertJsonPath('code', 'recent_auth_required')
        ->assertJsonPath('data.password_confirmation_available', false)
        ->assertJsonPath('data.confirm_url', null);
});
