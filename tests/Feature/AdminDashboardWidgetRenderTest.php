<?php

use App\Filament\Resources\Payments\Widgets\TopPayersWidget;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\Dashboard\BusinessMetricsWidget;
use App\Filament\Widgets\Dashboard\ContentBreakdownWidget;
use App\Filament\Widgets\Dashboard\CountryActivityWidget;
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
use App\Models\DailyGameStat;
use App\Models\DailyUserActivityStat;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const DASHBOARD_WIDGETS = [
    DashboardKpiWidget::class,
    QueuesWidget::class,
    PaymentDynamicsWidget::class,
    BusinessMetricsWidget::class,
    CountryActivityWidget::class,
    TopPayersWidget::class,
    FunnelWidget::class,
    ContentBreakdownWidget::class,
    RegistrationsWidget::class,
    RegisteredCountriesWidget::class,
    FreeGameStatsWidget::class,
    GuestExperimentWidget::class,
    SubscriptionStatusWidget::class,
    PlanBreakdownWidget::class,
];

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);

    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->superadmin, 'admin');
});

function seedDashboardData(): void
{
    $user = User::factory()->create(['name' => 'Quote \' & <b>bold</b> ünicode']);

    Payment::query()->create([
        'public_id' => 'PAY-RENDER-1',
        'user_id' => $user->getKey(),
        'amount_minor' => 2_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'is_synthetic' => false,
    ]);

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'vip')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addYear(),
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addYear(),
    ]);

    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'colors',
        'subject_key' => '',
        'stat_date' => now()->subDay()->toDateString(),
        'plays_count' => 12,
    ]);

    $subject = OnlineQuizSubject::query()->forceCreate([
        'user_id' => $user->getKey(),
        'name' => 'Set with "quotes" & <script>alert(1)</script>',
        'slug' => 'set-with-quotes',
        'is_active' => true,
    ]);

    OnlineQuizQuestion::query()->forceCreate([
        'subject_id' => $subject->getKey(),
        'question_text' => 'Unicode ✓ and \'apostrophes\'?',
        'option_a' => 'a',
        'option_b' => 'b',
        'option_c' => 'c',
        'option_d' => 'd',
    ]);

    foreach ([
        DailyAnalyticsService::EVENT_CHECKOUT_VIEWED,
        DailyAnalyticsService::EVENT_CHECKOUT_START,
        DailyAnalyticsService::EVENT_PAYMENT_SUCCESS,
    ] as $event) {
        DailyUserActivityStat::query()->create([
            'stat_date' => now()->subDay()->toDateString(),
            'actor_key' => 'u:'.$user->getKey(),
            'user_id' => $user->getKey(),
            'event_key' => $event,
            'context_key' => '',
            'total_count' => 1,
        ]);
    }
}

it('renders every dashboard widget with data', function (string $widget): void {
    seedDashboardData();

    Livewire::test($widget)
        ->assertOk()
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('Undefined variable')
        ->assertDontSee('admin.dashboard.');
})->with(DASHBOARD_WIDGETS);

it('renders every dashboard widget with no data at all', function (string $widget): void {
    Livewire::test($widget)
        ->assertOk()
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('admin.dashboard.');
})->with(DASHBOARD_WIDGETS);

it('changes the payment period, chart type and summary together', function (): void {
    seedDashboardData();

    $component = Livewire::test(PaymentDynamicsWidget::class);

    expect($component->instance()->getSelectedPeriod())->toBe('7d')
        ->and($component->instance()->chartType())->toBe('bar');

    $component->call('setPeriod', '30d');

    expect($component->instance()->getSelectedPeriod())->toBe('30d')
        ->and($component->instance()->chartType())->toBe('line');

    $component->call('setPeriod', '180d');

    expect($component->instance()->getSelectedPeriod())->toBe('180d')
        ->and($component->instance()->chartType())->toBe('bar');
});

it('opens the registrations trend on the last seven days', function (): void {
    seedDashboardData();

    expect(Livewire::test(RegistrationsWidget::class)->instance()->getSelectedPeriod())->toBe('7d');
});

it('names the whole-history period in the chart caption', function (): void {
    seedDashboardData();

    Livewire::test(RegistrationsWidget::class)
        ->call('setPeriod', 'all')
        ->assertSee(__('admin.dashboard.registrations.periods.all'));
});

it('canonicalises a hostile period, game key and range from the browser', function (): void {
    $payments = Livewire::test(PaymentDynamicsWidget::class);
    $payments->call('setPeriod', "30d'; DROP TABLE payments--");
    expect($payments->instance()->getSelectedPeriod())->toBe('7d');

    $payments->set('filter', '../../etc/passwd');
    expect($payments->instance()->getSelectedPeriod())->toBe('7d');

    $games = Livewire::test(FreeGameStatsWidget::class);
    $games->call('setGame', "colors' OR 1=1--");
    expect($games->instance()->gameKey)->toBe('all');

    $games->call('setRange', 'yearly');
    expect($games->instance()->range)->toBe('daily');

    $countries = Livewire::test(RegisteredCountriesWidget::class);
    $countries->call('setRange', "90d' OR 1=1--");
    expect($countries->instance()->range)->toBe('all');

    $countries->set('range', '../../etc/passwd');
    expect($countries->instance()->getStats()['range'])->toBe('all');
});

it('serializes chart payloads without leaking raw markup or identity data', function (): void {
    seedDashboardData();

    $html = Livewire::test(FreeGameStatsWidget::class)->html();

    expect($html)->not->toContain('actor_key')
        ->and($html)->not->toContain('<script>');

    $payments = Livewire::test(PaymentDynamicsWidget::class)->html();
    expect($payments)->not->toContain('PAY-RENDER-1');
});

/**
 * Filament renders chart options verbatim into an x-data="..." attribute. A
 * double quote anywhere in that JS closes the attribute early and Alpine then
 * fails to parse the expression, taking the whole chart down.
 */
it('emits chart options that cannot terminate the x-data attribute', function (string $widget): void {
    seedDashboardData();

    $options = Livewire::test($widget)->instance()->chartOptions();

    expect((string) $options->toHtml())->not->toContain('"');
})->with([
    PaymentDynamicsWidget::class,
    RegistrationsWidget::class,
    FreeGameStatsWidget::class,
    SubscriptionStatusWidget::class,
]);

it('keeps a hostile currency code out of the chart tooltip JS', function (): void {
    $user = User::factory()->create();

    Payment::query()->create([
        'public_id' => 'PAY-CURRENCY-1',
        'user_id' => $user->getKey(),
        'amount_minor' => 100_000,
        'currency' => '">x',
        'status' => 'paid',
        'is_synthetic' => false,
    ]);

    $component = Livewire::test(PaymentDynamicsWidget::class);

    expect((string) $component->instance()->chartOptions()->toHtml())
        ->not->toContain('">x')
        ->toContain(' UZS');
});

it('does not poll expensive aggregates on a timer', function (): void {
    foreach ([PaymentDynamicsWidget::class, RegistrationsWidget::class, FreeGameStatsWidget::class, SubscriptionStatusWidget::class] as $widget) {
        expect(Livewire::test($widget)->html())->not->toContain('wire:poll');
    }
});

it('renders a doughnut empty state rather than a fabricated slice', function (): void {
    $component = Livewire::test(SubscriptionStatusWidget::class);

    expect($component->instance()->hasAnySegmentData())->toBeFalse()
        ->and($component->instance()->chartData()['datasets'])->toBe([])
        ->and($component->html())->toContain(e(__('admin.dashboard.subscriptions.empty')));
});

it('links every top payer row to that user rather than a modal', function (): void {
    seedDashboardData();

    $payer = User::query()->where('email', '!=', $this->superadmin->email)->firstOrFail();

    Livewire::test(TopPayersWidget::class)
        ->assertOk()
        ->assertSee($payer->name)
        ->assertSee(UserResource::getUrl('view', ['record' => $payer]), escape: false);
});

it('hides the top payer table unless the actor may see both payments and users', function (): void {
    $paymentsOnly = User::factory()->create();
    $paymentsOnly->givePermissionTo(config('admin.permissions.admin_access'));
    $paymentsOnly->givePermissionTo(config('admin.permissions.payments_view'));

    $this->actingAs($paymentsOnly->fresh(), 'admin');
    expect(TopPayersWidget::canView())->toBeFalse()
        ->and(PaymentDynamicsWidget::canView())->toBeTrue();

    $usersOnly = User::factory()->create();
    $usersOnly->givePermissionTo(config('admin.permissions.admin_access'));
    $usersOnly->givePermissionTo(config('admin.permissions.users_view'));

    $this->actingAs($usersOnly->fresh(), 'admin');
    expect(TopPayersWidget::canView())->toBeFalse();
});

it('shows the merged payment card without a separate sales card', function (): void {
    seedDashboardData();

    $html = Livewire::test(PaymentDynamicsWidget::class)->html();

    // Calendar windows and the rolling trend now live in one card.
    expect($html)->toContain(e(__('admin.dashboard.payments.today')))
        ->and($html)->toContain(e(__('admin.dashboard.payments.month')))
        ->and($html)->toContain(e(__('admin.dashboard.payments.trend')))
        ->and($html)->toContain(e(__('admin.dashboard.payments.revenue')));

    expect(class_exists('App\Filament\Widgets\Dashboard\SalesWidget'))->toBeFalse();
});

it('labels every business metric in words and keeps the acronym as a hint', function (): void {
    seedDashboardData();

    $html = Livewire::test(BusinessMetricsWidget::class)->html();

    foreach (['mrr', 'arr', 'arppu', 'payers', 'dau', 'mau', 'stickiness'] as $metric) {
        expect($html)->toContain(e(__('admin.dashboard.business.'.$metric)))
            ->and($html)->toContain(e(__('admin.dashboard.business.'.$metric.'_hint')));
    }

    // The bare acronym must not be the label a reader sees first.
    expect(__('admin.dashboard.business.mrr'))->not->toBe('MRR')
        ->and(__('admin.dashboard.business.dau'))->not->toBe('DAU');
});

it('gives every content number a column header', function (): void {
    seedDashboardData();

    $html = Livewire::test(ContentBreakdownWidget::class)->html();

    expect($html)->toContain('<th')
        ->and($html)->toContain(e(__('admin.dashboard.content.table_game')))
        ->and($html)->toContain(e(__('admin.dashboard.content.questions')))
        ->and($html)->toContain(e(__('admin.dashboard.content.sets')));
});

it('shows pricing reach and labelled refusal reasons in the funnel widget', function (): void {
    $buyer = User::factory()->create();

    DailyUserActivityStat::query()->create([
        'stat_date' => now()->toDateString(),
        'actor_key' => 'guest',
        'user_id' => null,
        'event_key' => DailyAnalyticsService::EVENT_PRICING_VIEWED,
        'context_key' => '',
        'total_count' => 4321,
    ]);
    foreach (User::factory()->count(7)->create() as $member) {
        DailyUserActivityStat::query()->create([
            'stat_date' => now()->toDateString(),
            'actor_key' => 'u:'.$member->getKey(),
            'user_id' => $member->getKey(),
            'event_key' => DailyAnalyticsService::EVENT_PRICING_VIEWED,
            'context_key' => '',
            'total_count' => 1,
        ]);
    }
    DailyUserActivityStat::query()->create([
        'stat_date' => now()->toDateString(),
        'actor_key' => 'u:'.$buyer->getKey(),
        'user_id' => $buyer->getKey(),
        'event_key' => DailyAnalyticsService::EVENT_CHECKOUT_REJECTED,
        'context_key' => 'submit:accept_renewal_terms',
        'total_count' => 23,
    ]);

    Livewire::test(FunnelWidget::class)
        ->assertSeeInOrder([
            __('admin.dashboard.funnel.pricing_members'),
            'admin-dash-funnel__value">7<',
            __('admin.dashboard.funnel.pricing_guest_views'),
            'admin-dash-funnel__value">4 321<',
            __('admin.dashboard.funnel.rejection_stages.submit').' · '.__('admin.dashboard.funnel.rejection_fields.accept_renewal_terms'),
            'admin-dash-funnel__value">23<',
        ], false);
});

it('says the checkout signals are not counted yet instead of showing a false zero', function (): void {
    Livewire::test(FunnelWidget::class)
        ->assertSee(__('admin.dashboard.funnel.signals_not_counted'))
        ->assertDontSee(__('admin.dashboard.funnel.rejections_empty', ['date' => '']));
});

it('hides the checkout signals when the funnel cannot be read', function (): void {
    $this->mock(AdminDashboardAnalyticsService::class)
        ->shouldReceive('funnel')
        ->andThrow(new RuntimeException('analytics down'));

    Livewire::test(FunnelWidget::class)
        ->assertSee(__('admin.dashboard.states.error'))
        ->assertDontSee(__('admin.dashboard.funnel.pricing_members'));
});
