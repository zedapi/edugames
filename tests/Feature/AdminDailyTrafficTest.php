<?php

use App\Filament\Widgets\Dashboard\DailyTrafficWidget;
use App\Models\DailyActiveCountryStat;
use App\Models\DailyActiveGuestCountryStat;
use App\Models\DailyActiveGuestTotal;
use App\Models\DailyGameCountryStat;
use App\Models\DailyGameStat;
use App\Models\DailyUserActivityStat;
use App\Models\DailyUserCountryStat;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 12:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->actor = User::factory()->create();
    $this->actor->assignRole(config('admin.roles.superadmin'));

    config([
        'edugames.analytics.visitor_cookie_enabled' => true,
        'edugames.analytics.available_since' => [],
    ]);
    trafficRedis();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function trafficSiteRow(string $date, int $pageViews, int $uniqueVisitors): void
{
    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_PAGE,
        'game_key' => DailyAnalyticsService::GAME_PAGE_VIEW,
        'subject_key' => '',
        'stat_date' => $date,
        'plays_count' => $pageViews,
        'unique_visitors' => $uniqueVisitors,
    ]);
}

function trafficPlayRow(string $date, string $gameKey, int $plays): void
{
    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => $gameKey,
        'subject_key' => '',
        'stat_date' => $date,
        'plays_count' => $plays,
        'unique_visitors' => 0,
    ]);
}

function trafficLoginRow(string $date, int $userId, int $count = 1): void
{
    DailyUserActivityStat::query()->create([
        'stat_date' => $date,
        'actor_key' => 'u:'.$userId,
        'user_id' => $userId,
        'event_key' => DailyAnalyticsService::EVENT_LOGIN_SUCCESS,
        'context_key' => '',
        'total_count' => $count,
    ]);
}

/**
 * @param  array<string, array<string, int>>  $games  hash fields per Ymd
 * @param  array<string, int>  $visitors  sketch count per Ymd
 * @param  array<string, array<string, int>>  $activities  hash fields per Ymd
 * @param  array<string, int>  $guests  live active-guest sketch count per Ymd
 * @param  array<string, array<string, int>>  $guestCountries  live per-country guest counts per Ymd
 * @param  array<string, array<string, int>>  $countryHashes  live country hash fields per Ymd
 */
function trafficRedis(array $games = [], array $visitors = [], array $activities = [], bool $fail = false, array $guests = [], array $guestCountries = [], array $countryHashes = []): void
{
    $day = fn (string $key): string => (string) preg_replace('/^.*:(\d{8})(:.*)?$/', '$1', $key);

    $redis = Mockery::mock();
    Redis::swap($redis);

    if ($fail) {
        $redis->shouldReceive('hGetAll')->andThrow(new RuntimeException('Redis is down'));
        $redis->shouldReceive('pfCount')->andThrow(new RuntimeException('Redis is down'));
        $redis->shouldReceive('pipeline')->andThrow(new RuntimeException('Redis is down'));
        $redis->shouldReceive('get')->andThrow(new RuntimeException('Redis is down'));

        return;
    }

    $redis->shouldReceive('hGetAll')->andReturnUsing(function (string $key) use ($games, $activities, $day): array {
        return str_starts_with($key, 'analytics:daily-game:')
            ? ($games[$day($key)] ?? [])
            : ($activities[$day($key)] ?? []);
    });
    $redis->shouldReceive('pfCount')->andReturnUsing(fn (string $key): int => $visitors[$day($key)] ?? 0);
    $redis->shouldReceive('get')->andReturnUsing(fn (string $key): ?string => null);

    // The guest reader works through one pipeline per read: EXISTS to find the live days, then
    // PFCOUNT per live day, and for the per-country table SMEMBERS of the day's country set
    // followed by one PFCOUNT per country.
    $redis->shouldReceive('pipeline')->andReturnUsing(function (Closure $commands) use ($guests, $guestCountries, $countryHashes, $day): array {
        $replies = [];

        $commands(new class($guests, $guestCountries, $countryHashes, $day, $replies)
        {
            public function __construct(
                private array $guests,
                private array $guestCountries,
                private array $hashes,
                private Closure $day,
                private array &$replies,
            ) {}

            public function __call(string $method, array $arguments): static
            {
                $key = (string) ($arguments[0] ?? '');
                $date = ($this->day)($key);
                $count = $this->guests[$date] ?? 0;
                $codes = $this->guestCountries[$date] ?? [];
                $suffix = str_contains($key, 'daily-active-guests:') ? (string) substr($key, strrpos($key, ':') + 1) : '';

                $this->replies[] = match (strtolower($method)) {
                    'exists' => $count > 0 ? 1 : 0,
                    'smembers' => array_keys($codes),
                    'pfcount' => $suffix === '' || $suffix === 'all' ? $count : (int) ($codes[$suffix] ?? 0),
                    // A hash a client reads answers its fields, and a missing key answers an
                    // empty array — never `true` (`2026-11-01-code-review-02.md` CR-09).
                    'hgetall' => $this->hashes[$date] ?? [],
                    default => true,
                };

                return $this;
            }
        });

        return $replies;
    });
}

function trafficGuestTotal(string $date, int $guests, bool $complete = true): void
{
    DailyActiveGuestTotal::query()->create([
        'stat_date' => $date,
        'guests_count' => $guests,
        'completed_at' => $complete ? Carbon::parse($date)->endOfDay()->addMinutes(10) : null,
    ]);
}

function trafficGuestCaptureBeforeWindow(): void
{
    trafficGuestTotal(now()->toImmutable()->startOfDay()->subDays(40)->toDateString(), 1);
}

function trafficActiveUser(string $date, ?User $user = null, string $event = DailyAnalyticsService::EVENT_GAMEPLAY_START): User
{
    $user ??= User::factory()->create();

    DailyUserActivityStat::query()->create([
        'stat_date' => $date,
        'actor_key' => 'u:'.$user->getKey(),
        'user_id' => $user->getKey(),
        'event_key' => $event,
        'context_key' => '',
        'total_count' => 1,
    ]);

    return $user;
}

function trafficTable(): array
{
    return app(AdminDashboardAnalyticsService::class)->dailyTraffic(test()->actor);
}

function trafficRow(string $date): array
{
    return collect(trafficTable()['rows'])->firstWhere('date', $date);
}

it('compares each day with the same weekday a week earlier, as a signed number and a share', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $day = $today->subDay();
    $weekAgo = $day->subDays(7);
    trafficGuestCaptureBeforeWindow();

    trafficSiteRow($day->toDateString(), 300, 900);
    trafficPlayRow($day->toDateString(), 'flags', 18);
    trafficActiveUser($day->toDateString());
    trafficActiveUser($day->toDateString());
    trafficGuestTotal($day->toDateString(), 10);

    trafficSiteRow($weekAgo->toDateString(), 200, 700);
    trafficPlayRow($weekAgo->toDateString(), 'flags', 10);
    trafficActiveUser($weekAgo->toDateString());
    trafficGuestTotal($weekAgo->toDateString(), 7);

    $rows = collect(trafficTable()['rows']);

    expect($rows)->toHaveCount(AdminDashboardAnalyticsService::TRAFFIC_DAYS)
        ->and($rows->first()['date'])->toBe($today->toDateString())
        ->and($rows->first()['is_today'])->toBeTrue()
        ->and($rows->last()['date'])->toBe($today->subDays(13)->toDateString());

    $metrics = $rows->firstWhere('date', $day->toDateString())['metrics'];

    expect($metrics['unique_visitors']['value'])->toBe(12)
        ->and($metrics['unique_visitors']['previous'])->toBe(8)
        ->and($metrics['unique_visitors']['delta'])->toBe(4.0)
        ->and($metrics['unique_visitors']['delta_percent'])->toBe(50.0)
        ->and($metrics['plays']['value'])->toBe(18)
        ->and($metrics['plays']['value'])->toBe(18)
        ->and($metrics['plays']['delta'])->toBe(8.0)
        ->and($metrics['page_views']['value'])->toBe(300)
        ->and($metrics['page_views']['delta'])->toBe(100.0)
        ->and($metrics['depth']['value'])->toBe(1.5)
        ->and($metrics['depth']['previous'])->toBe(1.25)
        ->and($metrics['depth']['delta'])->toBe(0.25);
});

it('never counts a page view as a play', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();

    trafficSiteRow($day, 500, 20);
    trafficPlayRow($day, 'flags', 7);

    $metrics = trafficRow($day)['metrics'];

    expect($metrics['plays']['value'])->toBe(7)
        ->and($metrics['page_views']['value'])->toBe(500);
});

it('reports an unknown depth and an unknown share rather than a zero', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();

    trafficPlayRow($day, 'flags', 9);

    $metrics = trafficRow($day)['metrics'];

    expect($metrics['depth']['value'])->toBeNull()
        ->and($metrics['depth']['delta'])->toBeNull()
        ->and($metrics['plays']['value'])->toBe(9)
        ->and($metrics['plays']['delta'])->toBe(9.0)
        ->and($metrics['plays']['delta_percent'])->toBeNull();
});

it('counts registrations and distinct signed-in accounts per day', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay();

    User::factory()->count(2)->create(['created_at' => $day->addHours(3)]);
    $first = User::factory()->create(['created_at' => $day->subDays(30)]);
    $second = User::factory()->create(['created_at' => $day->subDays(30)]);

    trafficLoginRow($day->toDateString(), (int) $first->getKey(), 5);
    trafficLoginRow($day->toDateString(), (int) $second->getKey());

    $metrics = trafficRow($day->toDateString())['metrics'];

    expect($metrics['registrations']['value'])->toBe(2)
        ->and($metrics['unique_logins']['value'])->toBe(2);
});

it('publishes per-day rates over complete days only and withholds totals for daily-distinct columns', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();
    trafficGuestCaptureBeforeWindow();

    trafficSiteRow($day, 130, 900);
    trafficPlayRow($day, 'flags', 65);
    trafficActiveUser($day);
    trafficActiveUser($day);
    trafficGuestTotal($day, 8);
    trafficRedis(games: [now()->format('Ymd') => ['free_game|flags||0' => 1000]]);

    $totals = trafficTable()['totals'];

    expect($totals['page_views']['total'])->toBe(130)
        ->and($totals['page_views']['per_day'])->toBe(10.0)
        ->and($totals['plays']['total'])->toBe(65)
        ->and($totals['plays']['per_day'])->toBe(5.0)
        ->and($totals['unique_visitors']['total'])->toBeNull()
        ->and($totals['unique_logins']['total'])->toBeNull()
        ->and($totals['depth']['total'])->toBeNull()
        ->and($totals['depth']['per_day'])->toBe(6.5);
});

it('fills today from Redis, marks it in progress and leaves it out of every comparison', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $user = User::factory()->create();

    trafficSiteRow($today->subDays(7)->toDateString(), 50, 5);
    trafficGuestTotal($today->subDays(7)->toDateString(), 2);
    trafficRedis(
        games: [$today->format('Ymd') => ['free_game|flags||0' => 40, 'content_set|tug_of_war||12' => 2, 'page|page_view||0' => 90]],
        visitors: [$today->format('Ymd') => 11],
        activities: [$today->format('Ymd') => [
            'u:'.$user->getKey().'|'.$user->getKey().'|login_success|' => 3,
            'u:'.$user->getKey().'|'.$user->getKey().'|gameplay_start|' => 1,
            'guest|0|login_success|' => 4,
        ]],
        guests: [$today->format('Ymd') => 10],
    );

    $row = trafficRow($today->toDateString());

    expect($row['complete'])->toBeFalse()
        ->and($row['available'])->toBeTrue()
        ->and($row['as_of'])->not->toBeNull()
        ->and($row['metrics']['plays']['value'])->toBe(42)
        ->and($row['metrics']['page_views']['value'])->toBe(90)
        ->and($row['metrics']['unique_visitors']['value'])->toBe(11)
        ->and($row['metrics']['unique_logins']['value'])->toBe(1)
        ->and($row['metrics']['depth']['value'])->toBe(3.82)
        ->and($row['metrics']['unique_visitors']['delta'])->toBeNull()
        ->and($row['metrics']['plays']['delta_percent'])->toBeNull();
});

it('reconciles a persisted day with Redis by the larger value, never the sum', function (int $persisted, int $live, int $expected): void {
    $today = now()->toImmutable()->startOfDay();

    trafficPlayRow($today->toDateString(), 'flags', $persisted);
    trafficRedis(games: [$today->format('Ymd') => ['free_game|flags||0' => $live]]);

    expect(trafficRow($today->toDateString())['metrics']['plays']['value'])->toBe($expected);
})->with([
    'redis ahead' => [8, 10, 10],
    'database ahead' => [10, 8, 10],
]);

it('never reads yesterday counters into today', function (): void {
    $today = now()->toImmutable()->startOfDay();

    trafficRedis(games: [$today->subDay()->format('Ymd') => ['free_game|flags||0' => 77]]);

    expect(trafficRow($today->toDateString())['metrics']['plays']['value'])->toBe(0)
        ->and(trafficRow($today->subDay()->toDateString())['metrics']['plays']['value'])->toBe(77)
        ->and(trafficRow($today->subDay()->toDateString())['complete'])->toBeFalse();
});

it('keeps an empty flushed day complete', function (): void {
    $yesterday = now()->toImmutable()->startOfDay()->subDay()->toDateString();

    $row = trafficRow($yesterday);

    expect($row['complete'])->toBeTrue()
        ->and($row['metrics']['plays']['value'])->toBe(0);
});

it('shows an unreadable Redis as unknown, never as zero', function (): void {
    $today = now()->toImmutable()->startOfDay();

    User::factory()->create(['created_at' => $today->addHour()]);
    trafficRedis(fail: true);

    $row = trafficRow($today->toDateString());

    expect($row['available'])->toBeFalse()
        ->and($row['complete'])->toBeFalse()
        ->and($row['metrics']['plays']['value'])->toBeNull()
        ->and($row['metrics']['unique_visitors']['value'])->toBeNull()
        ->and($row['metrics']['unique_logins']['value'])->toBeNull()
        ->and($row['metrics']['registrations']['value'])->toBe(1);
});

it('shows days before a metric started collecting as unknown and later zeros as zero', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $since = $today->subDays(3)->toDateString();

    config(['edugames.analytics.available_since' => ['page_views' => $since]]);
    trafficSiteRow($today->subDays(4)->toDateString(), 10, 6);
    trafficGuestTotal($since, 4);
    trafficGuestTotal($today->subDays(2)->toDateString(), 0);

    $before = trafficRow($today->subDays(4)->toDateString())['metrics'];
    $after = trafficRow($today->subDays(2)->toDateString())['metrics'];

    expect($before['page_views']['value'])->toBeNull()
        ->and($before['unique_visitors']['value'])->toBeNull()
        ->and($before['depth']['value'])->toBeNull()
        ->and($after['unique_visitors']['value'])->toBe(0)
        ->and($after['page_views']['value'])->toBe(0);
});

it('counts active players as the signed-in users plus the guests who played', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();
    trafficGuestCaptureBeforeWindow();

    trafficSiteRow($day, 500, 900);
    trafficPlayRow($day, 'flags', 40);
    trafficActiveUser($day);
    trafficActiveUser($day);
    trafficActiveUser($day);
    trafficGuestTotal($day, 5);

    $metrics = trafficRow($day)['metrics'];

    expect($metrics['unique_visitors']['value'])->toBe(8)
        ->and($metrics['depth']['value'])->toBe(5.0);
});

it('counts a user once a day however many events that user has', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();
    trafficGuestCaptureBeforeWindow();

    $repeat = trafficActiveUser($day);
    trafficActiveUser($day, $repeat, DailyAnalyticsService::EVENT_PRICING_VIEWED);
    trafficGuestTotal($day, 1);

    expect(trafficRow($day)['metrics']['unique_visitors']['value'])->toBe(2);
});

it('leaves active players unknown before guest counting started', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $capture = $today->subDays(3);

    trafficActiveUser($capture->subDays(2)->toDateString());
    trafficGuestTotal($capture->toDateString(), 6);
    trafficActiveUser($capture->addDay()->toDateString());
    trafficGuestTotal($capture->addDay()->toDateString(), 3);

    expect(trafficRow($capture->subDays(2)->toDateString())['metrics']['unique_visitors']['value'])->toBeNull()
        ->and(trafficRow($capture->subDays(2)->toDateString())['metrics']['depth']['value'])->toBeNull()
        ->and(trafficRow($capture->addDay()->toDateString())['metrics']['unique_visitors']['value'])->toBe(4);
});

it('shows active players as unknown throughout while guest counting never ran', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();

    trafficActiveUser($day);
    trafficPlayRow($day, 'flags', 9);

    $metrics = trafficRow($day)['metrics'];

    expect($metrics['unique_visitors']['value'])->toBeNull()
        ->and($metrics['depth']['value'])->toBeNull()
        ->and($metrics['plays']['value'])->toBe(9);
});

it('marks the switch-on day partial, so it carries no change and no per-day share', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $capture = $today->subDays(8);

    trafficGuestTotal($capture->toDateString(), 4);
    trafficActiveUser($capture->toDateString());
    trafficSiteRow($capture->toDateString(), 120, 900);
    trafficPlayRow($capture->toDateString(), 'flags', 20);

    $weekLater = $capture->addDays(7);
    trafficGuestTotal($weekLater->toDateString(), 6);
    trafficActiveUser($weekLater->toDateString());
    trafficSiteRow($weekLater->toDateString(), 200, 900);
    trafficPlayRow($weekLater->toDateString(), 'flags', 30);

    $table = trafficTable();
    $captureRow = collect($table['rows'])->firstWhere('date', $capture->toDateString());
    $laterRow = collect($table['rows'])->firstWhere('date', $weekLater->toDateString());

    expect($captureRow['partial'])->toBe(['unique_visitors', 'depth', 'page_views'])
        ->and($captureRow['metrics']['unique_visitors']['value'])->toBe(5)
        ->and($captureRow['metrics']['unique_visitors']['delta'])->toBeNull()
        ->and($captureRow['metrics']['depth']['value'])->toBeNull()
        ->and($captureRow['metrics']['plays']['value'])->toBe(20)
        ->and($laterRow['metrics']['unique_visitors']['delta'])->toBeNull()
        ->and($laterRow['metrics']['plays']['delta'])->toBe(10.0)
        ->and($table['totals']['page_views']['total'])->toBe(200);
});

it('leaves active players unknown on a past day with neither a finished count nor a live sketch', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $day = $today->subDays(3)->toDateString();

    trafficGuestTotal($today->subDays(5)->toDateString(), 2);
    trafficActiveUser($day);
    trafficPlayRow($day, 'flags', 12);

    $metrics = trafficRow($day)['metrics'];

    expect($metrics['unique_visitors']['value'])->toBeNull()
        ->and($metrics['plays']['value'])->toBe(12);
});

it('reports active players as unknown and names the pause once counting is switched off', function (): void {
    $today = now()->toImmutable()->startOfDay();

    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    trafficGuestTotal($today->subDays(4)->toDateString(), 3);
    $liveUser = trafficActiveUser($today->subDays(4)->toDateString());
    trafficRedis(activities: [$today->format('Ymd') => ['u:'.$liveUser->getKey().'|'.$liveUser->getKey().'|gameplay_start|' => 1]]);

    $table = trafficTable();
    $past = collect($table['rows'])->firstWhere('date', $today->subDays(4)->toDateString());
    $live = collect($table['rows'])->firstWhere('date', $today->toDateString());

    expect($past['metrics']['unique_visitors']['value'])->toBe(4)
        ->and($live['metrics']['unique_visitors']['value'])->toBeNull()
        ->and($live['guests_paused'])->toBeTrue();
});

it('drops the page-view column while its counter is switched off', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => false]);

    $table = trafficTable();

    expect($table['metrics'])->not->toContain('page_views')
        ->and($table['totals'])->not->toHaveKey('page_views')
        ->and($table['rows'][0]['metrics'])->not->toHaveKey('page_views');
});

it('rereads Redis for today after the live window', function (): void {
    $today = now()->toImmutable()->startOfDay();

    trafficRedis(games: [$today->format('Ymd') => ['free_game|flags||0' => 5]]);
    expect(trafficRow($today->toDateString())['metrics']['plays']['value'])->toBe(5);

    trafficRedis(games: [$today->format('Ymd') => ['free_game|flags||0' => 9]]);
    expect(trafficRow($today->toDateString())['metrics']['plays']['value'])->toBe(5);

    $this->travel(AdminDashboardAnalyticsService::LIVE_CACHE_TTL_SECONDS + 1)->seconds();
    expect(trafficRow($today->toDateString())['metrics']['plays']['value'])->toBe(9);
});

function engagementActivity(User $user, string $date): void
{
    DailyUserActivityStat::query()->create([
        'stat_date' => $date,
        'actor_key' => 'u:'.$user->getKey(),
        'user_id' => $user->getKey(),
        'event_key' => DailyAnalyticsService::EVENT_GAMEPLAY_START,
        'context_key' => '',
        'total_count' => 1,
    ]);
}

it('counts today from Redis in DAU and MAU without counting anyone twice', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $returning = User::factory()->create();
    $newcomer = User::factory()->create();
    $earlier = User::factory()->create();

    engagementActivity($returning, $today->subDays(3)->toDateString());
    engagementActivity($earlier, $today->subDays(10)->toDateString());

    $field = fn (User $user): string => 'u:'.$user->getKey().'|'.$user->getKey().'|gameplay_start|';
    trafficRedis(activities: [$today->format('Ymd') => [
        $field($returning) => 2,
        $field($newcomer) => 1,
        'u:999999|999999|gameplay_start|' => 1,
    ]]);

    $engagement = app(AdminDashboardAnalyticsService::class)->engagement($this->actor);

    expect($engagement['dau'])->toBe(2)
        ->and($engagement['mau'])->toBe(3)
        ->and($engagement['stickiness'])->toBe(66.7)
        ->and($engagement['includes_today'])->toBeTrue();
});

it('shows DAU as unknown when Redis is unreadable and nothing is persisted for today', function (): void {
    $today = now()->toImmutable()->startOfDay();

    engagementActivity(User::factory()->create(), $today->subDays(2)->toDateString());
    trafficRedis(fail: true);

    $engagement = app(AdminDashboardAnalyticsService::class)->engagement($this->actor);

    expect($engagement['dau'])->toBeNull()
        ->and($engagement['stickiness'])->toBeNull()
        ->and($engagement['mau'])->toBe(1)
        ->and($engagement['includes_today'])->toBeFalse();
});

it('leaves an unflushed yesterday out of the per-day row', function (): void {
    $today = now()->toImmutable()->startOfDay();

    trafficPlayRow($today->subDays(2)->toDateString(), 'flags', 26);
    trafficRedis(games: [$today->subDay()->format('Ymd') => ['free_game|flags||0' => 1000]]);

    $table = trafficTable();

    expect(collect($table['rows'])->firstWhere('date', $today->subDay()->toDateString())['complete'])->toBeFalse()
        ->and($table['totals']['plays']['total'])->toBe(26)
        ->and($table['totals']['plays']['per_day'])->toBe(round(26 / 12, 2));
});

it('renders the in-progress marker, the hint and the page-view column state', function (): void {
    $this->actingAs($this->actor, 'admin');
    $today = now()->toImmutable()->startOfDay();
    trafficRedis(games: [$today->format('Ymd') => ['free_game|flags||0' => 4]]);

    trafficRedis(games: [
        $today->format('Ymd') => ['free_game|flags||0' => 4],
        $today->subDay()->format('Ymd') => ['free_game|flags||0' => 2],
    ]);

    Livewire::test(DailyTrafficWidget::class)
        ->assertSee(__('admin.dashboard.traffic.in_progress', ['time' => now()->format('H:i')]))
        ->assertSee(__('admin.dashboard.traffic.not_finalized', ['time' => now()->format('H:i')]))
        ->assertSeeHtml('admin-dash-table__status')
        ->assertDontSeeHtml('class="sr-only"')
        ->assertSee(__('admin.dashboard.traffic.unique_visitors_hint'))
        ->assertSee(__('admin.dashboard.traffic.columns.page_views'));

    config(['edugames.analytics.visitor_cookie_enabled' => false]);

    Livewire::test(DailyTrafficWidget::class)
        ->assertDontSee(__('admin.dashboard.traffic.columns.page_views'));
});

it('renders an unreadable Redis as temporarily unavailable', function (): void {
    $this->actingAs($this->actor, 'admin');
    trafficRedis(fail: true);

    Livewire::test(DailyTrafficWidget::class)
        ->assertSee(__('admin.dashboard.traffic.unavailable'));
});

it('names the scrolling traffic table and its keyboard region by the caption above it', function (): void {
    $this->actingAs($this->actor, 'admin');
    trafficRedis(games: [now()->toImmutable()->startOfDay()->format('Ymd') => ['free_game|flags||0' => 4]]);

    Livewire::test(DailyTrafficWidget::class)
        ->assertSeeHtml('<p id="dash-traffic-caption" class="admin-dash-table__caption" aria-live="polite" aria-atomic="true">')
        ->assertSeeHtml('<table class="admin-dash-table admin-dash-table--traffic" aria-labelledby="dash-traffic-caption">')
        ->assertDontSeeHtml('<caption');

    $html = Livewire::test(DailyTrafficWidget::class)->html();
    $start = (int) strrpos(substr($html, 0, (int) strpos($html, 'class="admin-dash-table-scroll"')), '<div');
    $openingTag = substr($html, $start, (int) strpos($html, '>', $start) - $start + 1);

    // One assertion over the region's own opening tag: an attribute moved to any other element
    // leaves this tag short of it.
    expect($openingTag)->toContain('role="region"')
        ->and($openingTag)->toContain('tabindex="0"')
        ->and($openingTag)->toContain('aria-labelledby="dash-traffic-caption"')
        ->and($openingTag)->toContain('wire:loading.attr="aria-busy"');
});

function trafficCountryPlayRow(string $date, string $country, int $plays, string $context = DailyAnalyticsService::CONTEXT_FREE_GAME, string $gameKey = 'flags'): void
{
    DailyGameCountryStat::query()->create([
        'stat_date' => $date,
        'game_context' => $context,
        'game_key' => $gameKey,
        'country_code' => $country,
        'plays_count' => $plays,
        'unique_visitors' => 0,
    ]);
}

function trafficCountryUsers(string $date, string $country, int $users, bool $complete = true): void
{
    DailyActiveCountryStat::query()->create([
        'stat_date' => $date,
        'country_code' => $country,
        'users_count' => $users,
        'completed_at' => $complete ? Carbon::parse($date)->endOfDay()->addMinutes(10) : null,
    ]);
}

function trafficCountryGuests(string $date, string $country, int $guests): void
{
    DailyActiveGuestCountryStat::query()->create([
        'stat_date' => $date,
        'country_code' => $country,
        'guests_count' => $guests,
    ]);
}

function trafficUserCountry(string $date, User $user, string $country, int $events = 1): void
{
    DailyUserCountryStat::query()->create([
        'stat_date' => $date,
        'user_id' => $user->getKey(),
        'country_code' => $country,
        'events_count' => $events,
    ]);
}

function trafficCountryTable(string $country): array
{
    return app(AdminDashboardAnalyticsService::class)->dailyTraffic(test()->actor, $country);
}

it('shows every column of one country when that country is selected', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $day = $today->subDay()->toDateString();
    trafficGuestCaptureBeforeWindow();

    trafficCountryPlayRow($day, 'UZ', 40);
    trafficCountryPlayRow($day, 'KZ', 7);
    trafficCountryPlayRow($day, 'UZ', 120, DailyAnalyticsService::CONTEXT_PAGE, DailyAnalyticsService::GAME_PAGE_VIEW);
    trafficCountryUsers($day, '', 0);
    trafficCountryUsers($day, 'UZ', 3);
    trafficCountryUsers($day, 'KZ', 1);
    trafficGuestTotal($day, 9);
    trafficCountryGuests($day, 'UZ', 5);
    trafficCountryGuests($day, 'KZ', 4);

    $uz = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $day)['metrics'];
    $kz = collect(trafficCountryTable('KZ')['rows'])->firstWhere('date', $day)['metrics'];

    expect($uz['plays']['value'])->toBe(40)
        ->and($uz['page_views']['value'])->toBe(120)
        ->and($uz['unique_visitors']['value'])->toBe(8)
        ->and($uz['depth']['value'])->toBe(5.0)
        ->and($kz['plays']['value'])->toBe(7)
        ->and($kz['unique_visitors']['value'])->toBe(5);
});

it('counts a registration and a login in the country of that user activity that day', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $day = $today->subDay();
    $date = $day->toDateString();
    trafficGuestCaptureBeforeWindow();

    $registered = User::factory()->create(['created_at' => $day->addHours(2)]);
    $older = User::factory()->create(['created_at' => $day->subDays(40)]);

    trafficActiveUser($date, $registered);
    trafficUserCountry($date, $registered, 'UZ', 3);
    trafficUserCountry($date, $older, 'KZ', 2);
    trafficLoginRow($date, (int) $older->getKey());
    trafficGuestTotal($date, 0);
    trafficCountryPlayRow($date, 'UZ', 1);
    trafficCountryPlayRow($date, 'KZ', 1);

    $uz = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $date)['metrics'];
    $kz = collect(trafficCountryTable('KZ')['rows'])->firstWhere('date', $date)['metrics'];

    expect($uz['registrations']['value'])->toBe(1)
        ->and($uz['unique_logins']['value'])->toBe(0)
        ->and($kz['registrations']['value'])->toBe(0)
        ->and($kz['unique_logins']['value'])->toBe(1);
});

it('counts a user active in two countries on one day in the country of most events', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $day = $today->subDay();
    $date = $day->toDateString();
    trafficGuestCaptureBeforeWindow();

    $user = trafficActiveUser($date);
    trafficUserCountry($date, $user, 'UZ', 4);
    trafficUserCountry($date, $user, 'KZ', 1);
    trafficLoginRow($date, (int) $user->getKey());
    trafficGuestTotal($date, 0);
    trafficCountryPlayRow($date, 'UZ', 1);
    trafficCountryPlayRow($date, 'KZ', 1);

    $uz = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $date)['metrics'];
    $kz = collect(trafficCountryTable('KZ')['rows'])->firstWhere('date', $date)['metrics'];

    expect($uz['unique_visitors']['value'])->toBe(1)
        ->and($uz['unique_logins']['value'])->toBe(1)
        ->and($kz['unique_visitors']['value'])->toBe(0)
        ->and($kz['unique_logins']['value'])->toBe(0);
});

it('offers only countries with data in the window, most plays first', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $inside = $today->subDays(2)->toDateString();
    $outside = $today->subDays(20)->toDateString();

    trafficCountryPlayRow($inside, 'KZ', 5);
    trafficCountryPlayRow($inside, 'UZ', 50);
    trafficCountryPlayRow($outside, 'DE', 80);

    expect(app(AdminDashboardAnalyticsService::class)->trafficCountries($this->actor))->toBe(['UZ', 'KZ']);
});

it('falls back to all countries for a code that is not on offer or not a code at all', function (string $given): void {
    trafficCountryPlayRow(now()->toImmutable()->startOfDay()->subDay()->toDateString(), 'UZ', 10);

    $service = app(AdminDashboardAnalyticsService::class);

    expect($service->canonicalTrafficCountry($given, $this->actor))->toBe('all');
})->with([
    'unknown code' => ['XX'],
    'a code with a trailing character' => ['uz-'],
    'injection' => ["UZ' OR 1"],
    'empty' => [''],
    'the word all' => ['all'],
]);

it('accepts an offered code in any case and keys the cache by the canonical one', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();
    trafficCountryPlayRow($day, 'UZ', 10);

    $service = app(AdminDashboardAnalyticsService::class);

    expect($service->canonicalTrafficCountry('uz', $this->actor))->toBe('UZ')
        ->and(collect($service->dailyTraffic($this->actor, 'uz')['rows'])->firstWhere('date', $day)['metrics']['plays']['value'])->toBe(10);
});

it('keeps the all-countries table unchanged while a country is on offer', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();
    trafficGuestCaptureBeforeWindow();

    trafficPlayRow($day, 'flags', 30);
    trafficCountryPlayRow($day, 'UZ', 30);
    trafficActiveUser($day);
    trafficGuestTotal($day, 4);

    $all = trafficRow($day)['metrics'];

    expect($all['plays']['value'])->toBe(30)
        ->and($all['unique_visitors']['value'])->toBe(5);
});

it('refuses a country change from an actor without the dashboard permission', function (): void {
    $stranger = User::factory()->create();
    $this->actingAs($stranger);

    expect(fn () => app(DailyTrafficWidget::class)->setCountry('UZ'))
        ->toThrow(HttpException::class);
});

it('canonicalises a country a client writes straight onto the property', function (): void {
    trafficCountryPlayRow(now()->toImmutable()->startOfDay()->subDay()->toDateString(), 'UZ', 10);

    Livewire::actingAs($this->actor)
        ->test(DailyTrafficWidget::class)
        ->set('country', "UZ' OR 1")
        ->call('getTraffic')
        ->assertSet('country', 'all');
});

it('names the selected country in the table caption and renders the selector', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();
    trafficCountryPlayRow($day, 'UZ', 10);

    Livewire::actingAs($this->actor)
        ->test(DailyTrafficWidget::class)
        ->assertSee(__('admin.dashboard.traffic.country_label'))
        ->assertSee(__('admin.dashboard.traffic.all_countries'))
        ->call('setCountry', 'UZ')
        ->assertSee(app(DailyTrafficWidget::class)->countryLabel('UZ'))
        ->assertSee(__('admin.dashboard.traffic.country_caption'));
});

it('leaves a day before guest counting unknown even while a live sketch answers for it', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $before = $today->subDays(5);
    $capture = $today->subDays(3);

    trafficActiveUser($before->toDateString());
    trafficGuestTotal($capture->toDateString(), 6);
    trafficRedis(guests: [$before->format('Ymd') => 5]);

    expect(trafficRow($before->toDateString())['metrics']['unique_visitors']['value'])->toBeNull();
});

it('reports a live day as unknown while guest counting is switched off', function (): void {
    $today = now()->toImmutable()->startOfDay();

    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    trafficGuestTotal($today->subDays(4)->toDateString(), 3);
    $user = trafficActiveUser($today->subDays(4)->toDateString());
    trafficRedis(
        activities: [$today->format('Ymd') => ['u:'.$user->getKey().'|'.$user->getKey().'|gameplay_start|' => 1]],
        guests: [$today->format('Ymd') => 7],
    );

    expect(trafficRow($today->toDateString())['metrics']['unique_visitors']['value'])->toBeNull();
});

it('combines a persisted country day with its live hash by the larger value, never the sum', function (): void {
    $today = now()->toImmutable()->startOfDay();
    trafficGuestCaptureBeforeWindow();

    trafficCountryPlayRow($today->toDateString(), 'UZ', 7);
    trafficRedis(games: [], visitors: [], activities: [], fail: false, guests: []);
    app(\App\Services\Analytics\DailyAnalyticsService::class);

    $live = Mockery::mock();
    Redis::swap($live);
    $live->shouldReceive('hGetAll')->andReturn([]);
    $live->shouldReceive('pfCount')->andReturn(0);
    $live->shouldReceive('get')->andReturn(null);
    $live->shouldReceive('pipeline')->andReturnUsing(function (Closure $commands): array {
        $replies = [];

        $commands(new class($replies)
        {
            public function __construct(private array &$replies) {}

            public function __call(string $method, array $arguments): static
            {
                $key = (string) ($arguments[0] ?? '');

                $this->replies[] = match (strtolower($method)) {
                    'hgetall' => ['free_game|flags|UZ' => 9],
                    'exists' => 0,
                    'pfcount' => 0,
                    'smembers' => [],
                    default => true,
                };

                return $this;
            }
        });

        return $replies;
    });

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $today->toDateString());

    expect($row['metrics']['plays']['value'])->toBe(9);
});

it('never reads the site-wide live totals into a country table', function (): void {
    $today = now()->toImmutable()->startOfDay();
    trafficGuestCaptureBeforeWindow();

    trafficCountryPlayRow($today->subDay()->toDateString(), 'UZ', 10);
    trafficCountryPlayRow($today->toDateString(), 'UZ', 4);
    trafficRedis(
        games: [$today->format('Ymd') => ['free_game|flags||0' => 500, 'page|page_view||0' => 900]],
        visitors: [$today->format('Ymd') => 400],
    );

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $today->toDateString());

    expect($row['metrics']['plays']['value'])->toBe(4)
        ->and($row['metrics']['page_views']['value'])->toBe(0);
});

it('counts today active users in a country table, not only its guests', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $date = $today->toDateString();
    trafficGuestCaptureBeforeWindow();

    $user = User::factory()->create();
    trafficCountryPlayRow($date, 'UZ', 12);
    trafficUserCountry($date, $user, 'UZ', 3);
    trafficRedis(
        activities: [$today->format('Ymd') => ['u:'.$user->getKey().'|'.$user->getKey().'|gameplay_start|' => 1]],
        guests: [$today->format('Ymd') => 4],
        guestCountries: [$today->format('Ymd') => ['UZ' => 4]],
    );

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $date)['metrics'];

    expect($row['unique_visitors']['value'])->toBe(5)
        ->and($row['depth']['value'])->toBe(2.4);
});

it('leaves a country day unknown while neither a row nor the hash can answer it', function (): void {
    $today = now()->toImmutable()->startOfDay();
    trafficGuestCaptureBeforeWindow();

    trafficCountryPlayRow($today->subDay()->toDateString(), 'UZ', 10);
    trafficRedis(fail: true);

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $today->toDateString())['metrics'];

    expect($row['plays']['value'])->toBeNull()
        ->and($row['page_views']['value'])->toBeNull();
});

it('leaves the guests of a live day unknown while its country set cannot be read', function (): void {
    $today = now()->toImmutable()->startOfDay();
    trafficGuestCaptureBeforeWindow();

    $redis = Mockery::mock();
    Redis::swap($redis);
    $redis->shouldReceive('hGetAll')->andReturn([]);
    $redis->shouldReceive('pfCount')->andReturn(0);
    $redis->shouldReceive('get')->andReturn(null);
    $redis->shouldReceive('pipeline')->andReturnUsing(function (Closure $commands): array {
        $replies = [];

        $commands(new class($replies)
        {
            public function __construct(private array &$replies) {}

            public function __call(string $method, array $arguments): static
            {
                // The day is live, but its country set answers a reply shape no client returns.
                $this->replies[] = match (strtolower($method)) {
                    'exists' => 1,
                    'smembers' => 'not-an-array',
                    'pfcount' => 6,
                    default => true,
                };

                return $this;
            }
        });

        return $replies;
    });

    trafficCountryPlayRow($today->toDateString(), 'UZ', 8);

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $today->toDateString())['metrics'];

    expect($row['unique_visitors']['value'])->toBeNull();
});

it('offers the countries ordered by plays alone, never by page views', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();

    trafficCountryPlayRow($day, 'KZ', 30);
    trafficCountryPlayRow($day, 'UZ', 5);
    trafficCountryPlayRow($day, 'UZ', 900, DailyAnalyticsService::CONTEXT_PAGE, DailyAnalyticsService::GAME_PAGE_VIEW);

    expect(app(AdminDashboardAnalyticsService::class)->trafficCountries($this->actor))->toBe(['KZ', 'UZ']);
});

it('keeps the per-day average of plays per player out of the switch-on day', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $capture = $today->subDays(6);

    trafficGuestTotal($capture->toDateString(), 4);
    trafficActiveUser($capture->toDateString());
    trafficPlayRow($capture->toDateString(), 'flags', 100);

    $later = $capture->addDay();
    trafficGuestTotal($later->toDateString(), 1);
    trafficActiveUser($later->toDateString());
    trafficPlayRow($later->toDateString(), 'flags', 4);

    expect(trafficTable()['totals']['depth']['per_day'])->toBe(2.0);
});

it('resolves the users of a day whose country rows carry no completion marker', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $day = $today->subDays(2);
    $date = $day->toDateString();
    trafficGuestCaptureBeforeWindow();

    // A per-country row without the '' marker the fold writes: stale, so it must not be read.
    trafficCountryUsers($date, 'UZ', 99, complete: false);
    trafficCountryPlayRow($date, 'UZ', 6);
    $user = trafficActiveUser($date);
    trafficUserCountry($date, $user, 'UZ', 2);
    trafficGuestTotal($date, 1);
    trafficCountryGuests($date, 'UZ', 1);

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $date)['metrics'];

    // One active user resolved live, plus the day's one guest — never the stale row's 99.
    expect($row['unique_visitors']['value'])->toBe(2)
        ->and($row['unique_visitors']['value'])->not->toBe(100);
});

it('never offers the unresolved country as a choice', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();

    trafficCountryPlayRow($day, '', 40);
    trafficCountryPlayRow($day, 'UZ', 5);

    expect(app(AdminDashboardAnalyticsService::class)->trafficCountries($this->actor))->toBe(['UZ']);
});

it('keeps a folded day on its persisted countries, never on the live hash', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $day = $today->subDays(2);
    $date = $day->toDateString();
    trafficGuestCaptureBeforeWindow();

    $user = trafficActiveUser($date);
    trafficUserCountry($date, $user, 'UZ', 3);
    trafficCountryUsers($date, '', 0);
    trafficCountryUsers($date, 'UZ', 1);
    trafficCountryPlayRow($date, 'UZ', 4);
    trafficCountryPlayRow($date, 'KZ', 4);
    trafficGuestTotal($date, 0);
    trafficLoginRow($date, (int) $user->getKey());

    // The live hash of this folded day claims another country with more events. A folded day
    // must not read it, or a finished day would keep moving.
    $redis = Mockery::mock();
    Redis::swap($redis);
    $redis->shouldReceive('hGetAll')->andReturnUsing(fn (string $key): array => str_contains($key, 'user-country')
        ? [$user->getKey().'|KZ' => 50]
        : []);
    $redis->shouldReceive('pfCount')->andReturn(0);
    $redis->shouldReceive('get')->andReturn(null);
    $redis->shouldReceive('pipeline')->andReturn([]);

    $uz = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $date)['metrics'];
    $kz = collect(trafficCountryTable('KZ')['rows'])->firstWhere('date', $date)['metrics'];

    expect($uz['unique_logins']['value'])->toBe(1)
        ->and($kz['unique_logins']['value'])->toBe(0);
});

it('leaves a live guest day unknown while its counts cannot be read', function (): void {
    $today = now()->toImmutable()->startOfDay();
    trafficGuestCaptureBeforeWindow();
    trafficCountryPlayRow($today->toDateString(), 'UZ', 9);

    $redis = Mockery::mock();
    Redis::swap($redis);
    $redis->shouldReceive('hGetAll')->andReturn([]);
    $redis->shouldReceive('pfCount')->andReturn(0);
    $redis->shouldReceive('get')->andReturn(null);
    $redis->shouldReceive('pipeline')->andReturnUsing(function (Closure $commands): mixed {
        $replies = [];
        $sawCount = false;

        $commands(new class($replies, $sawCount)
        {
            public function __construct(private array &$replies, private bool &$sawCount) {}

            public function __call(string $method, array $arguments): static
            {
                if (strtolower($method) === 'pfcount') {
                    // The counts themselves fail, after the country set was read.
                    $this->sawCount = true;
                }

                $this->replies[] = match (strtolower($method)) {
                    'exists' => 1,
                    'smembers' => ['UZ'],
                    default => true,
                };

                return $this;
            }
        });

        return $sawCount ? null : $replies;
    });

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $today->toDateString())['metrics'];

    expect($row['unique_visitors']['value'])->toBeNull();
});

it('shows a country day before the first per-country row as unknown, never as zero', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $first = $today->subDays(3);
    trafficGuestCaptureBeforeWindow();

    trafficCountryPlayRow($first->toDateString(), 'UZ', 12);
    trafficRedis();

    $rows = collect(trafficCountryTable('UZ')['rows']);
    $before = $rows->firstWhere('date', $first->subDay()->toDateString())['metrics'];
    $after = $rows->firstWhere('date', $first->toDateString())['metrics'];

    expect($before['plays']['value'])->toBeNull()
        ->and($before['page_views']['value'])->toBeNull()
        ->and($after['plays']['value'])->toBe(12);
});

it('never resolves an older country day from a live figure the all-countries row does not use', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $old = $today->subDays(9);
    $date = $old->toDateString();
    trafficGuestCaptureBeforeWindow();

    trafficCountryPlayRow($date, 'UZ', 5);
    $persisted = trafficActiveUser($date);
    trafficUserCountry($date, $persisted, 'UZ', 2);
    trafficGuestTotal($date, 0);

    // A second account the live snapshot of that old day would add. The all-countries row reads
    // the snapshot only over the trailing seven days, so the country table must not either.
    $live = User::factory()->create();
    trafficUserCountry($date, $live, 'UZ', 9);
    trafficRedis(activities: [$old->format('Ymd') => ['u:'.$live->getKey().'|'.$live->getKey().'|gameplay_start|' => 1]]);

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $date)['metrics'];
    $all = trafficRow($date)['metrics'];

    expect($row['unique_visitors']['value'])->toBe(1)
        ->and($all['unique_visitors']['value'])->toBe(1);
});

it('reads the live country hash of today through the pipeline, as a client would', function (): void {
    $today = now()->toImmutable()->startOfDay();
    trafficGuestCaptureBeforeWindow();

    trafficCountryPlayRow($today->subDay()->toDateString(), 'UZ', 1);
    trafficRedis(countryHashes: [$today->format('Ymd') => ['free_game|flags|UZ' => 14]]);

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $today->toDateString())['metrics'];

    expect($row['plays']['value'])->toBe(14);
});

it('keeps the per-day average of plays per player out of the switch-on day, in the window total too', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $capture = $today->subDays(6);

    trafficGuestTotal($capture->toDateString(), 4);
    trafficActiveUser($capture->toDateString());
    trafficPlayRow($capture->toDateString(), 'flags', 100);
    trafficSiteRow($capture->toDateString(), 900, 900);

    $later = $capture->addDay();
    trafficGuestTotal($later->toDateString(), 1);
    trafficActiveUser($later->toDateString());
    trafficPlayRow($later->toDateString(), 'flags', 4);
    trafficSiteRow($later->toDateString(), 20, 900);

    $totals = trafficTable()['totals'];

    expect($totals['depth']['per_day'])->toBe(2.0)
        ->and($totals['page_views']['total'])->toBe(20);
});

it('leaves a live guest day unknown while one of its country counts cannot be read', function (): void {
    $today = now()->toImmutable()->startOfDay();
    trafficGuestCaptureBeforeWindow();
    trafficCountryPlayRow($today->toDateString(), 'UZ', 9);

    $redis = Mockery::mock();
    Redis::swap($redis);
    $redis->shouldReceive('hGetAll')->andReturn([]);
    $redis->shouldReceive('pfCount')->andReturn(0);
    $redis->shouldReceive('get')->andReturn(null);
    $redis->shouldReceive('pipeline')->andReturnUsing(function (Closure $commands): array {
        $replies = [];

        $commands(new class($replies)
        {
            public function __construct(private array &$replies) {}

            public function __call(string $method, array $arguments): static
            {
                $key = (string) ($arguments[0] ?? '');

                $this->replies[] = match (strtolower($method)) {
                    'exists' => 1,
                    'smembers' => ['UZ', 'KZ'],
                    // The day's set was read, but one of its counts answers a reply shape no
                    // client returns, so the day as a whole is unknown.
                    'pfcount' => str_ends_with($key, ':KZ') ? 'not-a-number' : 3,
                    'hgetall' => [],
                    default => true,
                };

                return $this;
            }
        });

        return $replies;
    });

    $row = collect(trafficCountryTable('UZ')['rows'])->firstWhere('date', $today->toDateString())['metrics'];

    expect($row['unique_visitors']['value'])->toBeNull();
});

it('renders the partial note, the paused note and the approximation mark', function (): void {
    $today = now()->toImmutable()->startOfDay();
    $capture = $today->subDays(3);

    trafficGuestTotal($capture->toDateString(), 4);
    trafficActiveUser($capture->toDateString());
    trafficPlayRow($capture->toDateString(), 'flags', 20);
    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    trafficRedis();

    Livewire::actingAs($this->actor)
        ->test(DailyTrafficWidget::class)
        ->assertSee(__('admin.dashboard.traffic.partial', ['metrics' => 'faol o\'yinchilar']))
        ->assertSee(__('admin.dashboard.traffic.guests_paused'))
        ->assertSee('≈ 5');
});

it('names the country caption only while a country is selected', function (): void {
    $day = now()->toImmutable()->startOfDay()->subDay()->toDateString();
    trafficCountryPlayRow($day, 'UZ', 10);

    Livewire::actingAs($this->actor)
        ->test(DailyTrafficWidget::class)
        ->assertDontSee(__('admin.dashboard.traffic.country_caption'))
        ->call('setCountry', 'UZ')
        ->assertSee(__('admin.dashboard.traffic.country_caption'));
});

it('marks the estimated columns in the footer average and leaves the counted ones bare', function (): void {
    trafficRedis();

    Livewire::actingAs($this->actor)
        ->test(DailyTrafficWidget::class)
        ->assertDontSeeHtml('wire:loading.attr="disabled"');

    $widget = new DailyTrafficWidget;

    expect($widget->partialMetricsLabel())->toBe('faol o\'yinchilar, o\'yinchiga o\'yin va sahifa ko\'rishlar')
        ->and($widget->formatPerDay('unique_visitors', 12.5))->toBe('≈ 12.50')
        ->and($widget->formatPerDay('depth', 1.25))->toBe('≈ 1.25')
        ->and($widget->formatPerDay('plays', 12.5))->toBe('12.50')
        ->and($widget->formatPerDay('page_views', null))->toBe('—')
        ->and($widget->formatValue('depth', 1.25))->toBe('≈ 1.25')
        ->and($widget->formatValue('plays', 7))->toBe('7');

    // With the visitor cookie off there is no page views column, so neither list names it.
    config(['edugames.analytics.visitor_cookie_enabled' => false]);

    expect($widget->partialMetricsLabel())->toBe('faol o\'yinchilar va o\'yinchiga o\'yin');
});

it('keeps the partial note off a day it has nothing to add to', function (): void {
    // The capture day is inside the window, so it is partial, and Redis is unreadable, so the same
    // day is also unavailable: without the guard both notes render under one glyph.
    $capture = now()->toImmutable()->startOfDay()->subDays(3);
    trafficGuestTotal($capture->toDateString(), 4);
    trafficRedis(fail: true);

    $rendered = Livewire::actingAs($this->actor)->test(DailyTrafficWidget::class)->html();

    expect(substr_count($rendered, __('admin.dashboard.traffic.unavailable')))->toBeGreaterThan(0);

    $unavailableRows = preg_split('/<tr class="admin-dash-table__row">/', $rendered);

    foreach ($unavailableRows as $row) {
        if (str_contains($row, __('admin.dashboard.traffic.unavailable'))) {
            expect($row)->not->toContain(e(__('admin.dashboard.traffic.partial', ['metrics' => 'faol o\'yinchilar va sahifa ko\'rishlar'])));
        }
    }
});

it('shows one status glyph on a row that is both partial and still in progress', function (): void {
    $this->actingAs($this->actor, 'admin');
    $today = now()->toImmutable()->startOfDay();
    trafficGuestTotal($today->toDateString(), 6);
    trafficRedis(games: [$today->format('Ymd') => ['free_game|flags||0' => 4]]);

    $rendered = Livewire::test(DailyTrafficWidget::class)->html();
    $rows = preg_split('/<tr class="admin-dash-table__row">/', $rendered);
    $partialRows = array_values(array_filter(
        $rows,
        fn (string $row): bool => str_contains($row, e(__('admin.dashboard.traffic.partial', ['metrics' => 'faol o\'yinchilar va sahifa ko\'rishlar']))),
    ));

    expect($partialRows)->toHaveCount(1)
        ->and($partialRows[0])->toContain('admin-dash-table__status')
        ->and(substr_count($partialRows[0], 'admin-dash-table__status-icon'))->toBe(1)
        // The two halves are divided, so the timestamp does not run into the column list.
        ->and(preg_replace('/\s+/u', ' ', $partialRows[0]))->toContain('· '.e(__('admin.dashboard.traffic.partial', ['metrics' => 'faol o\'yinchilar va sahifa ko\'rishlar'])))
        ->and($partialRows[0])->toContain(e(__('admin.dashboard.traffic.in_progress', ['time' => (new DailyTrafficWidget)->formatAsOf(now()->toImmutable()->toIso8601String())])));
});

it('keeps the partial note off a switch-on day whose own figure is a dash', function (): void {
    $this->actingAs($this->actor, 'admin');
    // Guest counting is paused and the switch-on day was never finalized, so its players figure is
    // unknown: naming that column in the note would point the reader at a dash.
    $capture = now()->toImmutable()->startOfDay()->subDays(2);
    trafficGuestTotal($capture->toDateString(), 7, complete: false);
    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    trafficRedis();

    $rendered = Livewire::test(DailyTrafficWidget::class)->html();

    expect($rendered)->toContain(e(__('admin.dashboard.traffic.guests_paused')))
        ->and($rendered)->not->toContain(e('sanash yoqilgan paytdan hisoblangan'));
});
