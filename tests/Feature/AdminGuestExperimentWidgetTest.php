<?php

use App\Filament\Widgets\Dashboard\GuestExperimentWidget;
use App\Models\DailyGuestExperimentStat;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('sums daily experiment events without presenting unmatched counts as a conversion or p-value', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');
    config()->set('edugames.guest_round_quota.experiment.id', 'widget-test');

    foreach ([
        ['stat_date' => '2026-12-01', 'guests_count' => 80, 'cumulative_guests_count' => 80, 'cumulative_exposed_count' => 10, 'round_starts' => 200, 'registrations' => 9],
        ['stat_date' => '2026-12-02', 'guests_count' => 60, 'cumulative_guests_count' => 100, 'cumulative_exposed_count' => 20, 'round_starts' => 100, 'registrations' => 12],
    ] as $values) {
        DailyGuestExperimentStat::query()->create($values + ['experiment' => 'widget-test', 'variant' => 'soft']);
    }

    $widget = Livewire::test(GuestExperimentWidget::class)
        ->assertOk()
        ->assertSee(__('admin.dashboard.guest_experiment.comparison_unavailable'))
        ->assertDontSee(__('admin.dashboard.guest_experiment.registrations_per_exposed'));

    $stats = $widget->instance()->getStats();
    $soft = collect($stats['cumulative'])->firstWhere('variant', 'soft');

    expect($soft['guests'])->toBe(100)
        ->and($soft['cumulative_exposed'])->toBe(20)
        ->and($soft['round_starts'])->toBe(300)
        ->and($soft['registrations'])->toBe(21)
        ->and($soft)->not->toHaveKey('registrations_per_exposed')
        ->and($stats)->not->toHaveKey('tests');
});
