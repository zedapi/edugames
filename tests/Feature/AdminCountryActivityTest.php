<?php

use App\Filament\Widgets\Dashboard\CountryActivityWidget;
use App\Models\DailyActiveCountryStat;
use App\Models\DailyUserActivityStat;
use App\Models\DailyUserCountryStat;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\IpLocationService;
use App\Support\FlagIcon;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Support\FakeAnalyticsRedis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actor = User::factory()->create();
    $this->actor->assignRole(config('admin.roles.superadmin'));

    $this->redis = FakeAnalyticsRedis::install();
    $this->mock(IpLocationService::class, function ($mock): void {
        $mock->shouldReceive('details')->andReturnUsing(fn (string $ip): array => [
            'country_code' => ['203.0.113.9' => 'UZ', '198.51.100.7' => 'KZ'][$ip] ?? null,
        ]);
    });

    $this->today = caAt('2026-10-20 12:00:00')->startOfDay();
});

function caAt(string $time): CarbonImmutable
{
    $moment = CarbonImmutable::parse($time, config('app.timezone'));
    test()->travelTo($moment);

    return $moment;
}

function caService(): AdminDashboardAnalyticsService
{
    return app(AdminDashboardAnalyticsService::class);
}

function caActivity(string $range): array
{
    Cache::flush();

    return caService()->countryActivity(test()->actor, $range);
}

function caSince(CarbonImmutable $firstCaptureDay): void
{
    DailyUserCountryStat::query()->create([
        'stat_date' => $firstCaptureDay,
        'user_id' => User::factory()->create()->getKey(),
        'country_code' => 'TJ',
        'events_count' => 1,
    ]);
}

/**
 * @param  array<string, int>  $countries
 */
function caLive(User $user, CarbonImmutable $day, array $countries): void
{
    $id = $user->getKey();
    $ymd = $day->format('Ymd');
    test()->redis->hashes['analytics:user-activity:'.$ymd]['u:'.$id.'|'.$id.'|gameplay_start|'] = max(1, array_sum($countries));

    foreach ($countries as $code => $count) {
        test()->redis->hashes['analytics:user-country:'.$ymd][$id.'|'.$code] = $count;
    }
}

/**
 * @param  array<string, int>  $countries
 */
function caPersisted(User $user, CarbonImmutable $day, array $countries): void
{
    DailyUserActivityStat::query()->create([
        'stat_date' => $day,
        'actor_key' => 'u:'.$user->getKey(),
        'user_id' => $user->getKey(),
        'event_key' => DailyAnalyticsService::EVENT_GAMEPLAY_START,
        'context_key' => '',
        'total_count' => 1,
    ]);

    foreach ($countries as $code => $count) {
        DailyUserCountryStat::query()->create([
            'stat_date' => $day,
            'user_id' => $user->getKey(),
            'country_code' => $code,
            'events_count' => $count,
        ]);
    }
}

function caComplete(CarbonImmutable $day): void
{
    DailyActiveCountryStat::query()->create([
        'stat_date' => $day,
        'country_code' => '',
        'users_count' => 0,
        'completed_at' => $day->addDay()->setTime(0, 10),
    ]);
}

it('matches the DAU card for today after a same-day flush and later events', function (): void {
    caSince($this->today->subDays(3));
    $analytics = app(DailyAnalyticsService::class);
    [$a, $b, $c] = User::factory()->count(3)->create()->all();

    request()->server->set('REMOTE_ADDR', '203.0.113.9');
    $analytics->recordUserEvent(DailyAnalyticsService::EVENT_GAMEPLAY_START, $a);
    request()->server->set('REMOTE_ADDR', '198.51.100.7');
    $analytics->recordUserEvent(DailyAnalyticsService::EVENT_GAMEPLAY_START, $b);
    $analytics->flush($this->today);
    $this->redis->forget('analytics:user-activity:'.$this->today->format('Ymd'));
    $this->redis->forget('analytics:user-country:'.$this->today->format('Ymd'));

    request()->server->set('REMOTE_ADDR', '192.0.2.44');
    $analytics->recordUserEvent(DailyAnalyticsService::EVENT_GAMEPLAY_START, $c);
    $analytics->recordUserEvent(DailyAnalyticsService::EVENT_LOGIN_FAILURE, User::factory()->create());

    $activity = caActivity('today');
    $engagement = caService()->engagement($this->actor);

    expect($activity['total'])->toBe(3)
        ->and($engagement['dau'])->toBe($activity['total'])
        ->and($activity['rows'])->toBe([['code' => 'KZ', 'users' => 1], ['code' => 'UZ', 'users' => 1]])
        ->and($activity['unknown'])->toBe(1)
        ->and($activity['complete'])->toBeFalse()
        ->and($activity['as_of'])->not->toBeNull();
});

it('assigns a day to the country with the most events and a tie to the lower code', function (): void {
    caSince($this->today->subDays(3));
    $tied = User::factory()->create();
    $clear = User::factory()->create();

    caLive($tied, $this->today, ['UZ' => 3, 'KZ' => 3]);
    caLive($clear, $this->today, ['UZ' => 1, 'RU' => 4]);

    expect(caActivity('today')['rows'])->toBe([['code' => 'KZ', 'users' => 1], ['code' => 'RU', 'users' => 1]]);
});

it('assigns a range by days won, then summed events, then code', function (): void {
    caSince($this->today->subDays(3));
    $user = User::factory()->create();
    $yesterday = $this->today->subDay();

    $mirror = User::factory()->create();

    caPersisted($user, $yesterday, ['UZ' => 10, 'KZ' => 9]);
    caPersisted($mirror, $yesterday, ['KZ' => 10, 'UZ' => 9]);
    caComplete($yesterday);
    caLive($user, $this->today, ['KZ' => 5, 'UZ' => 1]);
    caLive($mirror, $this->today, ['UZ' => 5, 'KZ' => 1]);

    $week = caActivity('7d');

    expect($week['rows'])->toBe([['code' => 'KZ', 'users' => 1], ['code' => 'UZ', 'users' => 1]])
        ->and($week['total'])->toBe(2)
        ->and($week['starts_at_since'])->toBeTrue()
        ->and($week['included_through'])->toBe($this->today->toDateString())
        ->and(caActivity('yesterday')['rows'])->toBe([['code' => 'KZ', 'users' => 1], ['code' => 'UZ', 'users' => 1]]);
});

it('shows the no-data state until a range reaches since', function (): void {
    expect(caActivity('today')['has_data'])->toBeFalse()
        ->and(caActivity('7d')['has_data'])->toBeFalse();

    caSince($this->today->subDay());

    expect(caActivity('yesterday')['has_data'])->toBeFalse()
        ->and(caActivity('today')['has_data'])->toBeTrue()
        ->and(caActivity('7d')['starts_at_since'])->toBeTrue();
});

it('shows today as unavailable when the country hash cannot be read while DAU stays readable', function (): void {
    caSince($this->today->subDays(3));
    caLive(User::factory()->create(), $this->today, ['UZ' => 1]);
    $this->redis->failOn('hGetAll', 'analytics:user-country:');

    $activity = caActivity('today');

    expect($activity['available'])->toBeFalse()
        ->and($activity['unavailable_days'])->toBe(1)
        ->and(caService()->engagement($this->actor)['dau'])->toBe(1);
});

it('keeps the range to its allowlist and caches each range apart', function (): void {
    caSince($this->today->subDays(3));
    caLive(User::factory()->create(), $this->today, ['UZ' => 1]);
    caPersisted(User::factory()->create(), $this->today->subDay(), ['KZ' => 2]);
    caComplete($this->today->subDay());
    Cache::flush();

    expect(caService()->canonicalCountryRange('30d'))->toBe('today')
        ->and(caService()->canonicalCountryRange(' yesterday '))->toBe('yesterday')
        ->and(caService()->countryActivity($this->actor, 'today')['rows'])->toBe([['code' => 'UZ', 'users' => 1]])
        ->and(caService()->countryActivity($this->actor, 'yesterday')['rows'])->toBe([['code' => 'KZ', 'users' => 1]])
        ->and(caService()->countryActivity($this->actor, 'drop table')['rows'])->toBe([['code' => 'UZ', 'users' => 1]]);

    $this->actingAs($this->actor, 'admin');
    Livewire::test(CountryActivityWidget::class)
        ->call('setRange', '<script>')
        ->assertSet('range', 'today');
});

it('splits the day at Asia/Tashkent midnight', function (): void {
    caSince($this->today->subDays(3));
    $late = User::factory()->create();
    $early = User::factory()->create();
    $analytics = app(DailyAnalyticsService::class);

    caAt('2026-10-20 23:59:00');
    request()->server->set('REMOTE_ADDR', '203.0.113.9');
    $analytics->recordUserEvent(DailyAnalyticsService::EVENT_GAMEPLAY_START, $late);

    caAt('2026-10-21 00:01:00');
    request()->server->set('REMOTE_ADDR', '198.51.100.7');
    app(DailyAnalyticsService::class)->recordUserEvent(DailyAnalyticsService::EVENT_GAMEPLAY_START, $early);

    expect(caActivity('today')['rows'])->toBe([['code' => 'KZ', 'users' => 1]])
        ->and(caActivity('yesterday')['rows'])->toBe([['code' => 'UZ', 'users' => 1]])
        ->and(caActivity('yesterday')['complete'])->toBeFalse();
});

it('hides the widget and its queries from an admin without users_view', function (): void {
    $admin = User::factory()->create();
    $admin->givePermissionTo(config('admin.permissions.admin_access'));
    $this->actingAs($admin->fresh(), 'admin');

    expect(CountryActivityWidget::canView())->toBeFalse();

    $viewer = User::factory()->create();
    $viewer->givePermissionTo(config('admin.permissions.admin_access'), config('admin.permissions.users_view'));
    $this->actingAs($viewer->fresh(), 'admin');

    expect(CountryActivityWidget::canView())->toBeTrue();
});

it('renders localized country names, the unknown bucket and the range title', function (string $locale, string $country, string $unknown, string $title): void {
    caSince($this->today->subDays(3));
    caLive(User::factory()->create(), $this->today, ['UZ' => 2]);
    caLive(User::factory()->create(), $this->today, []);
    app()->setLocale($locale);
    Cache::flush();
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertSee($country)
        ->assertSee($unknown)
        ->assertSeeHtml('data-bucket="unknown"')
        ->assertSee($title)
        ->assertDontSeeHtml('data-bucket="others"')
        ->assertDontSee('admin.country_activity.');
})->with([
    'uz' => ['uz', 'O\'zbekiston', 'Aniqlanmagan', 'Bugun faol foydalanuvchilar (davlatlar)'],
    'en' => ['en', 'Uzbekistan', 'Unresolved', 'Active users today (countries)'],
]);

it('folds countries past the top ten into others and hides the unknown bucket at zero', function (): void {
    caSince($this->today->subDays(3));
    $codes = ['UZ', 'KZ', 'RU', 'TJ', 'KG', 'TR', 'DE', 'US', 'GB', 'FR', 'ES', 'IT'];

    foreach ($codes as $index => $code) {
        foreach (range(0, count($codes) - $index) as $ignored) {
            caLive(User::factory()->create(), $this->today, [$code => 1]);
        }
    }

    $activity = caActivity('today');

    expect($activity['rows'])->toHaveCount(AdminDashboardAnalyticsService::COUNTRY_TOP)
        ->and($activity['rows'][0])->toBe(['code' => 'UZ', 'users' => 13])
        ->and($activity['others'])->toBe(3 + 2)
        ->and($activity['countries'])->toBe(count($codes))
        ->and($activity['unknown'])->toBe(0)
        ->and(array_sum(array_column($activity['rows'], 'users')) + $activity['others'] + $activity['unknown'])->toBe($activity['total']);

    $this->actingAs($this->actor, 'admin');
    Cache::flush();

    Livewire::test(CountryActivityWidget::class)
        ->assertSee('Boshqalar')
        ->assertSeeHtml('data-bucket="others"')
        ->assertDontSeeHtml('data-bucket="unknown"')
        ->assertSee('7 kun');
});

it('picks the range country by total events over every day, not the first, last or won-day sums', function (): void {
    caSince($this->today->subDays(5));
    $user = User::factory()->create();

    caPersisted($user, $this->today->subDays(2), ['KZ' => 10, 'UZ' => 9]);
    caComplete($this->today->subDays(2));
    caPersisted($user, $this->today->subDay(), ['UZ' => 5]);
    caComplete($this->today->subDay());
    caLive($user, $this->today, ['RU' => 8, 'UZ' => 7]);

    expect(caActivity('7d')['rows'])->toBe([['code' => 'UZ', 'users' => 1]]);
});

it('renders the no-data, empty, unavailable and error states of the widget', function (): void {
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)->assertSee(__('admin.country_activity.no_data'));

    caSince($this->today->subDays(3));
    Cache::flush();
    Livewire::test(CountryActivityWidget::class)->assertSee(__('admin.country_activity.empty'));

    caLive(User::factory()->create(), $this->today, ['UZ' => 1]);
    $this->redis->failOn('hGetAll', 'analytics:user-country:');
    Cache::flush();
    Livewire::test(CountryActivityWidget::class)
        ->assertSee(__('admin.country_activity.unavailable'))
        ->assertSeeHtml('role="alert"')
        ->assertDontSeeHtml('admin-dash-table__row')
        ->tap(fn ($component) => expect(preg_match_all('/admin-dash-summary__value">\s*—\s*</u', $component->html()))->toBe(2));

    $this->partialMock(AdminDashboardAnalyticsService::class)
        ->shouldReceive('countryActivity')->andThrow(new RuntimeException('boom'));
    Livewire::test(CountryActivityWidget::class)
        ->assertSee(__('admin.dashboard.states.error'))
        ->assertDontSee('boom');
});

it('labels a range with an unavailable day as incomplete and shows the as-of time and since caption', function (): void {
    caSince($this->today->subDays(2));
    caLive(User::factory()->create(), $this->today->subDay(), ['KZ' => 1]);
    caLive(User::factory()->create(), $this->today, ['UZ' => 1]);
    $this->redis->failOn('hGetAll', 'analytics:user-country:'.$this->today->subDay()->format('Ymd'));
    Cache::flush();
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->call('setRange', '7d')
        ->assertSee(__('admin.country_activity.incomplete'))
        ->assertSee(__('admin.country_activity.as_of', ['time' => '12:00']))
        ->assertSee('sanasidan boshlab')
        ->assertSee(__('admin.country_activity.total_7d'))
        ->assertSee('O\'zbekiston')
        ->assertDontSee('Qozog\'iston');
});

it('refuses a range change from an admin who lost users_view', function (): void {
    $viewer = User::factory()->create();
    $viewer->givePermissionTo(config('admin.permissions.admin_access'), config('admin.permissions.users_view'));
    $this->actingAs($viewer->fresh(), 'admin');

    $component = Livewire::test(CountryActivityWidget::class);

    $viewer->revokePermissionTo(config('admin.permissions.users_view'));
    $this->actingAs($viewer->fresh(), 'admin');

    $component->call('setRange', 'yesterday')->assertForbidden();
});

it('does not cache an unavailable read, so a retry shows the recovered data at once', function (): void {
    caSince($this->today->subDays(3));
    caLive(User::factory()->create(), $this->today, ['UZ' => 1]);
    Cache::flush();
    $this->redis->failOn('hGetAll', 'analytics:user-country:');

    expect(caService()->countryActivity($this->actor, 'today')['available'])->toBeFalse();

    $this->redis->clearFailures();

    expect(caService()->countryActivity($this->actor, 'today')['rows'])->toBe([['code' => 'UZ', 'users' => 1]]);

    $this->redis->failOn('hGetAll', 'analytics:user-country:');
    Cache::flush();
    $this->actingAs($this->actor, 'admin');
    $component = Livewire::test(CountryActivityWidget::class)
        ->assertSee(__('admin.country_activity.unavailable'))
        ->assertDontSeeHtml('admin-dash-table__row');

    $this->redis->clearFailures();

    $component->call('retryAnalytics')
        ->assertDontSee(__('admin.country_activity.unavailable'))
        ->assertSeeHtml('admin-dash-table__row')
        ->assertSee("O'zbekiston");
});

it('flies the country flag beside each activity row and none for the unknown row', function (): void {
    caSince($this->today->subDays(3));
    caLive(User::factory()->create(), $this->today, ['KZ' => 1]);
    Cache::flush();

    $this->actingAs($this->actor, 'admin');
    $html = Livewire::test(CountryActivityWidget::class)->html();

    expect($html)->toContain(FlagIcon::url(code: 'KZ'))
        ->and(substr_count($html, 'admin-country-cell__flag'))->toBe(1);
});
