<?php

use App\Models\DailyActiveCountryStat;
use App\Models\DailyUserActivityStat;
use App\Models\DailyUserCountryStat;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\IpLocationService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;
use Tests\Support\FakeAnalyticsRedis;

uses(RefreshDatabase::class);

beforeEach(fn () => test()->seed(PlansSeeder::class));

function cfrActivity(User $user, string $date, string $event, ?string $country = null, int $events = 1): void
{
    DailyUserActivityStat::query()->create([
        'stat_date' => $date,
        'actor_key' => 'u:'.$user->getKey(),
        'user_id' => $user->getKey(),
        'event_key' => $event,
        'context_key' => '',
        'total_count' => 1,
    ]);

    if ($country !== null) {
        cfrCountry($user, $date, $country, $events);
    }
}

function cfrCountry(User $user, string $date, string $country, int $events = 1): void
{
    DailyUserCountryStat::query()->create([
        'stat_date' => $date,
        'user_id' => $user->getKey(),
        'country_code' => $country,
        'events_count' => $events,
    ]);
}

function cfrPaid(User $user, ?string $country, string $paidAt, int $amountMinor = 2900000, array $attributes = []): Payment
{
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $payment = Payment::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'paid',
        'country_code' => $country,
    ], $attributes));

    $payment->newQuery()->whereKey($payment->getKey())->update(['paid_at' => $paidAt]);

    return $payment;
}

/** @return array<string, mixed> */
function cfrAggregateStartedEarlier(): void
{
    cfrCountry(User::factory()->create(), '2026-10-01', 'US');
}

function cfrReport(array $options = []): array
{
    $status = Artisan::call('analytics:country-funnel', array_merge(['--json' => true], $options));

    expect($status)->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

function cfrRow(array $report, string $country): ?array
{
    return collect($report['rows'])->firstWhere('country', $country);
}

it('counts distinct users per country at every funnel step in one pass', function (): void {
    $us = User::factory()->create();
    $usTwo = User::factory()->create();
    $hk = User::factory()->create();

    cfrActivity($us, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'US');
    cfrActivity($us, '2026-10-21', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');
    cfrActivity($usTwo, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'US');
    cfrActivity($hk, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_REFUSED, 'HK');
    cfrPaid($us, 'US', '2026-10-21 10:00:00');

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-21']);

    expect($report['from'])->toBe('2026-10-20')
        ->and($report['to'])->toBe('2026-10-21')
        ->and(cfrRow($report, 'US'))->toMatchArray([
            'gate_shown' => 2,
            'pricing_viewed' => 1,
            'create_refused' => 0,
            'cash_payments' => 1,
            'cash_payers' => 1,
        ])
        ->and($report['revenue'])->toBe([[
            'country' => 'US',
            'currency' => 'UZS',
            'class' => 'cash',
            'revenue_minor' => 2900000,
        ]])
        ->and(cfrRow($report, 'HK'))->toMatchArray(['create_refused' => 1, 'gate_shown' => 0, 'cash_payments' => 0]);
});

it('counts a user once per step however many days they repeat it', function (): void {
    $user = User::factory()->create();

    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'US');
    cfrActivity($user, '2026-10-21', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'US');

    expect(cfrRow(cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-21']), 'US')['gate_shown'])->toBe(1);
});

it('counts a user who moves between days at the same step under both countries', function (): void {
    $user = User::factory()->create();

    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');
    cfrActivity($user, '2026-10-21', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'DE');

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-21']);

    expect(cfrRow($report, 'US')['pricing_viewed'])->toBe(1)
        ->and(cfrRow($report, 'DE')['pricing_viewed'])->toBe(1);
});

it('counts a user seen in two countries on one day only in the country with the most events', function (): void {
    $lower = User::factory()->create();
    $higher = User::factory()->create();
    $tied = User::factory()->create();

    cfrActivity($lower, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'DE', events: 40);
    cfrCountry($lower, '2026-10-20', 'US', 1);

    cfrActivity($higher, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'DE', events: 1);
    cfrCountry($higher, '2026-10-20', 'US', 40);

    cfrActivity($tied, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'DE', events: 5);
    cfrCountry($tied, '2026-10-20', 'US', 5);

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect(collect($report['rows'])->pluck('country')->all())->toBe(['DE', 'US'])
        ->and(cfrRow($report, 'DE')['gate_shown'])->toBe(2)
        ->and(cfrRow($report, 'US')['gate_shown'])->toBe(1);
});

it('keeps a step the country aggregate cannot attribute in an unknown row', function (): void {
    $user = User::factory()->create();

    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PAYMENT_SUCCESS);

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect(cfrRow($report, '')['payment_success'])->toBe(1);
});

it('reports payments without a purchase country and names the coverage', function (): void {
    $known = User::factory()->create();
    $unknown = User::factory()->create();

    cfrPaid($known, 'US', '2026-10-20 10:00:00');
    cfrPaid($unknown, null, '2026-10-20 11:00:00', 48000);

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect(cfrRow($report, '')['cash_payments'])->toBe(1)
        ->and(cfrRow($report, 'US')['cash_payments'])->toBe(1)
        ->and($report['coverage']['paid_rows'])->toBe(2)
        ->and($report['coverage']['paid_with_country'])->toBe(1)
        ->and($report['coverage']['paid_without_country'])->toBe(1);
});

it('reports the coverage per money class so a required null is not read as capture failure', function (): void {
    $cash = User::factory()->create();
    $gifted = User::factory()->create();

    cfrPaid($cash, 'US', '2026-10-20 10:00:00');
    cfrPaid($gifted, null, '2026-10-20 11:00:00', 0, ['is_synthetic' => true]);

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect($report['coverage']['cash_rows'])->toBe(1)
        ->and($report['coverage']['cash_with_country'])->toBe(1)
        ->and($report['coverage']['cash_without_country'])->toBe(0)
        ->and($report['coverage']['granted_rows'])->toBe(1)
        ->and($report['coverage']['granted_without_country'])->toBe(1)
        ->and($report['coverage']['paid_without_country'])->toBe(1);
});

it('carries the aggregation caveats in the json payload as well as the table', function (): void {
    $user = User::factory()->create();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect($report['notes']['steps'])->toContain('one country per user and day')
        ->and($report['notes']['money'])->toContain('own country_code')
        ->and($report['notes']['coverage'])->toContain('no class share is a capture rate')
        ->and($report['notes']['coverage'])->toContain('renewal');
});

it('keeps the coverage share over every row of the window when a country filter narrows the table', function (): void {
    $known = User::factory()->create();
    $unknown = User::factory()->create();

    cfrPaid($known, 'US', '2026-10-20 10:00:00');
    cfrPaid($unknown, null, '2026-10-20 11:00:00', 48000);

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20', '--country' => ['us']]);

    expect(collect($report['rows'])->pluck('country')->all())->toBe(['US'])
        ->and($report['coverage']['paid_rows'])->toBe(2)
        ->and($report['coverage']['paid_without_country'])->toBe(1)
        ->and($report['coverage']['scope'])->toContain('not narrowed by --country');
});

it('says that the per-country step columns do not partition the window', function (): void {
    $user = User::factory()->create();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-20', '--to' => '2026-10-20'])
        ->expectsOutputToContain('one country per user and day')
        ->assertExitCode(0);
});

it('reports the intent coverage as well as the payment coverage', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    foreach (['US', null] as $code) {
        $intent = PaymentIntent::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'amount_minor' => 2900000,
            'currency' => 'UZS',
            'status' => 'pending',
            'country_code' => $code,
        ]);

        $intent->newQuery()->whereKey($intent->getKey())->update(['created_at' => '2026-10-20 09:00:00']);
    }

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect($report['coverage']['intents'])->toBe(2)
        ->and($report['coverage']['intents_with_country'])->toBe(1)
        ->and($report['coverage']['intents_without_country'])->toBe(1);
});

it('prints the payer count of every money class, not only of cash', function (): void {
    $cash = User::factory()->create();
    $gifted = User::factory()->create();

    cfrPaid($cash, 'US', '2026-10-20 10:00:00');
    cfrPaid($gifted, 'US', '2026-10-20 11:00:00', 0, ['is_synthetic' => true]);

    foreach (['granted payers', 'organisation payers'] as $column) {
        $this->artisan('analytics:country-funnel', ['--from' => '2026-10-20', '--to' => '2026-10-20'])
            ->expectsOutputToContain($column)
            ->assertExitCode(0);
    }

    expect(cfrRow(cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']), 'US')['granted_payers'])->toBe(1);
});

it('keeps gifted and organisation rows out of the cash columns', function (): void {
    $cash = User::factory()->create();
    $gifted = User::factory()->create();
    $seat = User::factory()->create();

    cfrPaid($cash, 'US', '2026-10-20 09:00:00', 2900000);
    cfrPaid($gifted, 'US', '2026-10-20 10:00:00', 0, ['is_synthetic' => true]);
    cfrPaid($seat, 'US', '2026-10-20 11:00:00', 19900000, [
        'organization_subscription_id' => OrganizationTestSupport::licence(OrganizationTestSupport::organization())->getKey(),
        'seats' => 10,
    ]);

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect(cfrRow($report, 'US'))->toMatchArray([
        'cash_payments' => 1,
        'cash_payers' => 1,
        'granted_payments' => 1,
        'organisation_payments' => 1,
    ])
        ->and(collect($report['revenue'])->pluck('class')->all())->toBe(['cash', 'organisation'])
        ->and(collect($report['revenue'])->firstWhere('class', 'cash')['revenue_minor'])->toBe(2900000);
});

it('never adds two currencies of one country into a single revenue figure', function (): void {
    $soum = User::factory()->create();
    $dollar = User::factory()->create();

    cfrPaid($soum, 'US', '2026-10-20 09:00:00', 2900000);
    cfrPaid($dollar, 'US', '2026-10-20 10:00:00', 499, ['currency' => 'USD']);

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect(collect($report['revenue'])->map(fn (array $row): array => [$row['country'], $row['currency'], $row['revenue_minor']])->all())
        ->toBe([['US', 'USD', 499], ['US', 'UZS', 2900000]])
        ->and(cfrRow($report, 'US')['cash_payments'])->toBe(2);
});

it('excludes activity and payments outside the window', function (): void {
    $user = User::factory()->create();

    cfrActivity($user, '2026-10-19', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'US');
    cfrPaid($user, 'US', '2026-10-19 10:00:00');

    expect(cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-21'])['rows'])->toBe([]);
});

it('includes the last day of the window to its final second', function (): void {
    $user = User::factory()->create();

    cfrActivity($user, '2026-10-21', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');
    cfrPaid($user, 'US', '2026-10-21 23:59:59');

    expect(cfrRow(cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-21']), 'US'))
        ->toMatchArray(['pricing_viewed' => 1, 'cash_payments' => 1]);
});

it('limits the report to the requested countries', function (): void {
    $us = User::factory()->create();
    $hk = User::factory()->create();

    cfrActivity($us, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'US');
    cfrActivity($hk, '2026-10-20', DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, 'HK');

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20', '--country' => ['hk']]);

    expect(collect($report['rows'])->pluck('country')->all())->toBe(['HK']);
});

it('counts only paid payments and ignores a deleted one', function (): void {
    $user = User::factory()->create();

    cfrPaid($user, 'US', '2026-10-20 09:00:00', 1000);
    cfrPaid($user, 'US', '2026-10-20 10:00:00', 5000, ['status' => 'pending']);
    cfrPaid($user, 'US', '2026-10-20 11:00:00', 2000)->delete();

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect(cfrRow($report, 'US')['cash_payments'])->toBe(1)
        ->and(collect($report['revenue'])->firstWhere('class', 'cash')['revenue_minor'])->toBe(1000);
});

it('refuses a window that runs backwards', function (): void {
    expect(Artisan::call('analytics:country-funnel', ['--from' => '2026-10-21', '--to' => '2026-10-20']))->toBe(1);
});

it('refuses a country filter that is not an alpha-2 code instead of reporting every country', function (): void {
    $us = User::factory()->create();
    cfrActivity($us, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    expect(Artisan::call('analytics:country-funnel', ['--from' => '2026-10-20', '--to' => '2026-10-20', '--country' => ['USA']]))->toBe(1)
        ->and(Artisan::output())->toContain('--country=USA');
});

it('refuses a date that is not a real calendar day instead of moving the window', function (): void {
    expect(Artisan::call('analytics:country-funnel', ['--from' => '2026-02-31', '--to' => '2026-10-20']))->toBe(1)
        ->and(Artisan::call('analytics:country-funnel', ['--from' => 'last week', '--to' => '2026-10-20']))->toBe(1)
        ->and(Artisan::call('analytics:country-funnel', ['--from' => '2026-13-01', '--to' => '2026-10-20']))->toBe(1);
});

it('reports a gate event recorded through the live pipeline after the daily flush', function (): void {
    FakeAnalyticsRedis::install();

    app()->instance(IpLocationService::class, new class extends IpLocationService
    {
        public function details(string $ipAddress): array
        {
            return ['country_code' => 'HK'];
        }
    });

    $user = User::factory()->create();
    $this->travelTo('2026-10-20 10:00:00');
    request()->server->set('REMOTE_ADDR', '203.0.113.7');

    app(DailyAnalyticsService::class)->recordUserEvent(DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, $user, 'free_scoped_used|tug_of_war');

    $this->travelTo('2026-10-21 00:10:00');
    app(DailyAnalyticsService::class)->flushRecent();

    expect(cfrRow(cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']), 'HK')['gate_shown'])->toBe(1);
});

it('reports the coverage of a window that holds an intent but no paid row and no activity', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
        'country_code' => 'US',
    ]);

    $intent->newQuery()->whereKey($intent->getKey())->update(['created_at' => '2026-10-20 09:00:00']);

    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-20', '--to' => '2026-10-20'])
        ->expectsOutputToContain('No activity or payment in that window')
        ->expectsOutputToContain('payment intents 1 of 1')
        ->assertExitCode(0);
});

it('names every unfolded day of the window, not only the last', function (): void {
    $user = User::factory()->create();
    cfrAggregateStartedEarlier();
    cfrActivity($user, '2026-10-18', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    DailyActiveCountryStat::query()->create([
        'stat_date' => '2026-10-19',
        'country_code' => '',
        'users_count' => 0,
        'completed_at' => '2026-10-20 00:10:00',
    ]);

    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-18', '--to' => '2026-10-20'])
        ->expectsOutputToContain('2 days of the window are not folded yet, so their step columns read as zero rather than as missing: 2026-10-18, 2026-10-20.')
        ->assertExitCode(0);
});

it('says nothing about a day the per-user aggregate cannot have folded yet', function (): void {
    $user = User::factory()->create();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    DailyActiveCountryStat::query()->create([
        'stat_date' => '2026-10-21',
        'country_code' => '',
        'users_count' => 0,
        'completed_at' => '2026-10-22 00:10:00',
    ]);

    // The aggregate's own first writable day is 2026-10-21 here, so no earlier day of the
    // window can carry a marker and none is named.
    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-18', '--to' => '2026-10-21'])
        ->doesntExpectOutputToContain('not folded yet')
        ->assertExitCode(0);
});

it('carries the unfolded days in the json payload as well as the warning', function (): void {
    $user = User::factory()->create();
    cfrAggregateStartedEarlier();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect($report['unfolded_days'])->toBe(['2026-10-20']);
});

it('warns that the last day of the window is not folded yet', function (): void {
    $user = User::factory()->create();
    cfrAggregateStartedEarlier();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-20', '--to' => '2026-10-20'])
        ->expectsOutputToContain('not folded yet')
        ->assertExitCode(0);
});

it('says nothing about folding once the last day carries its completion marker', function (): void {
    $user = User::factory()->create();
    cfrAggregateStartedEarlier();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    DailyActiveCountryStat::query()->create([
        'stat_date' => '2026-10-20',
        'country_code' => '',
        'users_count' => 0,
        'completed_at' => '2026-10-21 00:10:00',
    ]);

    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-20', '--to' => '2026-10-20'])
        ->doesntExpectOutputToContain('not folded yet')
        ->assertExitCode(0);
});

it('attributes a payment-success step to the country of the user other activity that day', function (): void {
    $user = User::factory()->create();

    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'HK');
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PAYMENT_SUCCESS);

    $report = cfrReport(['--from' => '2026-10-20', '--to' => '2026-10-20']);

    expect(cfrRow($report, 'HK')['payment_success'])->toBe(1)
        ->and(cfrRow($report, ''))->toBeNull();
});

it('says nothing about folding while the per-user country aggregate has no day at all', function (): void {
    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-18', '--to' => '2026-10-20'])
        ->doesntExpectOutputToContain('not folded yet')
        ->assertExitCode(0);
});

it('names a single unfolded day in the singular', function (): void {
    $user = User::factory()->create();
    cfrAggregateStartedEarlier();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    DailyActiveCountryStat::query()->create([
        'stat_date' => '2026-10-19',
        'country_code' => '',
        'users_count' => 0,
        'completed_at' => '2026-10-20 00:10:00',
    ]);

    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-19', '--to' => '2026-10-20'])
        ->expectsOutputToContain('1 day of the window is not folded yet, so its step columns read as zero rather than as missing: 2026-10-20.')
        ->assertExitCode(0);
});

it('reads a day as unfolded while only a per-country row carries its completion', function (): void {
    $user = User::factory()->create();
    cfrAggregateStartedEarlier();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    // A country row, not the '' marker the fold writes last: the day is not complete.
    DailyActiveCountryStat::query()->create([
        'stat_date' => '2026-10-20',
        'country_code' => 'US',
        'users_count' => 1,
        'completed_at' => '2026-10-21 00:10:00',
    ]);

    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-20', '--to' => '2026-10-20'])
        ->expectsOutputToContain('not folded yet')
        ->assertExitCode(0);
});

it('reads a day as unfolded while its marker row has no completion stamp', function (): void {
    $user = User::factory()->create();
    cfrAggregateStartedEarlier();
    cfrActivity($user, '2026-10-20', DailyAnalyticsService::EVENT_PRICING_VIEWED, 'US');

    DailyActiveCountryStat::query()->create([
        'stat_date' => '2026-10-20',
        'country_code' => '',
        'users_count' => 0,
        'completed_at' => null,
    ]);

    $this->artisan('analytics:country-funnel', ['--from' => '2026-10-20', '--to' => '2026-10-20'])
        ->expectsOutputToContain('not folded yet')
        ->assertExitCode(0);
});
