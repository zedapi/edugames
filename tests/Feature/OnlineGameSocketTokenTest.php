<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const SOCKET_TOKEN_SECRET = 'test-token-secret-xyz';

beforeEach(function (): void {
    config()->set('edugames.game_online.token_secret', SOCKET_TOKEN_SECRET);
});

/**
 * Decode + verify a realtime socket token, returning its claims. The token is
 * `base64url(payloadJson).hmacSha256(payloadPart)` — the exact contract the Node
 * game server enforces, so this guards the credential against silent drift.
 */
function decodeVerifiedSocketToken(string $token): array
{
    [$payloadPart, $signature] = array_pad(explode('.', $token, 2), 2, '');

    expect($payloadPart)->not->toBe('');
    expect(hash_equals(hash_hmac('sha256', $payloadPart, SOCKET_TOKEN_SECRET), $signature))->toBeTrue();

    $json = base64_decode(strtr($payloadPart, '-_', '+/'), true);
    $payload = json_decode((string) $json, true);

    expect($payload)->toBeArray();

    return $payload;
}

it('issues an unprivileged guest token to unauthenticated socket token requests', function (): void {
    $payload = decodeVerifiedSocketToken((string) $this->post('/api/game-online/token')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->json('token'));

    expect($payload['uid'])->toBe(0);
    expect($payload['role'])->toBe('guest');
    expect($payload['support_admin'])->toBeFalse();
});

it('issues a signed token whose claims match the authenticated user', function (): void {
    $user = User::factory()->create();

    $token = (string) $this->actingAs($user)
        ->post('/api/game-online/token')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->json('token');

    $payload = decodeVerifiedSocketToken($token);

    expect($payload['uid'])->toBe($user->getKey());
    expect($payload['role'])->toBe('user');
    // exp and iat are stamped from the same clock, so their delta is the exact TTL.
    expect($payload['exp'] - $payload['iat'])->toBe(300);
    expect($payload['aud'])->toBe('online-game');
    expect($payload['purpose'])->toBe('socket-auth');
    expect($payload)->toHaveKey('nonce');
    expect($payload['nonce'])->not->toBe('');
});

it('marks the token role as admin for admin users', function (): void {
    $admin = User::factory()->admin()->create();

    // Guard the premise: the factory admin state must actually grant admin access.
    expect($admin->hasAdminAccess())->toBeTrue();

    $token = (string) $this->actingAs($admin)
        ->post('/api/game-online/token')
        ->assertOk()
        ->json('token');

    expect(decodeVerifiedSocketToken($token)['role'])->toBe('admin');
});

it('writes a signed token into every new online page', function (string $path): void {
    config()->set('edugames.game_online.socket_url', 'https://realtime.test');
    $user = User::factory()->create();

    $html = $this->actingAs($user)->get($path)->assertOk()->getContent();

    expect(preg_match('/authToken: ("[^"]*")/', $html, $match))->toBe(1)
        ->and(decodeVerifiedSocketToken(json_decode($match[1], true))['uid'])->toBe($user->getKey());
})->with(['/uz/games/online/new', '/uz/games/online/627248', '/uz/games/online/invite/abcdef123456']);
