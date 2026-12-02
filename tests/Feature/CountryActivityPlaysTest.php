<?php

use App\Filament\Widgets\Dashboard\CountryActivityWidget;
use App\Models\DailyGameCountryStat;
use App\Models\DailyUserCountryStat;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Services\Analytics\DailyAnalyticsService;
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
    $this->today = CarbonImmutable::parse('2026-10-20 12:00:00', config('app.timezone'));
    $this->travelTo($this->today);
    $this->today = $this->today->startOfDay();
});

function cpActivity(string $range): array
{
    Cache::flush();

    return app(AdminDashboardAnalyticsService::class)->countryActivity(test()->actor, $range);
}

function cpLive(CarbonImmutable $day, array $fields): void
{
    foreach ($fields as $field => $count) {
        test()->redis->hashes['analytics:daily-country:'.$day->format('Ymd')][$field] = $count;
    }
}

function cpPersisted(CarbonImmutable $day, string $context, string $game, string $code, int $plays): void
{
    DailyGameCountryStat::query()->create([
        'stat_date' => $day,
        'game_context' => $context,
        'game_key' => $game,
        'country_code' => $code,
        'unique_visitors' => 0,
        'plays_count' => $plays,
    ]);
}

it('counts today\'s plays by country, without page views, with unresolved plays apart', function (): void {
    cpLive($this->today, [
        'demo|tug_of_war|UZ' => 40,
        'free_game|colors|UZ' => 5,
        'content_set|match_pairs|IN' => 7,
        'free_game|flags|' => 3,
        'page|page_view|UZ' => 900,
    ]);
    cpPersisted($this->today, 'page', 'page_view', 'UZ', 500);

    $plays = cpActivity('today')['plays'];

    expect($plays['available'])->toBeTrue()
        ->and($plays['counts'])->toBe(['UZ' => 45, 'IN' => 7])
        ->and($plays['unknown'])->toBe(3)
        ->and($plays['total'])->toBe(55);
});

it('takes the larger of the persisted and the live count per game, never their sum, and adds days in a range', function (): void {
    $yesterday = $this->today->subDay();
    cpPersisted($yesterday, 'demo', 'tug_of_war', 'UZ', 100);
    cpLive($yesterday, ['demo|tug_of_war|UZ' => 120, 'free_game|memory|KG' => 4]);
    cpPersisted($this->today->subDays(3), 'demo', 'tug_of_war', 'UZ', 50);
    cpLive($this->today, ['demo|tug_of_war|UZ' => 10]);

    expect(cpActivity('yesterday')['plays']['counts'])->toBe(['UZ' => 120, 'KG' => 4])
        ->and(cpActivity('7d')['plays']['counts'])->toBe(['UZ' => 180, 'KG' => 4])
        ->and(cpActivity('7d')['plays']['total'])->toBe(184);
});

it('marks plays unavailable when today\'s live hash cannot be read and nothing is persisted', function (): void {
    cpLive($this->today, ['demo|tug_of_war|UZ' => 10]);
    $this->redis->failOn('pipeline');

    $activity = cpActivity('today');

    expect($activity['plays']['available'])->toBeFalse()
        ->and($activity['table']['plays_shown'])->toBeFalse();

    cpPersisted($this->today->subDay(), 'demo', 'tug_of_war', 'KZ', 9);

    $yesterday = cpActivity('yesterday')['plays'];

    expect($yesterday['available'])->toBeTrue()
        ->and($yesterday['counts'])->toBe(['KZ' => 9]);
});

it('does not cache a plays read that failed', function (): void {
    cpLive($this->today, ['demo|tug_of_war|UZ' => 10]);
    Cache::flush();
    $this->redis->failOn('pipeline');

    $failed = app(AdminDashboardAnalyticsService::class)->countryActivity($this->actor, 'today');

    $this->redis->clearFailures();
    $retried = app(AdminDashboardAnalyticsService::class)->countryActivity($this->actor, 'today');

    expect($failed['plays']['available'])->toBeFalse()
        ->and($retried['plays']['total'])->toBe(10);
});

it('puts the plays of countries outside the rows into others, so the column adds up to the total', function (): void {
    DailyUserCountryStat::query()->create(['stat_date' => $this->today->subDays(3), 'user_id' => User::factory()->create()->getKey(), 'country_code' => 'TJ', 'events_count' => 1]);
    $user = User::factory()->create();
    $id = $user->getKey();
    $this->redis->hashes['analytics:user-activity:20261020']['u:'.$id.'|'.$id.'|gameplay_start|'] = 1;
    $this->redis->hashes['analytics:user-country:20261020'][$id.'|UZ'] = 1;
    cpLive($this->today, ['demo|tug_of_war|UZ' => 30, 'demo|tug_of_war|IN' => 8, 'free_game|colors|' => 2]);

    $table = cpActivity('today')['table'];

    expect($table['rows'])->toBe([['code' => 'UZ', 'users' => 1, 'guests' => 0, 'combined' => 1, 'plays' => 30]])
        ->and($table['others']['plays'])->toBe(8)
        ->and($table['unknown']['plays'])->toBe(2);
});

it('shows the plays column and tile in the widget', function (): void {
    DailyUserCountryStat::query()->create(['stat_date' => $this->today->subDays(3), 'user_id' => User::factory()->create()->getKey(), 'country_code' => 'TJ', 'events_count' => 1]);
    $user = User::factory()->create();
    $id = $user->getKey();
    $this->redis->hashes['analytics:user-activity:20261020']['u:'.$id.'|'.$id.'|gameplay_start|'] = 1;
    $this->redis->hashes['analytics:user-country:20261020'][$id.'|UZ'] = 1;
    cpLive($this->today, ['demo|tug_of_war|UZ' => 1234, 'demo|tug_of_war|IN' => 8]);
    Cache::flush();
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertSee(__('admin.country_activity.columns.plays'))
        ->assertSee(__('admin.country_activity.plays'))
        ->assertSee('1 242')
        ->assertSee('1 234')
        ->assertSeeHtml('data-bucket="others"')
        ->assertSee(__('admin.country_activity.plays_caption'));
});

it('keeps unrelated countries out of the plays read and is not called for an empty range', function (): void {
    $plays = null;

    expect(function () use (&$plays): void {
        $plays = app(DailyAnalyticsService::class)->countryPlays([]);
    })->not->toThrow(Throwable::class);

    expect($plays)->toBe(['counts' => [], 'unknown' => 0, 'total' => 0, 'unavailable_days' => 0]);
});

function cpUserToday(?string $code): void
{
    $user = User::factory()->create();
    $id = $user->getKey();
    test()->redis->hashes['analytics:user-activity:20261020']['u:'.$id.'|'.$id.'|gameplay_start|'] = 1;

    if ($code !== null) {
        test()->redis->hashes['analytics:user-country:20261020'][$id.'|'.$code] = 1;
    }
}

function cpSince(): void
{
    DailyUserCountryStat::query()->create(['stat_date' => test()->today->subDays(3), 'user_id' => User::factory()->create()->getKey(), 'country_code' => 'TJ', 'events_count' => 1]);
}

it('orders the columns users, share, plays and keeps three tiles while guests are off', function (): void {
    cpSince();
    cpUserToday('UZ');
    cpLive($this->today, ['demo|tug_of_war|UZ' => 5]);
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertSeeHtmlInOrder(['>'.e(__('admin.country_activity.columns.users')).'</th>', '>'.e(__('admin.country_activity.columns.share')).'</th>', '>'.e(__('admin.country_activity.columns.plays')).'</th>'])
        ->assertSeeHtml('admin-dash-summary--3')
        ->assertSeeHtml('data-column="plays">5</td>');
});

it('shows a dash in every plays cell and says so when the plays read fails', function (): void {
    cpSince();
    cpUserToday('UZ');
    cpUserToday(null);
    $this->partialMock(DailyAnalyticsService::class, function ($mock): void {
        $mock->shouldReceive('countryPlays')->andThrow(new RuntimeException('down'));
    });
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertSeeHtml('data-bucket="unknown"')
        ->assertSee(__('admin.country_activity.plays_unavailable'))
        ->assertDontSee(__('admin.country_activity.plays_caption'));

    $html = Livewire::test(CountryActivityWidget::class)->html();

    expect(preg_match('/data-metric="plays">.*?<p class="admin-dash-summary__value">\s*—\s*<\/p>/s', $html))->toBe(1)
        ->and(substr_count($html, 'data-column="plays">—</td>'))->toBe(2)
        ->and(cpActivity('today')['plays']['available'])->toBeFalse();
});

it('notes a range with days that have no play data', function (): void {
    cpSince();
    cpPersisted($this->today->subDays(2), 'demo', 'tug_of_war', 'UZ', 7);
    $this->redis->failOn('pipeline');
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->call('setRange', '7d')
        ->assertSee(__('admin.country_activity.plays_7d'))
        ->assertSee(__('admin.country_activity.plays_incomplete'));
});

it('names guests in the card title once guest figures are shown', function (): void {
    config(['edugames.analytics.visitor_cookie_enabled' => true]);
    $this->redis->strings['analytics:guest-capture-since'] = '20261015';
    $this->redis->sketches['analytics:daily-active-guests:20261020:UZ'] = ['g:one' => true];
    $this->redis->sketches['analytics:daily-active-guests:20261020:all'] = ['g:one' => true];
    $this->redis->sets['analytics:daily-active-guest-countries:20261020']['UZ'] = true;
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertSee(__('admin.country_activity.titles_with_guests.today'));

    config(['edugames.analytics.visitor_cookie_enabled' => false]);
    $this->redis->strings = [];
    $this->redis->sketches = [];
    Cache::flush();

    Livewire::test(CountryActivityWidget::class)
        ->assertDontSee(__('admin.country_activity.titles_with_guests.today'));
});

it('names the scrolling country table and its keyboard region by the caption above it', function (): void {
    cpSince();
    cpUserToday('UZ');
    $this->actingAs($this->actor, 'admin');

    Livewire::test(CountryActivityWidget::class)
        ->assertSeeHtml('<p id="dash-country-caption" class="admin-dash-table__caption">'.e(__('admin.country_activity.table_caption')).'</p>')
        ->assertSeeHtml('<div class="admin-dash-table-scroll" role="region" tabindex="0" aria-labelledby="dash-country-caption">')
        ->assertSeeHtml('<table class="admin-dash-table" aria-labelledby="dash-country-caption">')
        ->assertDontSeeHtml('<caption');
});

it('leads every country status note with its icon', function (): void {
    cpSince();
    cpUserToday('UZ');
    $this->partialMock(DailyAnalyticsService::class, function ($mock): void {
        $mock->shouldReceive('countryPlays')->andThrow(new RuntimeException('down'));
    });
    $this->actingAs($this->actor, 'admin');

    $html = Livewire::test(CountryActivityWidget::class)->html();
    $warning = 'M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875';

    expect(preg_match('/<span class="admin-dash-caption__note admin-dash-caption__note--stale">\s*<svg[^>]*admin-dash-caption__note-icon[^>]*>\s*<path[^>]*d="'.preg_quote($warning, '/').'.*?<\/svg>\s*<span>'.preg_quote(e(__('admin.country_activity.plays_unavailable')), '/').'<\/span>/s', $html))->toBe(1)
        ->and(preg_match('/<span class="admin-dash-caption__note">\s*<svg[^>]*admin-dash-caption__note-icon[^>]*>.*?<\/svg>\s*<span>\s*'.preg_quote(e(__('admin.country_activity.as_of', ['time' => now()->format('H:i')])), '/').'/s', $html))->toBe(1)
        ->and(preg_match('/<span class="admin-dash-caption__note[^"]*">\s*<span>/', $html))->toBe(0);
});
