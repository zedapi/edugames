<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\RefundRules;
use App\Services\Billing\RefundService;
use App\Services\Billing\WebhookAuditService;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\RefundRequestTestSupport;
use Tests\Support\StoredProviderPayloads;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

it('activates a paid order exactly once when the same webhook is replayed', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $payload = LemonSqueezyTestSupport::orderCreated($intent);

    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'activated');
    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'replayed');

    expect($intent->fresh()->status)->toBe('paid')
        ->and($intent->fresh()->payment->status)->toBe(PaymentStatus::Paid)
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(PaymentTransaction::query()->where('type', 'charge')->count())->toBe(1);
});

it('grants nothing for an order that is not paid', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, ['status' => 'pending']))
        ->assertOk()
        ->assertJsonPath('result', 'order_not_paid');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0)
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

it('rejects a body that no longer matches its signature', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $payload = LemonSqueezyTestSupport::orderCreated($intent);
    $signature = LemonSqueezyTestSupport::signature($payload);

    $tampered = $payload;
    $tampered['data']['attributes']['total'] = (int) $intent->amount_minor - 1000;

    LemonSqueezyTestSupport::post($this, $tampered, $signature)->assertStatus(401);

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('rejects every webhook while the signing secret is unset', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $payload = LemonSqueezyTestSupport::orderCreated($intent);
    $signature = LemonSqueezyTestSupport::signature($payload);

    // Absence is never permission: the signature is the only authentication this
    // provider offers, so an empty secret must refuse rather than skip the check.
    config(['edugames.payments.lemon_squeezy.signing_secret' => '']);

    LemonSqueezyTestSupport::post($this, $payload, $signature)->assertStatus(401);
    LemonSqueezyTestSupport::post($this, $payload, hash_hmac('sha256', (string) json_encode($payload), ''))
        ->assertStatus(401);

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('refuses a test-mode payload in production', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $payload = LemonSqueezyTestSupport::orderCreated($intent, [], ['test_mode' => true]);

    app()->detectEnvironment(fn (): string => 'production');

    LemonSqueezyTestSupport::post($this, $payload)->assertStatus(400);

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

/**
 * ARCH-07: the hosted page can outlive the intent's own 60-minute window. The buyer paid,
 * so the expired status must not be what refuses the activation.
 */
it('activates an intent that expired while the hosted checkout was open', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    $intent->forceFill(['status' => 'expired', 'expires_at' => now()->subHour()])->save();
    $intent->payment?->forceFill(['status' => PaymentStatus::Expired->value])->save();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))
        ->assertOk()
        ->assertJsonPath('result', 'activated');

    expect($intent->fresh()->status)->toBe('paid')
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', 'active')->count())->toBe(1);
});

/**
 * ARCH-18: the tier is never inferred from the amount, so a variant belonging to another
 * plan must refuse even though the binding and the total both match.
 */
it('activates nothing when the order item names another plan variant', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    $payload = LemonSqueezyTestSupport::orderCreated($intent, [
        'first_order_item' => ['variant_id' => (int) LemonSqueezyTestSupport::PLAN_PRICES['vip']['variant']],
    ]);

    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'variant_mismatch');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0)
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

it('activates nothing when the charged amount differs from the intent amount', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    $payload = LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor + 1,
        'total' => (int) $intent->amount_minor + 1,
    ]);

    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'amount_mismatch');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0)
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

/**
 * The provider bills the card in whole US cents and converts the UZS report back through
 * its own `currency_rate`, so a genuine payment deviates by up to one cent's worth of
 * tiyin (observed live 2026-09-05: +661 and -5800 tiyin). Within that bound the order
 * activates; beyond it, or without the rate, the mismatch still refuses.
 */
it('activates an order whose total drifts within one converted cent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'plus');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor + 661,
        'total' => (int) $intent->amount_minor + 661,
        'currency_rate' => '0.00008478',
    ]))->assertOk()->assertJsonPath('result', 'activated');

    expect($intent->fresh()->status)->toBe('paid')
        ->and((int) $intent->fresh()->payment->amount_minor)->toBe((int) $intent->amount_minor);
});

it('activates nothing when the drift exceeds one converted cent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'plus');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor - 12000,
        'total' => (int) $intent->amount_minor - 12000,
        'currency_rate' => '0.00008478',
    ]))->assertOk()->assertJsonPath('result', 'amount_mismatch');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0);
});

it('activates nothing for a drifted total when the payload carries no currency rate', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'plus');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor + 661,
        'total' => (int) $intent->amount_minor + 661,
    ]))->assertOk()->assertJsonPath('result', 'amount_mismatch');

    expect($intent->fresh()->status)->toBe('pending');
});

it('caps the drift tolerance at one percent whatever the rate claims', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'plus');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor - 100000,
        'total' => (int) $intent->amount_minor - 100000,
        'currency_rate' => '0.00000001',
    ]))->assertOk()->assertJsonPath('result', 'amount_mismatch');

    expect($intent->fresh()->status)->toBe('pending');
});

/**
 * The merchant of record may add tax on top of `custom_price`, so a genuinely paid order
 * arrives with a `total` above `amount_minor`. What is asserted is the untaxed figure;
 * refusing the taxed total would refuse a charge the buyer already made.
 */
it('activates a taxed order whose untaxed amount matches the intent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $tax = 45000;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor,
        'tax' => $tax,
        'total' => (int) $intent->amount_minor + $tax,
    ]))->assertOk()->assertJsonPath('result', 'activated');

    // The platform records what it asked for; the provider keeps the tax it collected.
    expect($intent->fresh()->status)->toBe('paid')
        ->and((int) $intent->fresh()->payment->amount_minor)->toBe((int) $intent->amount_minor)
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

/**
 * The live store prices tax-inclusively: an EU buyer's VAT sits inside `total`, so the
 * order shape below (2026-10-11, PL 23%) is a full payment, not a short one.
 */
it('activates a tax-inclusive order whose total matches the intent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $total = (int) $intent->amount_minor - 4094;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => $total,
        'tax' => intdiv($total * 23, 123),
        'tax_rate' => 23,
        'tax_inclusive' => true,
        'currency_rate' => '0.00008403',
        'total' => $total,
    ]))->assertOk()->assertJsonPath('result', 'activated');

    expect($intent->fresh()->status)->toBe('paid')
        ->and((int) $intent->fresh()->payment->amount_minor)->toBe((int) $intent->amount_minor)
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('reads a non-true tax_inclusive flag as tax added on top', function (mixed $flag): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $total = (int) $intent->amount_minor;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => $total,
        'tax' => intdiv($total * 23, 123),
        'tax_inclusive' => $flag,
        'currency_rate' => '0.00008403',
        'total' => $total,
    ]))->assertOk()->assertJsonPath('result', 'amount_mismatch');

    expect($intent->fresh()->status)->toBe('pending');
})->with([
    'false' => [false],
    'string true' => ['true'],
    'integer one' => [1],
    'null' => [null],
]);

it('activates nothing for a tax-inclusive order whose total is short of the intent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $total = (int) $intent->amount_minor - 100000;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => $total,
        'tax' => intdiv($total * 23, 123),
        'tax_inclusive' => true,
        'currency_rate' => '0.00008403',
        'total' => $total,
    ]))->assertOk()->assertJsonPath('result', 'amount_mismatch');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0);
});

/**
 * SEC-06's other half: an order that matches neither the untaxed nor the taxed reading is
 * still refused, so the tax fallback cannot be used to smuggle a smaller charge through.
 */
it('activates nothing when a tax field is what makes the totals add up to less', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor - 100000,
        'tax' => 100000,
        'total' => (int) $intent->amount_minor,
    ]))->assertOk()->assertJsonPath('result', 'amount_mismatch');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0);
});

/**
 * CR-01 / SEC-06: a discount applied on the hosted page leaves `subtotal` at the price
 * this platform asked for while `total` falls to what the card was actually charged.
 * Reading the untouched `subtotal` would activate the full plan for less money.
 */
it('activates nothing for an order a provider-side discount lowered', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $discount = 900000;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor,
        'discount_total' => $discount,
        'tax' => 0,
        'total' => (int) $intent->amount_minor - $discount,
    ]))->assertOk()->assertJsonPath('result', 'amount_mismatch');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Subscription::query()->count())->toBe(0)
        ->and(PaymentTransaction::query()->count())->toBe(0);
});

/**
 * CR-03: `subscription_created` is the only event carrying the checkout binding, so it is
 * the one that has to persist the durable key every later event resolves by.
 */
it('persists the durable provider keys and the renewal date when the subscription is created', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $renewsAt = now()->addMonths(6)->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-created-1', [
        'renews_at' => $renewsAt->copy()->utc()->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'subscription_linked');

    $subscription = Subscription::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($subscription->provider_subscription_id)->toBe('sub-created-1')
        ->and($subscription->provider_customer_id)->toBe('555001')
        ->and((bool) $subscription->auto_renew)->toBeTrue()
        ->and($subscription->isProviderManaged())->toBeTrue()
        ->and($subscription->renews_at->equalTo($renewsAt))->toBeTrue()
        ->and($subscription->current_period_ends_at->equalTo($renewsAt))->toBeTrue();
});

/**
 * The order confirmation owns activation, so a creation event that overtakes it has no
 * local row to hold the key: the provider is asked to redeliver rather than the key being
 * dropped.
 */
it('asks the provider to redeliver a subscription created before its order arrived', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-early-1'))
        ->assertStatus(503);

    expect(Subscription::query()->count())->toBe(0)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('received');

    // The redelivery after the order lands is what links the row.
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-early-1'))
        ->assertOk()
        ->assertJsonPath('result', 'subscription_linked');

    expect(Subscription::query()->where('provider_subscription_id', 'sub-early-1')->count())->toBe(1);
});

/**
 * The hosted checkout's `custom_price` sets the first charge only: the subscription item
 * stays bound to the variant's own price record, and that record is what the next period
 * bills. The offer publishes that the renewal takes the same amount again, so a binding
 * naming another figure is reported at `error`, which is the level a production
 * `LOG_LEVEL` still keeps.
 */
it('reports a bound price record that renews at a different amount than the charge', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $chargedMinor = (int) $intent->amount_minor;
    $boundMinor = $chargedMinor + 1_900_000;

    Http::fake([
        'api.lemonsqueezy.com/v1/prices/*' => Http::response([
            'data' => ['id' => 'price-9001', 'attributes' => ['unit_price' => $boundMinor]],
        ], 200),
    ]);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-price-drift-1', [
        'first_subscription_item' => ['price_id' => 'price-9001'],
    ]))->assertOk()->assertJsonPath('result', 'subscription_linked');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.price_binding_drift'
            && (int) ($context['charged_minor'] ?? 0) === $chargedMinor
            && (int) ($context['renews_on_minor'] ?? 0) === $boundMinor)
        ->once();

    // The detector reports; it never changes the answer the webhook gives.
    $subscription = Subscription::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($subscription->provider_subscription_id)->toBe('sub-price-drift-1')
        ->and($subscription->provider_customer_id)->toBe('555001')
        ->and($subscription->isProviderManaged())->toBeTrue()
        ->and($user->activeSubscription()->exists())->toBeTrue();
});

/**
 * SR-01 (`reports/full-audit/2026-09-28-senior-review.md`): the drift lookup is a provider call
 * with a five-second timeout, so it runs after the subscription row lock is released rather than
 * inside the transaction that holds it.
 */
it('looks the bound price up only after the subscription transaction has committed', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $baseLevel = DB::transactionLevel();
    $levelsAtCall = [];

    Http::fake([
        'api.lemonsqueezy.com/v1/prices/*' => function () use (&$levelsAtCall, $intent) {
            $levelsAtCall[] = DB::transactionLevel();

            return Http::response(['data' => ['id' => 'price-9003', 'attributes' => ['unit_price' => (int) $intent->amount_minor]]], 200);
        },
    ]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-price-unlocked-1', [
        'first_subscription_item' => ['price_id' => 'price-9003'],
    ]))->assertOk()->assertJsonPath('result', 'subscription_linked');

    expect($levelsAtCall)->toBe([$baseLevel]);
});

/**
 * The healthy binding: the price record the renewal will bill names the amount just
 * charged, so the delivery passes without a word.
 */
it('reports nothing when the bound price record matches the charged amount', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    Http::fake([
        'api.lemonsqueezy.com/v1/prices/*' => Http::response([
            'data' => ['id' => 'price-9002', 'attributes' => ['unit_price' => (int) $intent->amount_minor]],
        ], 200),
    ]);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-price-equal-1', [
        'first_subscription_item' => ['price_id' => 'price-9002'],
    ]))->assertOk()->assertJsonPath('result', 'subscription_linked');

    // Silence only counts as agreement once the binding was actually read.
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'prices/price-9002'));

    Log::shouldNotHaveReceived(
        'error',
        fn (mixed $message, mixed $context = null): bool => $message === 'billing.lemon_squeezy.price_binding_drift',
    );
    Log::shouldNotHaveReceived(
        'warning',
        fn (mixed $message, mixed $context = null): bool => $message === 'billing.lemon_squeezy.price_binding_unverified',
    );
});

/**
 * An unread binding is not a matching binding. The provider refusing the lookup is
 * recorded as unverified, and the subscription still links: the detector observes the
 * rail, it does not gate it.
 */
it('records the price binding as unverified when the provider call fails and still links', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    Http::fake(['api.lemonsqueezy.com/v1/prices/*' => Http::response([], 503)]);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-price-unverified-1', [
        'first_subscription_item' => ['price_id' => 'price-9003'],
    ]))->assertOk()->assertJsonPath('result', 'subscription_linked');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.price_binding_unverified'
            && (string) ($context['price_id'] ?? '') === 'price-9003')
        ->once();

    Log::shouldNotHaveReceived(
        'error',
        fn (mixed $message, mixed $context = null): bool => $message === 'billing.lemon_squeezy.price_binding_drift',
    );

    $subscription = Subscription::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($subscription->provider_subscription_id)->toBe('sub-price-unverified-1')
        ->and($user->activeSubscription()->exists())->toBeTrue();
});

/**
 * ARCH-21: the provider posts with no session and no token. The suite skips CSRF while the
 * environment is `testing`, so the exception is proven against the middleware itself with
 * the environment flipped, and a route outside the list is the control.
 */
it('excepts the webhook path from CSRF while a sibling web route stays protected', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $middleware = app(ValidateCsrfToken::class);
    $next = fn (): Response => new Response('ok');

    $webhook = Request::create(LemonSqueezyTestSupport::WEBHOOK_URI, 'POST');
    $webhook->setLaravelSession(app('session.store'));

    expect($middleware->handle($webhook, $next)->getStatusCode())->toBe(200);

    $protected = Request::create('/uz/checkout', 'POST');
    $protected->setLaravelSession(app('session.store'));

    expect(fn () => $middleware->handle($protected, $next))->toThrow(TokenMismatchException::class);
});

it('records a failed renewal in-app, keeps access and sends no mail of its own', function (): void {
    Mail::fake();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal'],
        'inv-failed-1',
    ))->assertOk()->assertJsonPath('result', 'past_due_recorded');

    $notification = Notification::query()->where('type', 'warning')->latest('id')->first();

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::PastDue->value)
        ->and($subscription->fresh()->grantsAccess())->toBeTrue()
        ->and($notification)->not->toBeNull()
        ->and($notification->title)->toBe(__('notifications.billing.renewal_failed_title', [], (string) $user->locale))
        ->and($notification->title)->not->toContain('notifications.billing')
        ->and($notification->message_key)->toBe('notifications.billing.renewal_failed_message')
        ->and($notification->message)->toBe(__('notifications.billing.renewal_failed_message', $notification->params, (string) $user->locale))
        ->and(NotificationRecipient::query()
            ->where('notification_id', $notification->getKey())
            ->where('user_id', $user->getKey())
            ->count())->toBe(1);

    // O-41: the provider already e-mails the customer through its own retry cycle.
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('notifies the buyer once when the same failed invoice arrives on two deliveries', function (): void {
    Mail::fake();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    $delivery = LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'updated_at' => '2026-09-08T10:00:00.000000Z'],
        'inv-failed-retry',
    );

    $retry = $delivery;
    $retry['data']['attributes']['updated_at'] = '2026-09-08T10:07:00.000000Z';
    $retry['meta']['webhook_id'] = 'wh-9002';

    LemonSqueezyTestSupport::post($this, $delivery)->assertOk()->assertJsonPath('result', 'past_due_recorded');
    $retryResponse = LemonSqueezyTestSupport::post($this, $retry)->assertOk();

    $notices = Notification::query()
        ->where('title', __('notifications.billing.renewal_failed_title', [], (string) $user->locale))
        ->pluck('id');

    expect($notices)->toHaveCount(1)
        ->and(NotificationRecipient::query()
            ->whereIn('notification_id', $notices)
            ->where('user_id', $user->getKey())
            ->count())->toBe(1)
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::PastDue->value)
        ->and($subscription->fresh()->grantsAccess())->toBeTrue()
        ->and(WebhookEvent::query()
            ->where('status', 'processed')
            ->get()
            ->filter(fn (WebhookEvent $event): bool => $event->eventName() === 'subscription_payment_failed')
            ->count())->toBe(2);

    $retryResponse->assertJsonPath('result', 'past_due_already_notified');

    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('records no second payment for the initial invoice and one renewal payment for a renewal invoice', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    // Only a date the paired `subscription_updated` has already advanced settles the
    // renewal locally, so the fixture is that event rather than a column write.
    $renewsAt = now()->addMonths(6)->startOfSecond();
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription, $renewsAt);

    $subscriptionId = (string) $subscription->provider_subscription_id;
    $total = (int) $intent->amount_minor;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        $subscriptionId,
        ['billing_reason' => 'initial', 'total' => $total, 'identifier' => 'INV-initial'],
        'inv-initial-1',
    ))->assertOk()->assertJsonPath('result', 'billing_reason_not_renewal');

    expect(Payment::query()->count())->toBe(1)
        ->and(PaymentIntent::query()->count())->toBe(1);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        $subscriptionId,
        ['billing_reason' => 'renewal', 'total' => $total, 'identifier' => 'INV-renewal'],
        'inv-renewal-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $renewalIntent = PaymentIntent::query()->latest('id')->firstOrFail();

    expect(Payment::query()->count())->toBe(2)
        ->and(PaymentIntent::query()->count())->toBe(2)
        ->and($renewalIntent->metadata['renewal_origin'] ?? null)->toBeTrue()
        ->and($renewalIntent->metadata['change_type'] ?? null)->toBe('renewal')
        ->and($renewalIntent->metadata['legacy_origin'] ?? null)->toBeNull()
        // A charge that already happened must never be swept by billing:expire-pending.
        ->and($renewalIntent->expires_at)->toBeNull()
        ->and($renewalIntent->status)->toBe('paid')
        // The provider owns the period end: it is the payload's renews_at, not now + months.
        ->and($subscription->fresh()->current_period_ends_at->equalTo($renewsAt))->toBeTrue()
        ->and($subscription->fresh()->ends_at->equalTo($renewsAt))->toBeTrue();
});

/**
 * O-62, which narrows ARCH-39 to what it was always about. A refund issued in the provider
 * dashboard is the only settlement this rail has while the reversal contract is uncertified,
 * and when it returns the whole charge the owner ruled that the access that charge bought
 * ends with it: the same terminal writer the local path takes, with the provider-side cancel
 * paired to the write so the card is not charged again for a plan nobody holds. What decides
 * it is the charge, not the event: a refunded renewal cycle keeps the subscription running
 * (the sibling below at the invoice charge, and the published refund policy), and a partial
 * refund keeps access too (the partial-movement sibling).
 */
it('ends the subscription and cancels it at the provider when a dashboard refund returns the whole first charge', function (string $event): void {
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response(['data' => ['attributes' => ['status' => 'cancelled']]], 200)]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-refund-1'))
        ->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $payment = $intent->fresh()->payment;
    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();

    expect($subscription->grantsAccess())->toBeTrue();

    LemonSqueezyTestSupport::post($this, [
        'meta' => ['event_name' => $event, 'test_mode' => false],
        'data' => [
            'type' => 'orders',
            'id' => 'order-refund-1',
            'attributes' => [
                'identifier' => 'ORD-order-refund-1',
                'customer_id' => 555001,
                'refunded_amount' => (int) $payment->amount_minor,
                'total' => (int) $payment->amount_minor,
            ],
        ],
    ])->assertOk()->assertJsonPath('result', 'refund_recorded');

    $refund = PaymentTransaction::query()->where('type', 'refund')->firstOrFail();
    $after = $subscription->fresh();

    expect($refund->amount_minor)->toBe((int) $payment->amount_minor)
        ->and($refund->status)->toBe('refunded')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($after->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($after->grantsAccess())->toBeFalse()
        ->and($user->activeSubscription()->exists())->toBeFalse()
        ->and((int) $after->plan_id)->toBe((int) $freePlan->getKey())
        ->and($after->auto_renew)->toBeFalse()
        ->and($after->cancelled_at)->not->toBeNull();

    // The local row is terminal either way; the pairing is what keeps the provider from
    // renewing a subscription this platform just closed.
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && str_contains($request->url(), '/subscriptions/sub-2001'));
})->with(['order_refunded', 'subscription_payment_refunded']);

it('never resolves a plan from the amount for a provider-origin renewal', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    // A renewal charged at the price of another tier still belongs to the plan the
    // subscription holds, never to the plan whose list price the amount happens to match.
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => (int) Plan::query()->where('code', 'vip')->value('price_minor'),
            'identifier' => 'INV-mispriced',
        ],
        'inv-mispriced-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $renewalIntent = PaymentIntent::query()->latest('id')->firstOrFail();

    expect((string) $renewalIntent->plan->code)->toBe('premium')
        ->and((string) $subscription->fresh()->plan->code)->toBe('premium');
});

/**
 * SEC-01: one key per resource answered every later `subscription_updated` `replayed`, so
 * the state change it carried — a dunning-exhausted subscription, a pause that ends access
 * — never landed. An identical resend must still dedupe.
 */
it('replays an identical delivery but still processes a later state change of the same subscription', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscriptionId = (string) $subscription->provider_subscription_id;

    $active = LemonSqueezyTestSupport::subscriptionEvent('subscription_updated', $subscriptionId, [
        'status' => 'active',
        'renews_at' => now()->addMonths(3)->startOfSecond()->toIso8601ZuluString(),
    ]);

    LemonSqueezyTestSupport::post($this, $active)->assertOk()->assertJsonPath('result', 'subscription_synced');
    LemonSqueezyTestSupport::post($this, $active)->assertOk()->assertJsonPath('result', 'replayed');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        $subscriptionId,
        ['status' => 'unpaid', 'ends_at' => now()->subMinute()->toIso8601ZuluString()],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($user->activeSubscription()->exists())->toBeFalse()
        // The first charge keeps its own key: its replay may never grant twice.
        ->and(WebhookEvent::query()->where('status', 'processed')->count())->toBe(3);
});

/**
 * SEC-01's other half: `order_created` describes one act, so a resend of it collapses onto
 * the same key even though the body digest would make it unique.
 */
it('keeps one audit row for a replayed order and grants once', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $payload = LemonSqueezyTestSupport::orderCreated($intent);

    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'activated');
    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'replayed');

    expect(WebhookEvent::query()->count())->toBe(1)
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(1);
});

/**
 * SEC-05: `refunded_amount` is the order's running total, so recording it as a movement
 * files the whole sum a second time — over-recorded money flips the payment to `refunded`
 * and revokes an entitlement the buyer only partly gave back.
 */
it('records only the movement of a second partial refund of the same order', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-partial-1'))
        ->assertOk();

    $payment = $intent->fresh()->payment;
    $charged = (int) $payment->amount_minor;
    $first = intdiv($charged, 4);
    $subscription = Subscription::query()->where('user_id', $user->getKey())->firstOrFail();
    $statusBefore = $subscription->statusValue();

    $refundEvent = fn (int $cumulative): array => [
        'meta' => ['event_name' => 'order_refunded', 'test_mode' => false],
        'data' => [
            'type' => 'orders',
            'id' => 'order-partial-1',
            'attributes' => [
                'identifier' => 'ORD-order-partial-1',
                'refunded_amount' => $cumulative,
                'total' => $charged,
            ],
        ],
    ];

    LemonSqueezyTestSupport::post($this, $refundEvent($first))->assertOk()->assertJsonPath('result', 'refund_recorded');
    // The identical resend is the delivery that must change nothing.
    LemonSqueezyTestSupport::post($this, $refundEvent($first))->assertOk()->assertJsonPath('result', 'replayed');
    LemonSqueezyTestSupport::post($this, $refundEvent($first * 2))->assertOk()->assertJsonPath('result', 'refund_recorded');

    $refunds = PaymentTransaction::query()->where('type', 'refund')->orderBy('id')->get();

    expect($refunds)->toHaveCount(2)
        ->and((int) $refunds[0]->amount_minor)->toBe($first)
        ->and((int) $refunds[1]->amount_minor)->toBe($first)
        ->and((int) $refunds->sum('amount_minor'))->toBe($first * 2)
        // Two quarters of the charge is not the whole charge: access stays. The row count
        // is not the boundary — QA-03 — the entitlement the `covered` threshold decides is.
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->statusValue())->toBe($statusBefore)
        ->and($subscription->fresh()->grantsAccess())->toBeTrue()
        ->and($subscription->fresh()->plan_id)->toBe($subscription->plan_id)
        ->and($user->activeSubscription()->exists())->toBeTrue();
});

/**
 * DB-02: a renewal that failed after its intent was written must be finished by the retry.
 * The guard is a confirmed charge, so a pending intent is resumed instead of being answered
 * "already recorded" over a payment nobody granted.
 */
it('finishes a renewal whose first delivery failed after the intent was written', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $renewsAt = now()->addMonths(6)->startOfSecond();
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription, $renewsAt);

    // The state the interrupted delivery left behind: intent and payment written, nothing
    // confirmed, and no sweeper that can reach a renewal intent with no expiry.
    $stranded = app(CheckoutService::class)->createProviderOriginIntent(
        $user,
        $subscription->plan,
        'lemon_squeezy',
        (int) $intent->amount_minor,
        ['subscription_id' => (string) $subscription->provider_subscription_id],
        'INV-resumed',
        null,
        true,
        null,
        'UZS',
    );

    expect($stranded->status)->toBe('pending');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-resumed'],
        'inv-resumed-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect($stranded->fresh()->status)->toBe('paid')
        ->and($stranded->fresh()->payment->status)->toBe(PaymentStatus::Paid)
        // No second intent: the interrupted one is the one that gets finished.
        ->and(PaymentIntent::query()->count())->toBe(2)
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(2);
});

/**
 * DB-05: a renewal invoice carries no period of its own. When the paired subscription event
 * has not arrived, the date is read from the provider rather than left on the old one the
 * subscriber's access expires on.
 */
it('reads the renewed period from the provider when the stored one is stale', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription->forceFill(['renews_at' => null, 'current_period_ends_at' => now()->subDay(), 'ends_at' => now()->subDay()])->save();

    $renewsAt = now()->addMonths(3)->startOfSecond();

    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([
            'data' => ['id' => 'sub-2001', 'attributes' => ['renews_at' => $renewsAt->copy()->utc()->toIso8601ZuluString()]],
        ], 200),
    ]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-period'],
        'inv-period-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect($subscription->fresh()->renews_at->equalTo($renewsAt))->toBeTrue()
        ->and($subscription->fresh()->current_period_ends_at->equalTo($renewsAt))->toBeTrue()
        ->and($user->activeSubscription()->exists())->toBeTrue();
});

/**
 * The same path when the provider cannot be reached: the money is recorded, the event stays
 * unprocessed, and the provider redelivers rather than the period being closed over a date
 * that already passed.
 */
it('holds a renewal event unprocessed while the renewed period cannot be resolved', function (): void {
    Queue::fake();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription->forceFill(['renews_at' => null])->save();

    $renewsAt = now()->addMonths(3)->startOfSecond();

    // The provider is unreachable for the first delivery and answers the redelivery.
    Http::fakeSequence('api.lemonsqueezy.com/v1/subscriptions/*')
        ->push([], 503)
        ->push(['data' => ['id' => 'sub-2001', 'attributes' => ['renews_at' => $renewsAt->copy()->utc()->toIso8601ZuluString()]]], 200);

    $event = LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-unresolved'],
        'inv-unresolved-1',
    );

    LemonSqueezyTestSupport::post($this, $event)->assertStatus(503);

    $audit = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($audit->status)->toBe('received')
        // The charge is recorded either way: the provider took the money.
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(2);

    // The redelivery finds the charge already recorded and finishes the period.
    LemonSqueezyTestSupport::post($this, $event)->assertOk()->assertJsonPath('result', 'renewal_already_recorded');

    expect(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(2)
        ->and($subscription->fresh()->current_period_ends_at->equalTo($renewsAt))->toBeTrue();

    // QA-04: one payment row is a proxy. What the buyer sees is the receipt and the
    // "premium activated" notice, so the redelivery is measured against those directly —
    // one of each per charge, the order's and the renewal's.
    $renewalPaymentId = (int) Payment::query()->latest('id')->value('id');

    expect(Notification::query()
        ->where('message_key', 'like', 'notifications.billing.payment_success%')
        ->count())->toBe(2)
        ->and(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(2)
        ->and(Queue::pushed(SendPaymentReceiptEmailJob::class)
            ->filter(fn (SendPaymentReceiptEmailJob $job): bool => $job->paymentId === $renewalPaymentId)
            ->count())->toBe(1);

    Queue::assertPushed(SendPaymentReceiptEmailJob::class, 2);
});

/**
 * SEC-04: the payload carries the provider's signed capability links — the customer portal,
 * the update-payment-method page, the receipt. None of them may reach a stored column.
 */
it('stores none of the provider capability links the payload carries', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    $payload = LemonSqueezyTestSupport::orderCreated($intent);
    $payload['data']['attributes']['urls'] = [
        'receipt' => 'https://app.lemonsqueezy.com/my-orders/SIGNED-RECEIPT-TOKEN',
    ];
    $payload['meta']['urls'] = ['customer_portal' => 'https://store.lemonsqueezy.com/billing?signature=SIGNED-PORTAL-TOKEN'];

    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'activated');

    $stored = StoredProviderPayloads::haystack(['webhook_events', 'payment_transactions', 'payment_intents']);

    expect($stored)->not->toContain('SIGNED-RECEIPT-TOKEN')
        ->not->toContain('SIGNED-PORTAL-TOKEN')
        ->not->toContain('customer_portal');
});

/**
 * CR-02: a settled refund returns the row to the free plan and a terminal status. A renewal
 * invoice arriving after it would record a charge and activate that free plan as a paid
 * one, so a terminal subscription refuses the renewal and writes nothing.
 */
it('records no renewal against a subscription a refund already ended', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();

    RefundRules::returnSubscriptionToFree($subscription, $freePlan, 'Refunded by support.');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-after-refund'],
        'inv-after-refund-1',
    ))->assertOk()->assertJsonPath('result', 'subscription_terminal');

    $after = $subscription->fresh();

    expect($after->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($after->plan_id)->toBe($freePlan->getKey())
        ->and($user->activeSubscription()->exists())->toBeFalse()
        // No renewal intent, no renewal payment: the charge is left in the audit row.
        ->and(PaymentIntent::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1);

    expect(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)->sole())
        ->severity->toBe(PaymentEvent::SEVERITY_ERROR)
        ->subscription_id->toBe($subscription->getKey());
});

it('reports a deferred renewal charge at error level once its subscription is refunded', function (): void {
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([], 500)]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-deferred'],
        'inv-deferred-1',
    ))->assertStatus(503);

    RefundRules::returnSubscriptionToFree($subscription->fresh(), Plan::query()->where('code', 'free')->firstOrFail(), 'Refunded by support.');
    $this->travel(6)->minutes();
    app(LemonSqueezyWebhookService::class)->settleDeferredEvents();

    expect(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)->sole())
        ->severity->toBe(PaymentEvent::SEVERITY_ERROR)
        ->subscription_id->toBe($subscription->getKey());
});

/**
 * `unpaid` is a suspension the provider can still recover, and when the card is updated the
 * `subscription_payment_success` for that charge can arrive before the `subscription_updated`
 * beside it, on an invoice issued before the suspension and paid after it. Refusing it as
 * terminal answers the delivery and drops the charge for good, so a charge paid no earlier than
 * the suspension is recorded, re-activates the row and stands the free grant
 * the suspension restored aside again; one older than it, or one that cannot be ordered, stays
 * refused (retro-11).
 */
it('records a renewal the provider recovered after suspending the subscription only when it is newer than the suspension', function (?int $paidOffsetMinutes, bool $recovers): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    app(FreeSubscriptionService::class)->ensure($user);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription($intent->fresh()->subscription);
    $suspendedAt = now()->startOfSecond();
    $renewsAt = now()->addMonth()->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent('subscription_updated', (string) $subscription->provider_subscription_id, [
        'status' => 'unpaid',
        'renews_at' => $renewsAt->copy()->utc()->toIso8601ZuluString(),
        'updated_at' => $suspendedAt->copy()->utc()->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'subscription_synced');

    $grant = Subscription::query()->where('user_id', $user->getKey())->where('source', FreeSubscriptionService::SOURCE)->sole();

    expect($subscription->fresh()->cancellation_reason)->toBe(Subscription::PROVIDER_SUSPENDED_REASON)
        ->and($grant->statusValue())->toBe(SubscriptionStatus::Active->value);

    $paidAt = $paidOffsetMinutes === null ? null : $suspendedAt->copy()->addMinutes($paidOffsetMinutes)->utc()->toIso8601ZuluString();
    $issuedAt = $paidOffsetMinutes === null ? null : $suspendedAt->copy()->subDays(3)->utc()->toIso8601ZuluString();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => (int) $intent->amount_minor,
            'identifier' => 'INV-recovered',
            'created_at' => $issuedAt,
            'updated_at' => $paidAt,
        ],
        'inv-recovered-1',
    ))->assertOk()->assertJsonPath('result', $recovers ? 'renewal_recorded' : 'subscription_terminal');

    $after = $subscription->fresh();

    expect(Payment::query()->where('subscription_id', $subscription->getKey())->where('status', PaymentStatus::Paid->value)->count())->toBe($recovers ? 2 : 1)
        ->and($after->statusValue())->toBe($recovers ? SubscriptionStatus::Active->value : SubscriptionStatus::Expired->value)
        ->and($after->cancellation_reason)->toBe($recovers ? null : Subscription::PROVIDER_SUSPENDED_REASON)
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($recovers ? $subscription->getKey() : $grant->getKey())
        ->and($grant->fresh()->statusValue())->toBe($recovers ? SubscriptionStatus::Cancelled->value : SubscriptionStatus::Active->value);
})->with([
    'paid after the suspension' => [1, true],
    'paid at the suspension time' => [0, true],
    'paid before the suspension' => [-1, false],
    'no readable time' => [null, false],
]);

/**
 * The `subscription_payment_success` sibling above refuses the same state. `past_due`
 * grants access, so a resent or late failure against a cancelled, expired or refunded row
 * would re-open a subscription no other path ever moves back.
 */
it('never returns a terminal subscription to an access-granting status on a failed renewal', function (string $terminal): void {
    Mail::fake();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription->forceFill(['status' => $terminal])->save();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal'],
        'inv-failed-'.$terminal,
    ))->assertOk()->assertJsonPath('result', 'subscription_terminal');

    $after = $subscription->fresh();

    expect($after->statusValue())->toBe($terminal)
        ->and($after->grantsAccess())->toBeFalse()
        ->and(Notification::query()
            ->where('title', __('notifications.billing.renewal_failed_title', [], (string) $user->locale))
            ->count())->toBe(0)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
})->with([
    SubscriptionStatus::Cancelled->value,
    SubscriptionStatus::Expired->value,
    SubscriptionStatus::Refunded->value,
]);

/**
 * `amount_minor` holds the platform price the first charge was asserted against, which is
 * `total` less the merchant of record's own tax. Recording the tax-inclusive figure would
 * store the two charges of one subscription in different units and make every healthy
 * renewal a reported discrepancy.
 */
it('records the tax-exclusive platform price for a taxed renewal and reports no discrepancy', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $platformMinor = (int) $intent->amount_minor;
    $taxMinor = 1_500_000;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => $platformMinor + $taxMinor,
            'tax' => $taxMinor,
            'identifier' => 'INV-taxed-renewal',
        ],
        'inv-taxed-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect((int) Payment::query()->latest('id')->firstOrFail()->amount_minor)->toBe($platformMinor)
        ->and((int) PaymentIntent::query()->latest('id')->firstOrFail()->amount_minor)->toBe($platformMinor);

    Log::shouldNotHaveReceived(
        'error',
        fn (mixed $message, mixed $context = null): bool => $message === 'billing.lemon_squeezy.renewal_amount_discrepancy',
    );
});

it('records the full total for a tax-inclusive renewal and reports no discrepancy', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'tax' => intdiv((int) $intent->amount_minor * 23, 123),
        'tax_inclusive' => true,
    ]))->assertOk()->assertJsonPath('result', 'activated');

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $platformMinor = (int) $intent->amount_minor;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => $platformMinor,
            'tax' => intdiv($platformMinor * 23, 123),
            'tax_inclusive' => true,
            'identifier' => 'INV-inclusive-renewal',
        ],
        'inv-inclusive-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect((int) Payment::query()->latest('id')->firstOrFail()->amount_minor)->toBe($platformMinor);

    Log::shouldNotHaveReceived(
        'error',
        fn (mixed $message, mixed $context = null): bool => $message === 'billing.lemon_squeezy.renewal_amount_discrepancy',
    );
});

/**
 * The renewal is the charge the offer promises stays the same, so a period taken at
 * another amount than the last paid charge is recorded at `error`: below that level a
 * production `LOG_LEVEL` drops the only signal the published promise broke.
 */
it('reports a renewal charged at another amount than the last paid charge at error level', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $expectedMinor = (int) $intent->amount_minor;
    $chargedMinor = $expectedMinor + 2_700_000;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => $chargedMinor,
            'tax' => 0,
            'identifier' => 'INV-renewal-discrepancy',
        ],
        'inv-renewal-discrepancy-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.renewal_amount_discrepancy'
            && (int) ($context['expected_minor'] ?? 0) === $expectedMinor
            && (int) ($context['charged_minor'] ?? 0) === $chargedMinor)
        ->once();

    // The provider took the money either way, so the charge is still recorded.
    expect((int) Payment::query()->latest('id')->firstOrFail()->amount_minor)->toBe($chargedMinor)
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(2);
});

/**
 * Without `currency_rate` there is no cent to convert, so the tolerance is zero and the
 * boundary of that branch is a single tiyin: an absent rate read as a permissive default
 * would let a repriced renewal through silently. The other half of this boundary — a
 * difference of exactly the zero tolerance — is the untouched charge asserted above.
 */
it('reports a renewal one tiyin from the last paid charge when the payload carries no currency rate', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $expectedMinor = (int) $intent->amount_minor;
    $chargedMinor = $expectedMinor + 1;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => $chargedMinor,
            'tax' => 0,
            'identifier' => 'INV-no-rate-edge',
        ],
        'inv-no-rate-edge-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.renewal_amount_discrepancy'
            && (int) ($context['expected_minor'] ?? 0) === $expectedMinor
            && (int) ($context['charged_minor'] ?? 0) === $chargedMinor)
        ->once();
});

/**
 * An unreadable refund amount is not a full refund: falling back to the order `total`
 * reversed the whole licence for a partial refund whose own figure never arrived.
 */
it('records no refund when the refunded amount is absent though the order total is readable', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-absent-1'))
        ->assertOk();

    $payment = $intent->fresh()->payment;

    LemonSqueezyTestSupport::post($this, [
        'meta' => ['event_name' => 'order_refunded', 'test_mode' => false],
        'data' => [
            'type' => 'orders',
            'id' => 'order-absent-1',
            'attributes' => [
                'identifier' => 'ORD-order-absent-1',
                'total' => (int) $payment->amount_minor,
            ],
        ],
    ])->assertOk()->assertJsonPath('result', 'refund_amount_unreadable');

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * A renewal names the row that was charged. Without that name the latest-ending
 * access-granting row wins, so an admin grant outliving the renewed subscription absorbs
 * the period, the plan and the usage reset, and the renewal payment links to it.
 */
it('extends the renewed subscription and not the later-ending row the same account holds', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $renewsAt = now()->addMonths(6)->startOfSecond();
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription, $renewsAt);

    $grantEndsAt = now()->addYears(2)->startOfSecond();
    $grant = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => (int) Plan::query()->where('code', 'plus')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
        'current_period_starts_at' => now(),
        'current_period_ends_at' => $grantEndsAt,
        'starts_at' => now(),
        'ends_at' => $grantEndsAt,
    ]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-two-rows'],
        'inv-two-rows-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $renewalIntent = PaymentIntent::query()->latest('id')->firstOrFail();
    $renewalPayment = Payment::query()->latest('id')->firstOrFail();
    $untouched = $grant->fresh();

    expect((int) ($renewalIntent->metadata['renewal_subscription_id'] ?? 0))->toBe((int) $subscription->getKey())
        ->and((int) $renewalPayment->subscription_id)->toBe((int) $subscription->getKey())
        ->and($subscription->fresh()->current_period_ends_at->equalTo($renewsAt))->toBeTrue()
        // The unrelated grant keeps its own plan and period: nothing about it was renewed.
        ->and($untouched->current_period_ends_at->equalTo($grantEndsAt))->toBeTrue()
        ->and((int) $untouched->plan_id)->toBe((int) $grant->plan_id);
});

/**
 * CR-04: a soft-deleted account leaves `subscription->user` null. The renewal path would
 * raise a TypeError and the provider would redeliver for ever; the failed-payment path
 * would dereference the same null while writing an in-app notice for nobody.
 */
it('refuses a renewal and skips the failed-renewal notice when the subscriber was deleted', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);
    $user->delete();

    expect($subscription->fresh()->user)->toBeNull();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-deleted'],
        'inv-deleted-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_context_incomplete');

    expect(PaymentEvent::query()->latest('id')->firstOrFail())
        ->event->toBe(PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)
        ->severity->toBe(PaymentEvent::SEVERITY_ERROR)
        ->subscription_id->toBe($subscription->getKey())
        ->context->toMatchArray(['reason' => 'renewal_context_incomplete']);

    $notificationsBefore = Notification::query()->count();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal'],
        'inv-deleted-failed-1',
    ))->assertOk()->assertJsonPath('result', 'past_due_recorded');

    expect(PaymentIntent::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1)
        ->and(Notification::query()->count())->toBe($notificationsBefore)
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::PastDue->value);
});

it('raises the severity of a terminal-row renewal only when the account is closed', function (bool $closed, string $severity): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription->forceFill(['status' => SubscriptionStatus::Cancelled->value])->save();

    if ($closed) {
        $user->delete();
    }

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-terminal'],
        'inv-terminal-1',
    ))->assertOk()->assertJsonPath('result', 'subscription_terminal');

    expect(PaymentEvent::query()->latest('id')->firstOrFail())
        ->severity->toBe($severity)
        ->subscription_id->toBe($subscription->getKey());
})->with([
    'closed account' => [true, PaymentEvent::SEVERITY_ERROR],
    'open account' => [false, PaymentEvent::SEVERITY_WARNING],
]);

/**
 * CR-06: the in-app notice may not publish "access continues until" over a period end that
 * has already lapsed — the dunning window has no local end date to name.
 */
it('publishes no continued-access date when the failed renewal has no future period', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $lapsed = now()->subDay();
    $subscription->forceFill(['current_period_ends_at' => $lapsed, 'ends_at' => $lapsed])->save();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal'],
        'inv-lapsed-failed-1',
    ))->assertOk()->assertJsonPath('result', 'past_due_recorded');

    $notification = Notification::query()->where('type', 'warning')->latest('id')->firstOrFail();

    expect($notification->message)->not->toContain($lapsed->format('d.m.Y'))
        ->and($notification->message)->toContain((string) $subscription->plan->name);
});

/**
 * SEC-13: `refunded_amount` is the provider's own running total, so only refunds this rail
 * reported may be subtracted from it. Counting a refund recorded on another channel answers
 * a real provider refund "already settled" and never revisits access.
 */
it('records a provider refund even when a refund was recorded outside the provider first', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-local-1'))
        ->assertOk();

    $payment = $intent->fresh()->payment;
    $charged = (int) $payment->amount_minor;

    // The shape a hand settlement leaves behind: refunded, but not observed on this rail.
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'external_id' => 'manual-local-1',
        'type' => 'refund',
        'idempotency_key' => 'manual-local-1',
        'status' => 'refunded',
        'amount_minor' => intdiv($charged * 3, 5),
        'payload' => ['reason' => 'Recorded by hand.'],
    ]);

    LemonSqueezyTestSupport::post($this, [
        'meta' => ['event_name' => 'order_refunded', 'test_mode' => false],
        'data' => [
            'type' => 'orders',
            'id' => 'order-local-1',
            'attributes' => [
                'identifier' => 'ORD-order-local-1',
                'refunded_amount' => intdiv($charged, 2),
                'total' => $charged,
            ],
        ],
    ])->assertOk()->assertJsonPath('result', 'refund_recorded');

    $providerRefund = PaymentTransaction::query()
        ->where('type', 'refund')
        ->get()
        ->filter(fn (PaymentTransaction $row): bool => data_get($row->payload, 'origin') === RefundService::REFUND_ORIGIN_PROVIDER_WEBHOOK);

    expect($providerRefund)->toHaveCount(1)
        ->and((int) $providerRefund->first()->amount_minor)->toBe($charged - intdiv($charged * 3, 5))
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(2);
});

/**
 * DB-11: a renewal delivered shortly before the stored `renews_at` finds a date that is
 * still in the future and still names the period this charge just ended. Copying it into
 * `ends_at` closes the renewed period on the day access was already expiring, so a date the
 * paired `subscription_updated` has not advanced is read as stale. The fixture property that
 * makes it observable is the state clock: the last provider write is three months old, so it
 * predates this invoice and cannot vouch for the date it left behind.
 */
it('asks the provider for the renewed period when the stored date only names the expiring one', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $expiring = now()->addHours(6)->startOfSecond();
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider(
        $this,
        $subscription,
        $expiring,
        now()->subMonths(3)->startOfSecond(),
    );

    $renewed = now()->addMonths(3)->startOfSecond();

    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([
            'data' => ['id' => 'sub-2001', 'attributes' => ['renews_at' => $renewed->copy()->utc()->toIso8601ZuluString()]],
        ], 200),
    ]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-boundary'],
        'inv-boundary-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $fresh = $subscription->fresh();

    expect($fresh->current_period_ends_at->equalTo($renewed))->toBeTrue()
        ->and($fresh->ends_at->equalTo($renewed))->toBeTrue()
        ->and($fresh->renews_at->equalTo($renewed))->toBeTrue()
        // The money is recorded either way: the provider took it.
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(2);
});

it('leaves the paid period where it was when the provider names no future renewal date', function (array $attributes): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $end = $subscription->current_period_ends_at;

    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response(['data' => ['id' => 'sub-2001', 'attributes' => $attributes]], 200),
    ]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-undated'],
        'inv-undated-1',
    ))->assertStatus(503);

    $fresh = $subscription->fresh();

    expect($fresh->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and($fresh->ends_at->equalTo($end))->toBeTrue()
        ->and($fresh->renews_at)->toBeNull();
})->with([
    'no date' => [['status' => 'active']],
    'a past date' => [['status' => 'active', 'renews_at' => '2020-01-01T00:00:00.000000Z']],
]);

/**
 * QA-01: the intent id alone never resolves an order. `{intent, user, plan}` is the binding
 * the hosted checkout carried, so an order naming another account activates nothing — not
 * for the payer whose intent it quotes and not for the account it names.
 */
it('activates nothing for an order whose binding names another account', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $stranger = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [
        'custom_data' => [
            'intent' => (string) $intent->public_id,
            'user' => (string) $stranger->getKey(),
            'plan' => (string) $intent->plan->code,
        ],
    ]))->assertOk()->assertJsonPath('result', 'intent_unmatched');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(0)
        ->and(Subscription::query()->count())->toBe(0)
        ->and(PaymentTransaction::query()->count())->toBe(0)
        // Unmatched, so the delivery stays visible to reconciliation instead of handled.
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * QA-01, the same binding on the second handler: `subscription_created` is what persists the
 * durable provider key, so a mismatched binding may not reach the subscriber's row either.
 */
it('links no provider key when the creation event binding names another account', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $stranger = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $payload = LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-foreign-1');
    $payload['meta']['custom_data']['user'] = (string) $stranger->getKey();

    LemonSqueezyTestSupport::post($this, $payload)->assertOk()->assertJsonPath('result', 'intent_unmatched');

    $subscription = Subscription::query()->where('user_id', $user->getKey())->sole();

    expect($subscription->provider_subscription_id)->toBeNull()
        ->and($subscription->provider_customer_id)->toBeNull()
        ->and($subscription->isProviderManaged())->toBeFalse()
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * QA-01: `provider_subscription_id` is the key every later event resolves by, so one account
 * claiming a key another already holds would redirect that subscriber's renewals,
 * cancellations and refunds. The claim is refused and the holder is left untouched.
 */
it('refuses a creation event reusing a provider subscription id another account holds', function (): void {
    $holderUser = User::factory()->create(['email_verified_at' => now()]);
    $holderIntent = LemonSqueezyTestSupport::startCheckout($holderUser, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($holderIntent, [], [], 'order-holder-1'))
        ->assertOk();

    $holder = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $holderUser->getKey())->firstOrFail(),
        'sub-shared-1',
    );

    $claimant = User::factory()->create(['email_verified_at' => now()]);
    $claimantIntent = LemonSqueezyTestSupport::startCheckout($claimant, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($claimantIntent, [], [], 'order-claimant-1'))
        ->assertOk();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($claimantIntent, 'sub-shared-1'))
        ->assertOk()
        ->assertJsonPath('result', 'subscription_id_conflict');

    $holderAfter = $holder->fresh();
    $claimantSubscription = Subscription::query()->where('user_id', $claimant->getKey())->sole();

    expect($holderAfter->provider_subscription_id)->toBe('sub-shared-1')
        ->and((int) $holderAfter->user_id)->toBe((int) $holderUser->getKey())
        ->and($holderAfter->provider_customer_id)->toBe('555001')
        ->and($holderAfter->updated_at->equalTo($holder->updated_at))->toBeTrue()
        ->and($claimantSubscription->provider_subscription_id)->toBeNull()
        ->and(Subscription::query()->where('provider_subscription_id', 'sub-shared-1')->count())->toBe(1)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * SEC-01: the hosted checkout stays usable until it expires, so a second purchase can
 * deliver a second `subscription_created` naming the same paid intent. The row already
 * holds a provider key, and another one is refused rather than written over it: the first
 * provider subscription would otherwise keep renewing against no local row at all.
 */
it('refuses a creation event that would re-link an already linked subscription to another provider key', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-first-1'))
        ->assertOk()
        ->assertJsonPath('result', 'subscription_linked');

    $linked = Subscription::query()->where('user_id', $user->getKey())->sole();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-second-1', [
        'customer_id' => 555002,
        'renews_at' => now()->addYear()->startOfSecond()->toIso8601ZuluString(),
    ]))->assertOk()->assertJsonPath('result', 'subscription_already_linked');

    $after = $linked->fresh();

    expect($after->provider_subscription_id)->toBe('sub-first-1')
        ->and($after->provider_customer_id)->toBe('555001')
        ->and($after->renews_at->equalTo($linked->renews_at))->toBeTrue()
        ->and($after->updated_at->equalTo($linked->updated_at))->toBeTrue()
        ->and(Subscription::query()->where('provider_subscription_id', 'sub-second-1')->sole()->grantsAccess())->toBeFalse()
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused')
        ->and(PaymentEvent::query()
            ->where('event', PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)
            ->where('context->reason', 'subscription_already_linked')
            ->count())->toBe(1);
});

/**
 * QA-01: the reference is what the charge row and every later refund resolve by, so an order
 * that carries neither an identifier nor a resource id is refused rather than confirmed
 * against a reference nothing can match.
 */
it('activates nothing for a paid order that carries no reference of its own', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, ['identifier' => ''], [], ''))
        ->assertOk()
        ->assertJsonPath('result', 'missing_order_reference');

    expect($intent->fresh()->status)->toBe('pending')
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(0)
        ->and(Subscription::query()->count())->toBe(0)
        ->and(PaymentTransaction::query()->count())->toBe(0)
        // Refused, not handled: the delivery stays visible to reconciliation.
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * QA-01: a state change about a subscription this platform never linked — one created in the
 * provider's own dashboard, or already unlinked here — writes nothing and leaves the
 * subscriptions it does hold alone.
 */
it('writes nothing for a state change naming a subscription this platform does not hold', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        'sub-not-linked-1',
        ['status' => 'expired', 'ends_at' => now()->subMinute()->toIso8601ZuluString()],
    ))->assertOk()->assertJsonPath('result', 'subscription_unmatched');

    $after = $subscription->fresh();

    expect($after->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($after->ends_at->equalTo($subscription->ends_at))->toBeTrue()
        ->and($user->activeSubscription()->exists())->toBeTrue()
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * QA-01: a refund is never guessed at. An event naming an order this rail never charged
 * records no money and keeps its audit row `received`, so reconciliation still sees it.
 */
it('records no refund for an event naming an order this platform never charged', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-known-1'))
        ->assertOk();

    $payment = $intent->fresh()->payment;

    LemonSqueezyTestSupport::post($this, [
        'meta' => ['event_name' => 'order_refunded', 'test_mode' => false],
        'data' => [
            'type' => 'orders',
            'id' => 'order-never-charged-1',
            'attributes' => [
                'identifier' => 'ORD-order-never-charged-1',
                'refunded_amount' => (int) $payment->amount_minor,
                'total' => (int) $payment->amount_minor,
            ],
        ],
    ])->assertOk()->assertJsonPath('result', 'refund_unmatched');

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * SEC-06: the charge resolver's closed input set is the provider's `(type, id)`; the
 * customer the payload names sits outside it, so it is checked against the subscription
 * owner before any ledger write. A refund naming another customer is refused and moves
 * nothing; one naming the owner is recorded.
 */
it('refuses a refund whose customer is not the subscription owner and records one whose customer is', function (
    int|string|null $customerId,
    string $result,
    int $refundRows,
): void {
    // The recorded row covers the charge, so it ends the subscription (O-62) and pairs the
    // provider cancel with it; the refusal row reaches neither.
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response(['data' => []], 200)]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-owner-1'))
        ->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $payment = $intent->fresh()->payment;
    $charged = (int) $payment->amount_minor;

    expect((int) $payment->subscription_id)->toBe((int) $subscription->getKey())
        ->and($subscription->provider_customer_id)->toBe('555001');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-owner-1',
        $charged,
        $charged,
        ['customer_id' => $customerId],
    ))->assertOk()->assertJsonPath('result', $result);

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe($refundRows)
        ->and($payment->fresh()->status)->toBe($refundRows === 1 ? PaymentStatus::Refunded : PaymentStatus::Paid)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe($refundRows === 1 ? 'processed' : 'refused')
        ->and(PaymentEvent::query()
            ->where('event', PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)
            ->where('severity', PaymentEvent::SEVERITY_ERROR)
            ->where('context->reason', 'refund_owner_mismatch')
            ->count())->toBe($refundRows === 1 ? 0 : 1);
})->with([
    'another customer' => [999999, 'refund_owner_mismatch', 0],
    'no customer while an owner is stored' => [null, 'refund_owner_mismatch', 0],
    'an empty customer while an owner is stored' => ['', 'refund_owner_mismatch', 0],
    'the owner' => [555001, 'refund_recorded', 1],
]);

/**
 * QA-01: the amount is read as the tiyin integer the store currency states. A decimal or
 * otherwise unreadable figure is refused rather than cast to a number the payload never
 * carried.
 */
it('records no refund when the reported amount cannot be read as a whole number', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-unreadable-1'))
        ->assertOk();

    $payment = $intent->fresh()->payment;

    LemonSqueezyTestSupport::post($this, [
        'meta' => ['event_name' => 'order_refunded', 'test_mode' => false],
        'data' => [
            'type' => 'orders',
            'id' => 'order-unreadable-1',
            'attributes' => [
                'identifier' => 'ORD-order-unreadable-1',
                'refunded_amount' => '12000.00',
                'total' => '12000.00',
            ],
        ],
    ])->assertOk()->assertJsonPath('result', 'refund_amount_unreadable');

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * QA-01: `refunded_amount` is the order's running total, so a delivery reporting a total the
 * rail has already settled — an out-of-order resend of an earlier one — is money that never
 * moved. It is closed as handled and records nothing.
 */
it('records nothing for a refund total this rail has already settled', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-settled-1'))
        ->assertOk();

    $payment = $intent->fresh()->payment;
    $charged = (int) $payment->amount_minor;

    $refundEvent = fn (int $cumulative): array => [
        'meta' => ['event_name' => 'order_refunded', 'test_mode' => false],
        'data' => [
            'type' => 'orders',
            'id' => 'order-settled-1',
            'attributes' => [
                'identifier' => 'ORD-order-settled-1',
                'refunded_amount' => $cumulative,
                'total' => $charged,
            ],
        ],
    ];

    LemonSqueezyTestSupport::post($this, $refundEvent($charged))->assertOk()->assertJsonPath('result', 'refund_recorded');

    // A different body, so it is not the replay branch that answers: the earlier total is
    // reported again and the delta it describes is money already returned.
    LemonSqueezyTestSupport::post($this, $refundEvent(intdiv($charged, 2)))
        ->assertOk()
        ->assertJsonPath('result', 'refund_already_settled');

    $refunds = PaymentTransaction::query()->where('type', 'refund')->get();

    expect($refunds)->toHaveCount(1)
        ->and((int) $refunds->first()->amount_minor)->toBe($charged)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('processed');
});

/**
 * CR-09: the recorder answers `null` when it wrote nothing. Here a hand settlement had
 * part-refunded the charge, the provider's total was recorded truncated to what remained,
 * and the same total is resent under a new delivery key: the delta still reads as unsettled
 * outside the lock, the recorder finds its own key and writes nothing, and the answer says so.
 */
it('answers refund_already_settled when a resent refund under a new delivery key records nothing', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-resent-1'))
        ->assertOk();

    $payment = $intent->fresh()->payment;
    $charged = (int) $payment->amount_minor;
    $byHand = intdiv($charged * 2, 5);

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'external_id' => 'manual-resent-1',
        'type' => 'refund',
        'idempotency_key' => 'manual-resent-1',
        'status' => 'refunded',
        'amount_minor' => $byHand,
        'payload' => ['reason' => 'Recorded by hand.'],
    ]);

    $event = LemonSqueezyTestSupport::refundEvent('order_refunded', 'order-resent-1', $charged, $charged);

    LemonSqueezyTestSupport::post($this, $event)->assertOk()->assertJsonPath('result', 'refund_recorded');

    $resent = $event;
    $resent['meta']['webhook_id'] = 'wh-resent-2';

    LemonSqueezyTestSupport::post($this, $resent)->assertOk()->assertJsonPath('result', 'refund_already_settled');

    $providerRefunds = PaymentTransaction::query()
        ->where('type', 'refund')
        ->get()
        ->filter(fn (PaymentTransaction $row): bool => data_get($row->payload, 'origin') === RefundService::REFUND_ORIGIN_PROVIDER_WEBHOOK);

    expect($providerRefunds)->toHaveCount(1)
        ->and((int) $providerRefunds->first()->amount_minor)->toBe($charged - $byHand)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(2)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('processed');
});

/**
 * SR-04's residue: the ninth refusal branch. `provider_subscription_id` is the durable key
 * every later event resolves by, so a creation event that carries none links nothing and
 * leaves the subscription locally managed rather than half-bound to a key that is empty.
 */
it('links no provider key when the creation event carries no subscription id', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $payload = LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-no-id-1');
    $payload['data']['id'] = '   ';

    LemonSqueezyTestSupport::post($this, $payload)
        ->assertOk()
        ->assertJsonPath('result', 'missing_subscription_id');

    $subscription = Subscription::query()->where('user_id', $user->getKey())->firstOrFail();

    expect($subscription->provider_subscription_id)->toBeNull()
        ->and($subscription->provider_customer_id)->toBeNull()
        ->and($subscription->renews_at)->toBeNull()
        ->and($subscription->isProviderManaged())->toBeFalse();
});

/**
 * The expiry reminders only run on a period end still in the future, so a provider-driven
 * end — dunning that ran out, a grace period that closed — reached the subscriber nowhere.
 */
it('tells the subscriber once when the provider ends the subscription', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscriptionId = (string) $subscription->provider_subscription_id;
    $endedAt = now()->subMinute()->toIso8601ZuluString();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        $subscriptionId,
        ['status' => 'expired', 'ends_at' => $endedAt],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    // The catch-all the provider sends beside it describes the same crossing.
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        $subscriptionId,
        ['status' => 'expired', 'ends_at' => $endedAt],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    $notices = Notification::query()
        ->where('title', __('notifications.billing.subscription_ended_title', [], (string) $user->locale))
        ->get();

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($user->activeSubscription()->exists())->toBeFalse()
        ->and($notices)->toHaveCount(1)
        ->and(NotificationRecipient::query()
            ->where('notification_id', $notices->first()->getKey())
            ->where('user_id', $user->getKey())
            ->count())->toBe(1);
});

/**
 * The provider states that `subscription_updated` accompanies every granular event, but a
 * store configured with only the granular ones must still stay in sync.
 */
it('syncs a collection pause and its resume from the granular events alone', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscriptionId = (string) $subscription->provider_subscription_id;
    $renewsAt = now()->addMonths(3)->startOfSecond()->toIso8601ZuluString();
    $pausedAt = now()->subMinutes(10)->startOfSecond()->toIso8601ZuluString();
    $resumedAt = now()->subMinutes(5)->startOfSecond()->toIso8601ZuluString();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_paused',
        $subscriptionId,
        ['status' => 'paused', 'pause' => ['mode' => 'void'], 'renews_at' => $renewsAt, 'updated_at' => $pausedAt],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and(Notification::query()
            ->where('title', __('notifications.billing.subscription_ended_title', [], (string) $user->locale))
            ->count())->toBe(1);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_unpaused',
        $subscriptionId,
        ['status' => 'active', 'renews_at' => $renewsAt, 'updated_at' => $resumedAt],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($subscription->fresh()->auto_renew)->toBeTrue();
});

/**
 * A grace-period cancellation keeps access until the period end, so it belongs to the
 * expiry reminders and never to the end-of-access notice.
 */
it('announces no ending for a cancellation the subscriber still has access under', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_cancelled',
        (string) $subscription->provider_subscription_id,
        ['status' => 'cancelled', 'ends_at' => now()->addMonth()->toIso8601ZuluString()],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    expect($subscription->fresh()->cancel_at_period_end)->toBeTrue()
        ->and($subscription->fresh()->grantsAccess())->toBeTrue()
        ->and(Notification::query()
            ->where('title', __('notifications.billing.subscription_ended_title', [], (string) $user->locale))
            ->count())->toBe(0);
});

/**
 * The provider always sends `subscription_payment_success` beside
 * `subscription_payment_recovered`, and both name the same invoice, so the recovery is
 * recorded as observed and only its sibling records the charge.
 */
it('records one renewal charge when a recovery arrives beside its payment success', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscriptionId = (string) $subscription->provider_subscription_id;
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        $subscriptionId,
        ['billing_reason' => 'renewal'],
        'inv-dunning-1',
    ))->assertOk()->assertJsonPath('result', 'past_due_recorded');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::PastDue->value);

    $recovered = [
        'billing_reason' => 'renewal',
        'total' => (int) $intent->amount_minor,
        'identifier' => 'INV-recovered',
    ];

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_recovered',
        $subscriptionId,
        $recovered,
        'inv-dunning-2',
    ))->assertOk()->assertJsonPath('result', 'recovery_observed');

    expect(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(1)
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::PastDue->value);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        $subscriptionId,
        $recovered,
        'inv-dunning-2',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(2)
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($subscription->fresh()->grantsAccess())->toBeTrue();
});

/**
 * A variant changed in the provider dashboard would otherwise leave the subscriber on an
 * entitlement they no longer pay for. Granting another plan is an owner decision.
 */
it('reports a provider-side plan change without moving the entitlement', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $planId = $subscription->plan_id;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_plan_changed',
        (string) $subscription->provider_subscription_id,
        [
            'status' => 'active',
            'variant_id' => (int) LemonSqueezyTestSupport::variantFor('vip'),
            'renews_at' => now()->addYear()->toIso8601ZuluString(),
        ],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'lemon_squeezy.subscription_variant_drift'
            && (string) ($context['observed_variant_id'] ?? '') === LemonSqueezyTestSupport::variantFor('vip'))
        ->once();

    expect($subscription->fresh()->plan_id)->toBe($planId)
        ->and($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Active->value);
});

/**
 * The audit trail is read by event name. A blanket trace of every key containing "name"
 * left a row nobody could tell a pause from an expiry by.
 */
it('keeps the event name readable in the audit trail while tracing the buyer', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'user_name' => 'Buyer Fixture',
        'user_email' => 'buyer.fixture@example.test',
    ]))->assertOk();

    $stored = WebhookEvent::query()->latest('id')->firstOrFail()->payload;

    expect(data_get($stored, 'meta.event_name'))->toBe('order_created')
        ->and((string) data_get($stored, 'data.attributes.user_name'))->toStartWith('[trace:')
        ->and((string) data_get($stored, 'data.attributes.user_email'))->toStartWith('[trace:')
        ->and(json_encode($stored))->not->toContain('Buyer Fixture')
        ->and(json_encode($stored))->not->toContain('buyer.fixture@example.test');
});

/**
 * CR-06: the per-delivery audit key is a digest of the body, so a manual resend from the
 * provider's webhook log is a new key rather than a replay. Only the provider's own
 * `updated_at` orders provider state, and an older payload carrying `active` must not
 * re-grant a subscription that already expired.
 */
it('refuses a provider state older than the one already applied', function (): void {
    Log::spy();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscriptionId = (string) $subscription->provider_subscription_id;
    $expiredAt = now()->subMinutes(5)->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        $subscriptionId,
        [
            'status' => 'expired',
            'ends_at' => $expiredAt->toIso8601ZuluString(),
            'updated_at' => $expiredAt->toIso8601ZuluString(),
        ],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($subscription->fresh()->provider_state_updated_at)->not->toBeNull();

    // A different body, so the digest differs and the replay guard never sees it.
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        $subscriptionId,
        [
            'status' => 'active',
            'renews_at' => now()->addMonths(3)->startOfSecond()->toIso8601ZuluString(),
            'updated_at' => $expiredAt->copy()->subDays(2)->toIso8601ZuluString(),
        ],
    ))->assertOk()->assertJsonPath('result', 'stale_provider_state');

    // SR-01: the log key and the recorded event name one thing.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'lemon_squeezy.provider_state_unordered'
            && ($context['reason'] ?? null) === 'stale_provider_state')
        ->once();
    Log::shouldNotHaveReceived('warning', fn (string $message): bool => $message === 'lemon_squeezy.webhook_refused');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($user->activeSubscription()->exists())->toBeFalse()
        ->and(PaymentEvent::query()
            ->where('event', PaymentEvent::PROVIDER_STATE_UNORDERED)
            ->where('context->reason', 'stale_provider_state')
            ->count())->toBe(1);
});

/**
 * CR-06's first deliberate non-refusal: the granular event and the `subscription_updated`
 * beside it describe one transition and carry the same `updated_at`, so ordering on
 * strictly-older is what keeps the second of the pair from being dropped.
 */
it('applies a provider state whose timestamp equals the one already applied', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscriptionId = (string) $subscription->provider_subscription_id;
    $changedAt = now()->subMinutes(5)->startOfSecond()->toIso8601ZuluString();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        $subscriptionId,
        [
            'status' => 'active',
            'renews_at' => now()->addMonths(3)->startOfSecond()->toIso8601ZuluString(),
            'updated_at' => $changedAt,
        ],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        $subscriptionId,
        ['status' => 'expired', 'ends_at' => $changedAt, 'updated_at' => $changedAt],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($user->activeSubscription()->exists())->toBeFalse();
});

/**
 * SEC-02 (retro-06): a body with no readable `updated_at` cannot be ordered against the
 * state already applied, so it may narrow access but never widen it. A timestamp-less
 * `active` on an expired row is refused and writes nothing.
 */
it('refuses a timestamp-less provider state that would widen access', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscriptionId = (string) $subscription->provider_subscription_id;
    $expiredAt = now()->subMinutes(5)->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        $subscriptionId,
        [
            'status' => 'expired',
            'ends_at' => $expiredAt->toIso8601ZuluString(),
            'updated_at' => $expiredAt->toIso8601ZuluString(),
        ],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    $expired = $subscription->fresh();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_resumed',
        $subscriptionId,
        ['status' => 'active', 'renews_at' => now()->addMonths(3)->startOfSecond()->toIso8601ZuluString()],
    ))->assertOk()->assertJsonPath('result', 'state_unordered');

    $after = $subscription->fresh();

    expect($after->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($after->renews_at)->toBeNull()
        ->and($after->current_period_ends_at->equalTo($expired->current_period_ends_at))->toBeTrue()
        ->and($user->activeSubscription()->exists())->toBeFalse()
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused')
        ->and(PaymentEvent::query()
            ->where('event', PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY)
            ->where('context->reason', 'state_unordered')
            ->count())->toBe(1);
});

/**
 * The sibling that keeps the rail syncing: a timestamp-less `expired` on an active row still
 * ends access, and says in the log that it was applied unordered.
 */
it('applies a timestamp-less provider state that narrows access and logs that it is unordered', function (): void {
    Log::spy();

    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        (string) $subscription->provider_subscription_id,
        ['status' => 'expired', 'ends_at' => now()->subMinute()->toIso8601ZuluString()],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'lemon_squeezy.provider_state_unordered')
        ->once();

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($user->activeSubscription()->exists())->toBeFalse()
        ->and(PaymentEvent::query()
            ->where('event', PaymentEvent::PROVIDER_STATE_UNORDERED)
            ->where('context->reason', 'observed_at_unreadable')
            ->count())->toBe(1);
});

/**
 * CR-08: the refetch runs while the provider's delivery is still open, so it must fail
 * fast and let the retry carry the work rather than turn one renewal into a timed-out
 * delivery plus a redelivery of the same charge.
 */
it('bounds the webhook refetch to the short provider-call timeout', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription->forceFill(['renews_at' => null])->save();

    $renewsAt = now()->addMonths(3)->startOfSecond();
    $options = [];

    Http::fake(function ($request, array $requestOptions) use ($renewsAt, &$options) {
        if (! str_contains($request->url(), '/subscriptions/')) {
            return null;
        }

        $options = $requestOptions;

        return Http::response([
            'data' => ['id' => 'sub-2001', 'attributes' => ['renews_at' => $renewsAt->copy()->utc()->toIso8601ZuluString()]],
        ], 200);
    });

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-timeout'],
        'inv-timeout-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect($options['timeout'] ?? null)->toBe(5)
        ->and($options['connect_timeout'] ?? null)->toBe(5)
        ->and($subscription->fresh()->current_period_ends_at->equalTo($renewsAt))->toBeTrue();
});

/**
 * REG-03: the guard orders provider state against a column, so the stored anchor must be
 * the instant the payload described. A `Carbon` carrying UTC is written back as an
 * app-timezone local time and lands `config('app.timezone')`'s offset behind that instant,
 * which is a window the guard refuses nothing inside. The gap here is one hour — smaller
 * than the +05:00 this app runs on — so only a correctly anchored column can refuse it.
 */
it('refuses a provider state older by less than the app timezone offset', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscriptionId = (string) $subscription->provider_subscription_id;
    $expiredAt = now()->subMinutes(5)->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_expired',
        $subscriptionId,
        [
            'status' => 'expired',
            'ends_at' => $expiredAt->toIso8601ZuluString(),
            'updated_at' => $expiredAt->toIso8601ZuluString(),
        ],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    // The anchor is the instant the payload named, not that wall clock read as local time.
    expect($subscription->fresh()->provider_state_updated_at->equalTo($expiredAt))->toBeTrue();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_updated',
        $subscriptionId,
        [
            'status' => 'active',
            'renews_at' => now()->addMonths(3)->startOfSecond()->toIso8601ZuluString(),
            'updated_at' => $expiredAt->copy()->subHour()->toIso8601ZuluString(),
        ],
    ))->assertOk()->assertJsonPath('result', 'stale_provider_state');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::Expired->value)
        ->and($user->activeSubscription()->exists())->toBeFalse();
});

/**
 * The first live renewal charged 9 601 321 against a stored 9 600 000 and raised
 * `renewal_amount_discrepancy` at error level on a perfectly healthy cycle: the provider bills in
 * whole US cents and converts the store currency back through its own rate.
 */
it('raises no renewal discrepancy for a total that drifts within one converted cent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => (int) $intent->amount_minor + 1321,
            'currency_rate' => '0.00008478',
            'identifier' => 'INV-drift-ok',
        ],
        'inv-drift-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Log::shouldNotHaveReceived('error', [
        'billing.lemon_squeezy.renewal_amount_discrepancy',
        Mockery::any(),
    ]);
});

/**
 * The edge of that tolerance, which the live figures on either side of it never reach: at
 * the 2026-09-05 rate one cent is 11 796 tiyin against the premium plan's 9 600 000, so a
 * renewal one tiyin further out is the first the operator has to see.
 */
it('raises no renewal discrepancy for a total that drifts by exactly one converted cent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => (int) $intent->amount_minor + 11796,
            'currency_rate' => '0.00008478',
            'identifier' => 'INV-drift-edge',
        ],
        'inv-drift-edge-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Log::shouldNotHaveReceived('error', [
        'billing.lemon_squeezy.renewal_amount_discrepancy',
        Mockery::any(),
    ]);
});

it('raises a renewal discrepancy for a total one tiyin beyond one converted cent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $expectedMinor = (int) $intent->amount_minor;
    $chargedMinor = $expectedMinor + 11797;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => $chargedMinor,
            'currency_rate' => '0.00008478',
            'identifier' => 'INV-drift-bad',
        ],
        'inv-drift-2',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.renewal_amount_discrepancy'
            && (int) ($context['expected_minor'] ?? 0) === $expectedMinor
            && (int) ($context['charged_minor'] ?? 0) === $chargedMinor)
        ->once();

    expect((int) Payment::query()->latest('id')->firstOrFail()->amount_minor)->toBe($chargedMinor);
});

/**
 * The other arm of the tolerance, mirroring the intent-path rule: an absurd `currency_rate`
 * makes one converted cent worth more than the whole charge, and without the one-percent
 * cap every renewal amount whatever would be tolerated and never reported.
 */
it('caps the renewal tolerance at one percent whatever the rate claims', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $expectedMinor = (int) $intent->amount_minor;
    // One tiyin past the one-percent cap, derived from the amount rather than written as a
    // literal: a literal tied to one catalog price stops exceeding the cap when prices rise.
    $chargedMinor = $expectedMinor + intdiv($expectedMinor, 100) + 1;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => $chargedMinor,
            'currency_rate' => '0.0000001',
            'identifier' => 'INV-drift-capped',
        ],
        'inv-drift-capped-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.renewal_amount_discrepancy'
            && (int) ($context['expected_minor'] ?? 0) === $expectedMinor
            && (int) ($context['charged_minor'] ?? 0) === $chargedMinor
            // The capped arm, so the bar the operator reads is the one percent rather than
            // the cent the rate claims: without it a real repricing and an unreadable rate
            // produce the same line.
            && ($context['tolerance_minor'] ?? null) === intdiv($expectedMinor, 100))
        ->once();
});

/**
 * QA-01. The comparison is absolute on purpose: a renewal charged LESS than the last paid
 * charge is the same broken promise as one charged more, and the offer's "the same amount
 * again" is what both break. Dropping `abs()` leaves this direction silent.
 */
it('reports a renewal charged less than the last paid charge at error level', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $expectedMinor = (int) $intent->amount_minor;
    $chargedMinor = $expectedMinor - 2_700_000;

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => $chargedMinor,
            'tax' => 0,
            'identifier' => 'INV-renewal-undercharge',
        ],
        'inv-renewal-undercharge-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.lemon_squeezy.renewal_amount_discrepancy'
            && (int) ($context['expected_minor'] ?? 0) === $expectedMinor
            && (int) ($context['charged_minor'] ?? 0) === $chargedMinor
            // No `currency_rate`, so the payload made no readable conversion claim and the
            // bar was an exact match: without this field that reads like a repricing.
            && ($context['tolerance_minor'] ?? null) === 0)
        ->once();

    expect((int) Payment::query()->latest('id')->firstOrFail()->amount_minor)->toBe($chargedMinor);
});

/**
 * QA-03. `1e-19` and `1e-320` both pass the rate's own `> 0 && < 1` guard while
 * `1.0 / $rate` leaves the integer range, and the unclamped cast turned the first into a
 * NEGATIVE tolerance — refusing an exactly matching order, so the buyer's card was charged
 * and the plan withheld. An unreadable rate is the absent-rate answer: an exact match.
 */
it('activates an exactly matching order whose currency rate is too small to convert', function (string $rate): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'plus');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'currency_rate' => $rate,
    ]))->assertOk()->assertJsonPath('result', 'activated');

    expect($intent->fresh()->status)->toBe('paid')
        ->and(Subscription::query()->where('user_id', $user->getKey())->where('status', 'active')->count())->toBe(1);
})->with(['1e-19', '1e-320']);

/**
 * QA-02. This refusal withholds a plan the card was already charged for, so it must not be
 * quieter than the renewal discrepancy beside it: at a production `LOG_LEVEL` of `error` a
 * `warning` here leaves the buyer's failed activation with nothing in the log.
 */
it('records a refused order total at error level', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => (int) $intent->amount_minor + 1,
        'total' => (int) $intent->amount_minor + 1,
    ]))->assertOk()->assertJsonPath('result', 'amount_mismatch');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'lemon_squeezy.webhook_refused'
            && ($context['reason'] ?? null) === 'order_total_mismatch'
            && ($context['intent'] ?? null) === $intent->public_id)
        ->once();

    expect($intent->fresh()->status)->toBe('pending');
});

/**
 * QA-01. `refunded_amount` is the merchant of record's gross order figure while
 * `amount_minor` is the tax-exclusive platform price, so a full refund of a taxed order
 * reports more money than this ledger ever took. The clamp is what normalises the two
 * scopes; without it the running total the next delivery is measured against is one this
 * platform never charged, and a settled refund is answered `refund_recorded` a second time.
 */
it('records a full refund of a taxed order at the platform price and settles the gross total once', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $taxMinor = 1_500_000;
    $platformMinor = (int) $intent->amount_minor;
    $grossMinor = $platformMinor + $taxMinor;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'tax' => $taxMinor,
        'total' => $grossMinor,
    ], [], 'order-taxed-refund-1'))->assertOk()->assertJsonPath('result', 'activated');

    $payment = $intent->fresh()->payment;

    expect((int) $payment->amount_minor)->toBe($platformMinor);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-taxed-refund-1',
        $grossMinor,
        $grossMinor,
    ))->assertOk()->assertJsonPath('result', 'refund_recorded');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'lemon_squeezy.refund_amount_clamped'
            && (int) ($context['reported_minor'] ?? 0) === $grossMinor)
        ->once();

    // Clamped before the ledger sees it, so nothing is left for the ledger's own last line
    // of defence to truncate and report.
    Log::shouldNotHaveReceived(
        'error',
        fn (mixed $message, mixed $context = null): bool => $message === 'billing.refund.provider_amount_truncated',
    );

    $refunds = PaymentTransaction::query()->where('type', 'refund')->get();

    expect($refunds)->toHaveCount(1)
        ->and((int) $refunds->first()->amount_minor)->toBe($platformMinor)
        ->and((int) $refunds->first()->amount_minor)->not->toBe($grossMinor)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);

    // The same gross total again on a body the digest cannot collapse: the replay guard is
    // not what answers it, the settled running total is.
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-taxed-refund-1',
        $grossMinor,
        $grossMinor,
        ['refunded_at' => '2026-09-09T10:15:00.000000Z'],
    ))->assertOk()->assertJsonPath('result', 'refund_already_settled');

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
});

it('records a full refund of a tax-inclusive order whose converted total is under the charge', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $platformMinor = (int) $intent->amount_minor;
    $totalMinor = $platformMinor - 4094;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => $totalMinor,
        'tax' => intdiv($totalMinor * 23, 123),
        'tax_inclusive' => true,
        'currency_rate' => '0.00008403',
        'total' => $totalMinor,
    ], [], 'order-inclusive-refund-1'))->assertOk()->assertJsonPath('result', 'activated');

    $payment = $intent->fresh()->payment;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-inclusive-refund-1',
        $totalMinor,
        $totalMinor,
    ))->assertOk()->assertJsonPath('result', 'refund_recorded');

    $refunds = PaymentTransaction::query()->where('type', 'refund')->get();

    expect($refunds)->toHaveCount(1)
        ->and((int) $refunds->first()->amount_minor)->toBe($platformMinor)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
});

it('keeps a partial refund of a tax-inclusive order partial', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    $totalMinor = (int) $intent->amount_minor - 4094;
    $partialMinor = intdiv($totalMinor, 2);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [
        'subtotal' => $totalMinor,
        'tax' => intdiv($totalMinor * 23, 123),
        'tax_inclusive' => true,
        'currency_rate' => '0.00008403',
        'total' => $totalMinor,
    ], [], 'order-inclusive-partial-1'))->assertOk()->assertJsonPath('result', 'activated');

    $payment = $intent->fresh()->payment;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-inclusive-partial-1',
        $partialMinor,
        $totalMinor,
    ))->assertOk();

    expect((int) PaymentTransaction::query()->where('type', 'refund')->sum('amount_minor'))->toBe($partialMinor)
        ->and($payment->fresh()->status)->not->toBe(PaymentStatus::Refunded);
});

/**
 * QA-02. The provider's numeric order id is one namespace across every rail and
 * `payment_transactions` is unique per `(provider_id, external_id)`, so another provider's
 * charge can legitimately carry the id this delivery names. Without the provider scope the
 * refund settles against that account's payment and reverses a licence nobody refunded.
 */
it('records no refund against another provider charge carrying the same external id', function (): void {
    $foreign = RefundRequestTestSupport::scenario(providerCode: 'click');
    $foreign['charge']->forceFill([
        'external_id' => 'order-shared-namespace-1',
        'payload' => ['data' => ['type' => 'orders']],
    ])->save();

    // The row satisfies every clause of the resolver but the provider scope, so nothing
    // else can be what refuses the delivery below.
    $candidate = PaymentTransaction::query()
        ->where('type', 'charge')
        ->where('external_id', 'order-shared-namespace-1')
        ->sole();

    expect((int) $candidate->provider_id)->toBe((int) $foreign['provider']->getKey())
        ->and(data_get($candidate->payload, 'data.type'))->toBe('orders');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-shared-namespace-1',
        (int) $foreign['payment']->amount_minor,
        (int) $foreign['payment']->amount_minor,
    ))->assertOk()->assertJsonPath('result', 'refund_unmatched');

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and($foreign['payment']->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($foreign['payment']->fresh()->refunded_at)->toBeNull()
        ->and($foreign['subscription']->fresh()->grantsAccess())->toBeTrue()
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * QA-02's other scope clause: orders and subscription invoices share that namespace on this
 * rail too, so the stored resource type is part of the match. An order refund naming a
 * number a renewal invoice already holds settles against nothing.
 */
it('records no order refund against a renewal invoice charge carrying the same numeric id', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-invoice-collision-1'))
        ->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $renewalMinor = (int) $intent->amount_minor;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => $renewalMinor],
        '9600123',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $renewalPayment = Payment::query()->latest('id')->firstOrFail();

    // The charge the number resolves to is this provider's own, so the stored resource
    // type is the only clause left to refuse the order refund below.
    $candidate = PaymentTransaction::query()
        ->where('type', 'charge')
        ->where('external_id', '9600123')
        ->sole();

    expect((int) $candidate->payment_id)->toBe((int) $renewalPayment->getKey())
        ->and(data_get($candidate->payload, 'data.type'))->toBe('subscription-invoices');

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        '9600123',
        $renewalMinor,
        $renewalMinor,
    ))->assertOk()->assertJsonPath('result', 'refund_unmatched');

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and($renewalPayment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(WebhookEvent::query()->latest('id')->firstOrFail()->status)->toBe('refused');
});

/**
 * QA-05. A refunded renewal resolves by the invoice identifier its own charge row carries,
 * not by the order one, and the money lands on the renewal payment rather than on the first
 * charge of the same subscription.
 */
it('records a renewal refund against the invoice charge and leaves the subscription alone', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-renewal-refund-1'))
        ->assertOk();

    $orderPayment = $intent->fresh()->payment;
    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription);

    $renewalMinor = (int) $intent->amount_minor;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => $renewalMinor, 'identifier' => 'INV-renewal-refund-1'],
        'inv-renewal-refund-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $renewalPayment = Payment::query()->latest('id')->firstOrFail();
    $before = $subscription->fresh();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'subscription_payment_refunded',
        'inv-renewal-refund-1',
        $renewalMinor,
        $renewalMinor,
        ['identifier' => 'INV-renewal-refund-1', 'customer_id' => 555001],
        'subscription-invoices',
    ))->assertOk()->assertJsonPath('result', 'refund_recorded');

    $refund = PaymentTransaction::query()->where('type', 'refund')->sole();
    $after = $subscription->fresh();

    expect((int) $refund->payment_id)->toBe((int) $renewalPayment->getKey())
        ->and((int) $refund->amount_minor)->toBe($renewalMinor)
        ->and($renewalPayment->fresh()->status)->toBe(PaymentStatus::Refunded)
        // The first charge of the same subscription is not what was refunded.
        ->and($orderPayment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($after->statusValue())->toBe($before->statusValue())
        ->and($after->current_period_ends_at->equalTo($before->current_period_ends_at))->toBeTrue()
        ->and($after->cancelled_at)->toBeNull();
});

/**
 * CR-01 of `2026-09-09-code-review-02.md`: the provider owns the period of a
 * provider-managed row, so the renewal charge may not add the plan's months to it on the
 * way through `activateSubscription()`. `settleRenewalPeriod()` is the single writer, and
 * when the provider cannot answer, the delivery is retried with the old period intact
 * rather than committing one this charge never bought.
 */
it('leaves the provider-managed period untouched when a renewal settles and the provider cannot answer', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription->forceFill(['renews_at' => null])->save();

    $before = $subscription->fresh();

    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([], 503)]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-period-held'],
        'inv-period-held-1',
    ))->assertStatus(503);

    $after = $subscription->fresh();

    expect($after->current_period_ends_at->equalTo($before->current_period_ends_at))->toBeTrue()
        ->and($after->ends_at->equalTo($before->ends_at))->toBeTrue()
        ->and($after->renews_at)->toBeNull()
        // The charge is recorded either way: the provider took the money.
        ->and(Payment::query()->where('status', PaymentStatus::Paid->value)->count())->toBe(2);
});

/**
 * CR-08's healthy half, through the rail's own writers: the paired `subscription_updated`
 * has already advanced `renews_at` and dated the state at the renewal, so the invoice that
 * follows settles from the stored date and the provider is never called.
 */
it('settles a renewal from the stored renewal date without calling the provider', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $chargedAt = now()->startOfSecond();
    $renewsAt = $chargedAt->copy()->addMonths(3);

    LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription, $renewsAt, $chargedAt);

    // A different date, so a call the rail must not make would be visible in the stored
    // period as well as in the request log.
    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([
            'data' => [
                'id' => 'sub-2001',
                'attributes' => ['renews_at' => now()->addMonths(9)->startOfSecond()->utc()->toIso8601ZuluString()],
            ],
        ], 200),
    ]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => (int) $intent->amount_minor,
            'identifier' => 'INV-stored-period',
            'created_at' => $chargedAt->copy()->utc()->toIso8601ZuluString(),
        ],
        'inv-stored-period-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/subscriptions/'));

    $after = $subscription->fresh();

    expect($after->current_period_ends_at->equalTo($renewsAt))->toBeTrue()
        ->and($after->ends_at->equalTo($renewsAt))->toBeTrue()
        ->and($after->renews_at->equalTo($renewsAt))->toBeTrue();
});

/**
 * The absent branch of the same guard (retro-06): an invoice that carries no issue time
 * cannot be ordered against the stored state, so the provider is asked even though the
 * stored date is fresh.
 */
it('asks the provider when the renewal invoice carries no issue time to order the stored state against', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $chargedAt = now()->startOfSecond();

    LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $subscription, $chargedAt->copy()->addMonths(3), $chargedAt);

    $providerRenewsAt = now()->addMonths(9)->startOfSecond();

    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([
            'data' => ['id' => 'sub-2001', 'attributes' => ['renews_at' => $providerRenewsAt->copy()->utc()->toIso8601ZuluString()]],
        ], 200),
    ]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => (int) $intent->amount_minor,
            'identifier' => 'INV-undated',
            'created_at' => null,
        ],
        'inv-undated-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/subscriptions/'));

    expect($subscription->fresh()->current_period_ends_at->equalTo($providerRenewsAt))->toBeTrue();
});

/**
 * One column, one clock (retro-07). `provider_state_updated_at` vouches for the stored
 * renewal date, so only a subscription body may write it: a dunning failure that stamped the
 * invoice's own time there made the recovered payment of that same invoice newer than nothing
 * — the invoice was issued before its failure — and the renewal settled from the date the
 * failure left behind, the next retry five days out, not the period the provider actually
 * sold. The fixture property that makes it observable is the gap between the three: the
 * provider's last subscription write is two hours old, the invoice an hour, its failure now.
 */
it('settles a recovered renewal from the provider and not from the date its failure left behind', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    // A past_due row renews at its next retry, so the stored date is in the future and names
    // no period anyone bought.
    $nextRetryAt = now()->addDays(5)->startOfSecond();
    $subscription = LemonSqueezyTestSupport::advanceRenewalAtProvider(
        $this,
        $subscription,
        $nextRetryAt,
        now()->subHours(2)->startOfSecond(),
    );

    $issuedAt = now()->subHour()->startOfSecond();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_failed',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'created_at' => $issuedAt->copy()->utc()->toIso8601ZuluString(),
            'updated_at' => now()->startOfSecond()->utc()->toIso8601ZuluString(),
        ],
        'inv-dunning-clock-1',
    ))->assertOk()->assertJsonPath('result', 'past_due_recorded');

    expect($subscription->fresh()->statusValue())->toBe(SubscriptionStatus::PastDue->value);

    $renewed = now()->addMonths(3)->startOfSecond();

    Http::fake([
        'api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([
            'data' => ['id' => 'sub-2001', 'attributes' => ['renews_at' => $renewed->copy()->utc()->toIso8601ZuluString()]],
        ], 200),
    ]);

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        [
            'billing_reason' => 'renewal',
            'total' => (int) $intent->amount_minor,
            'identifier' => 'INV-dunning-clock',
            'created_at' => $issuedAt->copy()->utc()->toIso8601ZuluString(),
        ],
        'inv-dunning-clock-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    $after = $subscription->fresh();

    expect($after->current_period_ends_at->equalTo($renewed))->toBeTrue()
        ->and($after->ends_at->equalTo($renewed))->toBeTrue()
        ->and($after->current_period_ends_at->equalTo($nextRetryAt))->toBeFalse();
});

/**
 * CR-01 of `2026-09-09-code-review.md`, the live delivery that exposed it: the initial
 * invoice is the charge `order_created` already recorded, and answering it `200` while
 * leaving the row `received` pins the admin triage badge on every new subscriber until an
 * operator learns to ignore it. An answered delivery is settled as `ignored`.
 */
it('settles the initial invoice of a new subscription as ignored rather than leaving it unprocessed', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'initial', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-initial-settled'],
        'inv-initial-settled-1',
    ))->assertOk()->assertJsonPath('result', 'billing_reason_not_renewal');

    $audit = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($audit->status)->toBe(WebhookEvent::STATUS_IGNORED)
        ->and($audit->isUnprocessed())->toBeFalse()
        // The triage surface reads this set: a new subscriber may not appear in it.
        ->and(WebhookEvent::query()->unprocessed()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(1);
});

/**
 * The guard in `WebhookAuditService::record()`. Every delivery writes `received` on the way
 * in, so an operator's resend of a refused delivery re-opens the row the platform already
 * answered. The resend here is the one that cannot settle its period, so nothing after the
 * entry write records a status of its own.
 */
it('keeps a refused audit row refused when the resend of it ends in a retry', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $subscription = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $subscription->forceFill(['renews_at' => null, 'status' => SubscriptionStatus::Cancelled->value])->save();

    $event = LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $subscription->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-resent'],
        'inv-resent-1',
    );

    $auditRow = fn (): WebhookEvent => WebhookEvent::query()
        ->where('external_event_id', 'like', 'lemon_squeezy:subscription_payment_success:inv-resent-1:%')
        ->sole();

    LemonSqueezyTestSupport::post($this, $event)->assertOk()->assertJsonPath('result', 'subscription_terminal');

    expect($auditRow()->status)->toBe(WebhookEvent::STATUS_REFUSED);

    // The row is renewable again and the refused delivery is resent from the provider's
    // webhook log, so the key is the same one.
    $subscription->forceFill(['status' => SubscriptionStatus::Active->value])->save();

    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => Http::response([], 503)]);

    LemonSqueezyTestSupport::post($this, $event)->assertStatus(503);

    expect($auditRow()->status)->toBe(WebhookEvent::STATUS_REFUSED);
});

/**
 * The same guard at its own door, for the answered status no delivery of this rail can
 * resend into a retry: an `ignored` row is settled, and a redelivery's entry write may not
 * turn it back into a delivery the triage surface counts. Only `processed` upgrades it.
 */
it('never re-opens an answered audit row with a redelivery entry write', function (string $answered): void {
    $audit = app(WebhookAuditService::class);
    $key = 'lemon_squeezy:order_refunded:order-answered-1';
    $payload = [
        'meta' => ['event_name' => 'order_refunded', 'test_mode' => false],
        'data' => ['type' => 'orders', 'id' => 'order-answered-1'],
    ];

    $audit->record(LemonSqueezyTestSupport::PROVIDER_CODE, $key, $payload, $answered);
    $audit->record(LemonSqueezyTestSupport::PROVIDER_CODE, $key, $payload, WebhookEvent::STATUS_RECEIVED);

    $row = WebhookEvent::query()->where('external_event_id', $key)->sole();

    expect($row->status)->toBe($answered)
        ->and($row->isUnprocessed())->toBe($answered === WebhookEvent::STATUS_REFUSED);

    $audit->record(LemonSqueezyTestSupport::PROVIDER_CODE, $key, $payload, WebhookEvent::STATUS_PROCESSED);

    expect(WebhookEvent::query()->where('external_event_id', $key)->sole()->status)
        ->toBe(WebhookEvent::STATUS_PROCESSED);
})->with([WebhookEvent::STATUS_IGNORED, WebhookEvent::STATUS_REFUSED]);

/**
 * DB-02: a partial provider refund deliberately leaves the payment `Paid`, so counting every
 * refunded transaction whose payment is not `refunded` makes the invariant page on healthy
 * data from the first partial refund and never clear. Only a charge whose settled refunds
 * already cover it diverges, and that one must still be counted.
 */
it('counts no refund status divergence for a partial provider refund and still counts a covered one', function (): void {
    $partialUser = User::factory()->create(['email_verified_at' => now()]);
    $partialIntent = LemonSqueezyTestSupport::startCheckout($partialUser, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($partialIntent, [], [], 'order-partial-invariant-1'))
        ->assertOk();

    $partialPayment = $partialIntent->fresh()->payment;
    $partialCharged = (int) $partialPayment->amount_minor;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-partial-invariant-1',
        intdiv($partialCharged, 4),
        $partialCharged,
    ))->assertOk()->assertJsonPath('result', 'refund_recorded');

    expect($partialPayment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['refund_payment_status_divergence'])->toBe(0);

    $coveredUser = User::factory()->create(['email_verified_at' => now()]);
    $coveredIntent = LemonSqueezyTestSupport::startCheckout($coveredUser, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($coveredIntent, [], [], 'order-covered-invariant-1'))
        ->assertOk();

    $coveredPayment = $coveredIntent->fresh()->payment;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent(
        'order_refunded',
        'order-covered-invariant-1',
        (int) $coveredPayment->amount_minor,
        (int) $coveredPayment->amount_minor,
    ))->assertOk()->assertJsonPath('result', 'refund_recorded');

    // The divergence the counter exists for: the money is fully back, the charge no longer
    // says so.
    $coveredPayment->fresh()->forceFill(['status' => PaymentStatus::Paid->value, 'refunded_at' => null])->save();

    expect(app(BillingInvariantMonitor::class)->snapshot()['refund_payment_status_divergence'])->toBe(1);
});

/**
 * DB-01: `recordProviderInitiatedRefund()` takes the provider's cumulative reported figure
 * and derives the movement itself, under the payment lock, so what the argument means is
 * asserted here against two running totals rather than two movements. The lock's own seam
 * is not observable on SQLite, where `lockForUpdate()` compiles to nothing.
 */
it('derives the movement of each cumulative refund total the provider reports', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-cumulative-1'))
        ->assertOk();

    $payment = $intent->fresh()->payment;
    $charged = (int) $payment->amount_minor;
    $firstCumulative = intdiv($charged, 10) * 3;
    $secondCumulative = intdiv($charged, 10) * 8;

    $refunds = app(RefundService::class);

    $refunds->recordProviderInitiatedRefund(
        $payment,
        $firstCumulative,
        'refund:order-cumulative-1:'.$firstCumulative,
        'Lemon Squeezy order_refunded',
        'lemon_squeezy:refund:order-cumulative-1:'.$firstCumulative,
    );

    $refunds->recordProviderInitiatedRefund(
        $payment->fresh(),
        $secondCumulative,
        'refund:order-cumulative-1:'.$secondCumulative,
        'Lemon Squeezy order_refunded',
        'lemon_squeezy:refund:order-cumulative-1:'.$secondCumulative,
    );

    $rows = PaymentTransaction::query()->where('type', 'refund')->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and((int) $rows[0]->amount_minor)->toBe($firstCumulative)
        ->and((int) $rows[1]->amount_minor)->toBe($secondCumulative - $firstCumulative)
        ->and((int) $rows->sum('amount_minor'))->toBe($secondCumulative)
        // Eight tenths of the charge is not the whole charge: the licence stands.
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});
