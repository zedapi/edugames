<?php

use App\Services\Games\OnlineGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

const LIFECYCLE_SECRET = 'lifecycle-token-secret-abc';

beforeEach(function (): void {
    config()->set('edugames.game_online.token_secret', LIFECYCLE_SECRET);
    config()->set('edugames.legacy.csrf_key', '');
});

/**
 * A Request backed by a real, started session, so the service can read the
 * session id (`sid`) and mint/persist the guest identity (`gid`) exactly as it
 * does behind the HTTP token endpoint.
 */
function lifecycleRequest(): Request
{
    $request = Request::create('/api/game-online/token', 'POST');
    $session = app('session')->driver();
    $session->start();
    $request->setLaravelSession($session);

    return $request;
}

/**
 * @return array<string, mixed>
 */
function lifecycleClaims(string $token): array
{
    [$payloadPart] = array_pad(explode('.', $token, 2), 2, '');
    $decoded = json_decode((string) base64_decode(strtr($payloadPart, '-_', '+/'), true), true);

    return is_array($decoded) ? $decoded : [];
}

it('mints a guest token with no user identity and a guest role', function (): void {
    $token = app(OnlineGameService::class)->buildSocketToken(lifecycleRequest(), null);

    $claims = lifecycleClaims($token);

    expect($claims['uid'])->toBe(0);
    expect($claims['uname'])->toBe('');
    expect($claims['role'])->toBe('guest');
    // A guest is still bound to a stable per-session identity so the Node server
    // can distinguish visitors without a login.
    expect($claims['gid'])->not->toBe('');
});

it('floors the token TTL at 120 seconds even when a shorter lifetime is requested', function (): void {
    $token = app(OnlineGameService::class)->buildSocketToken(lifecycleRequest(), null, ttlSeconds: 10);

    $claims = lifecycleClaims($token);

    expect($claims['exp'] - $claims['iat'])->toBe(120);
});

it('stamps issued-at and expiry from the frozen clock', function (): void {
    $frozen = now()->setDateTime(2026, 7, 12, 9, 0, 0);
    $this->travelTo($frozen);

    $token = app(OnlineGameService::class)->buildSocketToken(lifecycleRequest(), null, ttlSeconds: 300);

    $claims = lifecycleClaims($token);

    expect($claims['iat'])->toBe($frozen->timestamp);
    expect($claims['exp'])->toBe($frozen->timestamp + 300);
});

it('binds the token to the caller session without publishing the session id', function (): void {
    $request = lifecycleRequest();
    $sessionId = $request->session()->getId();

    $token = app(OnlineGameService::class)->buildSocketToken($request, null);
    $claims = lifecycleClaims($token);

    expect($claims['sid'])->toBe(hash_hmac('sha256', $sessionId, LIFECYCLE_SECRET));
    expect(json_encode($claims))->not->toContain($sessionId);
});

it('gives two sessions two different token partitions', function (): void {
    $service = app(OnlineGameService::class);

    $first = lifecycleClaims($service->buildSocketToken(lifecycleRequest(), null));

    app('session')->driver()->regenerate();
    $second = lifecycleClaims($service->buildSocketToken(lifecycleRequest(), null));

    expect($first['sid'])->not->toBe($second['sid']);
});

it('gives every issued token a unique nonce to resist replay', function (): void {
    $service = app(OnlineGameService::class);
    $request = lifecycleRequest();

    $first = lifecycleClaims($service->buildSocketToken($request, null));
    $second = lifecycleClaims($service->buildSocketToken($request, null));

    expect($first['nonce'])->not->toBe('');
    expect($second['nonce'])->not->toBe('');
    expect($first['nonce'])->not->toBe($second['nonce']);
});

it('caps lifetime and binds tokens to the socket audience and purpose', function (): void {
    $claims = lifecycleClaims(app(OnlineGameService::class)->buildSocketToken(
        lifecycleRequest(),
        null,
        ttlSeconds: 3600,
    ));

    expect($claims['exp'] - $claims['iat'])->toBe(300)
        ->and($claims['aud'])->toBe('online-game')
        ->and($claims['purpose'])->toBe('socket-auth');
});

it('refuses to mint a token when no signing secret is configured', function (): void {
    config()->set('edugames.game_online.token_secret', '');
    config()->set('edugames.legacy.csrf_key', '');

    expect(fn () => app(OnlineGameService::class)->buildSocketToken(lifecycleRequest(), null))
        ->toThrow(RuntimeException::class);
});
