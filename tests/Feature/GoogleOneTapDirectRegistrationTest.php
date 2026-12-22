<?php

use App\Models\LegalDocumentVersion;
use App\Models\LoginEvent;
use App\Models\Profile;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Auth\UserAuthService;
use App\Support\LegalDocuments;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    config()->set('edugames.google.one_tap_registration', true);
});

function fakeDirectOneTapToken(): void
{
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => 'one-tap-direct-1',
            'email' => 'one-tap-direct@example.com',
            'email_verified' => 'true',
            'name' => 'One Tap Newcomer',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);
}

function postDirectOneTap(Tests\TestCase $t): Illuminate\Testing\TestResponse
{
    fakeDirectOneTapToken();

    return $t->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ]);
}

function expectNoDirectOneTapAccount(): void
{
    expect(User::withTrashed()->count())->toBe(0)
        ->and(UserConsent::query()->count())->toBe(0)
        ->and(SocialAccount::query()->count())->toBe(0);
}

function directOneTapFailureReason(): ?string
{
    return LoginEvent::query()->where('auth_method', 'google_one_tap')->sole()->failure_reason;
}

it('creates the account and signs it in within the one tap request', function (): void {
    $sessionId = Str::random(40);
    keepBrowserSession($this, $sessionId);

    postDirectOneTap($this)
        ->assertOk()
        ->assertJsonStructure(['redirect']);

    expect(session()->getId())->not->toBe($sessionId);

    $user = User::query()->sole();
    $consents = UserConsent::query()->get();
    $versions = LegalDocuments::consentVersions();

    expect($user->registered_via)->toBe('google')
        ->and(Profile::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(Profile::query()->count())->toBe(1)
        ->and(SocialAccount::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(SocialAccount::query()->count())->toBe(1)
        ->and($versions)->not->toBeEmpty()
        ->and($consents)->toHaveCount(count($versions))
        ->and($consents->pluck('document')->sort()->values()->all())->toBe(collect($versions)->keys()->sort()->values()->all())
        ->and($consents->pluck('user_id')->unique()->all())->toBe([$user->getKey()])
        ->and($consents->pluck('consent_event_id')->unique())->toHaveCount(1)
        ->and($consents->pluck('accepted_via')->unique()->all())->toBe(['google_one_tap']);

    $this->assertAuthenticatedAs($user);
});

it('refuses an unknown identity without creating anything while the switch is off', function (): void {
    config()->set('edugames.google.one_tap_registration', false);

    postDirectOneTap($this)
        ->assertForbidden()
        ->assertJsonPath('code', 'registration_required')
        ->assertJsonPath('redirect', '/uz/register');

    $this->assertGuest();
    expectNoDirectOneTapAccount();
});

it('refuses the e-mail of a soft-deleted account without creating anything', function (): void {
    User::factory()->create([
        'email' => 'one-tap-direct@example.com',
        'username' => 'deleted_owner',
        'registered_via' => 'google',
    ])->delete();

    $counts = fn (): array => [
        User::withTrashed()->count(),
        Profile::query()->count(),
        SocialAccount::query()->count(),
        UserConsent::query()->count(),
    ];
    $before = $counts();

    postDirectOneTap($this)
        ->assertUnprocessable()
        ->assertJsonPath('errors.google.0.message', __('auth.messages.google_account_deleted'));

    $this->assertGuest();
    expect($counts())->toBe($before);
});

it('answers registration closed and audits it under that reason', function (): void {
    config()->set('edugames.security.registration_enabled', false);

    postDirectOneTap($this)
        ->assertForbidden()
        ->assertJsonPath('code', 'registration_closed')
        ->assertSessionHas('error', __('auth.messages.registration_closed'))
        ->assertSessionHas('google_one_tap_paused', true);

    $this->assertGuest();
    expectNoDirectOneTapAccount();

    expect(directOneTapFailureReason())->toBe('registration_closed');
});

it('answers registration unavailable while a legal document is unpublished', function (): void {
    LegalDocumentVersion::query()->where('document', 'privacy')->delete();

    postDirectOneTap($this)
        ->assertForbidden()
        ->assertJsonPath('code', 'registration_unavailable')
        ->assertJsonPath('message', __('auth.messages.registration_unavailable'))
        ->assertJsonPath('redirect', '/uz/register')
        ->assertSessionHas('error', __('auth.messages.registration_unavailable'))
        ->assertSessionHas('google_one_tap_paused', true);

    $this->assertGuest();
    expectNoDirectOneTapAccount();

    expect(directOneTapFailureReason())->toBe('legal_archive_unavailable');
});

it('answers an unexpected runtime fault with registration unavailable under its own reason', function (): void {
    $this->partialMock(UserAuthService::class, function ($mock): void {
        $mock->shouldReceive('findOrCreateGoogleUser')
            ->once()
            ->andThrow(new RuntimeException('unexpected'));
    });

    postDirectOneTap($this)
        ->assertForbidden()
        ->assertJsonPath('code', 'registration_unavailable')
        ->assertSessionHas('error', __('auth.messages.registration_unavailable'))
        ->assertSessionHas('google_one_tap_paused', true);

    $this->assertGuest();
    expectNoDirectOneTapAccount();

    expect(directOneTapFailureReason())->toBe('registration_failed');
});

it('refuses the same credential a second time and records no second account or consent act', function (): void {
    postDirectOneTap($this)->assertOk();

    auth()->guard('web')->logout();

    $this->postJson('/auth/google/one-tap', [
        'credential' => 'google-one-tap-id-token',
        'locale' => 'uz',
    ])->assertUnprocessable()
        ->assertJsonPath('errors.google.0.message', __('auth.messages.google_state_invalid'));

    $this->assertGuest();

    expect(User::withTrashed()->count())->toBe(1)
        ->and(UserConsent::query()->pluck('consent_event_id')->unique())->toHaveCount(1)
        ->and(LoginEvent::query()->where('auth_method', 'google_one_tap')->where('successful', false)->sole()->failure_reason)->toBe('google_nonce_invalid');
});

it('refuses a credential when the session holds no nonce and creates nothing', function (): void {
    fakeDirectOneTapToken();

    $this->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.google.0.message', __('auth.messages.google_state_invalid'));

    $this->assertGuest();
    expectNoDirectOneTapAccount();

    expect(directOneTapFailureReason())->toBe('google_nonce_invalid');
});

it('answers a duplicate insert race with the generic google failure', function (): void {
    $this->partialMock(UserAuthService::class, function ($mock): void {
        $mock->shouldReceive('findOrCreateGoogleUser')
            ->once()
            ->andThrow(new UniqueConstraintViolationException('sqlite', 'insert into users', [], new Exception('duplicate')));
    });

    $response = postDirectOneTap($this)
        ->assertUnprocessable()
        ->assertJsonPath('errors.google.0.message', __('auth.messages.google_failed'));

    expect($response->getContent())->not->toContain('registration_unavailable')
        ->and(directOneTapFailureReason())->toBe('registration_conflict');
});

it('pauses the prompt on the registration page a refusal lands on', function (): void {
    config()->set('edugames.google.one_tap_registration', false);

    postDirectOneTap($this)
        ->assertForbidden()
        ->assertSessionHas('error', __('auth.messages.google_registration_required'))
        ->assertSessionHas('google_one_tap_paused', true);

    $this->get('/uz/register')
        ->assertOk()
        ->assertSee('data-auto_prompt="false"', false);
});

it('refuses the request after the twentieth from one address within a minute', function (): void {
    $this->freezeTime();
    fakeDirectOneTapToken();

    $attempt = fn () => $this->postJson('/auth/google/one-tap', [
        'credential' => 'google-one-tap-id-token',
    ]);

    foreach (range(1, 20) as $ignored) {
        $attempt()->assertUnprocessable();
    }

    $attempt()->assertTooManyRequests();
});

it('stops creating accounts after sixty in an hour from one address and still signs existing ones in', function (): void {
    $this->freezeTime();
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => function ($request) {
            $identity = $request['id_token'];

            return Http::response([
                'iss' => 'https://accounts.google.com',
                'aud' => 'google-client-id.apps.googleusercontent.com',
                'sub' => $identity,
                'email' => $identity.'@example.com',
                'email_verified' => 'true',
                'name' => 'One Tap Newcomer',
                'nonce' => 'one-tap-nonce',
                'exp' => now()->addMinutes(5)->timestamp,
                'iat' => now()->subMinute()->timestamp,
            ], 200);
        },
    ]);

    $attempt = function (string $identity) {
        auth()->guard('web')->logout();

        return $this->withSession([
            'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
        ])->postJson('/auth/google/one-tap', ['credential' => $identity]);
    };

    foreach (range(1, 60) as $number) {
        $attempt('newcomer-'.$number)->assertOk();

        if ($number % 20 === 0) {
            $this->travel(61)->seconds();
        }
    }

    $attempt('newcomer-61')
        ->assertTooManyRequests()
        ->assertJsonMissingPath('redirect')
        ->assertSessionMissing('google_one_tap_paused');

    $this->assertGuest();

    expect(User::withTrashed()->count())->toBe(60)
        ->and(LoginEvent::query()->where('auth_method', 'google_one_tap')->where('successful', false)->sole()->failure_reason)->toBe('registration_throttled');

    $attempt('newcomer-1')->assertOk();

    $this->assertAuthenticatedAs(User::query()->where('email', 'newcomer-1@example.com')->sole());
});
