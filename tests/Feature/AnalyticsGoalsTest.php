<?php

use App\Models\AuthVerificationCode;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use App\Support\AnalyticsGoals;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function analyticsGoalsOf(string $html): array
{
    expect($html)->toContain('window.__EDUGAMES_ANALYTICS_CONFIG__');

    preg_match('/\bgoals:\s*(\[[^\]]*\])/', $html, $matches);

    return $matches === [] ? [] : json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The marker's store faults are not reachable through the configured store, so the
 * default store becomes one that throws on the counted-intent key for both the read
 * and the write, and behaves as the array store everywhere else.
 */
function analyticsGoalMarkerStoreFault(): void
{
    $store = new class extends ArrayStore
    {
        public function get($key)
        {
            if ($this->isMarkerKey((string) $key)) {
                throw new RuntimeException('cache unavailable');
            }

            return parent::get($key);
        }

        public function put($key, $value, $seconds)
        {
            if ($this->isMarkerKey((string) $key)) {
                throw new RuntimeException('cache unavailable');
            }

            return parent::put($key, $value, $seconds);
        }

        private function isMarkerKey(string $key): bool
        {
            return str_contains($key, 'analytics:checkout_paid:');
        }
    };

    Cache::extend('marker-fault', fn (): Repository => new Repository($store));
    config([
        'cache.stores.marker-fault' => ['driver' => 'marker-fault'],
        'cache.default' => 'marker-fault',
    ]);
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
        ])->assertOk();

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

function goalCardRailConfig(): void
{
    activeLocalPaymentProviders(['click_card']);

    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.recurring_user_ids' => '',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);
}

function goalCard(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-GOAL',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

function buyGoalWithCard(User $user, PaymentMethod $method): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
        'method_id' => $method->getKey(),
        'sms_code' => '12345',
        'plan_code' => 'premium',
    ]);
}

function goalReturnUrl(string $provider, string $intentPublicId): string
{
    return route('payments.return', [
        'locale' => 'uz',
        'provider' => $provider,
        'intent' => $intentPublicId,
    ]);
}

function latestGoalIntent(User $user): PaymentIntent
{
    return PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();
}

function payGoalIntentWithClick(string $reference, int $amountMinor, int $clickTransId): void
{
    $secret = (string) config('edugames.payments.click.secret_key');

    $prepare = [
        'click_trans_id' => $clickTransId,
        'service_id' => (string) config('edugames.payments.click.service_id'),
        'click_paydoc_id' => $clickTransId + 1000,
        'merchant_trans_id' => $reference,
        'amount' => Money::major($amountMinor),
        'action' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $prepare['sign_string'] = signClickWebhook($prepare, $secret);

    $prepared = test()->postJson('/payments/click/webhook', $prepare)
        ->assertOk()
        ->assertJsonPath('error', 0);

    $complete = array_merge($prepare, [
        'merchant_prepare_id' => $prepared->json('merchant_prepare_id'),
        'action' => 1,
        'error' => 0,
    ]);
    $complete['sign_string'] = signClickWebhook($complete, $secret, true);

    test()->postJson('/payments/click/webhook', $complete)
        ->assertOk()
        ->assertJsonPath('error', 0);
}

it('reaches the purchase goal when the saved-card rail charges inside the request', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    goalCardRailConfig();
    Http::fake([
        '*card_token/payment' => Http::response(['error_code' => 0, 'error_note' => 'Success', 'payment_id' => 7001, 'payment_status' => 2]),
        '*' => Http::response(['error_code' => 0], 200),
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);

    $charged = buyGoalWithCard($user, goalCard($user))
        ->assertOk()
        ->assertJsonPath('status', 'paid');

    $returnUrl = (string) $charged->json('redirect_url');

    $landing = $this->actingAs($user)->get($returnUrl)->assertOk()->getContent();
    $reopened = $this->actingAs($user)->get($returnUrl)->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([AnalyticsGoals::CHECKOUT_PAID])
        ->and(analyticsGoalsOf($reopened))->toBe([]);
});

it('reaches the purchase goal when a redirect rail settles in its webhook', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders(['click']);
    config()->set('edugames.payments.click.allowed_ips', []);

    $user = User::factory()->create(['email_verified_at' => now(), 'username' => 'goal_click_rail']);

    $this->actingAs($user)
        ->withHeader('X-Requested-With', 'XMLHttpRequest')
        ->postJson('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'click',
        ])
        ->assertOk()
        ->assertJsonPath('checkout.type', 'redirect');

    $intent = latestGoalIntent($user);

    payGoalIntentWithClick(
        (string) $intent->metadata['provider_binding']['merchant_trans_id'],
        (int) $intent->amount_minor,
        61001,
    );

    expect($intent->fresh()->status)->toBe('paid');

    $returnUrl = goalReturnUrl('click', (string) $intent->public_id);

    $landing = $this->actingAs($user)->get($returnUrl)->assertOk()->getContent();
    $reopened = $this->actingAs($user)->get($returnUrl)->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([AnalyticsGoals::CHECKOUT_PAID])
        ->and(analyticsGoalsOf($reopened))->toBe([]);
});

it('reaches the purchase goal on the history page the widget rail lands on', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders(['click_card']);
    config()->set('edugames.payments.click.allowed_ips', []);
    config()->set('edugames.payments.click.card_widget_url', 'https://my.click.uz/services/pay');

    $user = User::factory()->create(['email_verified_at' => now(), 'username' => 'goal_widget_rail']);

    $this->actingAs($user)
        ->withHeader('X-Requested-With', 'XMLHttpRequest')
        ->postJson('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'click_card',
        ])
        ->assertOk()
        ->assertJsonPath('checkout.type', 'widget');

    $intent = latestGoalIntent($user);

    payGoalIntentWithClick(
        (string) $intent->metadata['provider_binding']['merchant_trans_id'],
        (int) $intent->amount_minor,
        61002,
    );

    expect($intent->fresh()->status)->toBe('paid');

    $landing = $this->actingAs($user)->get('/uz/payments')->assertOk()->getContent();
    $next = $this->actingAs($user)->get('/uz/payments')->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([AnalyticsGoals::CHECKOUT_PAID])
        ->and(analyticsGoalsOf($next))->toBe([]);
});

it('leaves the purchase goal unqueued on the history page while the widget checkout is unpaid', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders(['click_card']);
    config()->set('edugames.payments.click.card_widget_url', 'https://my.click.uz/services/pay');

    $user = User::factory()->create(['email_verified_at' => now(), 'username' => 'goal_widget_unpaid']);

    $this->actingAs($user)
        ->withHeader('X-Requested-With', 'XMLHttpRequest')
        ->postJson('/uz/checkout', [
            'plan_code' => 'premium',
            'payment_method' => 'click_card',
        ])
        ->assertOk()
        ->assertJsonPath('checkout.type', 'widget');

    expect(latestGoalIntent($user)->status)->toBe('pending');

    $html = $this->actingAs($user)->get('/uz/payments')->assertOk()->getContent();

    expect(analyticsGoalsOf($html))->toBe([]);
});

it('leaves the purchase goal unqueued while the saved-card charge is still held', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    goalCardRailConfig();
    Http::fake([
        '*card_token/payment' => Http::response(['error_code' => 0, 'error_note' => 'Success', 'payment_id' => 7002, 'payment_status' => 1]),
        '*payment/status*' => clickAnswer(errorCode: -44, errorNote: 'Платеж не найден'),
        '*' => Http::response(['error_code' => 0], 200),
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);

    $held = buyGoalWithCard($user, goalCard($user))
        ->assertOk()
        ->assertJsonPath('status', 'pending');

    $html = $this->actingAs($user)->get((string) $held->json('redirect_url'))->assertOk()->getContent();

    expect(analyticsGoalsOf($html))->toBe([]);
});

it('leaves the purchase goal unqueued when the saved-card charge is refused', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    goalCardRailConfig();
    Http::fake([
        '*card_token/payment' => Http::response(['error_code' => 0, 'error_note' => 'Абонент не найден', 'payment_id' => 7003, 'payment_status' => -2046]),
        '*' => Http::response(['error_code' => 0], 200),
    ]);

    $user = User::factory()->create(['email_verified_at' => now()]);

    buyGoalWithCard($user, goalCard($user))->assertStatus(422);

    $intent = latestGoalIntent($user);

    expect($intent->status)->toBe('failed');

    $html = $this->actingAs($user)
        ->get(goalReturnUrl('click_card', (string) $intent->public_id))
        ->assertOk()
        ->getContent();

    expect(analyticsGoalsOf($html))->toBe([]);
});

it('leaves the purchase goal unqueued on a result the rail never paid', function (string $status): void {
    $this->seed(PlansSeeder::class);

    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
        'metadata' => [],
        'expires_at' => now()->addHour(),
    ]);

    $html = $this->actingAs($user)
        ->get(goalReturnUrl('click', (string) $intent->public_id))
        ->assertOk()
        ->getContent();

    expect(analyticsGoalsOf($html))->toBe([]);
})->with(['cancelled', 'expired']);

it('counts a zero-amount purchase once across the pages the buyer opens next', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();

    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $promo = PromoCode::query()->create([
        'code' => 'FREEONCE',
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
            'promo_code' => 'FREEONCE',
        ])
        ->assertOk();

    $dashboard = $this->actingAs($user)->get('/uz/dashboard')->assertOk()->getContent();
    $history = $this->actingAs($user)->get('/uz/payments')->assertOk()->getContent();

    expect(analyticsGoalsOf($dashboard))->toBe([AnalyticsGoals::CHECKOUT_PAID])
        ->and(analyticsGoalsOf($history))->toBe([]);
});

it('counts a purchase whose delivery a credential-bearing page swallowed', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();

    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $promo = PromoCode::query()->create([
        'code' => 'FREEONCE',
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
            'promo_code' => 'FREEONCE',
        ])
        ->assertOk();

    // The partial prints no goals array on a credential-bearing url, so this page
    // delivers nothing and the flash behind it ages out unread.
    $suppressed = $this->actingAs($user)->get('/uz/dashboard?code=provider-callback-code')->assertOk();

    expect(analyticsGoalsOf($suppressed->getContent()))->toBe([]);

    $history = $this->actingAs($user)->get('/uz/payments')->assertOk();

    expect(analyticsGoalsOf($history->getContent()))->toBe([AnalyticsGoals::CHECKOUT_PAID]);
});

it('counts a purchase once when the buyer opens it again in a new session', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);

    $user = User::factory()->create(['email_verified_at' => now(), 'username' => 'goal_new_session']);
    $intent = paidGoalIntent($user);
    $returnUrl = goalReturnUrl('click', (string) $intent->public_id);

    $landing = $this->actingAs($user)->get($returnUrl)->assertOk();

    expect(analyticsGoalsOf($landing->getContent()))->toBe([AnalyticsGoals::CHECKOUT_PAID]);

    $this->flushSession();
    $this->travel(29)->days();

    $returning = $this->actingAs($user)->get($returnUrl)->assertOk();

    expect(analyticsGoalsOf($returning->getContent()))->toBe([]);
});

it('keeps the paying buyer their billing page when the counted-marker store throws', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);

    $user = User::factory()->create(['email_verified_at' => now(), 'username' => 'goal_marker_fault']);
    $intent = paidGoalIntent($user);
    $returnUrl = goalReturnUrl('click', (string) $intent->public_id);

    analyticsGoalMarkerStoreFault();
    Exceptions::fake();

    $landing = $this->actingAs($user)->get($returnUrl)->assertOk();

    expect(analyticsGoalsOf($landing->getContent()))->toBe([AnalyticsGoals::CHECKOUT_PAID]);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'analytics.checkout_paid_marker_read_failed: RuntimeException');
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'analytics.checkout_paid_marker_write_failed: RuntimeException');
    Exceptions::assertNotReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), (string) $intent->public_id));
});

it('reaches the registration goal when the google callback creates the account', function (): void {
    publishLegalArchive();
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.google.redirect_uri', 'https://edugames.test/auth/google/callback');

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'callback-goal-1',
            'email' => 'callback-goal@example.com',
            'email_verified' => true,
            'name' => 'Callback Goal',
        ]),
    ]);

    $this->withSession(['auth.google_state' => 'callback-goal-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=callback-goal-state&code=google-code')
        ->assertRedirect();

    $landing = $this->get('/uz/dashboard')->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([AnalyticsGoals::REGISTER_COMPLETE]);
});

function paidGoalIntent(User $user): PaymentIntent
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);

    return PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => [],
        'expires_at' => now()->addHour(),
    ]);
}

it('leaves the purchase goal unqueued while an admin impersonates the payer', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);

    $superadmin = User::factory()->create();
    $payer = User::factory()->create(['email_verified_at' => now(), 'username' => 'goal_impersonated_payer']);
    $intent = paidGoalIntent($payer);

    $impersonated = [
        'admin.impersonator_id' => $superadmin->getKey(),
        'admin.impersonator_name' => $superadmin->name,
        'billing.intent_public_id' => (string) $intent->public_id,
    ];

    $result = $this->actingAs($payer)
        ->withSession($impersonated)
        ->get(goalReturnUrl('click', (string) $intent->public_id))
        ->assertOk();

    expect(analyticsGoalsOf($result->getContent()))->toBe([])
        ->and(Cache::has('analytics:checkout_paid:'.$intent->public_id))->toBeFalse();

    $history = $this->actingAs($payer)
        ->withSession($impersonated)
        ->get('/uz/payments')
        ->assertOk();

    expect(analyticsGoalsOf($history->getContent()))->toBe([])
        ->and(Cache::has('analytics:checkout_paid:'.$intent->public_id))->toBeFalse();
});

it('withholds the counted marker on the view whose url suppresses the goals array', function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);

    $user = User::factory()->create(['email_verified_at' => now(), 'username' => 'goal_suppressed_view']);
    $intent = paidGoalIntent($user);
    $returnUrl = goalReturnUrl('click', (string) $intent->public_id);

    $suppressed = $this->actingAs($user)->get($returnUrl.'&code=provider-callback-code')->assertOk();

    expect(analyticsGoalsOf($suppressed->getContent()))->toBe([]);

    $suppressed->assertSessionMissing('analytics.checkout_paid_pending');

    $dashboard = $this->actingAs($user)->get('/uz/dashboard')->assertOk();
    $landing = $this->actingAs($user)->get($returnUrl)->assertOk();

    expect(analyticsGoalsOf($dashboard->getContent()))->toBe([])
        ->and(analyticsGoalsOf($landing->getContent()))->toBe([AnalyticsGoals::CHECKOUT_PAID]);
});
