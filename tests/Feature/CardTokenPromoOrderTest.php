<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\IpLocationService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentEventRecorder;
use App\Services\Billing\PaymentFailedMailService;
use App\Services\Billing\PaynetTariffService;
use App\Services\Billing\PlanPriceCampaignService;
use App\Services\Billing\Providers\ClickCardTokenGateway;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Queue::fake();

    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.recurring_renew_before_days' => 1,
    ]);
});

function cardPromoOrderGateway(bool $ok = true): ClickCardTokenGateway
{
    return new class($ok) extends ClickCardTokenGateway
    {
        /** @var list<array{token: string, amount_minor: int, reference: string}> */
        public array $charges = [];

        public ?Closure $onCharge = null;

        public function __construct(private readonly bool $ok) {}

        public function payByToken(string $cardToken, int $amountMinor, string $merchantTransId): array
        {
            $this->charges[] = ['token' => $cardToken, 'amount_minor' => $amountMinor, 'reference' => $merchantTransId];

            if ($this->onCharge instanceof Closure) {
                ($this->onCharge)($merchantTransId);
            }

            return [
                'outcome' => $this->ok ? self::OUTCOME_PAID : self::OUTCOME_FAILED,
                'payment_id' => $this->ok ? '770011' : null,
                'payment_status' => $this->ok ? 2 : null,
                'error_code' => $this->ok ? 0 : -5,
                'error_note' => $this->ok ? 'Success' : 'Declined',
            ];
        }
    };
}

function cardPromoOrderCheckout(ClickCardTokenGateway $gateway, ?Closure $afterQuote = null): CheckoutService
{
    $checkout = new class(app(DailyAnalyticsService::class), app(IpLocationService::class), $gateway, app(PaymentFailedMailService::class), app(PaymentEventRecorder::class), app(PlanPriceCampaignService::class), app(PaynetTariffService::class)) extends CheckoutService
    {
        public ?Closure $afterQuote = null;

        public function quote(Plan $plan, User $user, ?string $promoCode, ?string $providerCode = null, bool $campaignApplies = false, bool $promoRecurs = false): array
        {
            $quote = parent::quote($plan, $user, $promoCode, $providerCode, $campaignApplies, $promoRecurs);

            if ($this->afterQuote instanceof Closure) {
                ($this->afterQuote)();
            }

            return $quote;
        }
    };
    $checkout->afterQuote = $afterQuote;

    return $checkout;
}

function cardPromoOrderCard(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-PROMO-ORDER',
        'card_number_masked' => '**** **** **** 5678',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

function cardPromoOrderPromo(): PromoCode
{
    return PromoCode::query()->create([
        'code' => 'LASTSEAT',
        'type' => 'fixed',
        'value_minor' => 100_000,
        'currency' => 'UZS',
        'max_uses' => 1,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);
}

function cardPromoOrderConsumeLastUse(PromoCode $promo): void
{
    $rival = User::factory()->create(['email_verified_at' => now()]);

    PromoCodeRedemption::query()->create([
        'promo_code_id' => $promo->getKey(),
        'user_id' => $rival->getKey(),
        'plan_id' => null,
        'payment_intent_id' => null,
        'payment_id' => null,
        'code' => $promo->code,
        'amount_before_minor' => 0,
        'discount_amount_minor' => 0,
        'amount_after_minor' => 0,
        'redeemed_at' => now(),
    ]);
    $promo->increment('uses_count');
}

it('never charges the card when the last promo use is taken between the quote and the charge', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $card = cardPromoOrderCard($user);
    $promo = cardPromoOrderPromo();
    $gateway = cardPromoOrderGateway();
    $checkout = cardPromoOrderCheckout($gateway, fn () => cardPromoOrderConsumeLastUse($promo));

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    expect((int) $plan->price_minor)->toBeGreaterThan(100_000);

    try {
        $checkout->chargeWithToken($user, 'premium', $card, 'LASTSEAT', false);
        $this->fail('Expected the purchase to be refused on the exhausted promo.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('promo_code');
    }

    expect($gateway->charges)->toBe([])
        ->and($promo->fresh()->uses_count)->toBe(1)
        ->and(PromoCodeRedemption::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(Payment::query()->where('user_id', $user->getKey())->where('status', PaymentStatus::Paid->value)->count())->toBe(0);
});

it('reserves the promo use before the charge and keeps it on the confirmed purchase', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $card = cardPromoOrderCard($user);
    $promo = cardPromoOrderPromo();
    $gateway = cardPromoOrderGateway();
    $usesAtCharge = null;
    $gateway->onCharge = function () use ($promo, &$usesAtCharge): void {
        $usesAtCharge = (int) $promo->fresh()->uses_count;
    };

    $result = cardPromoOrderCheckout($gateway)->chargeWithToken($user, 'premium', $card, 'LASTSEAT', false);

    expect($result['status'])->toBe('paid')
        ->and($gateway->charges)->toHaveCount(1)
        ->and($usesAtCharge)->toBe(1)
        ->and($promo->fresh()->uses_count)->toBe(1)
        ->and(PromoCodeRedemption::query()->where('payment_intent_id', $result['intent']->getKey())->count())->toBe(1);
});

it('returns the reserved promo use when the card charge is declined', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $card = cardPromoOrderCard($user);
    $promo = cardPromoOrderPromo();
    $gateway = cardPromoOrderGateway(ok: false);

    expect(fn () => cardPromoOrderCheckout($gateway)->chargeWithToken($user, 'premium', $card, 'LASTSEAT', false))
        ->toThrow(ValidationException::class);

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->sole();

    expect($gateway->charges)->toHaveCount(1)
        ->and($intent->status)->toBe('failed')
        ->and($promo->fresh()->uses_count)->toBe(0)
        ->and(PromoCodeRedemption::query()->where('promo_code_id', $promo->getKey())->count())->toBe(0);
});

it('leaves the provider reference and an error event when a charged card cannot be confirmed', function (string $exit): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $card = cardPromoOrderCard($user);
    $promo = cardPromoOrderPromo();
    $gateway = cardPromoOrderGateway();
    $gateway->onCharge = function (string $reference) use ($exit): void {
        if ($exit === 'promo_limit') {
            $intentId = PaymentIntent::query()->where('public_id', $reference)->value('id');
            PromoCodeRedemption::query()->where('payment_intent_id', $intentId)->delete();

            return;
        }

        Payment::updating(static function (Payment $payment): void {
            if ($payment->isDirty('status') && $payment->status === PaymentStatus::Paid) {
                throw new RuntimeException('activation store unavailable');
            }
        });
    };

    $charge = fn (): array => cardPromoOrderCheckout($gateway)->chargeWithToken($user, 'premium', $card, 'LASTSEAT', false);

    $exit === 'promo_limit'
        ? expect($charge)->toThrow(ValidationException::class)
        : expect($charge()['status'])->toBe('pending');

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->sole();
    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->sole();

    expect($gateway->charges)->toHaveCount(1)
        ->and($payment->external_transaction_id)->toBe('770011')
        ->and($payment->status)->not->toBe(PaymentStatus::Paid);

    $event = PaymentEvent::query()->where('payment_intent_id', $intent->getKey())->sole();

    expect($event->event)->toBe(PaymentEvent::CARD_CHARGE_UNCONFIRMED)
        ->and($event->severity)->toBe(PaymentEvent::SEVERITY_ERROR)
        ->and($event->external_id)->toBe('770011')
        ->and((int) $event->payment_id)->toBe((int) $payment->getKey())
        ->and((int) $event->amount_minor)->toBe((int) $intent->amount_minor)
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(0);
})->with(['promo_limit', 'confirmation_error']);

it('leaves the provider reference and an error event when a charged renewal cannot be confirmed', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $card = cardPromoOrderCard($user);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $card->getKey(),
        'renewal_amount_minor' => (int) $plan->price_minor,
    ]);
    $gateway = cardPromoOrderGateway();
    $gateway->onCharge = function (): void {
        Payment::updating(static function (Payment $payment): void {
            if ($payment->isDirty('status') && $payment->status === PaymentStatus::Paid) {
                throw new RuntimeException('activation store unavailable');
            }
        });
    };

    expect(fn () => cardPromoOrderCheckout($gateway)->chargeRenewal($subscription))
        ->toThrow(RuntimeException::class);

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->sole();
    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->sole();

    expect($gateway->charges)->toHaveCount(1)
        ->and($payment->external_transaction_id)->toBe('770011');

    $event = PaymentEvent::query()->where('payment_intent_id', $intent->getKey())->sole();

    expect($event->event)->toBe(PaymentEvent::CARD_CHARGE_UNCONFIRMED)
        ->and($event->severity)->toBe(PaymentEvent::SEVERITY_ERROR);
});

it('records no unconfirmed charge when a fully discounted card order cannot be confirmed', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $card = cardPromoOrderCard($user);
    cardPromoOrderPromo()->forceFill(['type' => 'percent', 'value_minor' => 10_000])->save();
    $gateway = cardPromoOrderGateway();
    Payment::updating(static function (Payment $payment): void {
        if ($payment->isDirty('status') && $payment->status === PaymentStatus::Paid) {
            throw new RuntimeException('activation store unavailable');
        }
    });

    expect(fn () => cardPromoOrderCheckout($gateway)->chargeWithToken($user, 'premium', $card, 'LASTSEAT', false))
        ->toThrow(RuntimeException::class);

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->sole();

    expect((int) $intent->amount_minor)->toBe(0)
        ->and($gateway->charges)->toBe([])
        ->and(PaymentEvent::query()->where('event', PaymentEvent::CARD_CHARGE_UNCONFIRMED)->count())->toBe(0)
        ->and(data_get($intent->metadata, 'charge_pending'))->toBeNull()
        ->and($intent->payment->external_transaction_id)->toBeNull();
});
