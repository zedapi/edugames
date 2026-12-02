<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('clears the verified badge from everyone except the superadmin and can roll back', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');

    $superadmin = User::factory()->create(['is_verified' => true]);
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $verifiedA = User::factory()->create(['is_verified' => true]);
    $verifiedB = User::factory()->create(['is_verified' => true]);
    $notVerified = User::factory()->create(['is_verified' => false]);

    // Dry run must not change anything.
    $this->artisan('users:reset-verified-badge')->assertSuccessful();
    expect($verifiedA->fresh()->is_verified)->toBeTrue();
    expect(Storage::disk('local')->allFiles())->toBe([]);

    // Apply clears non-superadmins and writes a backup.
    $this->artisan('users:reset-verified-badge --apply')->assertSuccessful();

    expect($superadmin->fresh()->is_verified)->toBeTrue()
        ->and($verifiedA->fresh()->is_verified)->toBeFalse()
        ->and($verifiedB->fresh()->is_verified)->toBeFalse()
        ->and($notVerified->fresh()->is_verified)->toBeFalse();

    $backups = Storage::disk('local')->files('maintenance');
    expect($backups)->toHaveCount(1);

    // Rollback restores exactly the two users that were cleared.
    $this->artisan('users:reset-verified-badge', ['--rollback' => $backups[0], '--apply' => true])
        ->assertSuccessful();

    expect($verifiedA->fresh()->is_verified)->toBeTrue()
        ->and($verifiedB->fresh()->is_verified)->toBeTrue()
        ->and($notVerified->fresh()->is_verified)->toBeFalse();
});
