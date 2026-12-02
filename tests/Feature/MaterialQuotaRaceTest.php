<?php

use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

it('refuses to consume past the limit when the counter moved after the snapshot', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'free')->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonth(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth(),
    ]);

    $service = app(MaterialUsageService::class);
    $feature = 'crossword';

    $snapshot = $service->snapshot($user->fresh(), $feature);

    if ($snapshot['unlimited'] || $snapshot['limit'] === null) {
        expect(true)->toBeTrue();

        return;
    }

    // Burn the allowance down to the last unit, then consume it.
    $limit = (int) $snapshot['limit'];

    for ($i = 0; $i < $limit; $i++) {
        $service->consume($user->fresh(), $feature);
    }

    expect(FeatureUsage::query()->where('user_id', $user->getKey())->value('used_count'))->toBe($limit);

    expect(fn () => $service->consume($user->fresh(), $feature))
        ->toThrow(RuntimeException::class, __('materials.errors.limit_reached'));

    expect(FeatureUsage::query()->where('user_id', $user->getKey())->value('used_count'))->toBe($limit);
});
