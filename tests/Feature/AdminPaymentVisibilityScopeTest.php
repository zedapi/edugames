<?php

use App\Filament\Resources\PaymentEvents\Pages\ListPaymentEvents;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('lists payment events by the same account rule as payments', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $event = fn (?User $user): PaymentEvent => PaymentEvent::query()->create([
        'user_id' => $user?->getKey(),
        'event' => PaymentEvent::INVARIANT_VIOLATION,
        'severity' => PaymentEvent::SEVERITY_ERROR,
        'created_at' => now(),
    ]);

    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $directStaff = User::factory()->create();
    $directStaff->givePermissionTo(config('admin.permissions.admin_access'));
    $closedStaff = User::factory()->create();
    $closedStaff->givePermissionTo(config('admin.permissions.admin_access'));
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $closedCustomer = User::factory()->create();

    $visible = [$event(User::factory()->create()), $event($closedCustomer), $event(null)];
    $staffOwned = [$event($operator), $event($directStaff), $event($closedStaff), $event($superadmin)];
    $closedStaff->delete();
    $closedCustomer->delete();

    $this->actingAs(User::factory()->admin()->create(), 'admin');
    Livewire::test(ListPaymentEvents::class)
        ->assertCanSeeTableRecords($visible)
        ->assertCanNotSeeTableRecords($staffOwned);

    $this->actingAs($superadmin, 'admin');
    Livewire::test(ListPaymentEvents::class)
        ->assertCanSeeTableRecords([...$visible, ...$staffOwned]);
});

it('hides staff payments from non-superadmin admins and aligns the payment policy with the list scope', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();
    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $directStaff = User::factory()->create();
    $directStaff->givePermissionTo(config('admin.permissions.admin_access'));
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    $regularUser = User::factory()->create();

    $regularPayment = Payment::query()->create([
        'public_id' => 'PAY-SCOPE-REGULAR',
        'user_id' => $regularUser->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);
    $operatorPayment = Payment::query()->create([
        'public_id' => 'PAY-SCOPE-OPERATOR',
        'user_id' => $operator->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);
    $directStaffPayment = Payment::query()->create([
        'public_id' => 'PAY-SCOPE-STAFF',
        'user_id' => $directStaff->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);
    $superadminPayment = Payment::query()->create([
        'public_id' => 'PAY-SCOPE-SUPERADMIN',
        'user_id' => $superadmin->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $this->actingAs($admin, 'admin');

    expect($admin->can('view', $regularPayment))->toBeTrue()
        ->and($admin->can('view', $operatorPayment))->toBeFalse()
        ->and($admin->can('view', $directStaffPayment))->toBeFalse()
        ->and($admin->can('view', $superadminPayment))->toBeFalse()
        ->and(PaymentResource::getEloquentQuery()->whereKey($regularPayment->getKey())->exists())->toBeTrue()
        ->and(PaymentResource::getEloquentQuery()->whereKey($operatorPayment->getKey())->exists())->toBeFalse()
        ->and(PaymentResource::getEloquentQuery()->whereKey($directStaffPayment->getKey())->exists())->toBeFalse()
        ->and(PaymentResource::getEloquentQuery()->whereKey($superadminPayment->getKey())->exists())->toBeFalse();
});
