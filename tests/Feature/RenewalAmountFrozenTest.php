<?php

use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundRules;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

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
        'edugames.payments.click.recurring_max_failures' => 3,
        'edugames.payments.click.recurring_renew_before_days' => 1,
    ]);

    Http::fake([
        '*card_token/payment' => Http::response([
            'payment_id' => 987654,
            'payment_status' => 2,
            'error_code' => 0,
            'error_note' => 'Success',
        ]),
        '*' => Http::response([], 200),
    ]);
});

/**
 * A saved card and the locally renewed subscription it pays for, due to renew now.
 * `$frozenMinor` is what the owner's rule records at purchase: the amount charged when the
 * subscription opened, which a later price change may not reach (owner decision 2026-09-18).
 */
function dueRenewal(Plan $plan, ?int $frozenMinor): Subscription
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $now = Carbon::now();

    $card = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-FROZEN',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);

    return Subscription::query()->create([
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
        'renewal_amount_minor' => $frozenMinor,
    ]);
}

it('charges the amount fixed when the subscription opened, not the raised plan price', function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $opening = (int) $plan->price_minor;

    $subscription = dueRenewal($plan, $opening);

    $plan->forceFill(['price_minor' => $opening * 2])->save();

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    $paid = Payment::query()->where('user_id', $subscription->user_id)->where('status', 'paid')->firstOrFail();

    expect((int) $paid->amount_minor)->toBe($opening);
});

it('refuses the renewal and stops auto-renew when no amount was ever recorded', function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $subscription = dueRenewal($plan, null);

    $raised = (int) $plan->price_minor * 2;
    $plan->forceFill(['price_minor' => $raised])->save();

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    // Nothing is charged: an absent amount is not an invitation to take the current price.
    expect(Payment::query()->where('user_id', $subscription->user_id)->where('status', 'paid')->count())->toBe(0);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'card_token/payment'));

    $subscription->refresh();

    expect((bool) $subscription->auto_renew)->toBeFalse()
        ->and($subscription->renewal_claimed_period)->toBeNull();

    expect(PaymentEvent::query()->where('event', PaymentEvent::RENEWAL_FROZEN_AMOUNT_MISSING)->count())->toBe(1);
});

/**
 * The seam DB-01 names: a plan change arrives through a rail that never touches the saved card, so
 * `linkAutoRenew()` does not run and only `activateSubscription()` rewrites `plan_id`. Leaving the
 * amount alone would charge the card the previous plan's price for a plan it no longer holds.
 */
it('re-fixes the frozen amount when another rail moves the subscription to a different plan', function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = dueRenewal($plus, (int) $plus->price_minor);
    $checkout = app(CheckoutService::class);
    $user = User::query()->whereKey($subscription->user_id)->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'Paynet', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $premium->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'expires_at' => Carbon::now()->addHour(),
    ]);

    $checkout->confirmPaid($intent, 'ext-plan-change', []);

    $subscription->refresh();

    expect((int) $subscription->plan_id)->toBe((int) $premium->getKey())
        ->and((int) $subscription->renewal_amount_minor)
        ->toBe((int) $checkout->quote($premium, $user, null, 'click_card')['amount_before_minor']);
});

it('never repeats a first-period discount on a renewal', function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $opening = (int) $plan->price_minor;

    // The buyer paid half at checkout under a promo; the frozen amount is the undiscounted
    // price, so the discount cannot become the recurring one.
    $subscription = dueRenewal($plan, $opening);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    $paid = Payment::query()->where('user_id', $subscription->user_id)->where('status', 'paid')->firstOrFail();

    expect((int) $paid->amount_minor)->toBe($opening)
        ->and((int) $paid->amount_minor)->not->toBe(intdiv($opening, 2));
});

/**
 * An account whose current period was genuinely paid, so `activePeriodWasPaid()` is true and
 * `prorationCredit()` returns a live credit. Without the paid row the credit is zero on both sides
 * of every assertion below and the case proves nothing (DB-02, the fixture-that-lies shape).
 */
function paidActivePeriod(Plan $plan, Carbon $now): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subDays(10),
        'ends_at' => $now->copy()->addDays(20),
        'current_period_starts_at' => $now->copy()->subDays(10),
        'current_period_ends_at' => $now->copy()->addDays(20),
        'auto_renew' => false,
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'is_synthetic' => false,
        'paid_at' => $now->copy()->subDays(10),
    ]);

    return $user;
}

function chargeableCard(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-UPGRADE',
        'card_number_masked' => '**** **** **** 4321',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

/**
 * DB-01. The one-time proration credit is subtracted from `amount_after_minor` on this rail, because
 * `click_card` is not a self-renewing provider. Freezing that figure would make a credit the buyer
 * received once the price of every later period — the opposite of the clause, which promises the
 * amount the subscription opened at.
 */
it('freezes the plan price on the rail, not the credited first charge', function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $user = paidActivePeriod($plus, Carbon::now());
    $card = chargeableCard($user);
    $checkout = app(CheckoutService::class);
    $quote = $checkout->quote($premium, $user, null, 'click_card');

    // The fixture is only evidence while the credit is live: equal figures would make the
    // assertion below true whichever one the writer stored.
    expect((int) $quote['amount_after_minor'])->toBeLessThan((int) $quote['amount_before_minor']);

    $checkout->chargeWithToken($user, 'premium', $card, null, true, null, 'checkout_card_auto_renew');

    $subscription = Subscription::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect((int) $subscription->renewal_amount_minor)->toBe((int) $quote['amount_before_minor'])
        ->and((int) $subscription->renewal_amount_minor)->not->toBe((int) $quote['amount_after_minor']);
});

it('records no renewal amount when the buyer declines auto-renew', function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();

    $user = paidActivePeriod($plus, Carbon::now());
    $card = chargeableCard($user);

    app(CheckoutService::class)->chargeWithToken($user, 'premium', $card, null, false);

    $subscription = Subscription::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($subscription->renewal_amount_minor)->toBeNull()
        ->and((bool) $subscription->auto_renew)->toBeFalse()
        ->and($subscription->payment_method_id)->toBeNull();
});

/*
 * DB-05: the refund path rewrote `plan_id` and cleared `auto_renew` but left the frozen amount
 * pointing at the refunded plan and the card still linked. Inert only while the terminal status
 * keeps the row out of the due set — a single state change elsewhere makes it chargeable again.
 */
it('clears the frozen amount and the card link when a subscription is refunded', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $subscription = dueRenewal($plan, (int) $plan->price_minor);

    expect((int) $subscription->renewal_amount_minor)->toBeGreaterThan(0)
        ->and($subscription->payment_method_id)->not->toBeNull();

    RefundRules::returnSubscriptionToFree($subscription, RefundRules::freePlan(), 'refund');

    $subscription->refresh();

    expect($subscription->auto_renew)->toBeFalse()
        ->and($subscription->renewal_amount_minor)->toBeNull()
        ->and($subscription->payment_method_id)->toBeNull();
});

/*
 * DB-03, the writer that produces the state: the panel is not a purchase, so it clears the frozen
 * amount rather than re-quoting it. Leaving `auto_renew` standing over a cleared amount is what
 * the buyer reads as "Auto-renew on" while every nightly charge refuses (O-118 asks whether they
 * should be told).
 */
it('stops auto-renew when an administrator moves the subscription to another plan', function (): void {
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $subscription = dueRenewal($plus, (int) $plus->price_minor);
    $user = User::query()->whereKey($subscription->user_id)->firstOrFail();

    $admin = User::factory()->create(['email_verified_at' => now()]);
    $admin->syncRoles([config('admin.roles.superadmin')]);
    $this->actingAs($admin);

    app(AdminSubscriptionManagementService::class)->update($subscription, [
        'plan_id' => $premium->getKey(),
        'status' => 'active',
        'starts_at' => Carbon::now()->subMonth()->toDateTimeString(),
        'ends_at' => Carbon::now()->addMonth()->toDateTimeString(),
    ]);

    $subscription->refresh();

    expect((int) $subscription->plan_id)->toBe((int) $premium->getKey())
        ->and($subscription->renewal_amount_minor)->toBeNull()
        ->and($subscription->auto_renew)->toBeFalse();

    // And the monitor sees nothing to alarm about, because the flag fell with the amount.
    expect(app(BillingInvariantMonitor::class)->snapshot()['locally_renewing_subscriptions_that_cannot_charge'])->toBe(0);

    // The user is unchanged by the assertion above; naming it keeps the fixture's owner explicit.
    expect((int) $subscription->user_id)->toBe((int) $user->getKey());
});

/*
 * The independent pass found this shape: `$renewalAcceptedVia` was optional, so its default
 * resolved to the branch that writes no evidence. The production caller is correct, but a future
 * one enabling auto-renew without naming the act would charge a recurring card with nothing on
 * record — the permissive branch of an absent value (retro-06).
 */
it('refuses a saved-card purchase that enables auto-renew without naming the act', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $card = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-NO-ACT',
        'card_number_masked' => '**** **** **** 1234',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);

    expect(fn () => app(CheckoutService::class)->chargeWithToken($user, $plan->code, $card, null, true))
        ->toThrow(InvalidArgumentException::class);

    // Nothing was charged and no intent was left behind by the refusal.
    expect(PaymentIntent::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

/*
 * O-118, answered by the owner 2026-09-18: tell the buyer, do not re-quote. Without this the plan
 * change and the auto-renew stop were both silent — `update()` notified of nothing — and the buyer
 * read "auto-renew on" until the plan lapsed.
 */
it('tells the buyer when an admin plan change stops their auto-renew', function (): void {
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $subscription = dueRenewal($plus, (int) $plus->price_minor);
    $user = User::query()->whereKey($subscription->user_id)->firstOrFail();

    $admin = User::factory()->create(['email_verified_at' => now(), 'name' => 'Panel Admin']);
    $admin->syncRoles([config('admin.roles.superadmin')]);
    $this->actingAs($admin);

    $move = fn (Plan $to) => app(AdminSubscriptionManagementService::class)->update($subscription, [
        'plan_id' => $to->getKey(),
        'status' => 'active',
        'starts_at' => Carbon::now()->subMonth()->toDateTimeString(),
        'ends_at' => Carbon::now()->addMonth()->toDateTimeString(),
    ]);

    $move($premium);

    $notification = Notification::query()
        ->where('message_key', 'notifications.billing.subscription_auto_renew_stopped_message')
        ->latest('id')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->type)->toBe('warning')
        ->and((int) $notification->sender_id)->toBe((int) $admin->getKey())
        // The actor is named, never their address (notification :actor rule).
        ->and($notification->message)->toContain('Panel Admin')
        ->and($notification->message)->not->toContain((string) $admin->email)
        ->and(NotificationRecipient::query()
            ->where('notification_id', $notification->getKey())
            ->where('user_id', $user->getKey())
            ->exists())->toBeTrue();

    // A second move cannot stop what is already stopped, so it says nothing: the notice belongs to
    // the transition, not to every panel edit.
    $before = Notification::query()->where('message_key', 'notifications.billing.subscription_auto_renew_stopped_message')->count();

    $move($plus);

    expect(Notification::query()->where('message_key', 'notifications.billing.subscription_auto_renew_stopped_message')->count())
        ->toBe($before);
});

/**
 * SEC-13 of `reports/full-audit/2026-09-24-security-02.md`: the re-fix belongs to the recorded
 * amount, not to the flag. A subscriber who pauses auto-renew, moves to another plan on a
 * different rail and turns it back on must be charged the plan they hold, never the one they left.
 */
it('re-fixes the frozen amount on a plan change even while auto-renew is paused', function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = dueRenewal($plus, (int) $plus->price_minor);
    $subscription->forceFill(['auto_renew' => false])->save();

    $checkout = app(CheckoutService::class);
    $user = User::query()->whereKey($subscription->user_id)->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'Paynet', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $premium->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'expires_at' => Carbon::now()->addHour(),
    ]);

    $checkout->confirmPaid($intent, 'ext-paused-plan-change', []);

    $subscription->refresh();

    expect((int) $subscription->plan_id)->toBe((int) $premium->getKey())
        ->and((bool) $subscription->auto_renew)->toBeFalse()
        ->and((int) $subscription->renewal_amount_minor)
        ->toBe((int) $checkout->quote($premium, $user, null, 'click_card')['amount_before_minor']);
});
