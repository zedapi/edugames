<?php

use App\Filament\Widgets\Dashboard\FreeGameStatsWidget;
use App\Models\DailyGameStat;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Support\FakeAnalyticsRedis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    $this->redis = FakeAnalyticsRedis::install();

    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));
});

function midnightClock(string $at): CarbonImmutable
{
    test()->travelTo(CarbonImmutable::parse($at, config('app.timezone')));

    return CarbonImmutable::now(config('app.timezone'))->startOfDay();
}

function midnightHash(FakeAnalyticsRedis $redis, CarbonImmutable $day, array $fields): void
{
    $redis->hashes['analytics:daily-game:'.$day->format('Ymd')] = $fields;
}

function midnightPersist(CarbonImmutable $day, string $context, string $game, string $subject, int $plays): void
{
    DailyGameStat::query()->create([
        'game_context' => $context,
        'game_key' => $game,
        'subject_key' => $subject,
        'stat_date' => $day->toDateString(),
        'plays_count' => $plays,
    ]);
}

function midnightFreeGames(User $actor, string $game = 'all', string $range = 'daily'): array
{
    return app(AdminDashboardAnalyticsService::class)->freeGames($actor, $game, $range);
}

it('keeps an unflushed yesterday in its own bucket at 00:05', function (): void {
    $today = midnightClock('2026-09-09 00:05:00');
    midnightHash($this->redis, $today->subDay(), ['free_game|colors||0' => 7]);
    midnightHash($this->redis, $today, ['free_game|colors||0' => 2]);

    $stats = midnightFreeGames($this->superadmin);

    expect($stats['today'])->toBe(2)
        ->and(array_slice($stats['values'], -2))->toBe([7, 2])
        ->and($stats['total'])->toBe(9)
        ->and($stats['live_days'])->toEqualCanonicalizing([$today->toDateString(), $today->subDay()->toDateString()])
        ->and($stats['pending_available'])->toBeTrue();
});

it('does not count a persisted yesterday twice while its hash still holds the same plays', function (): void {
    $today = midnightClock('2026-09-09 00:05:00');
    midnightPersist($today->subDay(), DailyAnalyticsService::CONTEXT_FREE_GAME, 'colors', '', 7);
    midnightHash($this->redis, $today->subDay(), ['free_game|colors||0' => 7]);
    midnightHash($this->redis, $today, ['free_game|colors||0' => 2]);

    $stats = midnightFreeGames($this->superadmin);

    expect($stats['today'])->toBe(2)
        ->and(array_slice($stats['values'], -2))->toBe([7, 2])
        ->and($stats['total'])->toBe(9)
        ->and($stats['live_days'])->toBe([$today->toDateString()]);
});

it('reconciles a day flushed during the day with its live hash by max, never a sum', function (): void {
    $today = midnightClock('2026-09-09 15:00:00');
    midnightPersist($today, DailyAnalyticsService::CONTEXT_FREE_GAME, 'colors', '', 4);
    midnightHash($this->redis, $today, ['free_game|colors||0' => 6]);

    $stats = midnightFreeGames($this->superadmin);

    expect($stats['today'])->toBe(6)
        ->and($stats['total'])->toBe(6);
});

it('keeps tug-of-war plays of every context in their own day', function (string $scope): void {
    $today = midnightClock('2026-09-09 00:05:00');
    midnightHash($this->redis, $today->subDay(), [
        'demo|tug_of_war|math|0' => 4,
        'content_set|tug_of_war|42|42' => 3,
        'page|tug_of_war||0' => 50,
    ]);
    midnightHash($this->redis, $today, [
        'free_game|tug_of_war||0' => 1,
        'demo|tug_of_war|english|0' => 1,
    ]);

    $stats = midnightFreeGames($this->superadmin, $scope);

    expect($stats['today'])->toBe(2)
        ->and(array_slice($stats['values'], -2))->toBe([7, 2])
        ->and($stats['total'])->toBe(9);
})->with(['tug_of_war', 'all']);

it('shows persisted days only and says so when the live read fails', function (): void {
    $today = midnightClock('2026-09-09 00:05:00');
    midnightPersist($today->subDays(2), DailyAnalyticsService::CONTEXT_FREE_GAME, 'colors', '', 5);
    midnightHash($this->redis, $today->subDay(), ['free_game|colors||0' => 7]);
    midnightHash($this->redis, $today, ['free_game|colors||0' => 2]);
    $this->redis->failOn('hGetAll', 'analytics:daily-game:'.$today->format('Ymd'));

    $stats = midnightFreeGames($this->superadmin);

    expect($stats['pending_available'])->toBeFalse()
        ->and($stats['live_days'])->toBe([])
        ->and($stats['today'])->toBe(0)
        ->and(array_slice($stats['values'], -3))->toBe([5, 0, 0])
        ->and($stats['total'])->toBe(5);
});

it('drops a whole live layer when the second day read fails, never a partial day', function (): void {
    $today = midnightClock('2026-09-09 00:05:00');
    midnightHash($this->redis, $today->subDay(), ['free_game|colors||0' => 7]);
    midnightHash($this->redis, $today, ['free_game|colors||0' => 2]);
    $this->redis->failOn('hGetAll', 'analytics:daily-game:'.$today->subDay()->format('Ymd'));

    $stats = midnightFreeGames($this->superadmin);

    expect($stats['pending_available'])->toBeFalse()
        ->and($stats['today'])->toBe(0)
        ->and($stats['total'])->toBe(0);
});

it('puts an unflushed Sunday into the previous week on Monday morning', function (): void {
    $today = midnightClock('2026-09-07 00:05:00');
    midnightHash($this->redis, $today->subDay(), ['free_game|colors||0' => 7]);
    midnightHash($this->redis, $today, ['free_game|colors||0' => 2]);

    $stats = midnightFreeGames($this->superadmin, 'all', 'weekly');

    expect(array_slice($stats['values'], -2))->toBe([7, 2]);
});

it('does not serve a payload cached before midnight after it', function (): void {
    $today = midnightClock('2026-09-08 23:59:00');
    midnightHash($this->redis, $today, ['free_game|colors||0' => 5]);

    expect(midnightFreeGames($this->superadmin)['today'])->toBe(5);

    $next = midnightClock('2026-09-09 00:01:00');
    midnightHash($this->redis, $next, ['free_game|colors||0' => 1]);

    $stats = midnightFreeGames($this->superadmin);

    expect($stats['today'])->toBe(1)
        ->and(array_slice($stats['values'], -2))->toBe([5, 1]);
});

it('does not serve a payload cached before the fold after it', function (): void {
    $today = midnightClock('2026-09-09 00:05:00');
    midnightHash($this->redis, $today->subDay(), ['free_game|colors||0' => 7]);

    expect(midnightFreeGames($this->superadmin)['live_days'])->toHaveCount(2);

    midnightPersist($today->subDay(), DailyAnalyticsService::CONTEXT_FREE_GAME, 'colors', '', 7);
    Cache::forget('analytics:flushed:'.$today->subDay()->format('Ymd'));
    Cache::add('analytics:fold-version', 0);
    Cache::increment('analytics:fold-version');

    expect(midnightFreeGames($this->superadmin)['live_days'])->toBe([$today->toDateString()]);
});

it('says yesterday is live only while it is unflushed', function (string $locale, string $yesterdayLive, string $todayLive): void {
    app()->setLocale($locale);
    $this->actingAs($this->superadmin, 'admin');
    $today = midnightClock('2026-09-09 00:05:00');
    midnightHash($this->redis, $today->subDay(), ['free_game|colors||0' => 7]);

    Livewire::test(FreeGameStatsWidget::class)
        ->assertSee($yesterdayLive)
        ->assertSee($todayLive)
        ->assertSeeHtml('admin-dash-caption__note-icon');

    Cache::flush();
    midnightPersist($today->subDay(), DailyAnalyticsService::CONTEXT_FREE_GAME, 'colors', '', 7);

    Livewire::test(FreeGameStatsWidget::class)
        ->assertDontSee($yesterdayLive)
        ->assertSee($todayLive);
})->with([
    'en' => ['en', 'Yesterday: live, not saved yet', 'Today: live'],
    'uz' => ['uz', 'Kecha: real vaqt, hali saqlanmagan', 'Bugun: real vaqt'],
]);

it('shows the unavailable warning instead of the live notes when the live read fails', function (string $locale, string $warning, string $todayLive): void {
    app()->setLocale($locale);
    $this->actingAs($this->superadmin, 'admin');
    $today = midnightClock('2026-09-09 00:05:00');
    $this->redis->failOn('hGetAll', 'analytics:daily-game:'.$today->format('Ymd'));

    Livewire::test(FreeGameStatsWidget::class)
        ->assertSee($warning)
        ->assertDontSee($todayLive)
        ->assertSeeHtml('M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875');
})->with([
    'en' => ['en', 'Live counts are temporarily unavailable', 'Today: live'],
    'uz' => ['uz', 'Real vaqt hisoblari vaqtincha mavjud emas', 'Bugun: real vaqt'],
]);
