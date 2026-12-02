<?php

use App\Models\User;
use App\Support\GuestBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const QUIZ_TOKEN_SECRET = 'quiz-token-secret-111';
const GAME_TOKEN_SECRET = 'game-token-secret-222';

const QUIZ_BROWSER_HEADERS = [
    'User-Agent' => 'Pest Test Browser',
    'X-Requested-With' => 'XMLHttpRequest',
    'Accept' => 'application/json',
    'Origin' => 'http://localhost',
];

beforeEach(function (): void {
    config()->set('edugames.online_quiz.token_secret', QUIZ_TOKEN_SECRET);
    config()->set('edugames.game_online.token_secret', GAME_TOKEN_SECRET);
});

/**
 * Recompute the HMAC and constant-time compare it against the token's signature
 * part for a given secret. Returns whether the token is a valid credential for
 * that specific realtime service — the exact check each Node server performs.
 */
function quizTokenSignatureMatches(string $token, string $secret): bool
{
    [$payloadPart, $signature] = array_pad(explode('.', $token, 2), 2, '');

    if ($payloadPart === '' || $signature === '') {
        return false;
    }

    return hash_equals(hash_hmac('sha256', $payloadPart, $secret), (string) $signature);
}

/**
 * @return array<string, mixed>
 */
function quizTokenClaims(string $token): array
{
    [$payloadPart] = array_pad(explode('.', $token, 2), 2, '');
    $decoded = json_decode((string) base64_decode(strtr($payloadPart, '-_', '+/'), true), true);

    return is_array($decoded) ? $decoded : [];
}

it('issues only a guest-scoped token to unauthenticated visitors so guests can rotate before expiry', function (): void {
    foreach ([
        '/api/online-quiz/token' => QUIZ_TOKEN_SECRET,
        '/api/game-online/token' => GAME_TOKEN_SECRET,
    ] as $endpoint => $secret) {
        $token = (string) $this->post($endpoint)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->json('token');

        expect(quizTokenSignatureMatches($token, $secret))->toBeTrue();

        $claims = quizTokenClaims($token);
        expect($claims['uid'])->toBe(0);
        expect($claims['role'])->toBe('guest');
        expect($claims['uname'])->toBe('');
        expect($claims['support_admin'])->toBeFalse();
        expect($claims['gid'])->not->toBe('');
    }
});

it('issues a signed online-quiz token whose claims match the authenticated user', function (): void {
    $user = User::factory()->create();

    $token = (string) $this->actingAs($user)
        ->post('/api/online-quiz/token')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->json('token');

    expect(quizTokenSignatureMatches($token, QUIZ_TOKEN_SECRET))->toBeTrue();

    $claims = quizTokenClaims($token);
    expect($claims['uid'])->toBe($user->getKey());
    expect($claims['role'])->toBe('user');
    expect($claims['exp'] - $claims['iat'])->toBe(300);
    expect($claims['aud'])->toBe('online-quiz');
    expect($claims['purpose'])->toBe('socket-auth');
});

it('signs online-quiz and online-game tokens with isolated secrets so neither is valid on the other service', function (): void {
    $user = User::factory()->create();

    $quizToken = (string) $this->actingAs($user)
        ->post('/api/online-quiz/token')
        ->assertOk()
        ->json('token');

    $gameToken = (string) $this->actingAs($user)
        ->post('/api/game-online/token')
        ->assertOk()
        ->json('token');

    // Each credential must verify only against its own service secret. A quiz
    // token replayed at the game socket (or vice versa) must fail the HMAC check.
    expect(quizTokenSignatureMatches($quizToken, QUIZ_TOKEN_SECRET))->toBeTrue();
    expect(quizTokenSignatureMatches($quizToken, GAME_TOKEN_SECRET))->toBeFalse();

    expect(quizTokenSignatureMatches($gameToken, GAME_TOKEN_SECRET))->toBeTrue();
    expect(quizTokenSignatureMatches($gameToken, QUIZ_TOKEN_SECRET))->toBeFalse();
});

it('returns 503 without leaking a token when the online-quiz secret is unconfigured', function (): void {
    config()->set('edugames.online_quiz.token_secret', '');

    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->postJson('/api/online-quiz/token')
        ->assertStatus(503)
        ->assertJsonPath('ok', false);

    expect($response->json('token'))->toBeNull();
});

it('keeps the strict token ceiling for calls with no browser context and leaves the browser bucket intact', function (): void {
    $user = User::factory()->create();

    // No X-Requested-With: the call carries no browser context, so it is bounded by
    // the strict 60/min address bucket rather than the classroom-sized pair.
    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($user)->postJson('/api/online-quiz/token')->assertOk();
    }

    $this->actingAs($user)->postJson('/api/online-quiz/token')->assertStatus(429);

    $this->actingAs($user)
        ->withHeaders(QUIZ_BROWSER_HEADERS)
        ->postJson('/api/online-quiz/token')
        ->assertOk();
});

it('gives each browser-context guest on one shared address its own token allowance', function (): void {
    $this->withCredentials();

    $guestA = str_repeat('a', 48);
    $guestB = str_repeat('b', 48);

    for ($i = 0; $i < 120; $i++) {
        $this->withCookie(GuestBinding::COOKIE, $guestA)
            ->withHeaders(QUIZ_BROWSER_HEADERS)
            ->postJson('/api/online-quiz/token')
            ->assertOk();
    }

    $this->withCookie(GuestBinding::COOKIE, $guestA)
        ->withHeaders(QUIZ_BROWSER_HEADERS)
        ->postJson('/api/online-quiz/token')
        ->assertStatus(429);

    $this->withCookie(GuestBinding::COOKIE, $guestB)
        ->withHeaders(QUIZ_BROWSER_HEADERS)
        ->postJson('/api/online-quiz/token')
        ->assertOk();
});

it('bounds browser-context token issuance per address no matter how many bindings a client mints', function (): void {
    $this->withCredentials();

    $this->withHeaders(QUIZ_BROWSER_HEADERS)->postJson('/api/online-quiz/token')->assertOk();

    for ($i = 1; $i < 600; $i++) {
        $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', $i))
            ->withHeaders(QUIZ_BROWSER_HEADERS)
            ->postJson('/api/online-quiz/token')
            ->assertOk();
    }

    $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', 600))
        ->withHeaders(QUIZ_BROWSER_HEADERS)
        ->postJson('/api/online-quiz/token')
        ->assertStatus(429);
});

it('rates a token POST without an Origin header in the strict bucket', function (): void {
    $headerlessOrigin = [
        'User-Agent' => 'Pest Test Browser',
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'application/json',
    ];

    for ($i = 0; $i < 60; $i++) {
        $this->withHeaders($headerlessOrigin)->postJson('/api/online-quiz/token')->assertOk();
    }

    $this->withHeaders($headerlessOrigin)->postJson('/api/online-quiz/token')->assertStatus(429);

    $this->withHeaders(QUIZ_BROWSER_HEADERS)->postJson('/api/online-quiz/token')->assertOk();
});
