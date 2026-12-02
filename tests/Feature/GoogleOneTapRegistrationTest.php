<?php

use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

function fakeOneTapRegistrationToken(string $providerId, string $email): void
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
            'name' => 'One Tap Newcomer',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);
}

function oneTapRefusal(object $test): Illuminate\Testing\TestResponse
{
    return $test->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ]);
}

function oneTapClaimId(): string
{
    return (string) session('auth.one_tap_claim.id');
}

it('keeps one tap sign-in only while the registration flag is off', function (): void {
    config()->set('edugames.google.one_tap_registration', false);
    fakeOneTapRegistrationToken('one-tap-new-0', 'newcomer0@example.com');

    oneTapRefusal($this)->assertForbidden()->assertJsonPath('redirect', '/uz/register');

    $this->get('/uz/register/google-one-tap')->assertRedirect('/uz/register');

    expect(User::query()->count())->toBe(0)
        ->and(session('auth.one_tap_claim'))->toBeNull();
});

it('registers a new google identity only after it accepts all three documents on our sheet', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-1', 'newcomer1@example.com');

    $refusal = oneTapRefusal($this)->assertForbidden()
        ->assertJsonPath('code', 'registration_required')
        ->assertJsonPath('redirect', '/uz/register/google-one-tap');

    expect((string) $refusal->getContent())->not->toContain('newcomer1@example.com')
        ->and(User::query()->count())->toBe(0);

    $this->get('/uz/register/google-one-tap')
        ->assertOk()
        ->assertSee('newcomer1@example.com')
        ->assertSee(__('auth.one_tap_register_submit'));

    expect(User::query()->count())->toBe(0);

    $this->post('/uz/register/google-one-tap', ['claim' => oneTapClaimId()])->assertRedirect();

    $user = User::query()->where('email', 'newcomer1@example.com')->sole();

    $this->assertAuthenticatedAs($user);
    expect(SocialAccount::query()->where('provider_id', 'one-tap-new-1')->value('user_id'))->toBe($user->getKey())
        ->and(UserConsent::query()->where('user_id', $user->getKey())->count())->toBe(count(config('legal.consent_documents')))
        ->and(UserConsent::query()->where('user_id', $user->getKey())->where('accepted_via', '!=', 'google_one_tap')->count())->toBe(0);
});

it('refuses a replayed, expired or foreign one tap claim', function (string $case): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-2', 'newcomer2@example.com');
    oneTapRefusal($this)->assertForbidden();
    $claimId = oneTapClaimId();

    if ($case === 'replayed') {
        $this->post('/uz/register/google-one-tap', ['claim' => $claimId])->assertRedirect();
        auth()->logout();
        expect(User::query()->count())->toBe(1);
    }

    if ($case === 'expired') {
        $this->travel(6)->minutes();
    }

    if ($case === 'wrong id') {
        $claimId = str_repeat('x', 64);
    }

    $before = User::query()->count();

    $this->post('/uz/register/google-one-tap', ['claim' => $claimId])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['google' => __('auth.messages.google_state_invalid')]);

    expect(User::query()->count())->toBe($before);
})->with(['replayed', 'expired', 'wrong id']);

it('refuses a second submit while the first one holds the identity lock', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-3', 'newcomer3@example.com');
    oneTapRefusal($this)->assertForbidden();

    $held = Cache::lock('one-tap-register:one-tap-new-3', 10);
    expect($held->get())->toBeTrue();

    $this->post('/uz/register/google-one-tap', ['claim' => oneTapClaimId()])
        ->assertRedirect('/uz/register');

    $held->release();

    expect(User::query()->count())->toBe(0);
    $this->assertGuest();
});

it('signs in instead of creating a second account when the identity was linked meanwhile', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-4', 'newcomer4@example.com');
    oneTapRefusal($this)->assertForbidden();

    $existing = User::factory()->create(['email' => 'newcomer4@example.com']);
    SocialAccount::query()->create([
        'user_id' => $existing->getKey(),
        'provider' => 'google',
        'provider_id' => 'one-tap-new-4',
        'email' => 'newcomer4@example.com',
    ]);

    $this->post('/uz/register/google-one-tap', ['claim' => oneTapClaimId()])->assertRedirect();

    $this->assertAuthenticatedAs($existing);
    expect(User::query()->count())->toBe(1)
        ->and(UserConsent::query()->where('accepted_via', 'google_one_tap')->count())->toBe(0);
});

it('creates no account and no consent when the create path refuses', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-5', 'newcomer5@example.com');
    oneTapRefusal($this)->assertForbidden();

    User::factory()->create(['email' => 'newcomer5@example.com', 'username' => 'deleted_owner'])->delete();

    $this->post('/uz/register/google-one-tap', ['claim' => oneTapClaimId()])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['google']);

    expect(User::query()->count())->toBe(0)
        ->and(UserConsent::query()->count())->toBe(0)
        ->and(session('auth.one_tap_claim'))->toBeNull();
    $this->assertGuest();
});

it('shows the offer, terms and privacy links on the consent sheet', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-6', 'newcomer6@example.com');
    oneTapRefusal($this)->assertForbidden();

    $this->get('/uz/register/google-one-tap')
        ->assertOk()
        ->assertSee('href="/uz/public-offer"', false)
        ->assertSee('href="/uz/terms"', false)
        ->assertSee('href="/uz/privacy"', false);
});

it('refuses a stale copy of a claim that was already used', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-7', 'newcomer7@example.com');
    oneTapRefusal($this)->assertForbidden();
    $stale = session('auth.one_tap_claim');

    $this->post('/uz/register/google-one-tap', ['claim' => $stale['id']])->assertRedirect();
    auth()->logout();

    session()->put('auth.one_tap_claim', $stale);

    $this->post('/uz/register/google-one-tap', ['claim' => $stale['id']])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['google' => __('auth.messages.google_state_invalid')]);

    $this->assertGuest();
});

it('answers a malformed claim with the refusal instead of an error page', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-8', 'newcomer8@example.com');
    oneTapRefusal($this)->assertForbidden();

    $this->post('/uz/register/google-one-tap', ['claim' => ['x']])
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['google']);

    expect(App\Models\LoginEvent::query()->where('auth_method', 'google_one_tap')->where('failure_reason', 'google_state_invalid')->exists())->toBeTrue();
});

it('refuses a claim issued before the registration flag was switched off', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-9', 'newcomer9@example.com');
    oneTapRefusal($this)->assertForbidden();
    $claimId = oneTapClaimId();

    config()->set('edugames.google.one_tap_registration', false);

    $this->post('/uz/register/google-one-tap', ['claim' => $claimId])->assertRedirect('/uz/register');

    expect(User::query()->count())->toBe(0);
});

it('links a verified local account with the same e-mail by the existing rules', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-10', 'newcomer10@example.com');
    oneTapRefusal($this)->assertForbidden();

    $local = User::factory()->create(['email' => 'newcomer10@example.com', 'email_verified_at' => now()]);

    $this->post('/uz/register/google-one-tap', ['claim' => oneTapClaimId()])->assertRedirect();

    $this->assertAuthenticatedAs($local);
    expect(User::query()->count())->toBe(1)
        ->and(SocialAccount::query()->where('provider_id', 'one-tap-new-10')->value('user_id'))->toBe($local->getKey());
});

it('does not sign a banned account in through the consent sheet', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-new-11', 'newcomer11@example.com');
    oneTapRefusal($this)->assertForbidden();

    $banned = User::factory()->create(['email' => 'newcomer11@example.com', 'email_verified_at' => now()]);
    $banned->forceFill(['is_ban' => true])->save();

    $this->post('/uz/register/google-one-tap', ['claim' => oneTapClaimId()])
        ->assertRedirect('/uz/login')
        ->assertSessionHasErrors(['google' => __('auth.messages.account_banned')]);

    $this->assertGuest();
});

it('refuses the session id someone fixed before the claim was issued', function (): void {
    $dir = storage_path('framework/testing/one-tap-sessions-'.Illuminate\Support\Str::random(8));
    Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
    $this->beforeApplicationDestroyed(fn () => Illuminate\Support\Facades\File::deleteDirectory($dir));
    config()->set('session.driver', 'file');
    config()->set('session.files', $dir);
    config()->set('edugames.google.one_tap_registration', true);
    fakeOneTapRegistrationToken('one-tap-fixed-1', 'fixed@example.com');

    $fresh = function (): void {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        auth()->forgetGuards();
    };
    $cookie = config('session.cookie');

    $fresh();
    $fixedId = $this->get('/uz/login')->getCookie($cookie)->getValue();
    $fresh();
    $store = app('session')->driver();
    $store->setId($fixedId);
    $store->start();
    $store->put('auth.google_one_tap_nonces', ['one-tap-nonce' => now()->addMinutes(10)->timestamp]);
    $store->save();
    $fresh();

    $this->withCookie($cookie, $fixedId)->withCookie('locale', 'uz')->withCredentials()
        ->postJson('/auth/google/one-tap', ['credential' => 'google-one-tap-id-token', 'locale' => 'uz'])
        ->assertForbidden()
        ->assertJsonPath('redirect', '/uz/register/google-one-tap');
    $fresh();
    $this->defaultCookies = [];

    $sheet = $this->withCookie($cookie, $fixedId)->get('/uz/register/google-one-tap');
    preg_match('/name="claim" value="([^"]+)"/', (string) $sheet->getContent(), $match);
    $fresh();
    $this->defaultCookies = [];

    $this->withCookie($cookie, $fixedId)->post('/uz/register/google-one-tap', ['claim' => $match[1] ?? 'none']);

    $sheet->assertRedirect('/uz/register');
    expect(User::query()->where('email', 'fixed@example.com')->exists())->toBeFalse();
});
