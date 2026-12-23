<?php

use App\Enums\PaymentStatus;
use App\Exceptions\Billing\UpgradeCreditChangedException;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Queue::fake();
});

// ── helpers ───────────────────────────────────────────────────────────────────

function makeIntent(User $user, Plan $plan, PaymentProvider $provider): PaymentIntent
{
    $proration = app(CheckoutService::class)->prorationCredit($user, $plan);

    return PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $plan->price_minor - $proration['credit_minor'],
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [
            'change_type' => $proration['change_type'],
            'previous_plan_id' => $proration['previous_plan_id'],
            'proration_credit_minor' => $proration['credit_minor'],
            'proration_basis_payment_id' => $proration['basis_payment_id'] ?? null,
        ],
        'expires_at' => now()->addHour(),
    ]);
}

// ── happy path ────────────────────────────────────────────────────────────────

it('activates a subscription and marks intent+payment paid on confirm', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $intent = makeIntent($user, $plan, $provider);

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(0);

    $confirmed = app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-001', ['status' => 'PAYMENT_STATUS_PAID']);

    // Intent status must be paid
    expect($confirmed->status)->toBe('paid')
        ->and($confirmed->confirmed_at)->not->toBeNull();

    // Payment record created and confirmed
    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();
    expect($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->external_transaction_id)->toBe('ext-tx-001');

    // Subscription activated for the user
    $subscription = Subscription::query()
        ->where('user_id', $user->getKey())
        ->where('status', 'active')
        ->first();

    expect($subscription)->not->toBeNull()
        ->and($subscription->plan_id)->toBe($plan->getKey())
        ->and($confirmed->subscription_id)->toBe($subscription->getKey())
        ->and($payment->subscription_id)->toBe($subscription->getKey())
        ->and($subscription->current_period_ends_at)->not->toBeNull()
        ->and($subscription->current_period_ends_at->greaterThan(now()))->toBeTrue();

    // Receipt email queued
    Queue::assertPushed(SendPaymentReceiptEmailJob::class, function (SendPaymentReceiptEmailJob $job) use ($payment): bool {
        return $job->paymentId === $payment->getKey();
    });
});

it('extends an existing active subscription rather than creating a duplicate', function (): void {
    $now = Carbon::parse('2026-06-01 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $firstEndsAt = $now->copy()->addDays(5);
    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $firstEndsAt,
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $firstEndsAt,
    ]);

    $intent = makeIntent($user, $plan, $provider);
    app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-extension', []);

    $rows = Subscription::query()->where('user_id', $user->getKey())->get();
    expect($rows)->toHaveCount(1);

    $updated = $subscription->fresh();
    expect($updated->current_period_ends_at->equalTo($firstEndsAt->copy()->addMonth()))->toBeTrue()
        ->and($updated->ends_at->equalTo($firstEndsAt->copy()->addMonth()))->toBeTrue()
        ->and((int) $updated->current_period_ends_at->diffInDays($now, true))->toBe(35);
});

it('stacks a second checkout quoted as new onto the period the first one bought', function (): void {
    $now = Carbon::parse('2026-06-01 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $first = makeIntent($user, $plan, $provider);
    $second = makeIntent($user, $plan, $provider);

    expect(data_get($first->metadata, 'change_type'))->toBe('new')
        ->and(data_get($second->metadata, 'change_type'))->toBe('new');

    app(CheckoutService::class)->confirmPaid($first, 'ext-tx-first-tab', []);
    $this->travelTo($now->copy()->addMinutes(10));
    app(CheckoutService::class)->confirmPaid($second, 'ext-tx-second-tab', []);

    $row = Subscription::query()->where('user_id', $user->getKey())->sole();

    expect($row->current_period_ends_at->toDateTimeString())->toBe('2026-08-01 12:00:00')
        ->and($row->ends_at->toDateTimeString())->toBe('2026-08-01 12:00:00')
        ->and($row->current_period_starts_at->toDateTimeString())->toBe('2026-06-01 12:00:00');
});

it('refuses a second credited upgrade once the first has spent the basis', function (): void {
    $now = Carbon::parse('2026-06-01 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subDays(15),
        'ends_at' => $now->copy()->addDays(15),
        'current_period_starts_at' => $now->copy()->subDays(15),
        'current_period_ends_at' => $now->copy()->addDays(15),
    ]);
    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => (int) $plus->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => $now->copy()->subDays(15),
        'is_synthetic' => false,
    ]);

    $first = makeIntent($user, $vip, $provider);
    $second = makeIntent($user, $vip, $provider);

    expect(data_get($first->metadata, 'change_type'))->toBe('upgrade')
        ->and(data_get($second->metadata, 'change_type'))->toBe('upgrade')
        ->and(data_get($second->metadata, 'proration_credit_minor'))->toBeGreaterThan(0);

    app(CheckoutService::class)->confirmPaid($first, 'ext-tx-first-upgrade', []);
    $this->travelTo($now->copy()->addMinutes(10));
    expect(fn () => app(CheckoutService::class)->confirmPaid($second, 'ext-tx-second-upgrade', []))
        ->toThrow(UpgradeCreditChangedException::class);

    $row = $subscription->fresh();

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and((int) $row->plan_id)->toBe((int) $vip->getKey())
        ->and($row->current_period_ends_at->toDateTimeString())->toBe('2027-06-01 12:00:00')
        ->and($row->current_period_starts_at->toDateTimeString())->toBe('2026-06-01 12:00:00');
});

it('keeps the remainder of a gift period when its holder buys a paid plan', function (): void {
    $now = Carbon::parse('2026-06-01 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $gift = Plan::query()->where('code', 'gift')->firstOrFail();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $gift->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => $now->copy()->subDays(10),
        'ends_at' => $now->copy()->addDays(20),
        'current_period_starts_at' => $now->copy()->subDays(10),
        'current_period_ends_at' => $now->copy()->addDays(20),
    ]);

    $intent = makeIntent($user, $plus, $provider);
    app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-gift-holder', []);

    $row = $subscription->fresh();

    expect($row->current_period_ends_at->toDateTimeString())->toBe('2026-07-21 12:00:00')
        ->and((int) $row->plan_id)->toBe((int) $plus->getKey())
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(data_get($intent->metadata, 'change_type'))->toBe('upgrade_uncredited')
        ->and(data_get($intent->metadata, 'proration_credit_minor'))->toBe(0);
});

it('replaces a free-plan period the grant stand-down does not reach instead of stacking it', function (): void {
    $now = Carbon::parse('2026-06-01 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $free = Plan::query()->where('code', 'free')->firstOrFail();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $free->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => $now->copy()->subDays(10),
        'ends_at' => $now->copy()->addDays(20),
        'current_period_starts_at' => $now->copy()->subDays(10),
        'current_period_ends_at' => $now->copy()->addDays(20),
    ]);

    $intent = makeIntent($user, $plus, $provider);
    app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-admin-free', []);

    $row = $subscription->fresh();

    expect($row->current_period_ends_at->toDateTimeString())->toBe('2026-07-01 12:00:00')
        ->and($row->current_period_starts_at->toDateTimeString())->toBe('2026-06-01 12:00:00')
        ->and((int) $row->plan_id)->toBe((int) $plus->getKey())
        ->and(data_get($intent->metadata, 'change_type'))->toBe('new');
});

it('starts a paid subscription from now when the previous subscription is expired', function (): void {
    $now = Carbon::parse('2026-06-01 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonths(2),
        'ends_at' => $now->copy()->subDay(),
        'current_period_starts_at' => $now->copy()->subMonths(2),
        'current_period_ends_at' => $now->copy()->subDay(),
    ]);

    $intent = makeIntent($user, $plan, $provider);
    app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-after-expiry', []);

    $renewed = Subscription::query()
        ->where('user_id', $user->getKey())
        ->where('current_period_ends_at', '>', $now)
        ->firstOrFail();

    expect($renewed->current_period_starts_at->equalTo($now))->toBeTrue()
        ->and($renewed->starts_at->equalTo($now))->toBeTrue()
        ->and($renewed->current_period_ends_at->equalTo($now->copy()->addMonth()))->toBeTrue();
});

it('locks the subscription owner before checking for an active subscription', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $intent = makeIntent($user, $plan, $provider);
    $connection = DB::connection();
    $originalGrammar = $connection->getQueryGrammar();
    $queries = [];

    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value ? '/* for update */' : '';
        }
    });

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-owner-lock', []);
    } finally {
        $connection->setQueryGrammar($originalGrammar);
    }

    expect(collect($queries)->contains(fn (string $sql): bool => str_contains($sql, 'from "users"')
        && str_contains($sql, '/* for update */')))->toBeTrue();
});

it('is idempotent — re-confirming the same intent does not double-activate', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $intent = makeIntent($user, $plan, $provider);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-idem', []);
    app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-idem', []); // duplicate

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1);
    expect(Payment::query()->where('payment_intent_id', $intent->getKey())->count())->toBe(1);

    // Receipt emailed only once
    Queue::assertPushed(SendPaymentReceiptEmailJob::class, 1);
});

it('records one promo redemption when confirmPaid is retried for the same intent', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);
    $promo = PromoCode::query()->create([
        'code' => 'IDEMPROMO',
        'type' => 'percent',
        'value_minor' => 1000,
        'currency' => 'UZS',
        'max_uses' => 10,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);
    $promo->plans()->attach($plan);

    $intent = makeIntent($user, $plan, $provider);
    $intent->forceFill([
        'metadata' => [
            'promo' => [
                'id' => $promo->getKey(),
                'code' => $promo->code,
            ],
            'amount_before_minor' => $plan->price_minor,
            'discount_amount_minor' => 0,
            'amount_after_minor' => $plan->price_minor,
        ],
    ])->save();

    app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-promo-idem', []);
    app(CheckoutService::class)->confirmPaid($intent, 'ext-tx-promo-idem', []);

    expect(Payment::query()->where('payment_intent_id', $intent->getKey())->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(PromoCodeRedemption::query()->where('payment_intent_id', $intent->getKey())->count())->toBe(1)
        ->and($promo->fresh()->uses_count)->toBe(1);
});
