<?php

use App\Filament\Pages\Auth\AdminRequestPasswordReset;
use App\Models\User;
use App\Notifications\Auth\AdminPanelPasswordResetNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Notifications\Livewire\Notifications as FilamentNotifications;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function panelAdmin(): User
{
    $user = User::factory()->create();
    $user->forceFill([
        'email_verified_at' => now(),
        'is_verified' => true,
        'is_ban' => false,
    ])->save();
    $user->givePermissionTo(config('admin.permissions.admin_access'));

    return $user->fresh();
}

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/**
 * Filament's own reset notification implements ShouldQueue. With no worker
 * running the panel reported success while the link was never delivered.
 */
it('sends the panel reset link synchronously, not through the queue', function (): void {
    Notification::fake();
    $admin = panelAdmin();

    Livewire::test(AdminRequestPasswordReset::class)
        ->fillForm(['email' => $admin->email])
        ->call('request')
        ->assertHasNoFormErrors();

    Notification::assertSentTo($admin, AdminPanelPasswordResetNotification::class);

    expect(is_subclass_of(AdminPanelPasswordResetNotification::class, ShouldQueue::class))->toBeFalse();
});

it('sends no panel reset link to an account without panel access', function (): void {
    Notification::fake();
    $outsider = User::factory()->create();
    $outsider->forceFill(['email_verified_at' => now()])->save();

    Livewire::test(AdminRequestPasswordReset::class)
        ->fillForm(['email' => $outsider->email])
        ->call('request');

    Notification::assertNothingSentTo($outsider);
});

/**
 * Filament's reset writes only the hash and a new remember token. Without the
 * listener a panel reset left password_changed_at null — which the profile
 * reads as "this account never set a password" — and left every stolen session
 * alive.
 */
it('stamps password_changed_at and revokes sessions after a panel reset', function (): void {
    $admin = panelAdmin();
    $admin->forceFill(['password_changed_at' => null])->save();

    $device = $admin->devices()->create([
        'session_id' => 'sess-'.$admin->getKey(),
        'ip_hash' => hash('sha256', '127.0.0.1'),
        'user_agent_hash' => hash('sha256', 'phpunit'),
        'signed_in_at' => now(),
        'last_used_at' => now(),
    ]);

    $token = Password::broker(config('auth.defaults.passwords'))->createToken($admin);

    $status = Password::broker(config('auth.defaults.passwords'))->reset(
        ['email' => $admin->email, 'token' => $token, 'password' => 'NewPassw0rd!2026'],
        function (User $user) {
            $user->forceFill(['password' => Hash::make('NewPassw0rd!2026')])->save();
            event(new Illuminate\Auth\Events\PasswordReset($user));
        },
    );

    expect($status)->toBe(Password::PASSWORD_RESET)
        ->and($admin->fresh()->password_changed_at)->not->toBeNull()
        ->and($device->fresh()?->revoked_at)->not->toBeNull();
});

/**
 * The panel reset form is unauthenticated. Filament's INVALID_USER answer named
 * which addresses do and do not hold panel access.
 */
it('answers a panel admin and a non-admin address identically', function (): void {
    Notification::fake();
    $admin = panelAdmin();
    $outsider = User::factory()->create();

    // Two requests only: Filament rate-limits this page to two per minute, and
    // an admin against a non-admin is the pair that would leak panel access.
    $titles = collect([$admin->email, $outsider->email])
        ->map(function (string $email): string {
            Livewire::test(AdminRequestPasswordReset::class)
                ->fillForm(['email' => $email])
                ->call('request');

            $bag = new FilamentNotifications;
            $bag->mount();

            // The bag accumulates across calls in one test, so the answer to
            // this request is its last entry.
            $last = $bag->notifications->last();

            return $last instanceof FilamentNotification ? (string) $last->getTitle() : '';
        });

    expect($titles->first())->toBe(__(Password::RESET_LINK_SENT))
        ->and($titles->unique())->toHaveCount(1);
});
