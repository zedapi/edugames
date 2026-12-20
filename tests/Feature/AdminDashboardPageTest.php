<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Payments\Widgets\TopPayersWidget;
use App\Filament\Widgets\Dashboard\AttributionWidget;
use App\Filament\Widgets\Dashboard\BusinessMetricsWidget;
use App\Filament\Widgets\Dashboard\ContentBreakdownWidget;
use App\Filament\Widgets\Dashboard\CountryActivityWidget;
use App\Filament\Widgets\Dashboard\DailyTrafficWidget;
use App\Filament\Widgets\Dashboard\DashboardKpiWidget;
use App\Filament\Widgets\Dashboard\FreeGameStatsWidget;
use App\Filament\Widgets\Dashboard\FunnelWidget;
use App\Filament\Widgets\Dashboard\GuestExperimentWidget;
use App\Filament\Widgets\Dashboard\PaymentDynamicsWidget;
use App\Filament\Widgets\Dashboard\PlanBreakdownWidget;
use App\Filament\Widgets\Dashboard\QueuesWidget;
use App\Filament\Widgets\Dashboard\RegisteredCountriesWidget;
use App\Filament\Widgets\Dashboard\RegistrationsWidget;
use App\Filament\Widgets\Dashboard\SubscriptionStatusWidget;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * An actor holding only admin.access: panel entry, no domain permission.
 */
function bareAdmin(): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(config('admin.permissions.admin_access'));

    return $user->fresh();
}

function adminWith(string ...$permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo(config('admin.permissions.admin_access'));

    foreach ($permissions as $permission) {
        $user->givePermissionTo(config('admin.permissions.'.$permission));
    }

    return $user->fresh();
}

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);
});

it('redirects an unauthenticated visitor to the admin login', function (): void {
    $this->get('/admin')->assertRedirect('/admin/login');
});

it('does not grant admin panel access to a web-guard identity', function (): void {
    $admin = bareAdmin();

    $this->actingAs($admin);

    $this->get('/admin')->assertRedirect('/admin/login');
});

it('forbids banned, unverified and non-admin accounts', function (): void {
    $banned = bareAdmin();
    $banned->forceFill(['is_ban' => true])->save();
    $this->actingAs($banned, 'admin')->get('/admin')->assertForbidden();

    $unverified = User::factory()->unverified()->create();
    $unverified->givePermissionTo(config('admin.permissions.admin_access'));
    $this->actingAs($unverified->fresh(), 'admin')->get('/admin')->assertForbidden();

    $plain = User::factory()->create();
    $this->actingAs($plain, 'admin')->get('/admin')->assertForbidden();
});

it('renders exactly one dashboard at the admin root', function (): void {
    $this->actingAs(bareAdmin(), 'admin');

    $this->get('/admin')
        ->assertOk()
        ->assertSee(__('admin.dashboard.title'));

    expect(Dashboard::getRoutePath(filament()->getPanel('admin')))->toBe('/');
});

it('shows no domain widget to an actor holding only admin.access', function (): void {
    $this->actingAs(bareAdmin(), 'admin');

    expect(DashboardKpiWidget::canView())->toBeFalse()
        ->and(PaymentDynamicsWidget::canView())->toBeFalse()
        ->and(RegistrationsWidget::canView())->toBeFalse()
        ->and(FreeGameStatsWidget::canView())->toBeFalse()
        ->and(SubscriptionStatusWidget::canView())->toBeFalse()
        ->and(PlanBreakdownWidget::canView())->toBeFalse()
        ->and(FunnelWidget::canView())->toBeFalse()
        ->and(CountryActivityWidget::canView())->toBeFalse()
        ->and(RegisteredCountriesWidget::canView())->toBeFalse()
        ->and(TopPayersWidget::canView())->toBeFalse();
});

it('runs no domain query for an actor holding only admin.access', function (): void {
    $this->actingAs(bareAdmin(), 'admin');

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->get('/admin')->assertOk();

    $domainTables = [
        'payments',
        'subscriptions',
        'daily_game_stats',
        'daily_user_activity_stats',
        'daily_user_country_stats',
        'daily_active_country_stats',
        'online_quiz_questions',
        'online_quiz_subjects',
        'profiles',
        'countries',
    ];

    foreach ($queries as $sql) {
        foreach ($domainTables as $table) {
            expect($sql)->not->toContain('from "'.$table.'"')
                ->and($sql)->not->toContain('join "'.$table.'"');
        }
    }
});

it('reveals a widget only with its own permission', function (): void {
    $matrix = [
        [RegistrationsWidget::class, 'users_view'],
        [CountryActivityWidget::class, 'users_view'],
        [RegisteredCountriesWidget::class, 'users_view'],
        [PaymentDynamicsWidget::class, 'payments_view'],
        [PaymentDynamicsWidget::class, 'payments_manage'],
        [FunnelWidget::class, 'payments_view'],
        [SubscriptionStatusWidget::class, 'subscriptions_manage'],
        [PlanBreakdownWidget::class, 'subscriptions_manage'],
        [FreeGameStatsWidget::class, 'games_manage'],
    ];

    foreach ($matrix as [$widget, $permission]) {
        $this->actingAs(bareAdmin(), 'admin');
        expect($widget::canView())->toBeFalse();

        $this->actingAs(adminWith($permission), 'admin');
        expect($widget::canView())->toBeTrue();
    }
});

it('accepts content.manage as an alternative for free game metrics', function (): void {
    $this->actingAs(adminWith('content_manage'), 'admin');

    expect(FreeGameStatsWidget::canView())->toBeTrue();
});

it('shows the KPI card as soon as any single domain permission is held', function (): void {
    $this->actingAs(adminWith('users_view'), 'admin');

    expect(DashboardKpiWidget::canView())->toBeTrue();
});

it('renders the dashboard for a fully permitted actor with empty datasets', function (): void {
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($superadmin, 'admin');

    $this->get('/admin')
        ->assertOk()
        ->assertSee(__('admin.dashboard.title'))
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('Undefined');
});

it('registers each dashboard widget exactly once', function (): void {
    $widgets = (new Dashboard)->getWidgets();

    expect($widgets)->toBe(array_unique($widgets))
        ->and($widgets)->toHaveCount(15);
});

it('renders the dashboard widgets in the owner-approved order', function (): void {
    expect((new Dashboard)->getWidgets())->toBe([
        DashboardKpiWidget::class,
        QueuesWidget::class,
        RegistrationsWidget::class,
        AttributionWidget::class,
        PaymentDynamicsWidget::class,
        FreeGameStatsWidget::class,
        GuestExperimentWidget::class,
        ContentBreakdownWidget::class,
        FunnelWidget::class,
        SubscriptionStatusWidget::class,
        PlanBreakdownWidget::class,
        BusinessMetricsWidget::class,
        RegisteredCountriesWidget::class,
        CountryActivityWidget::class,
        DailyTrafficWidget::class,
    ]);
});

it('keeps the widget order in the page array only', function (): void {
    foreach ((new Dashboard)->getWidgets() as $widget) {
        expect((new ReflectionProperty($widget, 'sort'))->getValue())->toBeNull();
    }
});

it('renders the visible widgets in source order for an admin with partial access', function (): void {
    $this->actingAs(adminWith('payments_view'), 'admin');

    $this->get('/admin')
        ->assertOk()
        ->assertDontSee(__('admin.dashboard.registrations.title'))
        ->assertSeeInOrder([
            __('admin.dashboard.payments.title'),
            __('admin.dashboard.funnel.title'),
            __('admin.dashboard.business.title'),
        ]);
});
