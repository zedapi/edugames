<?php

use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('stacks repeated admin grants after the current subscription expiry', function (): void {
    $now = Carbon::parse('2026-06-30 10:00:00');
    $this->travelTo($now);
    $this->seed(PlansSeeder::class);
    Queue::fake();

    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => $now]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);

    foreach (range(1, 4) as $grantNumber) {
        $subscription = $service->createForUser($user, [
            'plan_id' => $plan->getKey(),
            'status' => 'active',
            'source' => 'admin',
            'payment_amount' => Money::major((int) $plan->price_minor),
        ]);

        expect((int) $subscription->current_period_ends_at->diffInDays($now, true))
            ->toBe($grantNumber * 30);
    }

    $periods = Subscription::query()
        ->where('user_id', $user->getKey())
        ->orderBy('current_period_ends_at')
        ->get();

    expect($periods)->toHaveCount(4)
        ->and($periods->pluck('current_period_ends_at')->map(
            fn ($date): int => (int) $date->diffInDays($now, true),
        )->all())->toBe([30, 60, 90, 120])
        ->and(Payment::query()->where('user_id', $user->getKey())->where('status', 'paid')->count())->toBe(4)
        ->and($user->fresh()->activeSubscription?->current_period_ends_at?->equalTo($now->copy()->addDays(30)))->toBeTrue();

    $this->travelTo($now->copy()->addDays(31));

    expect($user->fresh()->activeSubscription?->current_period_ends_at?->equalTo($now->copy()->addDays(60)))->toBeTrue();

    Queue::assertPushed(SendPaymentReceiptEmailJob::class, 4);
});

it('keeps the paid plan in force when an admin stacks a smaller grant after it (O-206)', function (): void {
    $now = Carbon::parse('2026-06-30 10:00:00');
    $this->travelTo($now);
    $this->seed(PlansSeeder::class);
    Queue::fake();

    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => $now]);
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);
    $this->actingAs($admin);

    $paid = $service->createForUser($user, ['plan_id' => $premium->getKey(), 'status' => 'active', 'source' => 'admin']);
    $stacked = $service->createForUser($user, ['plan_id' => $plus->getKey(), 'status' => 'active', 'source' => 'admin']);

    expect($stacked->current_period_starts_at->equalTo($paid->current_period_ends_at))->toBeTrue()
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($paid->getKey())
        ->and($user->fresh()->activeSubscription?->plan_id)->toBe($premium->getKey());

    $this->travelTo($paid->current_period_ends_at->copy()->addMinute());

    expect($user->fresh()->activeSubscription?->getKey())->toBe($stacked->getKey());
});
