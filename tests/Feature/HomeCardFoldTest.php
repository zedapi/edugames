<?php

use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Home\HomeCardFold;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\Support\HomeCardRun;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('games.stats.store', 'array');
    $this->cards = HomeCardRun::start($this)->at('2027-02-03 10:00:00');
    config()->set('home.cards.layout', 'daily');
});

afterEach(function (): void {
    Sleep::fake(false);
    $this->cards->stop();
});

function homeCardVisitOn(Tests\TestCase $test, string $moment, string $browser = 'one'): void
{
    $test->cards->at($moment);
    $day = str_replace('-', '', substr($moment, 0, 10));
    $test->cards->send($browser, $test->cards->context($browser, $day), [['event' => 'exposed'], ['event' => 'opened', 'game' => 'chess']])->assertOk();
}

function homeCardFoldAt(Tests\TestCase $test, string $moment): void
{
    $test->cards->at($moment)->fold();
}

/**
 * @param  array<string, int>  $state
 * @return array<string, array<string, int>>
 */
function homeCardVisitStored(array $state, int $browsers = 1): array
{
    return HomeCardRun::sorted([
        'five_games_daily|soft|ru' => ['exposed|' => $browsers, 'opened_other|' => $browsers, 'opened_other|game:chess' => $browsers],
        '||' => ['events_accepted|' => 2 * $browsers, ...$state],
    ]);
}

function homeCardRunNumber(Tests\TestCase $test): string
{
    return (string) Redis::get($test->cards->key('run'));
}

it('writes the counters and the state of a day, and the same again without a change', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    $run = 'run|run:'.homeCardRunNumber($this);
    $this->cards->at('2027-02-04 00:05:00');
    $expected = homeCardVisitStored(['folded_through|' => 20270203, 'cut|' => 0, 'incomplete|' => 0, $run => 1]);

    expect(app(DailyAnalyticsService::class)->flushRecent()['home_cards'])->toBe(8)
        ->and($this->cards->stored('2027-02-03'))->toBe($expected)
        ->and(app(DailyAnalyticsService::class)->flushRecent()['home_cards'])->toBe(8)
        ->and($this->cards->stored('2027-02-03'))->toBe($expected)
        ->and(DB::table('daily_home_card_stats')->count())->toBe(8);
});

it('keeps the item of a press in the hero', function (): void {
    config()->set('home.hero.count_until', '2027-02-16');
    $press = fn (string $item): array => ['event' => 'hero_pressed', 'item' => $item];
    $this->cards->send('one', null, [$press('game:mental-arithmetic'), $press('arrow')])->assertOk();
    $this->cards->send('two', null, [$press('game:mental-arithmetic')])->assertOk();
    homeCardFoldAt($this, '2027-02-04 00:05:00');

    $stored = $this->cards->stored('2027-02-03');

    expect(array_keys($stored))->toBe(['||'])
        ->and(array_filter($stored['||'], fn (string $name): bool => str_starts_with($name, 'hero_pressed|'), ARRAY_FILTER_USE_KEY))
        ->toBe(['hero_pressed|arrow' => 1, 'hero_pressed|game:mental-arithmetic' => 2]);
});

it('is finished once the last day of the window is folded', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    $run = 'run|run:'.homeCardRunNumber($this);
    homeCardFoldAt($this, '2027-02-04 00:05:00');
    $this->cards->at('2027-02-09 23:59:59');
    $this->cards->send('one', null, [['event' => 'played_60s', 'game' => 'colors']])->assertOk();
    $this->cards->fold();

    expect($this->cards->stored('2027-02-03')['||']['folded_through|'])->toBe(20270208);

    homeCardFoldAt($this, '2027-02-10 00:00:00');

    expect($this->cards->stored('2027-02-03'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'opened_other|' => 1, 'opened_other|game:chess' => 1,
            'started|' => 1, 'repaired_started|' => 1, 'started|game:colors' => 1,
            'played_60s|' => 1, 'played_60s|game:colors' => 1,
        ],
        '||' => ['events_accepted|' => 2, 'folded_through|' => 20270209, 'cut|' => 0, 'incomplete|' => 0, $run => 1],
    ]));
});

it('marks a day whose counters no longer agree, for good, and lowers nothing', function (Closure $lose): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00', 'one');
    homeCardVisitOn($this, '2027-02-03 11:00:00', 'two');
    homeCardFoldAt($this, '2027-02-04 00:05:00');
    $before = $this->cards->stored('2027-02-03');
    $hash = Redis::hGetAll($this->cards->key('count:20270203'));
    $number = homeCardRunNumber($this);

    expect($before['||']['incomplete|'])->toBe(0);

    $lose($this->cards);
    homeCardFoldAt($this, '2027-02-05 00:05:00');
    $after = $this->cards->stored('2027-02-03');

    expect($after['||']['incomplete|'])->toBe(1)
        ->and($after['five_games_daily|soft|ru'])->toBe($before['five_games_daily|soft|ru'])
        ->and($after['||']['events_accepted|'])->toBe(4);

    Redis::del($this->cards->key('count:20270203'));
    Redis::hMSet($this->cards->key('count:20270203'), $hash);
    Redis::set($this->cards->key('run'), $number);
    homeCardFoldAt($this, '2027-02-10 00:05:00');

    expect($this->cards->stored('2027-02-03')['||']['incomplete|'])->toBe(1);
})->with([
    'a lower value' => [fn (HomeCardRun $cards) => Redis::hIncrBy($cards->key('count:20270203'), 'five_games_daily|soft|ru|exposed|', -1)],
    'a counter that is gone' => [fn (HomeCardRun $cards) => Redis::hDel($cards->key('count:20270203'), 'five_games_daily|soft|ru|opened_other|game:chess')],
    'the counter hash is gone' => [fn (HomeCardRun $cards) => Redis::del($cards->key('count:20270203'))],
    'the run number is gone' => [fn (HomeCardRun $cards) => Redis::del($cards->key('run'))],
    'another run number' => [fn (HomeCardRun $cards) => Redis::set($cards->key('run'), 'ffffffffffffffff')],
    'the counters have no run number' => [fn (HomeCardRun $cards) => Redis::hDel($cards->key('count:20270203'), '__run')],
]);

it('marks a day that is counted again under a second run number, even with higher counters', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    $first = homeCardRunNumber($this);
    homeCardFoldAt($this, '2027-02-04 00:05:00');
    Redis::del(...array_values($this->cards->keys('home-cards:*')));
    homeCardVisitOn($this, '2027-02-03 12:00:00', 'one');
    homeCardVisitOn($this, '2027-02-03 12:00:00', 'two');
    $second = homeCardRunNumber($this);
    homeCardFoldAt($this, '2027-02-05 00:05:00');

    expect($second)->not->toBe($first)
        ->and($this->cards->stored('2027-02-03'))->toBe(homeCardVisitStored(
            ['folded_through|' => 20270204, 'cut|' => 0, 'incomplete|' => 1, 'run|run:'.$first => 1, 'run|run:'.$second => 1],
            browsers: 2,
        ));
});

it('keeps a finished day finished when its hash has expired', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    $run = 'run|run:'.homeCardRunNumber($this);
    homeCardFoldAt($this, '2027-02-10 00:05:00');
    Redis::del($this->cards->key('count:20270203'));
    homeCardFoldAt($this, '2027-02-11 00:05:00');

    expect($this->cards->stored('2027-02-03'))->toBe(homeCardVisitStored(['folded_through|' => 20270210, 'cut|' => 0, 'incomplete|' => 0, $run => 1]));
});

it('marks a day whose hash is gone one day before its window was folded', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    homeCardFoldAt($this, '2027-02-09 00:05:00');
    Redis::del($this->cards->key('count:20270203'));
    homeCardFoldAt($this, '2027-02-10 00:05:00');

    expect($this->cards->stored('2027-02-03')['||']['incomplete|'])->toBe(1);
});

it('cuts the open days when the switch goes off, for good, and leaves the finished ones', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00', 'one');
    homeCardVisitOn($this, '2027-02-08 10:00:00', 'two');
    $run = 'run|run:'.homeCardRunNumber($this);
    homeCardFoldAt($this, '2027-02-10 00:05:00');
    homeCardVisitOn($this, '2027-02-10 10:00:00', 'three');
    config()->set('home.cards.enabled', false);
    homeCardFoldAt($this, '2027-02-11 00:05:00');

    expect($this->cards->stored('2027-02-03'))->toBe(homeCardVisitStored(['folded_through|' => 20270209, 'cut|' => 0, 'incomplete|' => 0, $run => 1]))
        ->and($this->cards->stored('2027-02-08'))->toBe(homeCardVisitStored(['folded_through|' => 20270209, 'cut|' => 1, 'incomplete|' => 0, $run => 1]))
        ->and($this->cards->stored('2027-02-10'))->toBe(homeCardVisitStored(['cut|' => 1, 'incomplete|' => 0, $run => 1]));

    config()->set('home.cards.enabled', true);
    homeCardFoldAt($this, '2027-02-17 00:05:00');

    expect($this->cards->stored('2027-02-08'))->toBe(homeCardVisitStored(['folded_through|' => 20270216, 'cut|' => 1, 'incomplete|' => 0, $run => 1]))
        ->and($this->cards->stored('2027-02-10')['||']['cut|'])->toBe(1);
});

it('folds every experiment with data and cuts the open days of the one that is not current', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    $firstRun = 'run|run:'.homeCardRunNumber($this);
    homeCardFoldAt($this, '2027-02-04 00:05:00');
    $second = $this->cards->id.'-b';
    config()->set('home.cards.experiment.id', $second);
    homeCardVisitOn($this, '2027-02-04 10:00:00', 'one');
    homeCardVisitOn($this, '2027-02-04 10:00:00', 'two');
    $secondRun = 'run|run:'.Redis::get('home-cards:'.$second.':run');
    homeCardFoldAt($this, '2027-02-05 00:05:00');

    expect($this->cards->stored('2027-02-03'))->toBe(homeCardVisitStored(['folded_through|' => 20270203, 'cut|' => 1, 'incomplete|' => 0, $firstRun => 1]))
        ->and($this->cards->stored('2027-02-04'))->toBe([])
        ->and($this->cards->stored('2027-02-04', $second))->toBe(homeCardVisitStored(['folded_through|' => 20270204, 'cut|' => 0, 'incomplete|' => 0, $secondRun => 1], browsers: 2))
        ->and($this->cards->stored('2027-02-03', $second))->toBe([]);
});

it('reaches fourteen days back after missed runs and no further', function (string $moment, bool $written): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    homeCardFoldAt($this, $moment);

    expect($this->cards->stored('2027-02-03') !== [])->toBe($written);

    if ($written) {
        expect($this->cards->stored('2027-02-03')['||'])->toMatchArray(['folded_through|' => 20270216, 'cut|' => 0, 'incomplete|' => 0]);
    }
})->with(['the fourteenth day' => ['2027-02-17 00:05:00', true], 'the fifteenth day' => ['2027-02-18 00:05:00', false]]);

it('folds the same days whatever date the command is given', function (string $date): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    $run = 'run|run:'.homeCardRunNumber($this);
    homeCardVisitOn($this, '2027-02-04 09:00:00', 'two');
    $this->cards->fold($date);

    expect($this->cards->stored('2027-02-03'))->toBe(homeCardVisitStored(['folded_through|' => 20270203, 'cut|' => 0, 'incomplete|' => 0, $run => 1]))
        ->and($this->cards->stored('2027-02-04'))->toBe([]);
})->with(['yesterday', 'today', '2027-01-05']);

it('writes nothing for a day that was never written', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    homeCardFoldAt($this, '2027-02-10 00:05:00');

    expect(DB::table('daily_home_card_stats')->distinct()->pluck('stat_date')->all())->toBe(['2027-02-03']);
});

it('writes and marks nothing while Redis is away', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    homeCardFoldAt($this, '2027-02-04 00:05:00');
    $stored = $this->cards->stored('2027-02-03');
    $this->cards->at('2027-02-05 00:05:00')->breakRedis();
    $warnings = $this->cards->warnings();

    expect(app(DailyAnalyticsService::class)->flushRecent()['home_cards'])->toBe(0)
        ->and(array_column($warnings->getArrayCopy(), 1))->toBe(['home_cards.fold_unavailable'])
        ->and($this->cards->stored('2027-02-03'))->toBe($stored);

    $this->cards->repairRedis();
    $this->cards->fold();

    expect($this->cards->stored('2027-02-03')['||'])->toMatchArray(['folded_through|' => 20270204, 'incomplete|' => 0]);
});

it('leaves out only the day whose counters answer with an error', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    homeCardVisitOn($this, '2027-02-04 10:00:00', 'two');
    homeCardFoldAt($this, '2027-02-05 00:05:00');
    $stored = $this->cards->stored('2027-02-04');
    Redis::del($this->cards->key('count:20270204'));
    Redis::set($this->cards->key('count:20270204'), 'broken');
    $warnings = $this->cards->warnings();
    homeCardFoldAt($this, '2027-02-06 00:05:00');

    expect($this->cards->stored('2027-02-04'))->toBe($stored)
        ->and($this->cards->stored('2027-02-03')['||']['folded_through|'])->toBe(20270205)
        ->and(array_column($warnings->getArrayCopy(), 1))->toBe(['home_cards.fold_unavailable']);
});

it('writes a day of more than one batch whole or not at all', function (): void {
    $counters = [];

    foreach (range(1, 1100) as $number) {
        $counters['five_games_daily|||slot_seen|card_slot:card_'.$number.':1'] = $number;
    }

    Redis::set($this->cards->key('run'), 'aaaaaaaaaaaaaaaa');
    Redis::sAdd('home-cards:experiments', $this->cards->id);
    Redis::hMSet($this->cards->key('count:20270203'), ['__run' => 'aaaaaaaaaaaaaaaa', ...$counters]);
    $writes = 0;
    DB::listen(function ($query) use (&$writes): void {
        if (str_contains($query->sql, 'insert into "daily_home_card_stats"') && ++$writes === 2) {
            throw new RuntimeException('the second batch fails');
        }
    });
    homeCardFoldAt($this, '2027-02-04 00:05:00');

    expect($writes)->toBe(2)
        ->and($this->cards->stored('2027-02-03'))->toBe([]);

    $this->cards->fold();
    $stored = $this->cards->stored('2027-02-03');

    expect($stored['five_games_daily||'])->toHaveCount(1100)
        ->and(array_sum($stored['five_games_daily||']))->toBe(605550)
        ->and($stored['||'])->toBe(['cut|' => 0, 'folded_through|' => 20270203, 'incomplete|' => 0, 'run|run:aaaaaaaaaaaaaaaa' => 1]);
});

it('keeps the other figures of the day when the step of the cards fails', function (): void {
    $this->mock(HomeCardFold::class)->shouldReceive('run')->once()->andThrow(new RuntimeException('no table'));

    expect(app(DailyAnalyticsService::class)->flushRecent())->toBe([
        'game_stats' => 0,
        'user_activities' => 0,
        'country_stats' => 0,
        'user_countries' => 0,
        'guest_countries' => 0,
        'guest_experiments' => 21,
        'home_cards' => 0,
    ]);
});

it('waits for a fold that is running and writes nothing beside it', function (): void {
    homeCardVisitOn($this, '2027-02-03 10:00:00');
    $this->cards->at('2027-02-04 00:05:00');
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::store('array')->lock('analytics:flush:home-cards', 600);
    $lock->get();

    expect(app(DailyAnalyticsService::class)->flushRecent()['home_cards'])->toBe(0)
        ->and($this->cards->stored('2027-02-03'))->toBe([]);

    $lock->release();

    expect(app(DailyAnalyticsService::class)->flushRecent()['home_cards'])->toBe(8);
});

it('holds one row for an identity, under the named index, without an empty key column', function (): void {
    $row = [
        'stat_date' => '2027-02-03', 'experiment' => 'run', 'variant' => 'five_games_daily', 'gate_variant' => 'soft',
        'locale' => 'ru', 'metric' => 'exposed', 'dimension' => '', 'value' => 1,
    ];
    $unique = array_values(array_filter(Schema::getIndexes('daily_home_card_stats'), fn (array $index): bool => $index['unique'] && ! $index['primary']));
    DB::table('daily_home_card_stats')->insert($row);

    expect(array_column($unique, 'columns', 'name'))->toBe([
        'dhcs_identity_unique' => ['stat_date', 'experiment', 'variant', 'gate_variant', 'locale', 'metric', 'dimension'],
    ])
        ->and(fn () => DB::table('daily_home_card_stats')->insert($row))->toThrow(QueryException::class);

    foreach (['stat_date', 'experiment', 'variant', 'gate_variant', 'locale', 'metric', 'dimension'] as $column) {
        expect(fn () => DB::table('daily_home_card_stats')->insert([...$row, 'metric' => 'clicked', $column => null]))->toThrow(QueryException::class);
    }

    DB::table('daily_home_card_stats')->insert(['stat_date' => '2027-02-04', 'value' => 18446744073]);
    $defaults = DB::table('daily_home_card_stats')->where('stat_date', '2027-02-04')->first(['experiment', 'variant', 'gate_variant', 'locale', 'metric', 'dimension']);

    expect((array) $defaults)->toBe(['experiment' => '', 'variant' => '', 'gate_variant' => '', 'locale' => '', 'metric' => '', 'dimension' => '']);
});

it('creates the table and its unique key each only when it is missing', function (): void {
    $migration = require database_path('migrations/2026_12_24_180000_create_daily_home_card_stats_table.php');
    $keys = fn (): array => array_values(array_diff(array_column(Schema::getIndexes('daily_home_card_stats'), 'name'), ['primary']));
    DB::table('daily_home_card_stats')->insert(['stat_date' => '2027-02-03', 'value' => 7]);

    $migration->up();

    expect($keys())->toBe(['dhcs_identity_unique']);

    Schema::table('daily_home_card_stats', fn (Blueprint $table) => $table->dropUnique('dhcs_identity_unique'));
    $migration->up();

    expect($keys())->toBe(['dhcs_identity_unique'])
        ->and(DB::table('daily_home_card_stats')->pluck('value')->all())->toBe([7]);

    $migration->down();
    $migration->down();

    expect(Schema::hasTable('daily_home_card_stats'))->toBeFalse();

    $migration->up();

    expect($keys())->toBe(['dhcs_identity_unique']);
});
