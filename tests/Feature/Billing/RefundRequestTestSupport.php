<?php

namespace Tests\Feature\Billing;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Subscription;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A settled personal Paynet order built through the real models, so the intake
 * guard reads the same provider row, subscription and paid_at the product does.
 */
class RefundRequestTestSupport
{
    /**
     * `payment_transactions` holds UNIQUE (provider_id, external_id) and every scenario
     * reuses one provider row, so two scenarios in a test must not draw the same id.
     */
    private static int $sequence = 0;

    public static function provider(string $code = 'paynet'): PaymentProvider
    {
        return PaymentProvider::query()->firstOrCreate(
            ['code' => $code],
            ['name' => strtoupper($code), 'is_active' => true],
        );
    }

    public static function reviewer(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * A settled order that already carries the pending request an approval needs.
     *
     * @return array{user: User, payment: Payment, subscription: Subscription, provider: PaymentProvider, charge: PaymentTransaction, request: RefundRequest}
     */
    public static function pendingRequest(?User $user = null, array $paymentOverrides = [], string $providerCode = 'paynet'): array
    {
        $scenario = self::scenario(user: $user, providerCode: $providerCode, paymentOverrides: $paymentOverrides);

        $request = RefundRequest::query()->create([
            'payment_id' => $scenario['payment']->getKey(),
            'user_id' => $scenario['user']->getKey(),
            'status' => RefundRequest::STATUS_PENDING,
            'reason' => 'Kurs ochilmadi, pulni qaytaring.',
            'requested_at' => now(),
        ]);

        return [...$scenario, 'request' => $request];
    }

    /**
     * The state a crash between the approval commit and processApproved() leaves: the
     * request consumes the payer's allowance while no refund transaction exists.
     *
     * @return array{user: User, payment: Payment, subscription: Subscription, provider: PaymentProvider, charge: PaymentTransaction, request: RefundRequest}
     */
    public static function approvedRequestWithoutRefund(User $reviewer, ?User $user = null): array
    {
        $scenario = self::pendingRequest($user);

        $scenario['request']->forceFill([
            'status' => RefundRequest::STATUS_APPROVED,
            'review_reason' => 'Sabab asosli, tasdiqlandi.',
            'reviewed_by_id' => $reviewer->getKey(),
            'reviewed_at' => now(),
            'approved_at' => now(),
        ])->save();

        return [...$scenario, 'request' => $scenario['request']->fresh()];
    }

    /**
     * A request written past the model and past the service, so `refund_requests`
     * `.open_user_id` is the only thing left that can refuse it.
     */
    public static function insertRawRequest(User $user, Payment $payment, string $status): int
    {
        return (int) DB::table('refund_requests')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'payment_id' => $payment->getKey(),
            'user_id' => $user->getKey(),
            'status' => $status,
            'reason' => Crypt::encryptString('Tashqaridan yozilgan sorov.'),
            'requested_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The same order, carrying the intent marker `createProviderOriginIntent()` writes for
     * an automatic renewal. That marker is what moves the payment off the one-per-lifetime
     * allowance and onto the per-rolling-year renewal cap.
     *
     * @param  array<string, mixed>  $paymentOverrides
     * @return array{user: User, payment: Payment, subscription: Subscription, provider: PaymentProvider, charge: PaymentTransaction}
     */
    public static function renewalScenario(
        ?User $user = null,
        string $providerCode = 'paynet',
        string $status = PaymentStatus::Paid->value,
        DateTimeInterface|string|null $paidAt = 'now',
        array $paymentOverrides = [],
    ): array {
        $scenario = self::scenario(
            user: $user,
            providerCode: $providerCode,
            status: $status,
            paidAt: $paidAt,
            paymentOverrides: $paymentOverrides,
        );

        $intent = PaymentIntent::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $scenario['user']->getKey(),
            'plan_id' => $scenario['payment']->plan_id,
            'provider_id' => $scenario['provider']->getKey(),
            'amount_minor' => (int) $scenario['payment']->amount_minor,
            'currency' => 'UZS',
            'status' => 'paid',
            'metadata' => ['renewal_origin' => true],
        ]);

        $scenario['payment']->forceFill(['payment_intent_id' => $intent->getKey()])->save();

        return [...$scenario, 'payment' => $scenario['payment']->fresh()];
    }

    /**
     * @param  array<string, mixed>  $paymentOverrides
     * @return array{user: User, payment: Payment, subscription: Subscription, provider: PaymentProvider, charge: PaymentTransaction}
     */
    public static function scenario(
        ?User $user = null,
        string $providerCode = 'paynet',
        string $status = PaymentStatus::Paid->value,
        DateTimeInterface|string|null $paidAt = 'now',
        array $paymentOverrides = [],
    ): array {
        $user ??= User::factory()->create([
            'email_verified_at' => now(),
            'username' => 'refund_'.Str::lower(Str::random(8)),
        ]);
        $plan = Plan::query()->where('code', 'premium')->firstOrFail();
        $provider = self::provider($providerCode);

        $subscription = Subscription::query()->create([
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'status' => SubscriptionStatus::Active->value,
            'source' => 'payment',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'current_period_starts_at' => now()->subDay(),
            'current_period_ends_at' => now()->addMonth(),
        ]);

        $externalId = sprintf('7%06d', ++self::$sequence);

        $payment = Payment::query()->create(array_merge([
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'subscription_id' => $subscription->getKey(),
            'provider_id' => $provider->getKey(),
            'amount_minor' => (int) $plan->price_minor,
            'currency' => 'UZS',
            'status' => $status,
            'external_transaction_id' => $externalId,
            'paid_at' => $paidAt === 'now' ? now() : $paidAt,
        ], $paymentOverrides));

        $charge = PaymentTransaction::query()->create([
            'payment_id' => $payment->getKey(),
            'provider_id' => $provider->getKey(),
            'external_id' => $externalId,
            'type' => 'charge',
            'status' => $status === PaymentStatus::Paid->value ? 'paid' : 'prepared',
            'amount_minor' => (int) $plan->price_minor,
            'payload' => ['seeded' => true],
        ]);

        return compact('user', 'payment', 'subscription', 'provider', 'charge');
    }
}
