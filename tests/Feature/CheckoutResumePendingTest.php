<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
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

it('keeps a personal order resumable when a school licence payment settles after it', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);

    pendingIntentFor($user, 'paynet')->payment->forceFill(['status' => 'paid', 'organization_subscription_id' => 1])->save();

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertOk();
});

function promoOrderFor(User $user, int $usesCount, ?int $maxUses, int $redeemedByUser): PaymentIntent
{
    $promo = PromoCode::query()->create(['code' => 'RESUME10', 'type' => 'percent', 'value_minor' => 1000, 'currency' => 'UZS', 'max_uses' => $maxUses, 'per_user_limit' => 1, 'is_active' => true]);
    $promo->forceFill(['uses_count' => $usesCount])->save();
    $intent = pendingIntentFor($user);
    $intent->forceFill(['metadata' => array_merge($intent->metadata, ['promo' => ['id' => $promo->getKey()]])])->save();

    for ($index = 0; $index < $redeemedByUser; $index++) {
        PromoCodeRedemption::query()->create(['promo_code_id' => $promo->getKey(), 'user_id' => $user->getKey(), 'plan_id' => $intent->plan_id, 'code' => $promo->code, 'amount_before_minor' => 0, 'discount_amount_minor' => 0, 'amount_after_minor' => 0, 'redeemed_at' => now()]);
    }

    return $intent;
}

it('resumes a promo order only while the code still has room', function (int $usesCount, ?int $maxUses, int $redeemedByUser, int $status): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = promoOrderFor($user, $usesCount, $maxUses, $redeemedByUser);

    $this->actingAs($user)
        ->postJson('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertStatus($status);
})->with([
    'global limit reached' => [5, 5, 0, 422],
    'per-user limit reached' => [1, 5, 1, 422],
    'limits free' => [4, 5, 0, 200],
]);

function refusedUpgradeOrder(User $user): PaymentIntent
{
    $intent = pendingIntentFor($user);
    $intent->forceFill(['metadata' => array_merge($intent->metadata, ['proration_credit_minor' => 100])])->save();

    return $intent;
}

it('shows an order confirmation would refuse as expired, with a way to start over', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = refusedUpgradeOrder($user);

    $this->actingAs($user)
        ->get('/uz/payments/return/click?intent='.$intent->public_id)
        ->assertOk()
        ->assertSee(__('billing.result.expired.title', [], 'uz'))
        ->assertSee(__('billing.result.cta_restart', [], 'uz'))
        ->assertSee('/uz/pricing', false)
        ->assertDontSee(__('billing.result.pending.message', [], 'uz'));
});

it('never calls an order expired while money may already be on its way', function (string $case): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    if ($case === 'overtaken') {
        $intent = pendingIntentFor($user);
        pendingIntentFor($user, 'paynet')->payment->forceFill(['status' => 'paid'])->save();
    } else {
        $intent = refusedUpgradeOrder($user);
        PaymentTransaction::query()->create(['payment_id' => $intent->payment->getKey(), 'provider_id' => $intent->provider_id, 'external_id' => 'click-trans-9', 'type' => 'charge', 'status' => 'prepared', 'amount_minor' => (int) $intent->amount_minor]);
    }

    $this->actingAs($user)
        ->get('/uz/payments/return/click?intent='.$intent->public_id)
        ->assertOk()
        ->assertSee(__('billing.result.'.($case === 'overtaken' ? 'overtaken' : 'pending').'.title', [], 'uz'))
        ->assertDontSee(__('billing.result.expired.title', [], 'uz'));
})->with(['overtaken', 'charge opened']);

it('shows the resume refusal on the result page although nothing is resumable', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = refusedUpgradeOrder($user);
    $page = '/uz/payments/return/click?intent='.$intent->public_id;

    $this->actingAs($user)
        ->followingRedirects()
        ->from($page)
        ->post('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertOk()
        ->assertSee(__('billing.errors.payment_session_expired', [], 'uz'));
});

function mainContent(string $html): string
{
    return Illuminate\Support\Str::betweenFirst($html, '<div class="dashboard-page">', '</section>');
}

it('calls an order overtaken by the buyer\'s other order neither expired nor payable', function (string $kind): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    if ($kind === 'promo') {
        $older = promoOrderFor($user, 0, null, 0);
    } else {
        $older = refusedUpgradeOrder($user);
    }

    $this->travel(1)->minutes();
    $newer = pendingIntentFor($user);
    $newer->forceFill(['metadata' => $older->metadata])->save();
    $newer->payment->forceFill(['status' => 'paid'])->save();

    if ($kind === 'promo') {
        PromoCodeRedemption::query()->create(['promo_code_id' => data_get($older->metadata, 'promo.id'), 'user_id' => $user->getKey(), 'plan_id' => $older->plan_id, 'payment_intent_id' => $newer->getKey(), 'code' => 'RESUME10', 'amount_before_minor' => 0, 'discount_amount_minor' => 0, 'amount_after_minor' => 0, 'redeemed_at' => now()]);
    }

    $main = mainContent($this->actingAs($user)->get('/uz/payments/return/click?intent='.$older->public_id)->assertOk()->assertViewHas('state', 'overtaken')->getContent());

    expect($main)
        ->toContain(e(__('billing.result.overtaken.message', [], 'uz')))
        ->toContain('/uz/payments"')
        ->not->toContain('/pricing')
        ->not->toContain(e(__('billing.result.expired.title', [], 'uz')));

    $this->postJson('/uz/checkout/resume', ['intent' => $older->public_id])
        ->assertStatus(422)
        ->assertJsonPath('errors.intent.0.message', __('billing.errors.order_overtaken'));
})->with(['promo', 'upgrade']);

it('calls a refused order with no later purchase of the buyer expired', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = promoOrderFor($user, 5, 5, 0);

    $this->actingAs($user)
        ->get('/uz/payments/return/click?intent='.$intent->public_id)
        ->assertOk()
        ->assertViewHas('state', 'expired');
});

it('offers the plans instead of a refresh once resuming a pending order was refused', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user, 'click', ['expires_at' => now()->subMinute()]);
    $page = '/uz/payments/return/click?intent='.$intent->public_id;

    $before = mainContent($this->actingAs($user)->get($page)->getContent());
    $after = mainContent($this->followingRedirects()->from($page)->post('/uz/checkout/resume', ['intent' => $intent->public_id])->assertOk()->assertViewHas('state', 'pending')->getContent());

    expect($before)->toContain(e(__('billing.result.cta_refresh', [], 'uz')))->not->toContain('/uz/pricing')
        ->and($after)->toContain('/uz/pricing')
        ->toContain(e(__('billing.result.cta_restart', [], 'uz')))
        ->not->toContain(e(__('billing.result.cta_refresh', [], 'uz')));
});

it('does not send a buyer to a new purchase while the provider holds the payment', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = pendingIntentFor($user);
    PaymentTransaction::query()->create(['payment_id' => $intent->payment->getKey(), 'provider_id' => $intent->provider_id, 'external_id' => 'click-trans-10', 'type' => 'charge', 'status' => 'prepared', 'amount_minor' => (int) $intent->amount_minor]);

    $response = $this->actingAs($user)->followingRedirects()
        ->from('/uz/payments/return/click?intent='.$intent->public_id)
        ->post('/uz/checkout/resume', ['intent' => $intent->public_id])
        ->assertOk()
        ->assertViewHas('state', 'pending')
        ->assertDontSee(__('billing.errors.payment_session_expired', [], 'uz'));

    expect(mainContent($response->getContent()))->not->toContain('/uz/pricing')
        ->toContain(e(__('billing.result.cta_refresh', [], 'uz')));
});
