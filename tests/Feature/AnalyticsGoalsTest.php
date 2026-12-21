<?php

use App\Models\AuthVerificationCode;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use App\Support\AnalyticsGoals;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function analyticsGoalsOf(string $html): array
{
    expect($html)->toContain('window.__EDUGAMES_ANALYTICS_CONFIG__');

    preg_match('/\bgoals:\s*(\[[^\]]*\])/', $html, $matches);

    return $matches === [] ? [] : json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
}

it('reaches the registration goal on the page the verified user lands on', function (): void {
    $user = User::factory()->unverified()->create([
        'email' => 'goal-verify@example.com',
        'username' => 'goal_verify',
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

    $landing = $this->get('/uz/dashboard')->assertOk()->getContent();
    $next = $this->get('/uz/dashboard')->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([AnalyticsGoals::REGISTER_COMPLETE])
        ->and(analyticsGoalsOf($next))->toBe([]);
});

it('reaches the purchase goal through the dialog, which posts as json', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();

    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $promo = PromoCode::query()->create([
        'code' => 'FREEGOAL',
        'type' => 'percent',
        'value_minor' => 10000,
        'currency' => 'UZS',
        'max_uses' => 10,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);
    $promo->plans()->attach($plan);

    $this->actingAs($user)
        ->withHeader('X-Requested-With', 'XMLHttpRequest')
        ->postJson('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'paynet',
            'promo_code' => 'FREEGOAL',
        ])
        ->assertOk()
        ->assertJsonPath('redirect_url', url('/uz/payments'));

    $landing = $this->actingAs($user)->get('/uz/payments')->assertOk()->getContent();
    $next = $this->actingAs($user)->get('/uz/payments')->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([AnalyticsGoals::CHECKOUT_PAID])
        ->and(analyticsGoalsOf($next))->toBe([]);
});

it('reaches the registration goal when google one tap creates the account', function (): void {
    publishLegalArchive();
    config()->set('edugames.google.one_tap_registration', true);
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => 'one-tap-goal-1',
            'email' => 'one-tap-goal@example.com',
            'email_verified' => 'true',
            'name' => 'One Tap Goal',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);

    $this->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ])->assertForbidden();

    $this->post('/uz/register/google-one-tap', ['claim' => (string) session('auth.one_tap_claim.id')])
        ->assertRedirect();

    $landing = $this->get('/uz/dashboard')->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([AnalyticsGoals::REGISTER_COMPLETE]);
});

it('leaves the registration goal unqueued when google signs an existing account in', function (): void {
    publishLegalArchive();
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    $user = User::factory()->create([
        'email' => 'one-tap-returning@example.com',
        'email_verified_at' => now(),
    ]);
    SocialAccount::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'google',
        'provider_id' => 'one-tap-goal-2',
        'email' => $user->email,
    ]);

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => 'one-tap-goal-2',
            'email' => $user->email,
            'email_verified' => 'true',
            'name' => 'One Tap Returning',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);

    $this->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ])->assertOk();

    $this->assertAuthenticatedAs($user);

    $landing = $this->get('/uz/dashboard')->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([]);
});

it('refuses a goal name the allowlist does not carry', function (): void {
    $html = $this->withSession(['analytics.goals' => ['free_text_goal', AnalyticsGoals::CHECKOUT_PAID]])
        ->get('/uz')
        ->assertOk()
        ->getContent();

    expect(analyticsGoalsOf($html))->toBe([AnalyticsGoals::CHECKOUT_PAID]);
});
