<?php

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AdminAuditLog;
use App\Models\FreeGameRanking;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Profile\AccountDeletionService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');

    rescue(fn () => Redis::del('free-games:colors:leaders'), null, false);

    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($this->superadmin, 'admin');
    Filament::setCurrentPanel(config('admin.panel.id'));
});

function seedBoardEntry(?User $user, string $identityKey, string $handle, int $score): void
{
    FreeGameRanking::query()->create([
        'game_slug' => 'colors',
        'user_id' => $user?->getKey(),
        'identity_key' => $identityKey,
        'username' => $handle,
        'level' => 5,
        'score' => $score,
        'duration_seconds' => 30,
    ]);
}

function colorsBoardHandles(): array
{
    return collect(app(FreeGameLeaderboardService::class)->leaderboard('colors'))->pluck('username')->all();
}

it('takes an admin-deleted account off the cached board and keeps it off a rebuild', function (): void {
    $target = User::factory()->create();
    seedBoardEntry($target, 'u:'.$target->getKey(), 'DeletedHandle', 900);
    seedBoardEntry(null, 'g:bystander', 'Bystander', 100);

    expect(colorsBoardHandles())->toContain('DeletedHandle');

    expect(app(AdminUserManagementService::class)->softDeleteByAdmin($this->superadmin, $target))->toBeTrue();

    expect(colorsBoardHandles())->not->toContain('DeletedHandle')
        ->and(colorsBoardHandles())->toContain('Bystander');

    rescue(fn () => Redis::del('free-games:colors:leaders'), null, false);

    expect(colorsBoardHandles())->not->toContain('DeletedHandle')
        ->and(colorsBoardHandles())->toContain('Bystander')
        ->and(FreeGameRanking::query()->where('user_id', $target->getKey())->exists())->toBeTrue();
});

it('refuses to restore an account its owner erased', function (): void {
    $owner = User::factory()->create();

    app(AccountDeletionService::class)->delete($owner);

    $erased = User::withTrashed()->findOrFail($owner->getKey());

    expect($erased->trashed())->toBeTrue()
        ->and(fn () => app(AdminUserManagementService::class)->restoreByAdmin($this->superadmin, $erased))
        ->toThrow(ValidationException::class, __('admin.users.restore_self_erased_refused'));

    expect(User::withTrashed()->findOrFail($owner->getKey())->trashed())->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'user.restored')->exists())->toBeFalse();
});

it('shows the refusal in the users table and leaves the erased account deleted', function (): void {
    $owner = User::factory()->create();

    app(AccountDeletionService::class)->delete($owner);

    $erased = User::withTrashed()->findOrFail($owner->getKey());

    Livewire::test(ListUsers::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restore')->table($erased))
        ->assertNotified(__('admin.users.restore_self_erased_refused'));

    expect(User::withTrashed()->findOrFail($owner->getKey())->trashed())->toBeTrue();
});

it('still restores an account an admin deleted and lists it again', function (): void {
    $target = User::factory()->create();
    seedBoardEntry($target, 'u:'.$target->getKey(), 'ReturningHandle', 900);

    $service = app(AdminUserManagementService::class);
    $service->softDeleteByAdmin($this->superadmin, $target);

    expect($service->restoreByAdmin($this->superadmin, User::withTrashed()->findOrFail($target->getKey())))->toBeTrue()
        ->and($target->fresh()->trashed())->toBeFalse();

    rescue(fn () => Redis::del('free-games:colors:leaders'), null, false);

    expect(colorsBoardHandles())->toContain('ReturningHandle');
});
