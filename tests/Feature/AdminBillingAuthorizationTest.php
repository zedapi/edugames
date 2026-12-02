<?php

use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
});

function superadminActor(): User
{
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    return $superadmin->fresh();
}

function ownedSubscription(User $owner): Subscription
{
    return Subscription::query()->create([
        'user_id' => $owner->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
}

it('refuses an admin grant that the record-scoped policy denies, whatever the caller checked', function (): void {
    $admin = User::factory()->admin()->create();
    $staffTarget = User::factory()->admin()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $this->actingAs($admin);

    $grant = fn (User $target): Subscription => app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
    ]);

    expect(fn () => $grant($staffTarget))->toThrow(AuthorizationException::class)
        ->and(fn () => $grant($admin))->toThrow(AuthorizationException::class)
        ->and(Subscription::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0);
});

it('keeps the self-action guards in the billing policies for a superadmin', function (): void {
    $superadmin = superadminActor();
    $customer = User::factory()->create();

    $ownPayment = Payment::query()->create([
        'public_id' => 'PAY-AUTHZ-SELF-0001',
        'user_id' => $superadmin->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $customerPayment = Payment::query()->create([
        'public_id' => 'PAY-AUTHZ-OTHER-0001',
        'user_id' => $customer->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $ownSubscription = ownedSubscription($superadmin);
    $customerSubscription = ownedSubscription($customer);

    // Owner decision, 2026-08-20: granting is the one self-action a superadmin
    // may take. Refunding their own payment, and editing or cancelling their own
    // subscription afterwards, stay refused — so the grant remains a single
    // attributable act rather than an account they can steer unobserved.
    expect(Gate::forUser($superadmin)->allows('refund', $ownPayment))->toBeFalse()
        ->and(Gate::forUser($superadmin)->allows('cancel', $ownSubscription))->toBeFalse()
        ->and(Gate::forUser($superadmin)->allows('update', $ownSubscription))->toBeFalse()
        ->and(Gate::forUser($superadmin)->allows('createForUser', [Subscription::class, $superadmin]))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('create', Payment::class))->toBeFalse()
        ->and(Gate::forUser($superadmin)->allows('update', $customerPayment))->toBeFalse();

    expect(Gate::forUser($superadmin)->allows('refund', $customerPayment))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('cancel', $customerSubscription))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('update', $customerSubscription))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('createForUser', [Subscription::class, $customer]))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('create', Subscription::class))->toBeTrue();
});

it('keeps superadmin billing abilities when the seeded permission set is stale', function (): void {
    $superadmin = superadminActor();
    $customer = User::factory()->create();

    Role::query()
        ->where('name', config('admin.roles.superadmin'))
        ->firstOrFail()
        ->syncPermissions([]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $superadmin = $superadmin->fresh();

    $customerPayment = Payment::query()->create([
        'public_id' => 'PAY-AUTHZ-STALE-0001',
        'user_id' => $customer->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $ownPayment = Payment::query()->create([
        'public_id' => 'PAY-AUTHZ-STALE-0002',
        'user_id' => $superadmin->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    expect($superadmin->hasAdminPermission(config('admin.permissions.payments_manage')))->toBeTrue()
        ->and($superadmin->hasAdminAccess())->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('refund', $customerPayment))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('cancel', ownedSubscription($customer)))->toBeTrue();

    expect(Gate::forUser($superadmin)->allows('refund', $ownPayment))->toBeFalse();

    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));

    expect($operator->fresh()->hasAdminPermission(config('admin.permissions.payments_manage')))->toBeFalse();
});
