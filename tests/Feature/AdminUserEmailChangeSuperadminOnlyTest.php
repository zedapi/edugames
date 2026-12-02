<?php

use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\AdminAuditLog;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');

    $this->admin = User::factory()->admin()->create();
    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));

    $this->target = User::factory()->create([
        'name' => 'Target Person',
        'email' => 'owner@example.test',
    ]);
    $this->target->assignRole(config('admin.roles.user'));

    Filament::setCurrentPanel(config('admin.panel.id'));
});

it('lets a users_update admin pass the update policy but not rewrite the e-mail', function (): void {
    expect($this->admin->isSuperAdmin())->toBeFalse()
        ->and($this->admin->can('update', $this->target))->toBeTrue();

    expect(fn () => app(AdminUserManagementService::class)->updateAccountDetails($this->admin, $this->target, [
        'name' => 'Target Person',
        'email' => 'attacker@example.test',
    ]))->toThrow(AuthorizationException::class);

    expect($this->target->fresh()->email)->toBe('owner@example.test')
        ->and($this->target->fresh()->email_verified_at)->not->toBeNull()
        ->and(AdminAuditLog::query()->where('action', 'user.identity_changed')->exists())->toBeFalse();
});

it('ignores an e-mail a non-superadmin forges into the edit form state', function (): void {
    $this->actingAs($this->admin, 'admin');

    Livewire::test(EditUser::class, ['record' => $this->target->getRouteKey()])
        ->assertFormFieldIsDisabled('email')
        ->set('data.email', 'attacker@example.test')
        ->set('data.name', 'Renamed Person')
        ->call('save');

    expect($this->target->fresh()->email)->toBe('owner@example.test')
        ->and($this->target->fresh()->name)->toBe('Renamed Person');
});

it('still lets a non-superadmin submit the unchanged address with other edits', function (): void {
    $changed = app(AdminUserManagementService::class)->updateAccountDetails($this->admin, $this->target, [
        'name' => 'Renamed Person',
        'email' => 'OWNER@example.test',
    ]);

    expect($changed)->toBe(['name'])
        ->and($this->target->fresh()->email)->toBe('owner@example.test');
});

it('lets a superadmin rewrite another account e-mail', function (): void {
    $this->actingAs($this->superadmin, 'admin');

    Livewire::test(EditUser::class, ['record' => $this->target->getRouteKey()])
        ->assertFormFieldIsEnabled('email')
        ->fillForm(['email' => 'new-owner@example.test'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->target->fresh()->email)->toBe('new-owner@example.test')
        ->and($this->target->fresh()->email_verified_at)->toBeNull();
});
