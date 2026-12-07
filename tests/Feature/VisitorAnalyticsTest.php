<?php

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Models\DailyGameCountryStat;
use App\Models\DailyGameStat;
use App\Services\Analytics\DailyAnalyticsService;
use App\Support\GuestBinding;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie as CookieFacade;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-09 10:00:00');
    config(['games.stats.store' => 'array']);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function visitorCookieFrom($response)
{
    return collect($response->headers->getCookies())
        ->first(fn ($cookie): bool => $cookie->getName() === GuestBinding::COOKIE);
}

/**
 * The fold reads every sketch in one pipeline before it opens its transaction, so the
 * double has to answer in the order the commands were queued, not per key.
 *
 * @param  array<string, int>  $countsByKey
 */
function visitorSketchPipeline(array $countsByKey): void
{
    Redis::shouldReceive('pipeline')->andReturnUsing(function (Closure $commands) use ($countsByKey): array {
        $queued = [];

        $pipe = Mockery::mock();
        $pipe->shouldReceive('pfCount')->andReturnUsing(function (string $key) use (&$queued): void {
            $queued[] = $key;
        });
        $pipe->shouldReceive('hIncrBy', 'expire', 'pfAdd')->andReturnNull();

        $commands($pipe);

        return array_map(static fn (string $key): int => $countsByKey[$key] ?? 0, $queued);
    });
}

function visitorTerminates(Request $request, Response $response, bool $expected): void
{
    $analytics = Mockery::mock(DailyAnalyticsService::class);
    $analytics->shouldReceive('recordPageView')->times($expected ? 1 : 0);

    (new RecordVisitorAnalytics($analytics))->terminate($request, $response);
}

function visitorHtmlResponse(): Response
{
    return new Response('<p>ok</p>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
}

function visitorRequest(string $path): Request
{
    $request = Request::create($path, 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; rv:129.0) Gecko/20100101 Firefox/129.0');

    return $request;
}

it('folds the visitor sketch into unique visitors beside the play count', function (): void {
    $date = now()->toImmutable()->startOfDay();
    $key = $date->format('Ymd');
    $field = 'free_game|flags||0';
    $siteField = 'page|page_view||0';

    Redis::shouldReceive('hGetAll')->once()->with('analytics:daily-game:'.$key)->andReturn([$field => '3']);
    Redis::shouldReceive('hGetAll')->once()->with('analytics:user-activity:'.$key)->andReturn([]);
    Redis::shouldReceive('hGetAll')->once()->with('analytics:daily-country:'.$key)->andReturn([]);
    Redis::shouldReceive('hGetAll')->with('analytics:user-country:'.$key)->andReturn([]);
    visitorSketchPipeline([
        'analytics:daily-visitors:'.$key.':'.$field => 2,
        'analytics:daily-visitors:'.$key.':'.$siteField => 2,
    ]);

    app(DailyAnalyticsService::class)->flush($date);

    $row = DailyGameStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_FREE_GAME)
        ->where('game_key', 'flags')
        ->firstOrFail();

    expect($row->plays_count)->toBe(3)
        ->and($row->unique_visitors)->toBe(2)
        ->and(round($row->plays_count / $row->unique_visitors, 2))->toBe(1.5);

    $site = DailyGameStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_PAGE)
        ->where('game_key', DailyAnalyticsService::GAME_PAGE_VIEW)
        ->firstOrFail();

    // The site-wide row carries the day's visitor union even while the page-view
    // counter is disabled, so its play count stays at zero.
    expect($site->unique_visitors)->toBe(2)
        ->and($site->plays_count)->toBe(0);
});

it('writes one country row per context and game and never invents a country for an unresolved address', function (): void {
    $date = now()->toImmutable()->startOfDay();
    $key = $date->format('Ymd');

    Redis::shouldReceive('hGetAll')->once()->with('analytics:daily-game:'.$key)->andReturn([]);
    Redis::shouldReceive('hGetAll')->once()->with('analytics:user-activity:'.$key)->andReturn([]);
    Redis::shouldReceive('hGetAll')->once()->with('analytics:daily-country:'.$key)->andReturn([
        'free_game|flags|UZ' => '3',
        'free_game|flags|' => '4',
        'page|page_view|UZ' => '90',
    ]);
    Redis::shouldReceive('hGetAll')->with('analytics:user-country:'.$key)->andReturn([]);
    visitorSketchPipeline([
        'analytics:daily-country-visitors:'.$key.':free_game|flags|UZ' => 2,
        'analytics:daily-country-visitors:'.$key.':free_game|flags|' => 0,
        'analytics:daily-country-visitors:'.$key.':page|page_view|UZ' => 11,
    ]);

    app(DailyAnalyticsService::class)->flush($date);

    $resolved = DailyGameCountryStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_FREE_GAME)
        ->where('country_code', 'UZ')
        ->firstOrFail();

    $unresolved = DailyGameCountryStat::query()
        ->where('game_context', DailyAnalyticsService::CONTEXT_FREE_GAME)
        ->where('country_code', '')
        ->firstOrFail();

    expect($resolved->game_key)->toBe('flags')
        ->and($resolved->plays_count)->toBe(3)
        ->and($resolved->unique_visitors)->toBe(2)
        ->and($unresolved->plays_count)->toBe(4)
        ->and($unresolved->unique_visitors)->toBe(0)
        ->and(DailyGameCountryStat::query()->count())->toBe(3);

    // The page-view row keeps its own context, so a SUM over the play contexts can
    // never read 90 page views as 90 plays of a game called page_view.
    expect((int) DailyGameCountryStat::query()
        ->where('game_context', '!=', DailyAnalyticsService::CONTEXT_PAGE)
        ->sum('plays_count'))->toBe(7);
});

it('runs no redis command and sets no cookie while the visitor cookie flag is off', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => false]);

    Redis::shouldReceive('pipeline')->never();
    Redis::shouldReceive('pfAdd')->never();
    Redis::shouldReceive('hIncrBy')->never();

    $response = $this->get('/uz/cookies');

    $response->assertOk();
    expect(visitorCookieFrom($response))->toBeNull();
});

it('issues the visitor cookie once and never re-issues it to a browser that carries one', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => true]);

    $this->partialMock(DailyAnalyticsService::class, function ($mock): void {
        $mock->shouldReceive('recordPageView')->andReturnNull();
    });

    $first = $this->get('/uz/cookies');
    $issued = visitorCookieFrom($first);

    expect($issued)->not->toBeNull()
        ->and($issued->isHttpOnly())->toBeTrue()
        ->and(strtolower((string) $issued->getSameSite()))->toBe('lax');

    $binding = (string) session('free_games.session_binding');
    expect($binding)->not->toBe('');

    // The cookie jar is per request in production; inside one test process it keeps the
    // first request's queue, which would re-attach the cookie no matter what the code does.
    CookieFacade::flushQueuedCookies();

    $second = $this->withCookie(GuestBinding::COOKIE, $binding)->get('/uz/cookies');

    expect(visitorCookieFrom($second))->toBeNull();
});

it('leaves the binding alone when the cookie carries one and the session does not', function (): void {
    $binding = bin2hex(random_bytes(24));
    request()->cookies->set(GuestBinding::COOKIE, $binding);

    $hash = GuestBinding::ensureIssued(app('session.store'), 60);

    expect($hash)->toBe(sha1($binding))
        ->and(CookieFacade::getQueuedCookies())->toBe([]);
});

it('records a page view for an html page response', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => true]);

    visitorTerminates(visitorRequest('/uz/cookies'), visitorHtmlResponse(), true);
});

it('skips a page view for a json response, an api path and an admin path', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => true]);

    visitorTerminates(
        visitorRequest('/uz/cookies'),
        new Response('{"ok":true}', 200, ['Content-Type' => 'application/json']),
        false,
    );
    visitorTerminates(visitorRequest('/api/v1/materials'), visitorHtmlResponse(), false);
    visitorTerminates(visitorRequest('/internal/health'), visitorHtmlResponse(), false);
    visitorTerminates(visitorRequest('/'.config('admin.panel.path').'/pages/dashboard'), visitorHtmlResponse(), false);
    visitorTerminates(visitorRequest('/uz/cookies'), new Response('<p>gone</p>', 404, ['Content-Type' => 'text/html']), false);
});

it('skips a request whose user agent identifies a crawler', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => true]);

    $request = Request::create('/uz/cookies', 'GET');
    $request->headers->set('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1)');

    visitorTerminates($request, visitorHtmlResponse(), false);
});

it('skips a page view entirely while the flag is off', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => false]);

    visitorTerminates(visitorRequest('/uz/cookies'), visitorHtmlResponse(), false);
});

it('skips the flush rather than running a second unlocked one when the lock times out', function (): void {
    $lock = Mockery::mock();
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);

    $store = Mockery::mock(Repository::class);
    $store->shouldReceive('lock')->once()->andReturn($lock);

    Cache::shouldReceive('store')->once()->andReturn($store);
    Redis::shouldReceive('hGetAll')->never();

    expect(app(DailyAnalyticsService::class)->flush(now()))
        ->toBe([
            'game_stats' => 0,
            'user_activities' => 0,
            'country_stats' => 0,
            'user_countries' => 0,
            'guest_countries' => 0,
            'guest_experiments' => 0,
        ]);
});

it('lets a failure other than a lock timeout propagate instead of re-running the flush unlocked', function (): void {
    $lock = Mockery::mock();
    $lock->shouldReceive('block')->once()->andThrow(new RuntimeException('cache backend is down'));

    $store = Mockery::mock(Repository::class);
    $store->shouldReceive('lock')->once()->andReturn($lock);

    Cache::shouldReceive('store')->once()->andReturn($store);
    // The unlocked re-run is exactly what this must not do.
    Redis::shouldReceive('hGetAll')->never();

    expect(fn () => app(DailyAnalyticsService::class)->flush(now()))
        ->toThrow(RuntimeException::class, 'cache backend is down');
});

it('still reports yesterday plays in the minutes before the flush folds them', function (): void {
    Carbon::setTestNow('2026-09-09 00:05:00');

    $today = now()->toImmutable()->startOfDay();
    $yesterday = $today->subDay();
    $field = 'demo|tug_of_war|flags|0';

    Redis::shouldReceive('hMget')
        ->once()
        ->with('analytics:daily-game:'.$today->format('Ymd'), [$field])
        ->andReturn(['2']);
    Redis::shouldReceive('hMget')
        ->once()
        ->with('analytics:daily-game:'.$yesterday->format('Ymd'), [$field])
        ->andReturn(['7']);

    expect(app(DailyAnalyticsService::class)->pendingDemoCounts(['flags'], 'tug_of_war'))->toBe(['flags' => 9]);
});

it('drops yesterday from the pending read once its row has been persisted', function (): void {
    Carbon::setTestNow('2026-09-09 00:05:00');

    $today = now()->toImmutable()->startOfDay();
    $field = 'demo|tug_of_war|flags|0';

    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'flags',
        'subject_key' => '',
        'stat_date' => $today->subDay()->toDateString(),
        'plays_count' => 7,
    ]);

    Redis::shouldReceive('hMget')
        ->once()
        ->with('analytics:daily-game:'.$today->format('Ymd'), [$field])
        ->andReturn(['2']);

    expect(app(DailyAnalyticsService::class)->pendingDemoCounts(['flags'], 'tug_of_war'))->toBe(['flags' => 2]);
});

it('keeps pending free-game and tug-of-war plays of each day in its own bucket', function (): void {
    $today = now()->toImmutable()->startOfDay();

    DailyGameStat::query()->create([
        'game_context' => DailyAnalyticsService::CONTEXT_FREE_GAME,
        'game_key' => 'flags',
        'subject_key' => '',
        'stat_date' => $today->subDay()->toDateString(),
        'plays_count' => 1,
    ]);

    Redis::shouldReceive('hGetAll')
        ->once()
        ->with('analytics:daily-game:'.$today->format('Ymd'))
        ->andReturn([
            'demo|tug_of_war|math|0' => '7',
            'demo|tug_of_war|english|0' => '2',
            'content_set|tug_of_war|42|42' => '5',
            'free_game|tug_of_war||0' => '1',
            'page|tug_of_war||0' => '40',
            'demo|colors|math|0' => '100',
            'content_set|tug_of_war_extra|9|9' => '30',
            'free_game|flags||0' => '3',
            'free_game|flags|x|0' => '50',
        ]);

    expect(app(DailyAnalyticsService::class)->pendingFreeGamePlaysByDate(['flags'], 'tug_of_war', [
        DailyAnalyticsService::CONTEXT_FREE_GAME,
        DailyAnalyticsService::CONTEXT_DEMO,
        DailyAnalyticsService::CONTEXT_CONTENT_SET,
    ]))->toBe(['available' => true, 'days' => [$today->toDateString() => 18]]);
});
