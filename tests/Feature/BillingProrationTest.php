<?php

use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * O-63: the proration credit is owed to the `payments` entry behind the period, never to the
 * `source` label, so the fixture property that makes the credit observable is a linked,
 * non-synthetic, non-zero paid payment — and its absence is what makes a granted, gifted or
 * imported period observable as uncredited.
 */
function activeSubscriptionFor(
    User $user,
    string $planCode,
    Carbon $start,
    Carbon $end,
    bool $paid = true,
    string $source = 'payment',
): Subscription {
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => $source,
        'starts_at' => $start,
        'ends_at' => $end,
        'current_period_starts_at' => $start,
        'current_period_ends_at' => $end,
    ]);

    if ($paid) {
        Payment::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'subscription_id' => $subscription->getKey(),
            'amount_minor' => (int) $plan->price_minor,
            'currency' => 'UZS',
            'status' => 'paid',
            'is_synthetic' => false,
        ]);
    }

    return $subscription;
}

it('adds no proration for a brand-new subscriber', function (): void {
    $user = User::factory()->create();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $quote = app(CheckoutService::class)->quote($premium, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('new')
        ->and($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['amount_after_minor'])->toBe((int) $premium->price_minor);
});

it('credits the unused value of the current plan when upgrading', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    activeSubscriptionFor($user, 'plus', $now->copy()->subDays(15), $now->copy()->addDays(15));

    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $quote = app(CheckoutService::class)->quote($vip, $user, null, 'paynet');

    // Exactly half the plus period remains → half of the plus price is credited.
    $expectedCredit = (int) round($plus->price_minor * 0.5);

    expect($quote['change_type'])->toBe('upgrade')
        ->and($quote['proration_credit_minor'])->toBe($expectedCredit)
        ->and($quote['amount_after_minor'])->toBe((int) $vip->price_minor - $expectedCredit);
});

it('quotes one upgrade amount for the whole clock hour, and a smaller credit in the next', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:30');
    $this->travelTo($now);

    $user = User::factory()->create();
    activeSubscriptionFor($user, 'plus', $now->copy()->subDays(15), $now->copy()->addDays(15));

    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $checkout = app(CheckoutService::class);

    $opened = $checkout->quote($vip, $user, null, 'paynet');

    $this->travelTo(Carbon::parse('2026-06-15 12:40:00'));
    $submitted = $checkout->quote($vip, $user, null, 'paynet');

    expect($submitted['proration_credit_minor'])->toBe($opened['proration_credit_minor'])
        ->and($submitted['amount_after_minor'])->toBe($opened['amount_after_minor']);

    $this->travelTo(Carbon::parse('2026-06-15 13:00:00'));
    $nextHour = $checkout->quote($vip, $user, null, 'paynet');

    expect($nextHour['proration_credit_minor'])->toBeLessThan($opened['proration_credit_minor']);
});

it('credits nothing once the period has ended, inside the hour it ended in', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    activeSubscriptionFor($user, 'plus', $now->copy()->subDays(30), $now->copy()->addMinutes(5));

    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    $this->travelTo(Carbon::parse('2026-06-15 12:30:00'));
    $quote = app(CheckoutService::class)->quote($vip, $user, null, 'paynet');

    expect($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['amount_after_minor'])->toBe((int) $vip->price_minor);
});

it('never credits more than the amount owed', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    // Current plan (vip, 199k) worth far more than the upgrade target would ever be, but a
    // downgrade earns no credit, so the guard is exercised by a same-price edge instead:
    $user = User::factory()->create();
    activeSubscriptionFor($user, 'plus', $now->copy()->subSecond(), $now->copy()->addYears(5));

    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $quote = app(CheckoutService::class)->quote($vip, $user, null, 'paynet');

    expect($quote['proration_credit_minor'])->toBeLessThanOrEqual($quote['amount_before_minor'])
        ->and($quote['amount_after_minor'])->toBeGreaterThanOrEqual(0);
});

it('does not prorate a same-plan renewal', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    activeSubscriptionFor($user, 'plus', $now->copy()->subDays(10), $now->copy()->addDays(20));

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $quote = app(CheckoutService::class)->quote($plus, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('renewal')
        ->and($quote['proration_credit_minor'])->toBe(0);
});

it('does not credit a downgrade', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    activeSubscriptionFor($user, 'vip', $now->copy()->subMonths(2), $now->copy()->addMonths(10));

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $quote = app(CheckoutService::class)->quote($plus, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('downgrade')
        ->and($quote['proration_credit_minor'])->toBe(0);
});

/**
 * SEC-11: no writer updates `subscriptions.source` when money lands on a reused row, so a
 * buyer who paid during the free month kept a `free` label forever and lost the credit. The
 * paid fact is the linked payment, not the label.
 */
it('credits a paid period on a row the buyer did not open by paying', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    activeSubscriptionFor($user, 'plus', $now->copy()->subDays(15), $now->copy()->addDays(15), source: 'free');

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    $quote = app(CheckoutService::class)->quote($vip, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('upgrade')
        ->and($quote['proration_credit_minor'])->toBe((int) round($plus->price_minor * 0.5));
});

/**
 * SEC-11: an uncredited remainder is never forfeited. A period with no payment behind it earns
 * no cash credit, so it must stack onto the new plan the way a downgrade's remainder does —
 * and it must not be announced as an `upgrade`, which is what restarts the period.
 */
it('stacks the remainder of an unpaid period instead of forfeiting it', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $sub = activeSubscriptionFor(
        $user,
        'plus',
        $now->copy()->subDays(15),
        $now->copy()->addDays(15),
        paid: false,
        source: 'import',
    );

    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $checkout = app(CheckoutService::class);
    $quote = $checkout->quote($vip, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('upgrade_uncredited')
        ->and($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['amount_after_minor'])->toBe((int) $vip->price_minor);

    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $vip->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $vip->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => $quote['change_type']],
        'expires_at' => $now->copy()->addHour(),
    ]);

    $checkout->confirmPaid($intent, 'ext-uncredited-upgrade', []);

    $sub->refresh();

    // The 15 unused days survive the upgrade instead of being paid for twice.
    expect($sub->plan_id)->toBe($vip->getKey())
        ->and($sub->current_period_ends_at->equalTo($now->copy()->addDays(15)->addMonths(12)))->toBeTrue();
});

/**
 * The other side of the same seam: a period worth nothing has no remainder to carry, so the
 * free month is replaced rather than stacked. Stacking it would hand every converting buyer
 * the rest of their free month on the paid plan.
 */
it('starts a fresh period when a worthless period is replaced by a paid plan', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $sub = activeSubscriptionFor(
        $user,
        'free',
        $now->copy()->subDays(10),
        $now->copy()->addDays(20),
        paid: false,
        source: 'free',
    );

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $checkout = app(CheckoutService::class);
    $quote = $checkout->quote($plus, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('new')
        ->and($quote['proration_credit_minor'])->toBe(0);

    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plus->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => $quote['change_type']],
        'expires_at' => $now->copy()->addHour(),
    ]);

    $checkout->confirmPaid($intent, 'ext-free-replaced', []);

    $sub->refresh();
    $paid = Subscription::query()
        ->where('user_id', $user->getKey())
        ->where('plan_id', $plus->getKey())
        ->sole();

    expect($sub->status)->toBe(SubscriptionStatus::Cancelled)
        ->and($sub->cancellation_reason)->toBe(FreeSubscriptionService::PURCHASE_PAUSED_REASON)
        ->and($paid->current_period_starts_at->equalTo($now))->toBeTrue()
        ->and($paid->current_period_ends_at->equalTo($now->copy()->addMonth()))->toBeTrue();
});

it('resets the subscription period on a credited upgrade instead of stacking', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $sub = activeSubscriptionFor($user, 'plus', $now->copy()->subDays(15), $now->copy()->addDays(15));

    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);
    $quote = app(CheckoutService::class)->quote($vip, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('upgrade')
        ->and($quote['proration_credit_minor'])->toBeGreaterThan(0);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $vip->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $quote['amount_after_minor'],
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [
            'change_type' => $quote['change_type'],
            'previous_plan_id' => $quote['previous_plan_id'],
            'proration_credit_minor' => $quote['proration_credit_minor'],
            'proration_basis_payment_id' => $quote['proration_basis_payment_id'],
        ],
        'expires_at' => $now->copy()->addHour(),
    ]);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-upgrade', []);

    $sub->refresh();
    expect($sub->plan_id)->toBe($vip->getKey())
        ->and($sub->current_period_starts_at->equalTo($now))->toBeTrue()
        ->and($sub->current_period_ends_at->equalTo($now->copy()->addMonths(12)))->toBeTrue()
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('starts new-plan usage at zero when a free user upgrades to a paid plan', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();

    // Provision the free tier and partially consume its crossword allowance (limit 3).
    $usage = app(MaterialUsageService::class);
    $usage->consume($user, 'crossword');
    $usage->consume($user, 'crossword');
    $user->unsetRelation('activeSubscription');
    expect($usage->snapshot($user, 'crossword')['used'])->toBe(2);
    $user->unsetRelation('activeSubscription');

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plus->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => 'new'],
        'expires_at' => $now->copy()->addHour(),
    ]);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-free-to-paid', []);
    $user->unsetRelation('activeSubscription');

    $snapshot = $usage->snapshot($user, 'crossword');

    // The purchase opens its own row beside the stood-down grant, so the paid allowance
    // starts fresh while the spent free remainder survives the sale (O-77).
    expect($snapshot['subscription']['plan']['code'])->toBe('plus')
        ->and($snapshot['limit'])->toBe(15)
        ->and($snapshot['used'])->toBe(0)
        ->and($snapshot['remaining'])->toBe(15)
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(2);
});

it('grants a fresh allowance when the same plan is renewed', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $periodStart = $now->copy()->subDays(20);
    $periodEnd = $now->copy()->addDays(10);
    $sub = activeSubscriptionFor($user, 'plus', $periodStart, $periodEnd);

    // Exhaust the running period's crossword allowance (plus = 15).
    $usage = app(MaterialUsageService::class);
    foreach (range(1, 15) as $ignored) {
        $usage->consume($user, 'crossword');
    }

    $user->unsetRelation('activeSubscription');
    $before = $usage->snapshot($user, 'crossword');
    expect($before['remaining'])->toBe(0)
        ->and($before['allowed'])->toBeFalse();

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plus->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => 'renewal'],
        'expires_at' => $now->copy()->addHour(),
    ]);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-same-plan-renewal', []);

    $sub->refresh();
    $user->unsetRelation('activeSubscription');
    $after = $usage->snapshot($user, 'crossword');

    // A same-plan renewal stacks months onto the running period and keeps the
    // period anchor, so the allowance can only reset by clearing the counter.
    expect($sub->current_period_starts_at->equalTo($periodStart))->toBeTrue()
        ->and($sub->current_period_ends_at->equalTo($periodEnd->copy()->addMonth()))->toBeTrue()
        ->and($after['used'])->toBe(0)
        ->and($after['remaining'])->toBe(15)
        ->and($after['allowed'])->toBeTrue();
});

/**
 * The credit basis is the money the buyer paid for the period, never the list price: a promo
 * first charge that earned a near-list credit would make the upgrade cheaper than the plan.
 */
it('caps the proration credit at the amount actually paid for the period', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $subscription = activeSubscriptionFor($user, 'plus', $now->copy()->subDay(), $now->copy()->addDays(29));

    $paidMinor = 290_000;
    Payment::query()->where('subscription_id', $subscription->getKey())->update(['amount_minor' => $paidMinor]);

    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $quote = app(CheckoutService::class)->quote($vip, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('upgrade')
        ->and($quote['proration_credit_minor'])->toBeLessThanOrEqual($paidMinor)
        ->and($quote['proration_credit_minor'])->toBeGreaterThan(0);
});

/**
 * QA-01 of `reports/full-audit/2026-09-24-qa-03.md`: renewals charge the same row, so a
 * row's paid total grows every period and a cap on that total stops binding after the first
 * renewal. The basis is the latest paid payment — the one that bought the current period —
 * and the credit is its unused share, here after the list price doubled over two renewals.
 */
it('credits the unused share of the payment that bought the current period on a renewed row', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $subscription = activeSubscriptionFor($user, 'plus', $now->copy()->subDay(), $now->copy()->addDays(29));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $frozenMinor = (int) $plus->price_minor;

    foreach (range(1, 2) as $renewal) {
        Payment::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->getKey(),
            'plan_id' => $plus->getKey(),
            'subscription_id' => $subscription->getKey(),
            'amount_minor' => $frozenMinor,
            'currency' => 'UZS',
            'status' => 'paid',
            'is_synthetic' => false,
        ]);
    }

    $plus->forceFill(['price_minor' => $frozenMinor * 2])->save();

    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $quote = app(CheckoutService::class)->quote($vip, $user, null, 'paynet');

    expect($quote['change_type'])->toBe('upgrade')
        ->and($quote['proration_credit_minor'])->toBe((int) round($frozenMinor * 29 / 30));
});

/**
 * O-139 (2026-09-25): a credited upgrade re-plans the same row and links a payment reduced by
 * the credit it carried, so the next upgrade in the same period must count that credit as money
 * paid for the period. PLUS -> PREMIUM credits half of PLUS; half-way through PREMIUM the period
 * was worth PREMIUM's full price, not the net charge.
 */
it('counts the credit an upgrade carried when the same period is upgraded again', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $row = activeSubscriptionFor($user, 'plus', $now->copy()->subDays(15), $now->copy()->addDays(15));
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $checkout = app(CheckoutService::class);

    $first = $checkout->quote($premium, $user, null, 'paynet');
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $first['amount_after_minor'],
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [
            'change_type' => $first['change_type'],
            'previous_plan_id' => $first['previous_plan_id'],
            'proration_credit_minor' => $first['proration_credit_minor'],
            'proration_basis_payment_id' => $first['proration_basis_payment_id'],
        ],
        'expires_at' => $now->copy()->addHour(),
    ]);
    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $first['amount_after_minor'],
        'currency' => 'UZS',
        'status' => 'pending',
    ]);
    $checkout->confirmPaid($intent->fresh(), 'ext-first-upgrade', []);

    $row->refresh();
    expect((int) $row->plan_id)->toBe((int) $premium->getKey())
        ->and($first['proration_credit_minor'])->toBeGreaterThan(0);

    $start = $row->current_period_starts_at->getTimestamp();
    $end = $row->current_period_ends_at->getTimestamp();
    $this->travelTo(Carbon::createFromTimestamp(intdiv($start + $end, 2), config('app.timezone')));

    $second = app()->make(CheckoutService::class)->quote($vip, $user->fresh(), null, 'paynet');
    $fair = (int) round((int) $premium->price_minor * ($end - now()->getTimestamp()) / ($end - $start));

    expect($second['change_type'])->toBe('upgrade')
        ->and($second['proration_credit_minor'])->toBe($fair);
});

/**
 * O-139 (2026-09-25): a period bought for nothing earns nothing. A same-plan renewal paid with a
 * full promo is a zero `paid` payment on the row; an older charge for an earlier period must not
 * stand in for it, so the remainder stacks uncredited as any unpaid period's does.
 */
it('credits nothing for a current period that was bought for zero', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $row = activeSubscriptionFor($user, 'plus', $now->copy()->subDay(), $now->copy()->addDays(29));
    Payment::query()->where('subscription_id', $row->getKey())->update(['paid_at' => $now->copy()->subMonth()]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'subscription_id' => $row->getKey(),
        'amount_minor' => 0,
        'currency' => 'UZS',
        'status' => 'paid',
        'is_synthetic' => false,
        'paid_at' => $now->copy()->subDay(),
    ]);

    $quote = app(CheckoutService::class)->quote(Plan::query()->where('code', 'vip')->firstOrFail(), $user, null, 'paynet');

    expect($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['change_type'])->toBe('upgrade_uncredited');
});

/**
 * The payment that bought the current period is the one paid last, not the one created last: an
 * intent opened earlier and settled later owns a higher `paid_at` and a lower id. The fixture
 * gives the two payments different amounts so that the order is observable.
 */
it('reads the payment paid last, not the one created last, as the basis', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $row = activeSubscriptionFor($user, 'plus', $now->copy()->subDay(), $now->copy()->addDays(29), paid: false);

    $payment = fn (int $amount, Carbon $paidAt) => Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'subscription_id' => $row->getKey(),
        'amount_minor' => $amount,
        'currency' => 'UZS',
        'status' => 'paid',
        'is_synthetic' => false,
        'paid_at' => $paidAt,
    ]);

    $paidLast = intdiv((int) $plus->price_minor, 2);
    $payment($paidLast, $now->copy()->subDay());
    $payment((int) $plus->price_minor, $now->copy()->subMonth());

    $quote = app(CheckoutService::class)->quote(Plan::query()->where('code', 'vip')->firstOrFail(), $user, null, 'paynet');

    expect($quote['change_type'])->toBe('upgrade')
        ->and($quote['proration_credit_minor'])->toBe((int) round($paidLast * 29 / 30));
});

/**
 * A legacy `free` payment is imported synthetic but keeps the price it was listed at, so the
 * synthetic flag, not the amount, is what makes it earn nothing.
 */
it('credits nothing when the payment that bought the period is synthetic, whatever its amount', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $row = activeSubscriptionFor($user, 'plus', $now->copy()->subDay(), $now->copy()->addDays(29), paid: false);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $row->plan_id,
        'subscription_id' => $row->getKey(),
        'amount_minor' => (int) Plan::query()->where('code', 'plus')->value('price_minor'),
        'currency' => 'UZS',
        'status' => 'paid',
        'is_synthetic' => true,
        'paid_at' => $now->copy()->subDay(),
    ]);

    $quote = app(CheckoutService::class)->quote(Plan::query()->where('code', 'vip')->firstOrFail(), $user, null, 'paynet');

    expect($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['change_type'])->toBe('upgrade_uncredited');
});

/**
 * ARCH-08 (`2026-09-25-security-02.md` SEC-02): a local checkout never closes a provider-managed
 * row, so its payment stays `paid` and refundable in full; crediting it as well would pay the
 * same money back twice. Such a row earns no credit and its remainder is not claimed.
 */
it('credits nothing against a provider-managed row still in its paid period', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $row = activeSubscriptionFor($user, 'plus', $now->copy()->subDay(), $now->copy()->addDays(29));
    Payment::query()->where('subscription_id', $row->getKey())->update(['paid_at' => $now->copy()->subDay()]);
    $row->forceFill([
        'provider_subscription_id' => 'ls-sub-grace-1',
        'cancel_at_period_end' => true,
        'auto_renew' => false,
    ])->save();

    $quote = app(CheckoutService::class)->quote(Plan::query()->where('code', 'vip')->firstOrFail(), $user, null, 'paynet');

    expect($quote['proration_credit_minor'])->toBe(0)
        ->and($quote['change_type'])->toBe('upgrade_uncredited');
});

/**
 * ARCH-09 (`2026-09-25-security-02.md` SEC-03): a partial provider refund leaves the payment
 * `paid` at its full amount; the basis is what stayed with the platform.
 */
it('nets a settled partial refund out of the basis', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $row = activeSubscriptionFor($user, 'plus', $now->copy()->subDay(), $now->copy()->addDays(29));
    $payment = Payment::query()->where('subscription_id', $row->getKey())->sole();
    $payment->forceFill(['paid_at' => $now->copy()->subDay()])->save();
    $refundedMinor = intdiv((int) $payment->amount_minor, 3);

    App\Models\PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => false])->getKey(),
        'type' => 'refund',
        'status' => 'refunded',
        'amount_minor' => $refundedMinor,
        'idempotency_key' => 'partial-'.$payment->getKey(),
    ]);

    $quote = app(CheckoutService::class)->quote(Plan::query()->where('code', 'vip')->firstOrFail(), $user, null, 'paynet');

    expect($quote['change_type'])->toBe('upgrade')
        ->and($quote['proration_credit_minor'])->toBe((int) round(((int) $payment->amount_minor - $refundedMinor) * 29 / 30));
});
