<?php

use App\Enums\MailSendResult;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\AuthVerificationCode;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\AuthCodeService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

function closePublicRegistration(): void
{
    config()->set('edugames.security.registration_enabled', false);
}

function fakeGoogleCallbackProfile(string $providerId, string $email, string $name = 'Google User'): void
{
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => $providerId,
            'email' => $email,
            'email_verified' => true,
            'name' => $name,
        ]),
    ]);
}

function fakeGoogleOneTapProfile(string $providerId, string $email, string $nonce = 'one-tap-nonce'): void
{
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => $providerId,
            'email' => $email,
            'email_verified' => 'true',
            'name' => 'One Tap User',
            'nonce' => $nonce,
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);
}

it('keeps public registration enabled by default and creates email users', function (): void {
    expect(config('edugames.security.registration_enabled'))->toBeTrue();

    $this->mock(AuthCodeService::class, function ($mock): void {
        $mock->shouldReceive('issue')->once()->andReturn(MailSendResult::Sent);
    });

    $this->post('/uz/register', [
        'name' => 'Open Registration',
        'username' => 'open_registration',
        'email' => 'open-registration@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
        'privacy_consent' => '1',
    ])->assertRedirect('/uz/register/verify');

    expect(User::query()->where('email', 'open-registration@example.com')->exists())->toBeTrue();
});

it('renders a closed register page without registration integrations', function (): void {
    closePublicRegistration();
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.recaptcha.enabled', true);
    config()->set('edugames.recaptcha.site_key', 'recaptcha-site-key');

    $this->get('/uz/register')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee(__('auth.registration_closed_title'))
        ->assertSee('<title>'.e(__('auth.registration_closed_title')).' - EduGames.uz</title>', false)
        ->assertSee('name="robots" content="noindex, nofollow, noarchive"', false)
        ->assertDontSee('<form', false)
        ->assertDontSee('id="g_id_onload"', false)
        ->assertDontSee('data-google-redirect', false)
        ->assertDontSee('g-recaptcha-response', false)
        ->assertDontSee('recaptcha/api.js', false);
});

it('blocks stale email registration posts before creating records or issuing mail', function (): void {
    closePublicRegistration();

    $this->mock(AuthCodeService::class, function ($mock): void {
        $mock->shouldReceive('issue')->never();
    });

    $this->post('/uz/register', [
        'name' => 'Closed Registration',
        'username' => 'closed_registration',
        'email' => 'closed-registration@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
        'privacy_consent' => '1',
    ])->assertForbidden()
        ->assertSee(__('auth.registration_closed_title'));

    expect(User::query()->count())->toBe(0)
        ->and(DB::table('profiles')->count())->toBe(0)
        ->and(DB::table('subscriptions')->count())->toBe(0)
        ->and(AuthVerificationCode::query()->count())->toBe(0);
});

it('lets pending email verification finish and resend while registration is closed', function (): void {
    closePublicRegistration();

    $resendUser = User::factory()->unverified()->create([
        'email' => 'pending-resend@example.com',
        'username' => 'pending_resend',
    ]);

    $this->mock(AuthCodeMailService::class, function ($mock): void {
        $mock->shouldReceive('sendTo')->once()->andReturn(MailSendResult::Sent);
    });

    $this->withSession(['auth.pending_verification_user_id' => $resendUser->getKey()])
        ->post('/uz/register/verify/resend')
        ->assertRedirect();

    $user = User::factory()->unverified()->create([
        'email' => 'pending-verify@example.com',
        'username' => 'pending_verify',
    ]);

    AuthVerificationCode::query()->create([
        'user_id' => $user->getKey(),
        'email' => $user->email,
        'purpose' => AuthCodeService::PURPOSE_EMAIL_VERIFICATION,
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(10),
    ]);

    $this->withSession(['auth.pending_verification_user_id' => $user->getKey()])
        ->post('/uz/register/verify', ['code' => '123456'])
        ->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

it('blocks google oauth account creation while registration is closed', function (): void {
    closePublicRegistration();
    fakeGoogleCallbackProfile('google-new-closed', 'google-new-closed@example.com');

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/register');

    expect(User::query()->where('email', 'google-new-closed@example.com')->exists())->toBeFalse();
});

it('keeps google register redirects local while registration is closed', function (): void {
    closePublicRegistration();
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.google.redirect_uri', 'http://localhost/auth/google/callback');

    $this->withCookie('locale', 'uz')
        ->get('/auth/google/redirect?action=register')
        ->assertRedirect('/uz/register');

    expect(session()->has('auth.google_state'))->toBeFalse()
        ->and(session()->has('auth.google_action'))->toBeFalse();
});

it('lets existing google social accounts sign in while registration is closed', function (): void {
    closePublicRegistration();

    $existing = User::factory()->create(['email' => 'existing-google@example.com']);
    SocialAccount::query()->create([
        'user_id' => $existing->getKey(),
        'provider' => 'google',
        'provider_id' => 'google-existing-1',
        'email' => $existing->email,
        'profile' => [],
    ]);
    fakeGoogleCallbackProfile('google-existing-1', $existing->email);

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($existing);
});

it('links an existing local email through google oauth while registration is closed', function (): void {
    closePublicRegistration();

    $existing = User::factory()->create([
        'email' => 'local-link@example.com',
        'registered_via' => 'email',
    ]);

    fakeGoogleCallbackProfile('google-local-link-1', $existing->email);

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($existing);
    expect(SocialAccount::query()->where('provider_id', 'google-local-link-1')->exists())->toBeTrue();
});

it('returns a stable one tap registration closed response for new identities', function (): void {
    closePublicRegistration();
    fakeGoogleOneTapProfile('one-tap-new-closed', 'one-tap-new-closed@example.com');

    $this->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->postJson('/auth/google/one-tap', [
        'credential' => 'google-one-tap-id-token',
        'locale' => 'uz',
    ])->assertForbidden()
        ->assertJsonPath('code', 'registration_closed')
        ->assertJsonPath('redirect', '/uz/register');

    expect(User::query()->where('email', 'one-tap-new-closed@example.com')->exists())->toBeFalse();
});

it('lets existing one tap users sign in while registration is closed', function (): void {
    closePublicRegistration();

    $existing = User::factory()->create(['email' => 'one-tap-existing@example.com']);
    SocialAccount::query()->create([
        'user_id' => $existing->getKey(),
        'provider' => 'google',
        'provider_id' => 'one-tap-existing-1',
        'email' => $existing->email,
        'profile' => [],
    ]);
    fakeGoogleOneTapProfile('one-tap-existing-1', $existing->email);

    $this->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->postJson('/auth/google/one-tap', [
        'credential' => 'google-one-tap-id-token',
        'locale' => 'uz',
    ])->assertOk()
        ->assertJsonPath('redirect', '/uz/dashboard');

    $this->assertAuthenticatedAs($existing);
});

it('removes public signup entry points while registration is closed', function (): void {
    closePublicRegistration();
    $this->seed(PlansSeeder::class);

    $this->get('/uz/login')
        ->assertOk()
        ->assertSee(__('auth.registration_closed_login_notice'), false)
        ->assertDontSee('/uz/register', false);

    $this->get('/uz')
        ->assertOk()
        ->assertSee('href="http://localhost/uz/games/continue/login?path=%2Fuz%2Fmaterials"', false)
        ->assertDontSee('/uz/games/continue/register', false)
        ->assertDontSee('href="http://localhost/uz/register"', false);

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee('href="/uz/login"', false)
        ->assertDontSee('href="/uz/register"', false);
});

it('does not block filament manual user creation when public registration is closed', function (): void {
    closePublicRegistration();
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $role = Role::query()->where('name', config('admin.roles.user'))->firstOrFail();

    Livewire::actingAs($admin, 'admin')
        ->test(CreateUser::class)
        ->fillForm([
            'name' => 'Admin Created',
            'username' => 'admin_created',
            'email' => 'admin-created@example.com',
            'locale' => 'uz',
            'password' => 'secret123',
            'roles' => $role->getKey(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::query()->where('email', 'admin-created@example.com')->exists())->toBeTrue();
});

it('rejects the legacy click alias username shape in filament user creation', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $role = Role::query()->where('name', config('admin.roles.user'))->firstOrFail();

    Livewire::actingAs($admin, 'admin')
        ->test(CreateUser::class)
        ->fillForm([
            'name' => 'Alias Squatter',
            'username' => 'u113',
            'email' => 'alias-admin@example.com',
            'locale' => 'uz',
            'password' => 'secret123',
            'roles' => $role->getKey(),
        ])
        ->call('create')
        ->assertHasFormErrors(['username']);

    expect(User::query()->where('username', 'u113')->exists())->toBeFalse();
});
