<?php

use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
});

it('holds the refund request list to payments_manage and refuses payments_view staff', function (): void {
    RefundRequestTestSupport::pendingRequest();

    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $manager = User::factory()->admin()->create();

    expect($operator->hasAdminPermission((string) config('admin.permissions.admin_access')))->toBeTrue()
        ->and($operator->hasAdminPermission((string) config('admin.permissions.payments_view')))->toBeTrue()
        ->and($operator->hasAdminPermission((string) config('admin.permissions.payments_manage')))->toBeFalse()
        ->and($manager->hasAdminPermission((string) config('admin.permissions.payments_manage')))->toBeTrue();

    // The row carries the payer's decrypted reason, so the wider payments_view the payment
    // list is satisfied by must not open this list.
    $this->actingAs($operator, 'admin')
        ->get('/admin/refund-requests')
        ->assertForbidden();

    $this->actingAs($manager, 'admin')
        ->get('/admin/refund-requests')
        ->assertOk()
        ->assertSee(__('admin.navigation.refund_requests'))
        ->assertSee(__('admin.refund_requests.subheading'));
});
