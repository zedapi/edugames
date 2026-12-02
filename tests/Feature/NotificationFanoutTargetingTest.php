<?php

use App\Filament\Resources\Notifications\NotificationResource;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('broadcasts to every user', function (): void {
    User::factory()->count(3)->create();

    expect(NotificationResource::recipientCount('broadcast'))->toBe(User::query()->count());
});

it('targets only verified users in verified mode', function (): void {
    $verifiedA = User::factory()->create(['is_verified' => true]);
    $verifiedB = User::factory()->create(['is_verified' => true]);
    $plain = User::factory()->create(['is_verified' => false]);

    $ids = NotificationResource::recipientQuery('verified')->pluck('id')->all();

    expect(NotificationResource::recipientCount('verified'))->toBe(2)
        ->and($ids)->toContain($verifiedA->getKey(), $verifiedB->getKey())
        ->and($ids)->not->toContain($plain->getKey());
});

it('targets only staff with admin access and ignores plain users', function (): void {
    $staff = User::factory()->admin()->create();
    $plain = User::factory()->create();

    $ids = NotificationResource::recipientQuery('staff')->pluck('id')->all();

    expect(NotificationResource::recipientCount('staff'))->toBe(1)
        ->and($ids)->toContain($staff->getKey())
        ->and($ids)->not->toContain($plain->getKey());
});

it('counts a staff member once when admin access is granted through a role and directly', function (): void {
    $staff = User::factory()->admin()->create();
    $staff->givePermissionTo(config('admin.permissions.admin_access'));

    $ids = NotificationResource::recipientQuery('staff')->pluck('id')->all();

    expect(NotificationResource::recipientCount('staff'))->toBe(1)
        ->and(collect($ids)->filter(fn ($id): bool => (int) $id === $staff->getKey())->count())->toBe(1);
});

it('targets only the selected user in single-user mode and returns empty for a missing selection', function (): void {
    $selected = User::factory()->create();
    User::factory()->create();

    $ids = NotificationResource::recipientQuery('user', $selected->getKey())->pluck('id')->all();

    expect(NotificationResource::recipientCount('user', $selected->getKey()))->toBe(1)
        ->and($ids)->toContain($selected->getKey())
        ->and(NotificationResource::recipientCount('user', null))->toBe(0)
        ->and(NotificationResource::recipientCount('user', 999999))->toBe(0);
});

it('targets only users with an active subscription', function (): void {
    $this->seed(PlansSeeder::class);

    $subscribed = User::factory()->create();
    $unsubscribed = User::factory()->create();

    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $subscribed->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths(3),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth(),
    ]);

    $ids = NotificationResource::recipientQuery('active_subscription')->pluck('id')->all();

    expect(NotificationResource::recipientCount('active_subscription'))->toBe(1)
        ->and($ids)->toContain($subscribed->getKey())
        ->and($ids)->not->toContain($unsubscribed->getKey());
});
