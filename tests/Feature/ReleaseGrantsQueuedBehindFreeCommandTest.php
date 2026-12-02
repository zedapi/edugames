<?php

use App\Models\AdminAuditLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->now = Carbon::parse('2026-10-17 12:00:00');
    $this->travelTo($this->now);
    $this->seed(PlansSeeder::class);
});

function releaseQueuedRow(User $user, string $planCode, Carbon $startsAt, int $days = 30): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->value('id'),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addDays($days),
        'current_period_starts_at' => $startsAt,
        'current_period_ends_at' => $startsAt->copy()->addDays($days),
    ]);
}

it('starts a grant queued behind the free window now, keeps its end, and is idempotent', function (): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);
    $gift = releaseQueuedRow($user, 'gift', $free->current_period_ends_at->copy());
    $end = $gift->current_period_ends_at->copy();

    $this->artisan('subscriptions:release-grants-queued-behind-free')->assertExitCode(0);

    expect($gift->fresh()->current_period_starts_at->equalTo($free->current_period_ends_at))->toBeTrue()
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($free->getKey());

    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => true])->assertExitCode(0);
    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => true])->assertExitCode(0);

    $gift->refresh();

    expect($gift->current_period_starts_at->equalTo($this->now))->toBeTrue()
        ->and($gift->starts_at->equalTo($this->now))->toBeTrue()
        ->and($gift->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and($free->fresh()->cancellation_reason)->toBe(FreeSubscriptionService::PURCHASE_PAUSED_REASON)
        ->and($user->fresh()->activeSubscription?->getKey())->toBe($gift->getKey())
        ->and(AdminAuditLog::query()->where('action', 'subscription.updated')->where('target_user_id', $user->getKey())->count())->toBe(1);
});

it('leaves a row queued behind a paid period, or a future grant with no free window, where it is', function (): void {
    $paidUser = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($paidUser);
    $paid = releaseQueuedRow($paidUser, 'premium', $this->now->copy()->subDays(10), 90);
    $behindPaid = releaseQueuedRow($paidUser, 'plus', $paid->current_period_ends_at->copy());
    $lapsedUser = User::factory()->create();
    $future = releaseQueuedRow($lapsedUser, 'plus', $this->now->copy()->addDays(10));

    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => true])->assertExitCode(0);

    expect($behindPaid->fresh()->current_period_starts_at->equalTo($paid->current_period_ends_at))->toBeTrue()
        ->and($future->fresh()->current_period_starts_at->equalTo($this->now->copy()->addDays(10)))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'subscription.updated')->count())->toBe(0);
});

it('leaves a grant dated inside the free window unless it is named with --subscription', function (): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);
    $dated = releaseQueuedRow($user, 'vip', $free->current_period_ends_at->copy()->subDays(10));
    $start = $dated->current_period_starts_at->copy();

    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => true])->assertExitCode(0);

    expect($dated->fresh()->current_period_starts_at->equalTo($start))->toBeTrue();

    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => true, '--subscription' => [(string) $dated->getKey()]])->assertExitCode(0);

    expect($dated->fresh()->current_period_starts_at->equalTo($this->now))->toBeTrue();
});

it('releases only the listed rows and never one without a live free window', function (): void {
    $first = User::factory()->create();
    $firstFree = app(FreeSubscriptionService::class)->ensure($first);
    $listed = releaseQueuedRow($first, 'gift', $firstFree->current_period_ends_at->copy());
    $second = User::factory()->create();
    $secondFree = app(FreeSubscriptionService::class)->ensure($second);
    $unlisted = releaseQueuedRow($second, 'gift', $secondFree->current_period_ends_at->copy());
    $lapsed = releaseQueuedRow(User::factory()->create(), 'plus', $this->now->copy()->addDays(10));

    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => true, '--subscription' => [(string) $listed->getKey(), (string) $lapsed->getKey()]])->assertExitCode(0);

    expect($listed->fresh()->current_period_starts_at->equalTo($this->now))->toBeTrue()
        ->and($unlisted->fresh()->current_period_starts_at->equalTo($secondFree->current_period_ends_at))->toBeTrue()
        ->and($lapsed->fresh()->current_period_starts_at->equalTo($this->now->copy()->addDays(10)))->toBeTrue();
});

it('refuses a --subscription value that is not a positive id and releases nothing', function (string $value): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);
    $atEnd = releaseQueuedRow($user, 'gift', $free->current_period_ends_at->copy());
    $other = User::factory()->create();
    $otherFree = app(FreeSubscriptionService::class)->ensure($other);
    $dated = releaseQueuedRow($other, 'vip', $otherFree->current_period_ends_at->copy()->subDays(10));

    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => true, '--subscription' => [$value]])
        ->expectsOutputToContain('Not a subscription id: '.$value)
        ->assertExitCode(1);

    expect($atEnd->fresh()->current_period_starts_at->equalTo($free->current_period_ends_at))->toBeTrue()
        ->and($dated->fresh()->current_period_starts_at->equalTo($otherFree->current_period_ends_at->copy()->subDays(10)))->toBeTrue();
})->with(['abc' => ['abc'], 'zero' => ['0'], 'hash' => ['#123'], 'list' => ['1,2'], 'negative' => ['-1']]);

it('names a listed subscription it did not release and why', function (): void {
    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => true, '--subscription' => ['999']])
        ->expectsOutputToContain('Subscription 999 was not released: no such subscription.')
        ->assertExitCode(0);
});

it('names a listed id it leaves alone beside one it starts, on a dry run and with --apply', function (bool $apply): void {
    $user = User::factory()->create();
    $free = app(FreeSubscriptionService::class)->ensure($user);
    $gift = releaseQueuedRow($user, 'gift', $free->current_period_ends_at->copy());

    $this->artisan('subscriptions:release-grants-queued-behind-free', ['--apply' => $apply, '--subscription' => [(string) $gift->getKey(), '999']])
        ->expectsOutputToContain('Subscription 999 was not released: no such subscription.')
        ->assertExitCode(0);

    expect($gift->fresh()->current_period_starts_at->equalTo($apply ? $this->now : $free->current_period_ends_at))->toBeTrue();
})->with(['dry run' => [false], 'apply' => [true]]);
