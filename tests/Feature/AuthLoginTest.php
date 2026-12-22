<?php

use App\Enums\MailSendResult;
use App\Models\LoginEvent;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\AuthRateLimiterService;
use App\Services\Auth\RememberCookieLifetime;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

it('does not issue a remember cookie for a regular login when remember me is not selected', function () {
    $user = User::factory()->create([
        'email' => 'rememberless@example.com',
        'username' => 'rememberless',
        'password' => Hash::make('secret-password'),
    ]);

    $response = $this->post('/uz/login', [
        'username' => 'rememberless@example.com',
        'password' => 'secret-password',
    ]);

    $response
        ->assertRedirect('/uz/dashboard')
        ->assertCookieMissing(Auth::getRecallerName());

    $this->assertAuthenticatedAs($user);
});

it('issues a remember cookie only when remember me is selected', function () {
    $user = User::factory()->create([
        'email' => 'remembered@example.com',
        'username' => 'remembered',
        'password' => Hash::make('secret-password'),
    ]);

    $response = $this->post('/uz/login', [
        'username' => 'remembered@example.com',
        'password' => 'secret-password',
        'remember' => '1',
    ]);

    $response
        ->assertRedirect('/uz/dashboard')
        ->assertCookie(Auth::getRecallerName())
        ->assertCookie(app(RememberCookieLifetime::class)->markerName(Auth::guard('web')));

    $this->assertAuthenticatedAs($user);
});

it('rejects a legacy remember cookie that has no bounded lifetime marker', function () {
    $user = User::factory()->create([
        'email' => 'legacy-remember@example.com',
        'username' => 'legacy-remember',
        'password' => Hash::make('secret-password'),
        'remember_token' => 'legacy-remember-token',
    ]);
    $guard = Auth::guard('web');
    $recallerName = $guard->getRecallerName();
    $recaller = implode('|', [
        $user->getAuthIdentifier(),
        $user->getRememberToken(),
        $guard->hashPasswordForCookie($user->getAuthPassword()),
    ]);

    $this->withCookie($recallerName, $recaller)
        ->get('/uz/profile')
        ->assertRedirect('/uz/login')
        ->assertCookieExpired($recallerName);

    $this->assertGuest();
});

it('accepts a remember cookie only while its bound lifetime marker is valid', function () {
    $user = User::factory()->create([
        'email' => 'bounded-remember@example.com',
        'username' => 'bounded-remember',
        'password' => Hash::make('secret-password'),
        'remember_token' => 'bounded-remember-token',
    ]);
    $guard = Auth::guard('web');
    $recaller = implode('|', [
        $user->getAuthIdentifier(),
        $user->getRememberToken(),
        $guard->hashPasswordForCookie($user->getAuthPassword()),
    ]);
    $issuedAt = now()->timestamp;
    $marker = json_encode([
        'version' => 1,
        'user_id' => (string) $user->getAuthIdentifier(),
        'issued_at' => $issuedAt,
        'expires_at' => $issuedAt + 86400,
        'recaller_fingerprint' => hash_hmac('sha256', $recaller, (string) config('app.key')),
    ], JSON_THROW_ON_ERROR);

    $this->withCookies([
        $guard->getRecallerName() => $recaller,
        app(RememberCookieLifetime::class)->markerName($guard) => $marker,
    ])->get('/uz/profile')->assertOk();

    $this->assertAuthenticatedAs($user);
});

it('rejects an expired bounded remember-cookie marker', function () {
    $user = User::factory()->create([
        'email' => 'expired-remember@example.com',
        'username' => 'expired-remember',
        'password' => Hash::make('secret-password'),
        'remember_token' => 'expired-remember-token',
    ]);
    $guard = Auth::guard('web');
    $recallerName = $guard->getRecallerName();
    $recaller = implode('|', [
        $user->getAuthIdentifier(),
        $user->getRememberToken(),
        $guard->hashPasswordForCookie($user->getAuthPassword()),
    ]);
    $issuedAt = now()->subDays(31)->timestamp;
    $markerName = app(RememberCookieLifetime::class)->markerName($guard);
    $marker = json_encode([
        'version' => 1,
        'user_id' => (string) $user->getAuthIdentifier(),
        'issued_at' => $issuedAt,
        'expires_at' => now()->subMinute()->timestamp,
        'recaller_fingerprint' => hash_hmac('sha256', $recaller, (string) config('app.key')),
    ], JSON_THROW_ON_ERROR);

    $this->withCookies([
        $recallerName => $recaller,
        $markerName => $marker,
    ])->get('/uz/profile')
        ->assertRedirect('/uz/login')
        ->assertCookieExpired($recallerName)
        ->assertCookieExpired($markerName);

    $this->assertGuest();
});

it('records the user device on successful login', function () {
    $user = User::factory()->create([
        'email' => 'device@example.com',
        'username' => 'deviceuser',
        'password' => Hash::make('secret-password'),
    ]);

    $response = $this
        ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36')
        ->post('/uz/login', [
            'username' => 'device@example.com',
            'password' => 'secret-password',
        ]);

    $response->assertRedirect('/uz/dashboard');

    $device = UserDevice::query()
        ->where('user_id', $user->getKey())
        ->first();

    expect($device)->not->toBeNull();
    expect($device?->device_name)->toBe(trans('profile.device_name_with_platform', [
        'browser' => 'Chrome 135.0',
        'platform' => 'Windows',
    ], 'uz'));
    expect($device?->session_id)->not->toBeNull();
    expect($device?->last_used_at)->not->toBeNull();
});

it('rehashes imported bcrypt passwords to the current work factor after a successful login', function () {
    // The suite runs bcrypt at rounds=4 for speed, but this test is about the
    // production work factor: a cost-10 import is only storable, and only in
    // need of a rehash to 12, once the hasher itself is set to 12.
    config()->set('hashing.bcrypt.rounds', 12);
    Hash::forgetDrivers();

    $user = User::factory()->create([
        'email' => 'legacy-bcrypt@example.com',
        'username' => 'legacy_bcrypt',
        'password' => Hash::make('secret-password', ['rounds' => 10]),
    ]);
    $legacyHash = $user->password;

    $this->post('/uz/login', [
        'username' => 'legacy-bcrypt@example.com',
        'password' => 'secret-password',
    ])->assertRedirect('/uz/dashboard');

    $fresh = $user->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh?->password)->not->toBe($legacyHash)
        ->and(Hash::check('secret-password', (string) $fresh?->password))->toBeTrue()
        ->and(Hash::info((string) $fresh?->password)['algoName'] ?? null)->toBe('bcrypt')
        ->and((Hash::info((string) $fresh?->password)['options']['cost'] ?? null))->toBe(12);
});

it('blocks banned users from signing in', function () {
    User::factory()->create([
        'email' => 'banned@example.com',
        'username' => 'banned',
        'password' => Hash::make('secret-password'),
        'is_ban' => true,
    ]);

    $this->from('/uz/login')
        ->post('/uz/login', [
            'username' => 'banned@example.com',
            'password' => 'secret-password',
        ])
        ->assertRedirect('/uz/login')
        ->assertSessionHasErrors(['username']);

    $this->assertGuest();
});

it('keeps verified badge independent from email verification time', function () {
    $user = User::factory()->create([
        'is_verified' => false,
    ]);

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and($user->fresh()->is_verified)->toBeFalse();

    $user->forceFill(['is_verified' => true])->save();

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and($user->fresh()->is_verified)->toBeTrue();

    $user->forceFill(['email_verified_at' => null])->save();

    expect($user->fresh()->is_verified)->toBeTrue();
});

it('returns to the intended localized page after login', function () {
    $user = User::factory()->create([
        'email' => 'intended@example.com',
        'username' => 'intended',
        'password' => Hash::make('secret-password'),
    ]);

    $this->get('/uz/profile')->assertRedirect('/uz/login');

    $this
        ->post('/uz/login', [
            'username' => 'intended@example.com',
            'password' => 'secret-password',
        ])
        ->assertRedirect('/uz/profile');

    $this->assertAuthenticatedAs($user);
});

it('renders google one tap markup on both auth pages with their own context and legal notice', function () {
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    $signin = $this->get('/uz/login')
        ->assertOk()
        ->assertSee('id="g_id_onload"', false)
        ->assertSee('data-context="signin"', false)
        ->assertSee('data-google-redirect', false)
        ->assertSee('data-google-redirect-url', false)
        ->assertDontSee('data-google-signin-button', false)
        ->assertSee('id="signin-legal-consent"', false)
        ->assertSee('href="/uz/public-offer"', false)
        ->assertSee('href="/uz/terms"', false)
        ->assertSee('href="/uz/privacy"', false);

    $signup = $this->get('/uz/register')
        ->assertOk()
        ->assertSee('id="g_id_onload"', false)
        ->assertSee('data-context="signup"', false)
        ->assertSee('data-google-redirect', false)
        ->assertSee('data-google-redirect-url', false)
        ->assertDontSee('data-google-signin-button', false)
        ->assertSee('id="signup-legal-consent"', false)
        ->assertSee('href="/uz/public-offer"', false)
        ->assertSee('href="/uz/terms"', false)
        ->assertSee('href="/uz/privacy"', false);

    expect(strpos($signin->getContent(), 'id="signin-legal-consent"'))->toBeLessThan(strpos($signin->getContent(), 'g_id_onload'))
        ->and(strpos($signup->getContent(), 'id="signup-legal-consent"'))->toBeLessThan(strpos($signup->getContent(), 'g_id_onload'));
});

it('clears the account failure counter after a successful sign in', function () {
    User::factory()->create([
        'email' => 'clear-login@example.com',
        'username' => 'clear_login',
        'password' => Hash::make('secret-password'),
    ]);

    $limiter = app(AuthRateLimiterService::class);
    $key = $limiter->accountFailureKey('clear-login@example.com');
    $limiter->recordFailedLogin('clear-login@example.com');

    expect(RateLimiter::tooManyAttempts($key, 1))->toBeTrue();

    $this->post('/uz/login', [
        'username' => 'clear-login@example.com',
        'password' => 'secret-password',
    ])->assertRedirect('/uz/dashboard');

    expect(RateLimiter::tooManyAttempts($key, 1))->toBeFalse();
});

it('never clears the per-address register bucket after a successful sign up', function () {
    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('issue')->once()->andReturn(MailSendResult::Sent);
    });

    // Two refused attempts fill two of the three hourly slots this address gets.
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $this->from('/uz/register')->post('/uz/register', [
            'name' => 'Miss '.$attempt,
            'username' => 'miss_'.$attempt,
            'email' => 'miss'.$attempt.'@example.com',
            'password' => 'secret123',
            'password2' => 'mismatched',
            'privacy_consent' => '1',
        ]);
    }

    $this->post('/uz/register', [
        'name' => 'Limiter Reset',
        'username' => 'limiter_reset',
        'email' => 'limiter-reset@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
        'privacy_consent' => '1',
    ])->assertRedirect('/uz/register/verify');

    // The successful sign-up spent the third and last hourly slot, so the address is
    // done: account creation from one address stays bounded.
    $this->from('/uz/register')
        ->post('/uz/register', [
            'name' => 'Miss Again',
            'username' => 'miss_again',
            'email' => 'miss-again@example.com',
            'password' => 'secret123',
            'password2' => 'mismatched',
            'privacy_consent' => '1',
        ])
        ->assertSessionHas('auth_throttle_until');
});

it('never clears the per-address login bucket on a successful sign in', function () {
    $limiter = app(AuthRateLimiterService::class);

    User::factory()->create([
        'email' => 'ip-bucket@example.com',
        'username' => 'ip_bucket',
        'password' => Hash::make('secret-password'),
    ]);

    // Nine misses from one address, each against a different account so only the
    // per-address bucket fills: the tenth request is the successful sign in.
    for ($attempt = 0; $attempt < 9; $attempt++) {
        $this->from('/uz/login')->post('/uz/login', [
            'username' => 'miss'.$attempt.'@example.com',
            'password' => 'wrong-password',
        ]);
    }

    $limiter->recordFailedLogin('ip-bucket@example.com');

    $this->post('/uz/login', [
        'username' => 'ip-bucket@example.com',
        'password' => 'secret-password',
    ])->assertRedirect('/uz/dashboard');

    expect(RateLimiter::tooManyAttempts($limiter->accountFailureKey('ip-bucket@example.com'), 1))->toBeFalse();

    // The account buckets reset, the cross-account address ceiling does not: resetting
    // it would let one guess per account run from a single address without bound.
    $this->from('/uz/login')
        ->post('/uz/login', [
            'username' => 'miss9@example.com',
            'password' => 'wrong-password',
        ])
        ->assertSessionHas('auth_throttle_until');
});

it('clears the per-user login bucket after a successful sign-in so a later mistake is not throttled', function () {
    User::factory()->create([
        'email' => 'bucket-reset@example.com',
        'username' => 'bucket_reset',
        'password' => Hash::make('secret-password'),
    ]);

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $this->from('/uz/login')->post('/uz/login', [
            'username' => 'bucket-reset@example.com',
            'password' => 'wrong-password',
        ]);
    }

    $this->post('/uz/login', [
        'username' => 'bucket-reset@example.com',
        'password' => 'secret-password',
    ])->assertRedirect('/uz/dashboard');

    $this->post('/uz/logout')->assertRedirect('/uz/login');
    $this->assertGuest();

    $this->from('/uz/login')
        ->post('/uz/login', [
            'username' => 'bucket-reset@example.com',
            'password' => 'wrong-password',
        ])
        ->assertRedirect('/uz/login')
        ->assertSessionMissing('auth_throttle_until')
        ->assertSessionHasErrors(['username' => __('auth.messages.invalid_credentials')]);
});

it('defines the sign up limiter with matching hourly email and ip buckets', function () {
    $limiter = RateLimiter::limiter('auth.register');
    $request = \Illuminate\Http\Request::create('/uz/register', 'POST', [
        'email' => 'limited-register@example.com',
    ]);

    $limits = $limiter($request);

    expect($limits)->toHaveCount(2)
        ->and(get_object_vars($limits[0]))->toMatchArray([
            'key' => 'register.email|limited-register@example.com',
            'maxAttempts' => 3,
            'decaySeconds' => 3600,
        ])
        ->and(get_object_vars($limits[1]))->toMatchArray([
            'key' => 'register.ip|127.0.0.1',
            'maxAttempts' => 3,
            'decaySeconds' => 3600,
        ]);
});

it('keeps auth submit buttons gated by client state and server validation', function () {
    User::factory()->create([
        'email' => 'taken@example.com',
        'username' => 'taken_user',
    ]);

    $this->get('/uz/register')
        ->assertOk()
        ->assertSee(':disabled="!canSubmit()"', false)
        ->assertSee('x-model="form.email"', false)
        ->assertSee('x-model="form.password2"', false)
        ->assertSee('Ism majburiy.', false)
        ->assertDontSee('window.__signupMsgs', false)
        ->assertDontSee('usernameSuggestionUrl', false)
        ->assertDontSee('/api/v1/auth/username-suggestion', false);

    $this->from('/uz/register')
        ->post('/uz/register', [
            'name' => 'Qobilbek',
            'username' => 'taken_user',
            'email' => 'another-user@example.com',
            'password' => 'secret123',
            'password2' => 'secret123',
        ])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors([
            'username' => trans('validation.unique', ['attribute' => trans('auth.username', [], 'uz')], 'uz'),
        ]);
});

it('flashes login throttle cooldown so the submit button can stay disabled', function () {
    $response = null;

    for ($attempt = 0; $attempt < 4; $attempt++) {
        $response = $this->from('/uz/login')
            ->post('/uz/login', [
                'username' => 'limited-user@example.com',
                'password' => 'wrong-password',
            ]);
    }

    $response
        ->assertRedirect('/uz/login')
        ->assertSessionHas('auth_throttle_until')
        ->assertSessionHasErrors(['username']);

    $this->get('/uz/login')
        ->assertOk()
        ->assertSee(':disabled="isDisabled()"', false)
        ->assertSee('throttleUntil:', false);
});

it('redirects expired logout posts to the localized login page instead of rendering a 419 page', function () {
    $request = Request::create('/uz/logout', 'POST');
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);

    $route = app('router')->getRoutes()->match($request);
    $request->setRouteResolver(static fn () => $route);

    $response = app(ExceptionHandler::class)->render($request, new TokenMismatchException);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toContain('/uz/login')
        ->and($session->get('warning'))->toBeNull()
        ->and($session->get('status'))->toBe(__('auth.messages.logged_out'));
});

it('keeps google sign-in session-based without issuing a remember cookie', function () {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-user-1',
            'email' => 'google-user@example.com',
            'email_verified' => true,
            'name' => 'Google User',
        ]),
    ]);

    $response = $this
        ->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code');

    $response
        ->assertRedirect('/uz/dashboard')
        ->assertCookieMissing(Auth::getRecallerName());

    $this->assertAuthenticated();
    expect(User::query()->where('email', 'google-user@example.com')->first()?->registered_via)->toBe('google');
    expect(UserDevice::query()->count())->toBe(1);
    expect(LoginEvent::query()->sole()->auth_method)->toBe('google_oauth');
});

it('signs an existing account in with google one tap without issuing a remember cookie', function () {
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    $existing = User::factory()->create([
        'email' => 'one-tap@example.com',
        'registered_via' => 'google',
    ]);
    SocialAccount::query()->create([
        'user_id' => $existing->getKey(),
        'provider' => 'google',
        'provider_id' => 'google-one-tap-user-1',
        'email' => $existing->email,
        'profile' => [],
    ]);

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => 'google-one-tap-user-1',
            'email' => 'one-tap@example.com',
            'email_verified' => 'true',
            'name' => 'One Tap User',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);

    $response = $this
        ->withSession([
            'auth.google_one_tap_nonces' => [
                'one-tap-nonce' => now()->addMinutes(10)->timestamp,
            ],
        ])
        ->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ]);

    $response
        ->assertOk()
        ->assertJson(['redirect' => '/uz/dashboard'])
        ->assertCookieMissing(Auth::getRecallerName());

    $this->assertAuthenticatedAs($existing);
    expect(User::query()->count())->toBe(1);
    expect(UserDevice::query()->count())->toBe(1);
    expect(LoginEvent::query()->sole()->auth_method)->toBe('google_one_tap');
});
