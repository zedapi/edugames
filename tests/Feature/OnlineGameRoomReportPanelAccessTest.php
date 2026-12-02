<?php

use App\Filament\Resources\OnlineGameRoomReports\Pages\ListOnlineGameRoomReports;
use App\Models\OnlineGameRoomReport;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->reporter = User::factory()->create(['username' => 'reporter_o92']);
    $this->reported = User::factory()->create(['username' => 'reported_o92']);

    $this->report = OnlineGameRoomReport::query()->create([
        'reporter_user_id' => $this->reporter->id,
        'reported_user_id' => $this->reported->id,
        'room_code' => 'RPT001',
        'reason_code' => OnlineGameRoomReport::REASON_HARASSMENT,
    ]);

    $this->viewer = User::factory()->create();
    $this->viewer->givePermissionTo([
        config('admin.permissions.admin_access'),
        config('admin.permissions.support_view'),
    ]);

    $this->bystander = User::factory()->create();
    $this->bystander->givePermissionTo(config('admin.permissions.admin_access'));
});

it('opens the room-report list to a support.view holder', function (): void {
    $this->actingAs($this->viewer, 'admin')
        ->get('/admin/online-game-room-reports')
        ->assertOk()
        ->assertSee('RPT001');
});

it('refuses the room-report list to a panel user without support permission', function (): void {
    expect($this->bystander->hasAdminAccess())->toBeTrue();

    $this->actingAs($this->bystander, 'admin')
        ->get('/admin/online-game-room-reports')
        ->assertForbidden();
});

it('is read-only in the panel', function (): void {
    expect($this->viewer->can('create', OnlineGameRoomReport::class))->toBeFalse()
        ->and($this->viewer->can('update', $this->report))->toBeFalse()
        ->and($this->viewer->can('delete', $this->report))->toBeFalse()
        ->and($this->viewer->can('deleteAny', OnlineGameRoomReport::class))->toBeFalse();

    $this->actingAs($this->viewer, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListOnlineGameRoomReports::class)
        ->assertCanSeeTableRecords([$this->report])
        ->assertTableBulkActionDoesNotExist('delete');
});
