<?php

use App\Enums\MailSendResult;
use App\Models\User;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Games\GuestPlayExperiment;
use App\Services\Games\GuestRoundQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    config()->set('edugames.guest_round_quota.counting_enabled', true);
    config()->set('edugames.guest_round_quota.experiment.id', 'registration-attribution-test');
    config()->set('edugames.guest_round_quota.experiment.salt', 'registration-attribution-salt');
    config()->set('edugames.guest_round_quota.experiment.shares', ['soft' => 10000, 'hard' => 0]);
});

function registrationAttributionCounter(string $variant, string $counter = 'registrations'): string
{
    return 'registration-attribution-test|'.$variant.'|'.$counter;
}

function registrationAttributionPlay(string $binding, int $rounds): void
{
    $quota = app(GuestRoundQuota::class);
    $browser = guestQuotaBrowser($binding);

    foreach (range(1, $rounds) as $round) {
        $quota->enforce(null, $browser);
    }
}

function registrationAttributionGoogleCallback(Tests\TestCase $t, string $binding, string $subject): void
{
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.google.redirect_uri', 'https://edugames.test/auth/google/callback');
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => $subject,
            'email' => $subject.'@example.com',
            'email_verified' => true,
            'name' => 'Attribution Played',
        ]),
    ]);

    $t->withSession([
        'free_games.session_binding' => $binding,
        'auth.google_state' => 'registration-attribution-state',
    ])->get('/auth/google/callback?state=registration-attribution-state&code=google-code')
        ->assertRedirect();
}

it('attributes a verified email registration from the original guest session', function (): void {
    $sent = [];
    $binding = str_repeat('a', 48);
    registrationAttributionPlay($binding, 1);

    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->andReturnUsing(function (string $email, string $name, string $purpose, string $code) use (&$sent): MailSendResult {
            $sent[$email] = $code;

            return MailSendResult::Sent;
        });

    $this->withSession(['free_games.session_binding' => $binding])
        ->post('/uz/register', [
            'name' => 'Attribution Email',
            'username' => 'attribution_email',
            'email' => 'attribution-email@example.com',
            'password' => 'secret123',
            'password2' => 'secret123',
        ])
        ->assertRedirect('/uz/register/verify');

    Redis::spy();

    $this->post('/uz/register/verify', ['code' => $sent['attribution-email@example.com']])
        ->assertRedirect();

    $variant = app(GuestPlayExperiment::class)->variantFor(sha1($binding));

    Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant), 1)
        ->once();
});

it('attributes a new Google callback registration from the original guest session', function (): void {
    $binding = str_repeat('b', 48);
    registrationAttributionPlay($binding, 1);

    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.google.redirect_uri', 'https://edugames.test/auth/google/callback');
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'registration-attribution-google',
            'email' => 'attribution-google@example.com',
            'email_verified' => true,
            'name' => 'Attribution Google',
        ]),
    ]);

    Redis::spy();

    $this->withSession([
        'free_games.session_binding' => $binding,
        'auth.google_state' => 'registration-attribution-state',
    ])->get('/auth/google/callback?state=registration-attribution-state&code=google-code')
        ->assertRedirect();

    expect(User::query()->where('email', 'attribution-google@example.com')->exists())->toBeTrue();

    $variant = app(GuestPlayExperiment::class)->variantFor(sha1($binding));

    Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant), 1)
        ->once();
});

it('attributes a new Google one-tap registration from the original guest session', function (): void {
    $binding = str_repeat('c', 48);
    registrationAttributionPlay($binding, 1);
    config()->set('edugames.google.one_tap_registration', true);
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => 'registration-attribution-one-tap',
            'email' => 'attribution-one-tap@example.com',
            'email_verified' => 'true',
            'name' => 'Attribution One Tap',
            'nonce' => 'registration-attribution-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);

    $this->withSession([
        'free_games.session_binding' => $binding,
        'auth.google_one_tap_nonces' => [
            'registration-attribution-nonce' => now()->addMinutes(10)->timestamp,
        ],
    ])->postJson('/auth/google/one-tap', [
        'credential' => 'google-one-tap-id-token',
        'locale' => 'uz',
    ])->assertForbidden()
        ->assertJsonPath('redirect', '/uz/register/google-one-tap');

    preg_match(
        '/name="claim" value="([^"]+)"/',
        $this->get('/uz/register/google-one-tap')->getContent(),
        $match,
    );

    Redis::spy();

    $this->post('/uz/register/google-one-tap', ['claim' => $match[1] ?? 'none'])
        ->assertRedirect();

    $variant = app(GuestPlayExperiment::class)->variantFor(sha1($binding));

    Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant), 1)
        ->once();
});

it('attributes no registration to a browser that started no counted round today', function (): void {
    $binding = str_repeat('d', 48);

    Redis::spy();

    registrationAttributionGoogleCallback($this, $binding, 'attribution-idle');

    $variant = app(GuestPlayExperiment::class)->variantFor(sha1($binding));

    Redis::shouldNotHaveReceived('hIncrBy', ['guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant), 1]);
    Redis::shouldNotHaveReceived('hIncrBy', ['guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant, 'registrations_exposed'), 1]);
});

it('attributes a registration but not an exposed one to a browser that played inside its allowance', function (): void {
    config()->set('edugames.guest_round_quota.limit', 3);
    $binding = str_repeat('e', 48);
    registrationAttributionPlay($binding, 1);

    Redis::spy();

    registrationAttributionGoogleCallback($this, $binding, 'attribution-partial');

    $variant = app(GuestPlayExperiment::class)->variantFor(sha1($binding));

    Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant), 1)
        ->once();
    Redis::shouldNotHaveReceived('hIncrBy', ['guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant, 'registrations_exposed'), 1]);
});

it('attributes both counters once to a browser that used its whole allowance today', function (): void {
    config()->set('edugames.guest_round_quota.limit', 3);
    $binding = str_repeat('f', 48);
    registrationAttributionPlay($binding, 3);

    Redis::spy();

    registrationAttributionGoogleCallback($this, $binding, 'attribution-exhausted');

    $variant = app(GuestPlayExperiment::class)->variantFor(sha1($binding));

    Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant), 1)
        ->once();
    Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), registrationAttributionCounter($variant, 'registrations_exposed'), 1)
        ->once();
});
