<?php

use App\Filament\Widgets\Dashboard\BusinessMetricsWidget;
use App\Filament\Widgets\Dashboard\CountryActivityWidget;
use App\Models\ContentSet;
use App\Models\DailyActiveGuestCountryStat;
use App\Models\DailyActiveGuestTotal;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Auth\IpLocationService;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Games\GamePlayStatsService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Support\FakeAnalyticsRedis;

uses(RefreshDatabase::class);

const AG_BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0 Safari/537.36';

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actor = User::factory()->create();
    $this->actor->assignRole(config('admin.roles.superadmin'));

    $this->redis = FakeAnalyticsRedis::install();
    $this->asnLookups = 0;
    $this->mock(IpLocationService::class, function ($mock): void {
        $mock->shouldReceive('details')->andReturnUsing(fn (string $ip): array => [
            'country_code' => ['203.0.113.9' => 'UZ', '198.51.100.7' => 'KZ'][$ip] ?? null,
        ]);
        $mock->shouldReceive('asn')->andReturnUsing(function (string $ip): ?int {
            test()->asnLookups++;

            return ['43.119.10.10' => 45102, '203.0.113.9' => 8193][$ip] ?? null;
        });
    });

    config([
        'edugames.analytics.visitor_cookie_enabled' => true,
        'edugames.analytics.guest_excluded_asns' => [45102],
    ]);

    $this->today = agAt('2026-10-20 12:00:00')->startOfDay();
});

function agAt(string $time): CarbonImmutable
{
    $moment = CarbonImmutable::parse($time, config('app.timezone'));
    test()->travelTo($moment);

    return $moment;
}

function agGuest(string $ip = '203.0.113.9', ?string $binding = null, string $agent = AG_BROWSER): string
{
    $binding ??= bin2hex(random_bytes(24));
    $session = app('session.store');
    $session->flush();
    $session->put('free_games.session_binding', $binding);
    request()->setLaravelSession($session);
    request()->server->set('REMOTE_ADDR', $ip);
    request()->headers->set('User-Agent', $agent);
    request()->cookies->remove('free_games_guest');

    return $binding;
}

function agPlay(string $context = DailyAnalyticsService::CONTEXT_DEMO): bool
{
    return app(DailyAnalyticsService::class)->tryRecordGamePlay($context, 'tug_of_war', 'demo-slug');
}

function agGuestCommands(): array
{
    return array_values(array_filter(
        test()->redis->commands,
        fn (string $command): bool => str_contains($command, 'analytics:daily-active-guest') || str_contains($command, 'analytics:guest-capture-since'),
    ));
}

function agActivity(string $range, string $audience = 'all'): array
{
    Cache::flush();

    return app(AdminDashboardAnalyticsService::class)->countryActivity(test()->actor, $range, $audience);
}

it('counts nothing for guests and looks up no network while the flag is off', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    agGuest();

    expect(agPlay())->toBeTrue()
        ->and(agGuestCommands())->toBe([])
        ->and($this->asnLookups)->toBe(0);

    $result = app(DailyAnalyticsService::class)->flush($this->today);

    expect($result['guest_countries'])->toBe(0)
        ->and(DailyActiveGuestTotal::query()->count())->toBe(0)
        ->and(agActivity('today')['guests']['shown'])->toBeFalse();
});

it('folds nothing while the flag is off, even over sketches a switched-off capture left behind', function (): void {
    agGuest();
    agPlay();
    config(['edugames.analytics.visitor_cookie_enabled' => false]);

    app(DailyAnalyticsService::class)->flush($this->today);

    expect(DailyActiveGuestTotal::query()->count())->toBe(0);
});

it('folds no day before the capture date even when a sketch exists for it', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261020';
    $this->redis->sketches['analytics:daily-active-guests:20261019:all'] = ['g:early' => true];
    $this->redis->sets['analytics:daily-active-guest-countries:20261019']['UZ'] = true;

    app(DailyAnalyticsService::class)->flush($this->today->subDay());

    expect(DailyActiveGuestTotal::query()->count())->toBe(0);
});

it('counts one browser once a day and two browsers twice', function (): void {
    $binding = agGuest();
    agPlay();
    agGuest(binding: $binding);
    agPlay();

    expect($this->redis->pfCount('analytics:daily-active-guests:20261020:all'))->toBe(1);

    agGuest();
    agPlay();

    expect($this->redis->pfCount('analytics:daily-active-guests:20261020:all'))->toBe(2)
        ->and($this->redis->pfCount('analytics:daily-active-guests:20261020:UZ'))->toBe(2)
        ->and($this->redis->sMembers('analytics:daily-active-guest-countries:20261020'))->toBe(['UZ'])
        ->and($this->redis->strings['analytics:guest-capture-since'])->toBe('20261020')
        ->and($this->redis->expires['analytics:daily-active-guests:20261020:UZ'])->toBe(60 * 60 * 24 * 8);
});

it('never counts a signed-in, impersonated, bot, data-centre, unbound or page-view request', function (): void {
    agGuest();
    Auth::login(User::factory()->create());
    agPlay();
    Auth::logout();

    agGuest();
    app('session.store')->put(AdminImpersonationService::SESSION_IMPERSONATOR_ID, $this->actor->getKey());
    agPlay();

    agGuest(agent: 'Googlebot/2.1 (+http://www.google.com/bot.html)');
    agPlay();

    agGuest(ip: '43.119.10.10');
    agPlay();

    agGuest();
    app('session.store')->forget('free_games.session_binding');
    agPlay();

    agGuest();
    app(DailyAnalyticsService::class)->recordPageView();
    app(DailyAnalyticsService::class)->recordUserEvent(DailyAnalyticsService::EVENT_GAMEPLAY_START);

    expect(agGuestCommands())->toBe([]);
});

it('counts no guest when the play itself was not recorded', function (): void {
    $this->redis->failOn('hIncrBy', 'analytics:daily-game');
    agGuest();

    expect(agPlay())->toBeFalse()
        ->and(agGuestCommands())->toBe([]);
});

it('counts a guest whose network is unknown to the ASN database', function (): void {
    agGuest(ip: '192.0.2.44');
    agPlay();

    expect($this->redis->pfCount('analytics:daily-active-guests:20261020:all'))->toBe(1);
});

it('counts a guest on every play path', function (): void {
    $stats = app(GamePlayStatsService::class);
    $set = new ContentSet;
    $set->id = 77;

    agGuest();
    $stats->tryRecordDemoPlay('demo-slug', 'tug_of_war');
    agGuest();
    $stats->tryRecordPlay($set, 'tug_of_war');
    agGuest();
    $stats->recordPlay($set, 'match_pairs');
    agGuest();
    app(FreeGameLeaderboardService::class)->analytics('colors');

    expect($this->redis->pfCount('analytics:daily-active-guests:20261020:all'))->toBe(4);
});

it('files an unresolved address under unknown, never under a default country', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest(ip: '192.0.2.44');
    agPlay();

    $guests = agActivity('today')['guests'];

    expect($guests['unknown'])->toBe(1)
        ->and($guests['counts'])->toBe([])
        ->and($guests['total'])->toBe(1);
});

it('keeps the play when the guest write fails', function (): void {
    $this->redis->failOn('pfAdd', 'analytics:daily-active-guests');
    agGuest();

    $played = null;

    expect(function () use (&$played): void {
        $played = agPlay();
    })->not->toThrow(Throwable::class);

    expect($played)->toBeTrue()
        ->and($this->redis->hashes['analytics:daily-game:20261020']['demo|tug_of_war|demo-slug|0'] ?? null)->toBe(1);
});

it('persists from the capture day but shows guests only from the day after', function (): void {
    agGuest();
    agPlay();
    $analytics = app(DailyAnalyticsService::class);

    $analytics->flush($this->today->subDay());

    expect(DailyActiveGuestTotal::query()->count())->toBe(0)
        ->and(agActivity('today')['guests']['has_data'])->toBeFalse();

    agAt('2026-10-21 00:20:00');
    $analytics->flush($this->today);

    expect(DailyActiveGuestTotal::query()->value('guests_count'))->toBe(1)
        ->and(agActivity('yesterday')['guests']['has_data'])->toBeFalse()
        ->and(agActivity('today')['guests']['since'])->toBe('2026-10-21')
        ->and(agActivity('today')['guests']['has_data'])->toBeTrue();
});

it('never lowers a persisted count, writes nothing for a lost day and never completes a day early', function (): void {
    $analytics = app(DailyAnalyticsService::class);
    agGuest();
    agPlay();
    agGuest();
    agPlay();
    $analytics->flush($this->today);

    $total = DailyActiveGuestTotal::query()->first();

    expect($total->guests_count)->toBe(2)
        ->and($analytics->guestDayStates([$this->today])['completed'])->toBe([]);

    unset($this->redis->sketches['analytics:daily-active-guests:20261020:all']);
    $this->redis->sketches['analytics:daily-active-guests:20261020:all'] = ['g:one' => true];
    $analytics->flush($this->today);

    expect($total->fresh()->guests_count)->toBe(2);

    $this->redis->sketches = [];
    $this->redis->strings['analytics:guest-capture-since'] = '20261019';
    $analytics->flush($this->today->subDay());

    expect(DailyActiveGuestTotal::query()->where('stat_date', $this->today->subDay())->exists())->toBeFalse();
});

it('counts distinct guests across countries and days, and keeps the day total apart from the country sum', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    $traveller = agGuest();
    agPlay();
    agGuest(ip: '198.51.100.7', binding: $traveller);
    agPlay();

    agAt('2026-10-19 12:00:00');
    agGuest(binding: $traveller);
    agPlay();
    agAt('2026-10-20 12:00:00');

    $week = agActivity('7d')['guests'];

    expect($week['counts'])->toBe(['KZ' => 1, 'UZ' => 1])
        ->and($week['total'])->toBe(1);

    agAt('2026-10-21 00:15:00');
    app(DailyAnalyticsService::class)->flush($this->today);

    expect(DailyActiveGuestTotal::query()->where('stat_date', $this->today)->value('guests_count'))->toBe(1)
        ->and((int) DailyActiveGuestCountryStat::query()->where('stat_date', $this->today)->sum('guests_count'))->toBe(2);
});

it('unions the guests of the countries beyond the top ten', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    $codes = ['AA', 'BB', 'CC', 'DD', 'EE', 'FF', 'GG', 'HH', 'II', 'JJ', 'KK', 'LL'];

    foreach ($codes as $index => $code) {
        $key = 'analytics:daily-active-guests:20261020:'.$code;
        $this->redis->sketches[$key] = ['g:top'.$index => true, 'g:top'.$index.'b' => true];
        $this->redis->sets['analytics:daily-active-guest-countries:20261020'][$code] = true;
    }

    $this->redis->sketches['analytics:daily-active-guests:20261020:KK'] = ['g:shared' => true];
    $this->redis->sketches['analytics:daily-active-guests:20261020:LL'] = ['g:shared' => true];
    $this->redis->sketches['analytics:daily-active-guests:20261020:all'] = ['g:shared' => true];

    $table = agActivity('today', 'guests')['table'];

    expect(count($table['rows']))->toBe(10)
        ->and($table['others']['guests'])->toBe(1);
});

it('reads yesterday live before the flush and from the tables after it', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agAt('2026-10-19 15:00:00');
    agGuest();
    agPlay();
    agAt('2026-10-20 00:05:00');

    $before = agActivity('yesterday')['guests'];

    expect($before['total'])->toBe(1)
        ->and($before['complete'])->toBeFalse()
        ->and($before['as_of'])->not->toBeNull();

    agAt('2026-10-20 00:12:00');
    app(DailyAnalyticsService::class)->flush($this->today->subDay());
    $this->redis->sketches = [];

    $after = agActivity('yesterday')['guests'];

    expect($after['total'])->toBe(1)
        ->and($after['complete'])->toBeTrue()
        ->and($after['as_of'])->toBeNull();
});

it('shows guests when no user day exists and users when no guest day exists', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();

    $activity = agActivity('today');

    expect($activity['has_data'])->toBeFalse()
        ->and($activity['guests']['total'])->toBe(1)
        ->and($activity['table']['rows'])->toBe([['code' => 'UZ', 'users' => 0, 'guests' => 1, 'combined' => 1, 'plays' => 1]]);

    $this->actingAs($this->actor, 'admin');
    Livewire::test(CountryActivityWidget::class)
        ->assertSee('Mehmonlar')
        ->assertSee('≈ 1')
        ->assertDontSee(__('admin.country_activity.no_data'));
});

it('hides the guest columns while the flag is off and no guest day was ever kept, and canonicalises the audience', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertDontSee(__('admin.country_activity.columns.guests'))
        ->call('setAudience', '<script>')
        ->assertSet('audience', 'all');

    DailyActiveGuestTotal::query()->create(['stat_date' => $this->today->subDays(3), 'guests_count' => 4, 'completed_at' => $this->today->subDays(2)]);
    Cache::flush();

    Livewire::test(CountryActivityWidget::class)
        ->assertSee(__('admin.country_activity.guests_paused'))
        ->assertDontSeeHtml('wire:click="setAudience(');
});

it('shows the active guests figure beside DAU only once guests are counted', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    $this->actingAs($this->actor, 'admin');

    Livewire::test(BusinessMetricsWidget::class)->assertDontSee(__('admin.dashboard.business.active_guests'));

    Auth::forgetGuards();
    config(['edugames.analytics.visitor_cookie_enabled' => true]);
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    Cache::flush();
    $this->actingAs($this->actor, 'admin');

    Livewire::test(BusinessMetricsWidget::class)
        ->assertSee(__('admin.dashboard.business.active_guests'))
        ->assertSee('≈ 1');
});

it('keeps the earlier capture date when Redis loses the key and a new play sets it again', function (): void {
    DailyActiveGuestTotal::query()->create(['stat_date' => $this->today->subDays(3), 'guests_count' => 2, 'completed_at' => $this->today->subDays(2)]);
    agGuest();
    agPlay();

    expect($this->redis->strings['analytics:guest-capture-since'])->toBe('20261020')
        ->and(app(DailyAnalyticsService::class)->guestCountrySince()?->toDateString())->toBe('2026-10-18');
});

it('writes nothing for a day whose total sketch is gone', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    unset($this->redis->sketches['analytics:daily-active-guests:20261020:all']);

    app(DailyAnalyticsService::class)->flush($this->today);

    expect(DailyActiveGuestTotal::query()->count())->toBe(0);
});

it('writes nothing for a day whose country set is gone', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    unset($this->redis->sets['analytics:daily-active-guest-countries:20261020']);

    app(DailyAnalyticsService::class)->flush($this->today);

    expect(DailyActiveGuestTotal::query()->count())->toBe(0);
});

it('gives the active guests figure to user viewers only', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    Cache::flush();
    $payments = User::factory()->create();
    $payments->givePermissionTo(config('admin.permissions.admin_access'), config('admin.permissions.payments_view'));
    $this->actingAs($payments->fresh(), 'admin');

    Livewire::test(BusinessMetricsWidget::class)
        ->assertDontSee(__('admin.dashboard.business.active_guests'));

    expect((new BusinessMetricsWidget)->getActiveGuests())->toBeNull();
});

it('shows the audience switch only while guest figures are on screen, and an empty state for an empty audience', function (): void {
    agGuest();
    agPlay();
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertDontSeeHtml('wire:click="setAudience(');

    Auth::forgetGuards();
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    Cache::flush();
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertSeeHtml('wire:click="setAudience(')
        ->call('setAudience', 'users')
        ->assertSee(__('admin.country_activity.empty'));
});

it('words the card and marks every approximate cell by audience', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    $this->actingAs($this->actor, 'admin');

    $all = Livewire::test(CountryActivityWidget::class)
        ->assertSee(__('admin.country_activity.description_with_guests'))
        ->assertSee(__('admin.country_activity.table_captions.combined'))
        ->assertDontSee(__('admin.country_activity.table_caption'))
        ->html();

    expect(substr_count($all, '≈'))->toBeGreaterThanOrEqual(4);

    Livewire::test(CountryActivityWidget::class)
        ->call('setAudience', 'guests')
        ->assertSee(__('admin.country_activity.table_captions.guests'));

    Auth::forgetGuards();
    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    $this->redis->strings = [];
    DailyActiveGuestTotal::query()->delete();
    Cache::flush();
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertDontSee(__('admin.country_activity.description_with_guests'));
});

it('reads the day total from the total sketch when the country set is gone', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    unset($this->redis->sets['analytics:daily-active-guest-countries:20261020']);

    $guests = agActivity('today')['guests'];

    expect($guests['counts'])->toBe([])
        ->and($guests['total'])->toBe(1);
});

it('never lowers a persisted country count', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    agGuest();
    agPlay();
    app(DailyAnalyticsService::class)->flush($this->today);
    $this->redis->sketches['analytics:daily-active-guests:20261020:UZ'] = ['g:one' => true];

    app(DailyAnalyticsService::class)->flush($this->today);

    expect(DailyActiveGuestCountryStat::query()->where('country_code', 'UZ')->value('guests_count'))->toBe(2);
});

it('reads a single complete day from the tables once Redis has lost it, but never a seven-day union', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    $yesterday = $this->today->subDay();
    DailyActiveGuestCountryStat::query()->create(['stat_date' => $yesterday, 'country_code' => 'KZ', 'guests_count' => 3]);
    DailyActiveGuestTotal::query()->create(['stat_date' => $yesterday, 'guests_count' => 3, 'completed_at' => $this->today->setTime(0, 10)]);

    $single = agActivity('yesterday')['guests'];
    $week = agActivity('7d')['guests'];

    expect($single['counts'])->toBe(['KZ' => 3])
        ->and($single['complete'])->toBeTrue()
        ->and($week['counts'])->toBe([])
        ->and($week['unavailable_days'])->toBe(5);
});

it('does not cache a guest read that failed', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    Cache::flush();
    $this->redis->failOn('pipeline');

    $failed = app(AdminDashboardAnalyticsService::class)->countryActivity($this->actor, 'today');

    $this->redis->clearFailures();
    $retried = app(AdminDashboardAnalyticsService::class)->countryActivity($this->actor, 'today');

    expect($failed['guests']['available'])->toBeFalse()
        ->and($retried['guests']['total'])->toBe(1);
});

it('keeps an unknown audience to the allowlist in the service', function (): void {
    expect(agActivity('today', '<script>')['table']['audience'])->toBe('users')
        ->and(app(AdminDashboardAnalyticsService::class)->canonicalCountryAudience('<script>'))->toBe('all')
        ->and(app(AdminDashboardAnalyticsService::class)->canonicalCountryAudience('guests'))->toBe('guests');
});

it('reports no active guests figure while guests are not shown', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => false]);

    expect(app(AdminDashboardAnalyticsService::class)->activeGuestsToday($this->actor))->toBeNull();
});

it('warns once per service instance when the guest write fails', function (): void {
    \Illuminate\Support\Facades\Log::spy();
    $this->redis->failOn('pfAdd', 'analytics:daily-active-guests');
    $analytics = app(DailyAnalyticsService::class);
    agGuest();
    $analytics->tryRecordGamePlay(DailyAnalyticsService::CONTEXT_DEMO, 'tug_of_war', 'demo-slug');
    agGuest();
    $analytics->tryRecordGamePlay(DailyAnalyticsService::CONTEXT_DEMO, 'tug_of_war', 'demo-slug');

    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('analytics.guest_write_failed')->once();
});

it('lists only countries with the selected figure and marks every guest share as approximate', function (): void {
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    agGuest();
    agPlay();
    agGuest(ip: '192.0.2.44');
    agPlay();

    expect(agActivity('today', 'users')['table']['rows'])->toBe([])
        ->and(agActivity('today', 'guests')['table']['rows'])->toBe([['code' => 'UZ', 'users' => 0, 'guests' => 1, 'combined' => 1, 'plays' => 1]]);

    $this->actingAs($this->actor, 'admin');

    $html = Livewire::test(CountryActivityWidget::class)
        ->call('setAudience', 'guests')
        ->assertSeeHtml('data-bucket="unknown"')
        ->html();

    expect(substr_count($html, '≈ 50.0%'))->toBe(2);
});
