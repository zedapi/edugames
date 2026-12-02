<?php

use App\Enums\SubscriptionStatus;
use App\Mail\Billing\AdminSubscriptionRevokedMail;
use App\Models\AdminAuditLog;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('lets an operator revoke only the latest admin grant while preserving billing history', function (): void {
    $now = Carbon::parse('2026-06-30 10:00:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
    Mail::fake();

    $admin = User::factory()->admin()->create();
    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);
    $first = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);
    $latest = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);
    $paymentIds = Payment::query()->where('user_id', $target->getKey())->pluck('id')->all();

    $this->actingAs($operator);

    expect(Gate::forUser($operator)->allows('cancel', $latest))->toBeTrue();

    $revoked = $service->revokeAdminGrant($latest, 'Operator selected the wrong package.');

    expect($revoked->status)->toBe(SubscriptionStatus::Cancelled)
        ->and($revoked->cancelled_at?->equalTo($now))->toBeTrue()
        ->and($revoked->cancel_at_period_end)->toBeFalse()
        ->and($revoked->cancel_requested_at?->equalTo($now))->toBeTrue()
        ->and($revoked->cancellation_reason)->toBe('Operator selected the wrong package.')
        ->and($target->fresh()->activeSubscription?->is($first))->toBeTrue()
        ->and(Payment::query()->whereKey($paymentIds)->pluck('id')->all())->toBe($paymentIds)
        ->and(AdminAuditLog::query()->where('action', 'subscription.revoked')->count())->toBe(1)
        ->and(AdminAuditLog::query()->where('action', 'subscription.revoked')->first()?->context['reason'] ?? null)
        ->toBe('Operator selected the wrong package.')
        ->and(NotificationRecipient::query()->where('user_id', $target->getKey())->count())->toBe(3);

    Mail::assertQueued(AdminSubscriptionRevokedMail::class, function (AdminSubscriptionRevokedMail $mail) use ($target, $latest): bool {
        return $mail->hasTo($target->email)
            && $mail->target->is($target)
            && (int) $mail->subscription->getKey() === (int) $latest->getKey()
            && $mail->envelope()->subject === __('notifications.billing.subscription_revoked_title', [], $target->preferredLocale());
    });

    $service->revokeAdminGrant($latest->fresh(), 'Operator selected the wrong package.');

    expect(AdminAuditLog::query()->where('action', 'subscription.revoked')->count())->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $target->getKey())->count())->toBe(3);
});

it('rejects a non-latest or provider-contaminated admin grant without mutation', function (): void {
    $now = Carbon::parse('2026-06-30 10:00:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);
    $first = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);
    $middle = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);
    $latest = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    expect(fn () => $service->revokeAdminGrant($middle, 'Wrong middle grant.'))
        ->toThrow(ValidationException::class);

    $this->travel(1)->minute();
    $provider = PaymentProvider::query()->create([
        'code' => 'payme-test',
        'name' => 'Payme Test',
        'is_active' => true,
    ]);
    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $target->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => $plan->currency,
        'status' => 'paid',
    ]);

    expect(fn () => $service->revokeAdminGrant($latest, 'Wrong latest grant.'))
        ->toThrow(ValidationException::class)
        ->and($first->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($middle->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and($latest->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and(AdminAuditLog::query()->where('action', 'subscription.revoked')->count())->toBe(0);
});

it('prevents generic edits from bypassing revocation and preserves the original grant actor', function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();

    $admin = User::factory()->admin()->create();
    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);
    $subscription = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    $this->actingAs($operator);
    $payload = [
        'plan_id' => $plan->getKey(),
        'status' => 'cancelled',
        'source' => 'admin',
        'starts_at' => $subscription->starts_at,
        'ends_at' => $subscription->ends_at,
    ];

    expect(fn () => $service->update($subscription, $payload))
        ->toThrow(ValidationException::class)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);

    $payload['status'] = SubscriptionStatus::Active->value;
    $updated = $service->update($subscription, $payload);

    expect($updated->granted_by_admin_id)->toBe($admin->getKey());
});

it('can schedule the latest admin grant to cancel at period end without revoking access immediately', function (): void {
    $now = Carbon::parse('2026-06-30 10:00:00');
    $this->travelTo($now);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();

    $admin = User::factory()->admin()->create();
    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);
    $subscription = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
    ]);

    $this->actingAs($operator);
    $scheduled = $service->cancelAtPeriodEnd($subscription, 'Current grant should end with this billing cycle.');

    expect($scheduled->status)->toBe(SubscriptionStatus::Active)
        ->and($scheduled->cancel_at_period_end)->toBeTrue()
        ->and($scheduled->cancel_requested_at?->equalTo($now))->toBeTrue()
        ->and($scheduled->cancellation_reason)->toBe('Current grant should end with this billing cycle.')
        ->and($scheduled->cancelled_at)->toBeNull()
        ->and($target->fresh()->activeSubscription?->is($scheduled))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'subscription.cancellation_scheduled')->count())->toBe(1)
        ->and(NotificationRecipient::query()->where('user_id', $target->getKey())->count())->toBe(1);
});

it('uses a dedicated subscription permission and protects staff targets and history', function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);

    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $subscription = Subscription::query()->create([
        'user_id' => $target->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.admin'));
    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $paymentsOnly = User::factory()->create();
    $paymentsOnly->givePermissionTo(config('admin.permissions.payments_manage'));
    $regular = User::factory()->create();

    expect($superadmin->hasAdminPermission(config('admin.permissions.subscriptions_manage')))->toBeTrue()
        ->and($admin->hasAdminPermission(config('admin.permissions.subscriptions_manage')))->toBeTrue()
        ->and($operator->hasAdminPermission(config('admin.permissions.subscriptions_manage')))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('cancel', $subscription))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('cancel', $subscription))->toBeTrue()
        ->and(Gate::forUser($operator)->allows('cancel', $subscription))->toBeTrue()
        ->and(Gate::forUser($paymentsOnly)->allows('cancel', $subscription))->toBeFalse()
        ->and(Gate::forUser($paymentsOnly)->allows('createForUser', [Subscription::class, $target]))->toBeFalse()
        ->and(Gate::forUser($regular)->allows('cancel', $subscription))->toBeFalse()
        ->and(Gate::forUser($superadmin)->allows('delete', $subscription))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('delete', $subscription))->toBeFalse();

    $staffTarget = User::factory()->create();
    $staffTarget->assignRole(config('admin.roles.admin'));
    $staffSubscription = Subscription::query()->create([
        'user_id' => $staffTarget->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    expect(Gate::forUser($operator)->allows('cancel', $staffSubscription))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('cancel', $staffSubscription))->toBeFalse()
        ->and(Gate::forUser($superadmin)->allows('cancel', $staffSubscription))->toBeTrue();

    $relationManager = file_get_contents(app_path('Filament/Resources/Users/RelationManagers/SubscriptionsRelationManager.php'));

    expect($relationManager)->not->toContain('DeleteAction');
});

it('forces admin-created subscriptions to persist with the admin source', function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);

    $subscription = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
    ]);

    expect($subscription->source)->toBe('admin')
        ->and($subscription->fresh()->source)->toBe('admin')
        ->and(Payment::query()->where('subscription_id', $subscription->getKey())->exists())->toBeTrue();
});

/**
 * NotificationService::localizedKeyedNotification() re-renders from
 * message_key + params on read and outranks the stored message column, so the
 * two must be built from one params array. Previously the message applied an
 * :actor fallback that params did not, and the reader saw the params version.
 */
it('stores subscription notification params that render the same text as the message', function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();

    $admin = User::factory()->admin()->create(['name' => 'Dilnoza Karimova', 'email' => 'staff-secret@edugames.uz']);
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);

    $subscription = $service->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'admin',
    ]);

    $service->revokeAdminGrant($subscription, 'Wrong package.');

    $notifications = \App\Models\Notification::query()
        ->whereNotNull('message_key')
        ->where('message_key', 'like', 'notifications.billing.subscription_%')
        ->get();

    expect($notifications)->not->toBeEmpty();

    foreach ($notifications as $notification) {
        $rerendered = __($notification->message_key, $notification->params, $target->preferredLocale());

        expect($rerendered)->toBe($notification->message)
            ->and($rerendered)->not->toContain(':actor')
            ->and($notification->params['actor'])->toBe('Dilnoza Karimova')
            ->and(json_encode($notification->params))->not->toContain('staff-secret@edugames.uz');
    }
});
