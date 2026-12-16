<?php

use App\Filament\Widgets\Dashboard\GuestExperimentWidget;
use App\Models\DailyGuestExperimentStat;
use App\Models\User;
use App\Services\Games\GuestPlayExperiment;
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
        ->assertSee(__('admin.dashboard.guest_experiment.daily_title'))
        ->assertDontSee(__('admin.dashboard.guest_experiment.registrations_per_exposed'))
        ->assertDontSee('admin.dashboard.');

    $stats = $widget->instance()->getStats();
    $soft = collect($stats['cumulative'])->firstWhere('variant', 'soft');

    expect($soft['guests'])->toBe(100)
        ->and($soft['cumulative_exposed'])->toBe(20)
        ->and($soft['round_starts'])->toBe(300)
        ->and($soft['registrations'])->toBe(21)
        ->and($soft)->not->toHaveKey('registrations_per_exposed')
        ->and($stats)->not->toHaveKey('tests');
});

it('reads the cumulative arms from bounded queries however long the experiment has run', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');
    config()->set('edugames.guest_round_quota.experiment.id', 'widget-bound');

    foreach (range(0, 59) as $offset) {
        DailyGuestExperimentStat::query()->create([
            'experiment' => 'widget-bound',
            'variant' => 'soft',
            'stat_date' => now()->subDays($offset)->toDateString(),
            'guests_count' => 10,
            'cumulative_guests_count' => 10 * (60 - $offset),
            'round_starts' => 10,
            'registrations' => 1,
            'returned_next_day' => $offset % 2 === 0 ? 4 : null,
        ]);
    }

    $widget = Livewire::test(GuestExperimentWidget::class)->assertOk()->instance();

    $hydrated = 0;
    DailyGuestExperimentStat::retrieved(function () use (&$hydrated): void {
        $hydrated++;
    });

    $stats = $widget->getStats();
    $soft = collect($stats['cumulative'])->firstWhere('variant', 'soft');

    expect($soft['round_starts'])->toBe(600)
        ->and($soft['registrations'])->toBe(60)
        ->and($soft['returned_next_day'])->toBe(120)
        ->and($soft['return_denominator'])->toBe(300)
        ->and($soft['return_rate'])->toBe(0.4)
        ->and($hydrated)->toBeLessThanOrEqual(45);
});

it('sums the exposed registrations per arm and renders them without a derived ratio', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');
    config()->set('edugames.guest_round_quota.experiment.id', 'widget-exposed');

    foreach ([
        ['stat_date' => '2026-12-01', 'guests_count' => 80, 'cumulative_guests_count' => 80, 'cumulative_exposed_count' => 10, 'registrations' => 2000, 'registrations_exposed' => 1234],
        ['stat_date' => '2026-12-02', 'guests_count' => 60, 'cumulative_guests_count' => 100, 'cumulative_exposed_count' => 20, 'registrations' => 12, 'registrations_exposed' => 11],
        ['stat_date' => '2026-12-17', 'guests_count' => 40, 'cumulative_guests_count' => 140, 'cumulative_exposed_count' => 30, 'registrations' => 5, 'registrations_exposed' => 3],
    ] as $values) {
        DailyGuestExperimentStat::query()->create($values + ['experiment' => 'widget-exposed', 'variant' => 'soft']);
    }

    $widget = Livewire::test(GuestExperimentWidget::class)
        ->assertOk()
        ->assertSee(__('admin.dashboard.guest_experiment.registrations_exposed'))
        ->assertSee(__('admin.dashboard.guest_experiment.cumulative', ['date' => GuestPlayExperiment::COUNTING_RULE_FROM]))
        ->assertDontSee(':date')
        ->assertSee('2026-12-17')
        ->assertSeeHtml('<caption class="admin-dash-table__caption">')
        ->assertSee(__('admin.dashboard.guest_experiment.hint_before_cutover', ['date' => '2026-12-17']))
        ->assertDontSee('1 234')
        ->assertDontSee('1 245')
        ->assertDontSee(__('admin.dashboard.guest_experiment.registrations_per_exposed'))
        ->assertDontSee('admin.dashboard.');

    $soft = collect($widget->instance()->getStats()['cumulative'])->firstWhere('variant', 'soft');

    expect($soft['registrations_exposed'])->toBe(3)
        ->and($soft['registrations'])->toBe(2017)
        ->and($soft)->not->toHaveKey('registrations_per_exposed');
});

it('names the series own first day and drops the marker once no earlier day is shown', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');
    config()->set('edugames.guest_round_quota.experiment.id', 'widget-rotated');

    DailyGuestExperimentStat::query()->create([
        'experiment' => 'widget-rotated',
        'variant' => 'soft',
        'stat_date' => '2026-12-20',
        'guests_count' => 40,
        'cumulative_guests_count' => 40,
        'cumulative_exposed_count' => 30,
        'registrations' => 5,
        'registrations_exposed' => 3,
    ]);

    $widget = Livewire::test(GuestExperimentWidget::class)
        ->assertOk()
        ->assertSee(__('admin.dashboard.guest_experiment.cumulative', ['date' => '2026-12-20']))
        ->assertDontSee(__('admin.dashboard.guest_experiment.hint_before_cutover', ['date' => '2026-12-20']))
        ->assertDontSee('2026-12-17');

    $stats = $widget->instance()->getStats();

    expect($stats['countingFrom'])->toBe('2026-12-20')
        ->and($stats['cutoverPending'])->toBeFalse()
        ->and(collect($stats['cumulative'])->firstWhere('variant', 'soft')['registrations_exposed'])->toBe(3);
});
