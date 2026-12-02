<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * O-88: the public-room lobby publishes the handle, never the account name. Two
 * writers resolve it and both read `username ?: name` —
 * `OnlineGameService::buildSocketToken():51`, whose `uname` claim becomes
 * `session.username` and then `room:create`'s default host name, and
 * `OnlineGameController::renderPage():133`, which prefills the create form.
 *
 * The owner ruled the `name` arm unreachable on the data (0 of 36 494 accounts
 * hold an empty `username`), so ARCH-02 owes a case rather than a change. These
 * cases are that record: they construct the account shape the arm needs, show
 * the schema permits it, and name which value each writer then publishes.
 *
 * The Node half is stated, not asserted: `room:create` takes
 * `session.username || "Foydalanuvchi"`, so a `uname` of `''` would publish the
 * placeholder and a `uname` carrying `name` publishes the account name.
 */
uses(RefreshDatabase::class);

const PUBLIC_HOST_NAME_TOKEN_SECRET = 'test-token-secret-public-host-name';

beforeEach(function (): void {
    config()->set('edugames.game_online.token_secret', PUBLIC_HOST_NAME_TOKEN_SECRET);
    config()->set('edugames.game_online.socket_url', 'https://realtime.test');
});

/** @return array<string, mixed> */
function publicHostNameTokenClaims(string $token): array
{
    [$payloadPart, $signature] = array_pad(explode('.', $token, 2), 2, '');

    expect($payloadPart)->not->toBe('');
    expect(hash_equals(
        hash_hmac('sha256', $payloadPart, PUBLIC_HOST_NAME_TOKEN_SECRET),
        $signature,
    ))->toBeTrue();

    $payload = json_decode(
        (string) base64_decode(strtr($payloadPart, '-_', '+/'), true),
        true,
    );

    expect($payload)->toBeArray();

    return $payload;
}

/** The value the create form is prefilled with, read off the page's own config blob. */
function publicHostNamePagePrefill(string $html): string
{
    $start = strpos($html, 'window.__GAME_ONLINE__');

    expect($start)->not->toBeFalse();
    expect(preg_match(
        '/\busername:\s*(".*?"|null)/s',
        substr($html, (int) $start),
        $match,
    ))->toBe(1);

    return (string) json_decode($match[1], true);
}

it('permits the empty-username account shape the unreachable arm needs', function (): void {
    // `users.username` is NOT NULL with a unique index, which refuses NULL but
    // not the empty string, so the arm is reachable in schema even though no
    // account in the database holds it.
    expect(Schema::hasColumn('users', 'username'))->toBeTrue();

    $host = User::factory()->create(['username' => '', 'name' => 'Nodira Karimova']);

    expect((string) $host->fresh()->username)->toBe('');
    expect((string) $host->fresh()->name)->toBe('Nodira Karimova');
});

it('publishes the account name from both writers when the handle is empty', function (): void {
    $host = User::factory()->create(['username' => '', 'name' => 'Nodira Karimova']);

    $claims = publicHostNameTokenClaims((string) $this->actingAs($host)
        ->post('/api/game-online/token')
        ->assertOk()
        ->json('token'));

    $prefill = publicHostNamePagePrefill((string) $this->actingAs($host)
        ->get('/uz/games/online')
        ->assertOk()
        ->getContent());

    // Both writers take the `name` arm together, which is what O-88 requires of
    // them: a fix to one that left the other reading `name` would show here as a
    // disagreement, not as a passing half.
    expect($claims['uname'])->toBe('Nodira Karimova');
    expect($prefill)->toBe('Nodira Karimova');
    expect($claims['uname'])->toBe($prefill);
});

it('publishes the handle from both writers for every account that exists today', function (): void {
    $host = User::factory()->create(['username' => 'nodira_k', 'name' => 'Nodira Karimova']);

    $claims = publicHostNameTokenClaims((string) $this->actingAs($host)
        ->post('/api/game-online/token')
        ->assertOk()
        ->json('token'));

    $prefill = publicHostNamePagePrefill((string) $this->actingAs($host)
        ->get('/uz/games/online')
        ->assertOk()
        ->getContent());

    expect($claims['uname'])->toBe('nodira_k');
    expect($prefill)->toBe('nodira_k');
    expect($claims['uname'])->not->toBe('Nodira Karimova');
});

it('publishes nothing for a visitor with no account', function (): void {
    $claims = publicHostNameTokenClaims((string) $this->post('/api/game-online/token')
        ->assertOk()
        ->json('token'));

    $prefill = publicHostNamePagePrefill((string) $this->get('/uz/games/online')
        ->assertOk()
        ->getContent());

    expect($claims['uid'])->toBe(0);
    expect($claims['uname'])->toBe('');
    expect($prefill)->toBe('');
});
