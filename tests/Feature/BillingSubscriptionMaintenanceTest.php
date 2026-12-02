<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\SubscriptionReminderService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function maintenanceBillingPair(User $user, Plan $plan, PaymentProvider $provider, string $status, Carbon $expiresAt): array
{
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
        'metadata' => [],
        'expires_at' => $expiresAt,
        'confirmed_at' => $status === 'paid' ? now() : null,
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
    ]);

    return [$intent, $payment];
}

function reminderSubscriptionFor(User $user, string $planCode, Carbon $endsAt): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonths(2),
        'ends_at' => $endsAt,
        'current_period_starts_at' => now()->subMonths(2),
        'current_period_ends_at' => $endsAt,
    ]);
}

it('expires only stale pending intents and marks their payments expired', function (): void {
    $this->travelTo(Carbon::parse('2026-07-01 09:00:00'));

    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'Paynet', 'is_active' => true]);

    [$stale, $stalePayment] = maintenanceBillingPair($user, $plan, $provider, 'pending', now()->subHour());
    [$fresh, $freshPayment] = maintenanceBillingPair($user, $plan, $provider, 'pending', now()->addHour());
    [$paid, $paidPayment] = maintenanceBillingPair($user, $plan, $provider, 'paid', now()->subHour());

    $expired = app(CheckoutService::class)->expirePendingIntents();

    expect($expired)->toBe(1)
        ->and($stale->fresh()->status)->toBe('expired')
        ->and($stalePayment->fresh()->status)->toBe(PaymentStatus::Expired)
        ->and($fresh->fresh()->status)->toBe('pending')
        ->and($freshPayment->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and($paid->fresh()->status)->toBe('paid')
        ->and($paidPayment->fresh()->status)->toBe(PaymentStatus::Paid);
});

it('notifies a subscriber whose access ends in three days and does not resend on re-run', function (): void {
    $this->travelTo(Carbon::parse('2026-07-01 12:00:00'));

    $user = User::factory()->create(['locale' => 'uz']);
    $subscription = reminderSubscriptionFor($user, 'premium', now()->addDays(3));

    $sent = app(SubscriptionReminderService::class)->sendDueReminders();

    expect($sent)->toBe(1)
        ->and(Notification::query()->where('type', 'warning')->count())->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(1);

    $notification = Notification::query()->where('type', 'warning')->sole();
    expect((int) data_get($notification->params, 'subscription_id'))->toBe($subscription->getKey())
        ->and((int) data_get($notification->params, 'days'))->toBe(3);

    $resent = app(SubscriptionReminderService::class)->sendDueReminders();

    expect($resent)->toBe(0)
        ->and(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('sends the same reminder offset again for a later billing period', function (): void {
    $this->travelTo(Carbon::parse('2026-07-01 12:00:00'));

    $user = User::factory()->create(['locale' => 'uz']);
    $subscription = reminderSubscriptionFor($user, 'premium', now()->addDays(3));
    $service = app(SubscriptionReminderService::class);

    expect($service->sendDueReminders())->toBe(1);

    $this->travelTo(Carbon::parse('2026-08-01 12:00:00'));
    $subscription->forceFill([
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3),
    ])->save();

    expect($service->sendDueReminders())->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(2)
        ->and(DB::table('subscription_reminder_sends')->where('subscription_id', $subscription->getKey())->count())->toBe(2);
});

it('does not remind subscriptions ending outside the three and one day windows', function (): void {
    $this->travelTo(Carbon::parse('2026-07-01 12:00:00'));

    $user = User::factory()->create(['locale' => 'uz']);
    reminderSubscriptionFor($user, 'premium', now()->addDays(10));

    $sent = app(SubscriptionReminderService::class)->sendDueReminders();

    expect($sent)->toBe(0)
        ->and(NotificationRecipient::query()->count())->toBe(0);
});

// Legacy-shape subscriptions (current_period_ends_at null, ends_at set) are
// entitled everywhere the access checks look, so they must receive the same
// 3/1/0-day reminders; the claim key falls back to ends_at for them.
it('reminds a legacy-shape subscription that keeps its period only in ends_at', function (): void {
    $this->travelTo(Carbon::parse('2026-07-01 12:00:00'));

    $user = User::factory()->create(['locale' => 'uz']);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonths(2),
        'ends_at' => now()->addDays(3),
        'current_period_starts_at' => null,
        'current_period_ends_at' => null,
    ]);

    $sent = app(SubscriptionReminderService::class)->sendDueReminders();

    expect($sent)->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(DB::table('subscription_reminder_sends')
            ->where('subscription_id', $subscription->getKey())
            ->where('period_key', now()->addDays(3)->format('Y-m-d'))
            ->count())->toBe(1);

    $resent = app(SubscriptionReminderService::class)->sendDueReminders();

    expect($resent)->toBe(0);
});
