<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the admin user detail page when the user has an enum-cast payment status', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $target = User::factory()->create();

    Payment::query()->create([
        'public_id' => 'PAY-20260101-ABCDEF',
        'user_id' => $target->getKey(),
        'amount_minor' => 1_200_000,
        'currency' => 'UZS',
        'status' => PaymentStatus::Paid,
        'is_synthetic' => false,
    ]);

    // Regression: `Payment::$status` is cast to the PaymentStatus enum; concatenating it
    // directly as a string previously threw a 500 while building the payments feed.
    $this->actingAs($admin, 'admin')
        ->get('/admin/users/'.$target->getKey())
        ->assertOk()
        ->assertSee(__('billing.statuses.paid'));
});
