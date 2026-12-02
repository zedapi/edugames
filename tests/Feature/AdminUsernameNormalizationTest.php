<?php

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
    $this->actingAs($this->admin);

    Filament::setCurrentPanel(config('admin.panel.id'));
});

/**
 * The form stores `normalize($state)`, which collapses `_+` and trims, so a rule that
 * reads the typed string judges a different value from the one that lands in the column.
 */
it('refuses a reserved username the admin form would normalize into one', function (): void {
    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Sneaky Admin',
            'username' => 'admin_',
            'email' => 'sneaky@example.test',
            'password' => 'secret123',
            'roles' => [],
        ])
        ->call('create')
        ->assertHasFormErrors(['username']);

    expect(User::query()->where('username', 'admin')->exists())->toBeFalse();
});

it('refuses the payment-alias shape the same way once normalized', function (): void {
    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Alias Collider',
            'username' => 'u4242_',
            'email' => 'alias@example.test',
            'password' => 'secret123',
            'roles' => [],
        ])
        ->call('create')
        ->assertHasFormErrors(['username']);

    expect(User::query()->where('username', 'u4242')->exists())->toBeFalse();
});

it('never rewrites a username the editor did not touch', function (): void {
    // `normalize()` turns a hyphen into an underscore, so normalizing a field nobody
    // edited would silently rename the account while the admin was changing its
    // e-mail. The value that was already stored is passed through as typed — and not
    // re-validated either: 350 imported names fail the regex, and a refusal on an
    // untouched field would block every other edit on those accounts.
    $user = User::factory()->create(['username' => 'edugames-demo-editor']);
    $user->assignRole(config('admin.roles.superadmin'));

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
        ->fillForm(['email' => 'moved@example.test'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->username)->toBe('edugames-demo-editor')
        ->and($user->fresh()->email)->toBe('moved@example.test');
});
