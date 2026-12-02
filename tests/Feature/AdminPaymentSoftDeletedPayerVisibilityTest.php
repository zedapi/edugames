<?php

use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Payment;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps payments of a soft deleted payer in the non-superadmin ledger and revenue totals', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();
    $payer = User::factory()->create();

    $payment = Payment::query()->create([
        'public_id' => 'PAY-TRASHED-PAYER',
        'user_id' => $payer->getKey(),
        'amount_minor' => 250_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    $this->actingAs($admin, 'admin');

    $analytics = app(AdminDashboardAnalyticsService::class);
    $before = $analytics->paymentScope($admin)->whereKey($payment->getKey())->exists();

    $payer->delete();

    expect($before)->toBeTrue()
        ->and($payer->fresh()->trashed())->toBeTrue()
        ->and(PaymentResource::getEloquentQuery()->whereKey($payment->getKey())->exists())->toBeTrue()
        ->and($analytics->paymentScope($admin)->whereKey($payment->getKey())->exists())->toBeTrue();
});

it('still hides payments of staff accounts from non-superadmin admins', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();
    $staff = User::factory()->create();
    $staff->givePermissionTo(config('admin.permissions.admin_access'));

    $staffPayment = Payment::query()->create([
        'public_id' => 'PAY-TRASHED-STAFF',
        'user_id' => $staff->getKey(),
        'amount_minor' => 250_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    $staff->delete();

    $this->actingAs($admin, 'admin');

    expect(PaymentResource::getEloquentQuery()->whereKey($staffPayment->getKey())->exists())->toBeFalse()
        ->and(app(AdminDashboardAnalyticsService::class)->paymentScope($admin)->whereKey($staffPayment->getKey())->exists())->toBeFalse();
});
