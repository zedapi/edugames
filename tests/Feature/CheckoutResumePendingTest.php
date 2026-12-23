<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    config(['edugames.payments.click.checkout_url' => 'https://my.click.uz/services/pay']);
    config(['edugames.payments.paynet.checkout_url' => 'https://paynet.uz/checkout']);
});

function pendingIntentFor(User $user, string $providerCode = 'click', array $overrides = []): PaymentIntent
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->where('code', $providerCode)->firstOrFail();
    $publicId = (string) Str::ulid();

    $intent = PaymentIntent::query()->create(array_merge([
        'public_id' => $publicId,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 19900000,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['provider_binding' => [
            'merchant_trans_id' => 'resume-reference',
            'order_id' => 'resume-reference',
            'account' => 'resume-reference',
            'username' => 'resume-reference',
        ]],
        'expires_at' => now()->addMinutes(30),
    ], $overrides));

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $intent->amount_minor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    return $intent->fresh(['payment', 'provider', 'plan']);
}

it('re-opens the same pending payment without minting a new intent or touching its binding', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);
    $metadataBefore = json_encode($intent->metadata);

    $response = $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertOk();

    expect($response->json('checkout.url'))->toContain('resume-reference')
        ->and(PaymentIntent::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1)
        ->and(json_encode($intent->fresh()->metadata))->toBe($metadataBefore);
});

it('rebuilds the link from the stored reference, not from the current username', function (): void {
    $user = User::factory()->create(['email_verified_at' => now(), 'username' => 'before-rename']);
    $intent = pendingIntentFor($user);

    $user->forceFill(['username' => 'after-rename'])->save();

    $url = $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertOk()
        ->json('checkout.url');

    expect($url)->toContain('resume-reference')->not->toContain('after-rename');
});

it('refuses to resume another account\'s payment', function (): void {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $intruder = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($owner);

    $this->actingAs($intruder)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);
});

it('refuses to resume an expired payment session', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user, 'click', ['expires_at' => now()->subMinute()]);

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422)
        ->assertJsonPath('errors.intent.0.message', __('billing.errors.payment_session_expired'));
});

it('refuses to resume a saved-card charge that is already in flight', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user, 'click_card');

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);
});

it('refuses to resume once the rail has opened a transaction against the payment', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);

    PaymentTransaction::query()->create([
        'payment_id' => $intent->payment->getKey(),
        'provider_id' => $intent->provider_id,
        'external_id' => 'click-trans-1',
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => (int) $intent->amount_minor,
    ]);

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);
});

it('refuses to resume a rail the operator has closed since the payment started', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);

    PaymentProvider::query()->where('code', 'click')->update(['is_active' => false]);

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);
});

it('offers the newest resumable payment on checkout with the time the server stored', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $older = pendingIntentFor($user, 'paynet');
    $newest = pendingIntentFor($user, 'click', ['expires_at' => now()->addMinutes(12)]);

    $content = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($content)
        ->toContain(e(__('billing.pending_payment_title')))
        ->toContain($newest->public_id)
        ->toContain($newest->expires_at->toIso8601String())
        ->not->toContain($older->public_id);
});

it('offers no pending block when the account has no resumable payment', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $content = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($content)->toContain('pending: null');
});

it('refuses to resume an intent whose merchant reference was never stored', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user, 'click', ['metadata' => ['provider_binding' => ['transaction_param' => '']]]);

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);
});

it('refuses to resume an international-rail payment, whose link lives at the provider', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    \App\Models\PaymentProvider::query()->updateOrCreate(
        ['code' => 'lemon_squeezy'],
        ['name' => 'Lemon Squeezy', 'is_active' => true],
    );
    $intent = pendingIntentFor($user, 'lemon_squeezy');

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);
});

it('refuses to resume a licence payment an organization owner left unfinished', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);
    $intent->forceFill(['organization_subscription_id' => 1])->save();

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);

    $content = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($content)->toContain('pending: null');
});

it('refuses to resume once the purchase has been paid on another rail', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);

    $settled = pendingIntentFor($user, 'paynet');
    $settled->payment->forceFill(['status' => 'paid'])->save();

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);

    $content = $this->actingAs($user)->get('/uz/checkout/panel')->assertOk()->getContent();

    expect($content)->toContain('pending: null');
});

it('refuses to resume when an order opened earlier is paid later', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $earlier = pendingIntentFor($user, 'paynet');

    $this->travel(5)->minutes();
    $intent = pendingIntentFor($user);

    $this->travel(1)->minutes();
    $earlier->payment->forceFill(['status' => 'paid'])->save();

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);
});

it('records no second checkout start when a payment is resumed', function (): void {
    $recorded = [];
    $this->partialMock(\App\Services\Analytics\DailyAnalyticsService::class, function ($mock) use (&$recorded): void {
        $mock->shouldReceive('recordUserEvent')->andReturnUsing(
            function (string $event, $user = null, ?string $context = null) use (&$recorded): void {
                $recorded[] = $event;
            },
        );
    });

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertOk();

    expect($recorded)->not->toContain(\App\Services\Analytics\DailyAnalyticsService::EVENT_CHECKOUT_START);
});

it('keeps the resume route behind the impersonation guard every billing write carries', function (): void {
    $route = collect(app('router')->getRoutes())
        ->first(fn ($route): bool => $route->getName() === 'checkout.resume');

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('impersonation.critical')
        ->and($route->gatherMiddleware())->toContain('throttle:billing.checkout_resume');
});

it('shows the refusal on the provider return page when the session has expired', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user, 'click', ['expires_at' => now()->subMinute()]);

    $this->actingAs($user)
        ->from('/uz/payments/return/click?intent='.$intent->public_id)
        ->post('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertRedirect('/uz/payments/return/click?intent='.$intent->public_id)
        ->assertSessionHasErrors('intent');
});

it('refuses to resume while a provider-managed subscription holds the account', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);

    \App\Models\Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $intent->plan_id,
        'status' => 'active',
        'provider_subscription_id' => 'ls-sub-1',
        'auto_renew' => true,
        'cancel_at_period_end' => false,
        'current_period_started_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus(422);
});
