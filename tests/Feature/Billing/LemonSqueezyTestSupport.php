<?php

namespace Tests\Feature\Billing;

use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PlanProviderPrice;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;

/**
 * The rail as production configures it, minus the one fact a test must change: the seed
 * migration writes the provider row inactive and the per-plan rows beside it, so a test
 * database already holds both. What this helper does is flip `is_active` on, which is the
 * operator action the rail is otherwise waiting for.
 */
class LemonSqueezyTestSupport
{
    public const PROVIDER_CODE = 'lemon_squeezy';

    public const SIGNING_SECRET = 'ls-test-signing-secret';

    public const STORE_ID = '426900';

    public const USD_STORE_KEY = 'usd';

    public const USD_API_KEY = 'ls-test-usd-api-key';

    public const USD_SIGNING_SECRET = 'ls-test-usd-signing-secret';

    public const USD_STORE_ID = '777001';

    public const WEBHOOK_URI = '/payments/lemon-squeezy/webhook';

    public const HOSTED_CHECKOUT_URL = 'https://store.lemonsqueezy.com/checkout/hosted-1';

    /**
     * The owner-confirmed variant ids and markup deltas, mirroring
     * 2026_09_04_120100_seed_lemon_squeezy_provider_and_prices.
     *
     * @var array<string, array{variant: string, markup: int}>
     */
    public const PLAN_PRICES = [
        'plus' => ['variant' => '2091820', 'markup' => 1900000],
        'premium' => ['variant' => '2091825', 'markup' => 2700000],
        'vip' => ['variant' => '2091826', 'markup' => 9700000],
    ];

    public static function configure(): PaymentProvider
    {
        config([
            'edugames.payments.lemon_squeezy.api_url' => 'https://api.lemonsqueezy.com/v1/',
            'edugames.payments.lemon_squeezy.api_key' => 'ls-test-api-key',
            'edugames.payments.lemon_squeezy.signing_secret' => self::SIGNING_SECRET,
            'edugames.payments.lemon_squeezy.store_id' => self::STORE_ID,
            'edugames.payments.lemon_squeezy.store_domain' => 'store.lemonsqueezy.com',
        ]);

        self::seedPlanPrices();

        return PaymentProvider::query()->updateOrCreate(
            ['code' => self::PROVIDER_CODE],
            ['name' => 'Lemon Squeezy', 'is_active' => true],
        );
    }

    /**
     * The second store, complete. `$fields` writes only part of it instead, which is the
     * incomplete state the rail must refuse to be offered in.
     *
     * @param  array<string, string>|null  $fields
     */
    public static function configureUsdStore(?array $fields = null): void
    {
        $fields ??= [
            'api_key' => self::USD_API_KEY,
            'signing_secret' => self::USD_SIGNING_SECRET,
            'store_id' => self::USD_STORE_ID,
            'store_domain' => 'usd-store.lemonsqueezy.com',
            'currency' => 'USD',
        ];

        foreach ($fields as $field => $value) {
            config(['edugames.payments.lemon_squeezy.stores.'.self::USD_STORE_KEY.'.'.$field => $value]);
        }
    }

    /**
     * The price row moved to the dollar store: an absolute amount in its own currency, the
     * store that sells it and that store's live variant.
     */
    public static function moveToUsdStore(string $planCode, int $priceMinor, string $variantId = 'variant-usd-1'): void
    {
        self::configureUsdStore();

        $plan = Plan::query()->where('code', $planCode)->firstOrFail();

        PlanProviderPrice::query()->updateOrCreate(
            ['plan_id' => $plan->getKey(), 'provider_code' => self::PROVIDER_CODE],
            [
                'price_minor' => $priceMinor,
                'currency' => 'USD',
                'store_key' => self::USD_STORE_KEY,
                'provider_variant_id' => $variantId,
            ],
        );
    }

    public static function seedPlanPrices(): void
    {
        foreach (self::PLAN_PRICES as $planCode => $row) {
            $plan = Plan::query()->where('code', $planCode)->first();

            if (! $plan instanceof Plan) {
                continue;
            }

            PlanProviderPrice::query()->updateOrCreate(
                ['plan_id' => $plan->getKey(), 'provider_code' => self::PROVIDER_CODE],
                ['markup_minor' => $row['markup'], 'provider_variant_id' => $row['variant']],
            );
        }
    }

    /**
     * Stubs the checkout endpoint and nothing else. A case that drives a refund or a
     * renewal to completion goes on to call `subscriptions/*` or `prices/*` and reaches
     * the real API from here, costing seconds and flaking with the network; add a
     * scenario-local `api.lemonsqueezy.com/*` stub for those. `Http::fake()` merges and
     * the first registered pattern wins, so a later catch-all cannot shadow this one.
     */
    public static function fakeCheckoutApi(string $url = self::HOSTED_CHECKOUT_URL): void
    {
        Http::fake([
            'api.lemonsqueezy.com/v1/checkouts' => Http::response([
                'data' => ['id' => 'checkout-1', 'attributes' => ['url' => $url]],
            ], 201),
        ]);
    }

    public static function startCheckout(User $user, string $planCode = 'premium', ?string $promoCode = null): PaymentIntent
    {
        $result = app(CheckoutService::class)->createIntent($user, $planCode, self::PROVIDER_CODE, $promoCode);

        return $result['intent']->fresh(['payment', 'plan', 'provider', 'user']);
    }

    public static function variantFor(?string $planCode): string
    {
        return self::PLAN_PRICES[(string) $planCode]['variant'] ?? '0';
    }

    public static function signature(array $payload, ?string $secret = null): string
    {
        return hash_hmac('sha256', (string) json_encode($payload), $secret ?? self::SIGNING_SECRET);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function post(object $test, array $payload, ?string $signature = null): object
    {
        return $test->postJson(self::WEBHOOK_URI, $payload, [
            'X-Signature' => $signature ?? self::signature($payload),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function orderCreated(
        PaymentIntent $intent,
        array $attributes = [],
        array $meta = [],
        string $orderId = 'order-1001',
    ): array {
        $intent->loadMissing('plan');

        return [
            'meta' => array_merge([
                'event_name' => 'order_created',
                'test_mode' => false,
                'custom_data' => [
                    'intent' => (string) $intent->public_id,
                    'user' => (string) $intent->user_id,
                    'plan' => (string) $intent->plan?->code,
                ],
            ], $meta),
            'data' => [
                'type' => 'orders',
                'id' => $orderId,
                'attributes' => array_merge([
                    'status' => 'paid',
                    // The merchant of record states both figures: `subtotal` is what this
                    // platform asked for and `total` is what the card was charged.
                    'subtotal' => (int) $intent->amount_minor,
                    'tax' => 0,
                    'total' => (int) $intent->amount_minor,
                    'identifier' => 'ORD-'.$orderId,
                    'first_order_item' => [
                        'variant_id' => (int) self::variantFor($intent->plan?->code),
                    ],
                ], $attributes),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function subscriptionCreated(
        PaymentIntent $intent,
        string $subscriptionId = 'sub-2001',
        array $attributes = [],
    ): array {
        $intent->loadMissing('plan');

        return [
            'meta' => [
                'event_name' => 'subscription_created',
                'test_mode' => false,
                'custom_data' => [
                    'intent' => (string) $intent->public_id,
                    'user' => (string) $intent->user_id,
                    'plan' => (string) $intent->plan?->code,
                ],
            ],
            'data' => [
                'type' => 'subscriptions',
                'id' => $subscriptionId,
                'attributes' => array_merge([
                    'status' => 'active',
                    'variant_id' => (int) self::variantFor($intent->plan?->code),
                    'customer_id' => 555001,
                    'renews_at' => now()->addMonths(3)->toIso8601ZuluString(),
                ], $attributes),
            ],
        ];
    }

    /**
     * A refund delivery as the provider states it: `refunded_amount` is the order's running
     * gross total, so the caller passes the cumulative figure and the resource type the
     * charge must be resolved against.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function refundEvent(
        string $event,
        string $resourceId,
        int $refundedAmountMinor,
        int $totalMinor,
        array $attributes = [],
        string $resourceType = 'orders',
    ): array {
        return [
            'meta' => ['event_name' => $event, 'test_mode' => false],
            'data' => [
                'type' => $resourceType,
                'id' => $resourceId,
                'attributes' => array_merge([
                    'identifier' => 'ORD-'.$resourceId,
                    'refunded_amount' => $refundedAmountMinor,
                    'total' => $totalMinor,
                ], $attributes),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function subscriptionEvent(string $event, string $subscriptionId, array $attributes = []): array
    {
        return [
            'meta' => ['event_name' => $event, 'test_mode' => false],
            'data' => [
                'type' => 'subscriptions',
                'id' => $subscriptionId,
                'attributes' => $attributes,
            ],
        ];
    }

    /**
     * Every invoice the provider sends carries its issue time, and the renewal path orders
     * the stored renewal date against it, so the default is a minute behind the state write
     * `advanceRenewalAtProvider()` makes. A case about the absent branch passes
     * `'created_at' => null` to take it.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function invoiceEvent(
        string $event,
        string $subscriptionId,
        array $attributes = [],
        string $invoiceId = 'inv-3001',
    ): array {
        return [
            'meta' => ['event_name' => $event, 'test_mode' => false],
            'data' => [
                'type' => 'subscription-invoices',
                'id' => $invoiceId,
                'attributes' => array_merge([
                    'subscription_id' => $subscriptionId,
                    'billing_reason' => 'renewal',
                    'created_at' => now()->subMinute()->startOfSecond()->utc()->toIso8601ZuluString(),
                ], $attributes),
            ],
        ];
    }

    /**
     * The provider's own period write: the `subscription_updated` it sends beside a renewal,
     * carrying the advanced renewal date and the state time a later invoice is ordered against.
     */
    public static function advanceRenewalAtProvider(
        object $test,
        Subscription $subscription,
        ?CarbonInterface $renewsAt = null,
        ?CarbonInterface $updatedAt = null,
    ): Subscription {
        $renewsAt ??= now()->addMonths(6)->startOfSecond();
        $updatedAt ??= now()->startOfSecond();

        self::post($test, self::subscriptionEvent('subscription_updated', (string) $subscription->provider_subscription_id, [
            'status' => 'active',
            'renews_at' => $renewsAt->copy()->utc()->toIso8601ZuluString(),
            'updated_at' => $updatedAt->copy()->utc()->toIso8601ZuluString(),
        ]))->assertOk()->assertJsonPath('result', 'subscription_synced');

        return $subscription->fresh();
    }

    /**
     * A provider-managed subscription with the durable key the later events resolve by.
     */
    public static function linkProviderSubscription(
        Subscription $subscription,
        string $providerSubscriptionId = 'sub-2001',
        ?string $customerId = '555001',
    ): Subscription {
        $subscription->forceFill([
            'provider_subscription_id' => $providerSubscriptionId,
            'provider_customer_id' => $customerId,
            'auto_renew' => true,
            'cancel_at_period_end' => false,
        ])->save();

        return $subscription->fresh();
    }
}
