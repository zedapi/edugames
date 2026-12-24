<?php

use App\Models\ContentSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Support\HomeCardRun;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('games.stats.store', 'array');
    $this->pools = config('home.cards.pools');
    config()->set('home.cards.pools', []);
    $this->cards = HomeCardRun::start($this)->at('2027-02-20 10:00:00');
});

afterEach(function (): void {
    $this->cards->stop();
});

/**
 * @param  array<string, array<string, int>>  $rows
 * @param  array<string, int>  $state
 */
function homeCardStore(Tests\TestCase $test, string $date, array $rows, array $state = []): void
{
    $rows['||'] = [
        ...($rows['||'] ?? []),
        ...array_filter(['folded_through|' => 20270219, 'cut|' => 0, 'incomplete|' => 0, 'run|run:one' => 1, ...$state], fn (?int $value): bool => $value !== null),
    ];

    foreach ($rows as $group => $values) {
        [$variant, $gate, $locale] = explode('|', $group);

        foreach ($values as $name => $value) {
            [$metric, $dimension] = explode('|', $name);
            DB::table('daily_home_card_stats')->insert([
                'stat_date' => $date, 'experiment' => $test->cards->id, 'variant' => $variant, 'gate_variant' => $gate,
                'locale' => $locale, 'metric' => $metric, 'dimension' => $dimension, 'value' => $value,
            ]);
        }
    }
}

/**
 * @param  array<string, mixed>  $options
 * @return array{text: string, tables: array<string, list<array{caption: string, rows: list<list<string>>}>>}
 */
function homeCardReport(array $options = [], int $exit = 0): array
{
    expect(Artisan::call('home-cards:report', $options))->toBe($exit);

    $text = Artisan::output();
    $tables = [];
    [$heading, $caption, $rows, $gap] = ['', '', null, false];

    foreach ([...explode("\n", $text), ''] as $line) {
        if (str_starts_with($line, '|')) {
            $rows[] = array_map(trim(...), explode('|', trim($line, '|')));

            continue;
        }

        if (str_starts_with($line, '+')) {
            continue;
        }

        if ($rows !== null) {
            $tables[$heading][] = ['caption' => $caption, 'rows' => $rows];
            $rows = null;
        }

        if (trim($line) === '') {
            $gap = true;

            continue;
        }

        if ($gap) {
            $heading = $line;
            $gap = false;
        }

        $caption = $line;
    }

    return ['text' => $text, 'tables' => $tables];
}

/**
 * @param  array{text: string, tables: array<string, list<array{caption: string, rows: list<list<string>>}>>}  $report
 * @return list<list<string>>
 */
function homeCardTable(array $report, string $heading, string $caption, int $number = 0): array
{
    $found = [];

    foreach ($report['tables'] as $name => $tables) {
        foreach ($tables as $table) {
            if (str_starts_with($name, $heading) && str_starts_with($table['caption'], $caption)) {
                $found[] = $table['rows'];
            }
        }
    }

    return $found[$number] ?? throw new RuntimeException("No table {$heading} / {$caption} / {$number}");
}

/**
 * @param  list<list<string>>  $table
 * @return list<list<string>>
 */
function homeCardRowsOf(array $table, string ...$first): array
{
    return array_values(array_filter($table, fn (array $row): bool => array_slice($row, 0, count($first)) === $first));
}

/**
 * @return array<string, array<string, int>>
 */
function homeCardResult(): array
{
    return [
        'subjects_fixed|soft|uz' => ['exposed|' => 50, 'clicked|' => 5, 'registered|' => 4],
        'subjects_fixed|soft|ru' => ['exposed|' => 30, 'clicked|' => 3],
        'subjects_fixed|member|uz' => ['exposed|' => 20, 'clicked|' => 2],
        'subjects_random|soft|uz' => ['exposed|' => 90, 'clicked|' => 20, 'returned|' => 25],
        'subjects_random|member|uz' => ['exposed|' => 10],
        'games_fixed|control|uz' => ['exposed|' => 200, 'clicked|' => 30, 'played_60s|' => 5, 'played_60s|game:colors' => 5],
        'games_random|soft|uz' => [
            'exposed|' => 60, 'clicked|' => 30, 'repaired_clicked|' => 6,
            'started|' => 20, 'repaired_started|' => 1, 'started|game:jeopardy' => 20,
            'rounds_started|game:jeopardy' => 40, 'rounds_started|game:colors' => 10, 'repaired_rounds_started|' => 5,
            'rounds_finished|game:jeopardy' => 25,
            'finished|' => 5, 'finished|game:jeopardy' => 5,
            'opened_other|' => 5, 'opened_other|game:chess' => 3, 'opened_other|game:flags' => 4,
        ],
        'games_random|hard|uz' => ['exposed|' => 40, 'clicked|' => 20, 'registered|' => 3],
        '||' => [
            'events_accepted|' => 900, 'events_ignored|' => 50,
            'events_refused_context_invalid|' => 20, 'events_refused_context_expired|' => 10, 'events_refused_event_invalid|' => 20,
            'events_card_refused_context_expired|' => 4,
        ],
    ];
}

it('prints every figure of the groups against a table worked out by hand', function (): void {
    homeCardStore($this, '2027-02-03', homeCardResult());
    $before = DB::table('daily_home_card_stats')->orderBy('id')->get();
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-03']);
    $term = 'Uzbekistan school term, 2027-02-03 to 2027-02-03';
    $sizes = homeCardTable($report, $term, 'Browsers in the cohort');
    $figures = homeCardTable($report, $term, 'Out of the browsers that saw the cards');

    expect($sizes)->toBe([
        ['Group', 'control', 'soft', 'hard', 'member', 'all', 'Share'],
        ['subjects_fixed', '0', '80', '0', '20', '100', '20.0 %'],
        ['subjects_random', '0', '90', '0', '10', '100', '20.0 %'],
        ['games_fixed', '200', '0', '0', '0', '200', '40.0 %'],
        ['games_random', '0', '60', '40', '0', '100', '20.0 %'],
    ])
        ->and($report['text'])->toContain('three degrees of freedom: p < 0.0001.')
        ->and($figures[0])->toBe(['Figure', 'Group', 'Limit label', 'Browsers', 'Out of', 'Share', '95 % interval'])
        ->and($figures)->toHaveCount(1 + 15 * 4 * 5)
        ->and(homeCardRowsOf($figures, 'Clicked a card'))->toBe([
            ['Clicked a card', 'subjects_fixed', 'all', '10', '100', '10.0 %', '5.5 to 17.4 %'],
            ['Clicked a card', 'subjects_fixed', 'control', '0', '0', '–', '–'],
            ['Clicked a card', 'subjects_fixed', 'soft', '8', '80', '10.0 %', '5.2 to 18.5 %'],
            ['Clicked a card', 'subjects_fixed', 'hard', '0', '0', '–', '–'],
            ['Clicked a card', 'subjects_fixed', 'member', '2', '20', '10.0 %', '2.8 to 30.1 %'],
            ['Clicked a card', 'subjects_random', 'all', '20', '100', '20.0 %', '13.3 to 28.9 %'],
            ['Clicked a card', 'subjects_random', 'control', '0', '0', '–', '–'],
            ['Clicked a card', 'subjects_random', 'soft', '20', '90', '22.2 %', '14.9 to 31.8 %'],
            ['Clicked a card', 'subjects_random', 'hard', '0', '0', '–', '–'],
            ['Clicked a card', 'subjects_random', 'member', '0', '10', '0.0 %', '0.0 to 27.8 %'],
            ['Clicked a card', 'games_fixed', 'all', '30', '200', '15.0 %', '10.7 to 20.6 %'],
            ['Clicked a card', 'games_fixed', 'control', '30', '200', '15.0 %', '10.7 to 20.6 %'],
            ['Clicked a card', 'games_fixed', 'soft', '0', '0', '–', '–'],
            ['Clicked a card', 'games_fixed', 'hard', '0', '0', '–', '–'],
            ['Clicked a card', 'games_fixed', 'member', '0', '0', '–', '–'],
            ['Clicked a card', 'games_random', 'all', '50', '100', '50.0 %', '40.4 to 59.6 %'],
            ['Clicked a card', 'games_random', 'control', '0', '0', '–', '–'],
            ['Clicked a card', 'games_random', 'soft', '30', '60', '50.0 %', '37.7 to 62.3 %'],
            ['Clicked a card', 'games_random', 'hard', '20', '40', '50.0 %', '35.2 to 64.8 %'],
            ['Clicked a card', 'games_random', 'member', '0', '0', '–', '–'],
        ])
        ->and(homeCardRowsOf($figures, 'Registered', 'subjects_fixed'))->toBe([
            ['Registered', 'subjects_fixed', 'all', '4', '80', '5.0 %', '2.0 to 12.2 %'],
            ['Registered', 'subjects_fixed', 'control', '0', '0', '–', '–'],
            ['Registered', 'subjects_fixed', 'soft', '4', '80', '5.0 %', '2.0 to 12.2 %'],
            ['Registered', 'subjects_fixed', 'hard', '0', '0', '–', '–'],
            ['Registered', 'subjects_fixed', 'member', '0', '0', '–', '–'],
        ])
        ->and(homeCardRowsOf($figures, 'Registered', 'games_random', 'hard'))->toBe([['Registered', 'games_random', 'hard', '3', '40', '7.5 %', '2.6 to 19.9 %']])
        ->and(homeCardRowsOf($figures, 'Returned the next day', 'subjects_random', 'all'))->toBe([['Returned the next day', 'subjects_random', 'all', '25', '100', '25.0 %', '17.5 to 34.3 %']])
        ->and(homeCardRowsOf($figures, 'Finished a round', 'games_random', 'all'))->toBe([['Finished a round', 'games_random', 'all', '5', '100', '5.0 %', '2.2 to 11.2 %']])
        ->and(homeCardRowsOf($figures, 'Finished a round, jeopardy', 'games_random', 'all'))->toBe([['Finished a round, jeopardy', 'games_random', 'all', '5', '100', '5.0 %', '2.2 to 11.2 %']])
        ->and(homeCardRowsOf($figures, 'Finished a round', 'subjects_random', 'all'))->toBe([['Finished a round', 'subjects_random', 'all', '0', '100', '0.0 %', '0.0 to 3.7 %']])
        ->and(homeCardRowsOf($figures, 'Played 60 s, colors', 'games_fixed', 'all'))->toBe([['Played 60 s, colors', 'games_fixed', 'all', '5', '200', '2.5 %', '1.1 to 5.7 %']])
        ->and(array_values(array_unique(array_column(array_slice($figures, 1), 0))))->toBe([
            'Clicked a card',
            'Played 60 s', 'Played 60 s, tug_of_war', 'Played 60 s, colors', 'Played 60 s, true_false', 'Played 60 s, jeopardy', 'Played 60 s, odd_one_out',
            'Finished a round', 'Finished a round, tug_of_war', 'Finished a round, colors', 'Finished a round, true_false', 'Finished a round, jeopardy', 'Finished a round, odd_one_out',
            'Registered', 'Returned the next day',
        ])
        ->and(DB::table('daily_home_card_stats')->orderBy('id')->get())->toEqual($before);
});

it('compares two sides by adding browsers, never shares', function (): void {
    homeCardStore($this, '2027-02-03', homeCardResult());
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-03']);
    $term = 'Uzbekistan school term';
    $order = homeCardTable($report, $term, 'Order:');
    $list = homeCardTable($report, $term, 'Card list:');
    $interaction = homeCardTable($report, $term, 'Interaction:');

    expect($order[0])->toBe(['Figure', 'Limit label', 'Random', 'Fixed', 'Difference, points', '95 % interval'])
        ->and($order[1])->toBe(['Clicked a card', 'all', '70/200 35.0 %', '40/300 13.3 %', '+21.7', '+14.1 to +29.3'])
        ->and(homeCardRowsOf($order, 'Clicked a card', 'hard'))->toBe([['Clicked a card', 'hard', '20/40 50.0 %', '0/0 –', '–', '–']])
        ->and(homeCardRowsOf($order, 'Registered', 'all'))->toBe([['Registered', 'all', '3/190 1.6 %', '4/280 1.4 %', '+0.2', '-2.3 to +3.2']])
        ->and($list[0])->toBe(['Figure', 'Limit label', 'Games', 'Subjects', 'Difference, points', '95 % interval'])
        ->and($list[1])->toBe(['Clicked a card', 'all', '80/300 26.7 %', '30/200 15.0 %', '+11.7', '+4.4 to +18.5'])
        ->and($interaction[0])->toBe(['Figure', 'Limit label', 'Difference, points', '95 % interval'])
        ->and($interaction[1])->toBe(['Clicked a card', 'all', '+25.0', '+10.3 to +39.7'])
        ->and(homeCardRowsOf($interaction, 'Clicked a card', 'soft'))->toBe([['Clicked a card', 'soft', '–', '–']]);
});

it('prints repaired shares, answers, games outside the five and rounds', function (): void {
    homeCardStore($this, '2027-02-03', homeCardResult());
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-03']);
    $term = 'Uzbekistan school term';
    $repaired = homeCardTable($report, $term, 'Repaired: steps');
    $other = homeCardTable($report, $term, 'Opened a game outside');
    $rounds = homeCardTable($report, $term, 'Rounds, plain counts');

    expect($repaired[0])->toBe(['Group', 'Limit label', 'exposed', 'clicked', 'started', 'rounds_started', 'played_60s'])
        ->and(homeCardRowsOf($repaired, 'games_random', 'all'))->toBe([['games_random', 'all', '0/100 0.0 %', '6/50 12.0 %', '1/20 5.0 %', '5/50 10.0 %', '0/0 –']])
        ->and(homeCardRowsOf($repaired, 'games_random', 'soft'))->toBe([['games_random', 'soft', '0/60 0.0 %', '6/30 20.0 %', '1/20 5.0 %', '5/50 10.0 %', '0/0 –']])
        ->and(homeCardTable($report, $term, 'Messages received'))->toBe([
            ['Answer', 'Messages', 'Share'],
            ['accepted', '900', '90.0 %'],
            ['ignored', '50', '5.0 %'],
            ['refused, context_invalid', '20', '2.0 %'],
            ['refused, context_expired', '10', '1.0 %'],
            ['refused, event_invalid', '20', '2.0 %'],
            ['accepted, but its card part refused, context_invalid', '0', '0.0 %'],
            ['accepted, but its card part refused, context_expired', '4', '0.4 %'],
        ])
        ->and(array_column(homeCardRowsOf($other, 'all'), 2))->toBe(['0', '0', '0', '5'])
        ->and(homeCardRowsOf($other, 'chess', 'games_random'))->toBe([['chess', 'games_random', '3', '100', '3.0 %', '1.0 to 8.5 %']])
        ->and(homeCardRowsOf($other, 'flags', 'games_random')[0][2])->toBe('4')
        ->and($other)->toHaveCount(1 + 10 * 4)
        ->and(homeCardRowsOf($rounds, 'jeopardy', 'games_random'))->toBe([['jeopardy', 'games_random', '40', '25']])
        ->and(homeCardRowsOf($rounds, 'colors', 'games_random'))->toBe([['colors', 'games_random', '10', '0']])
        ->and($rounds)->toHaveCount(1 + 5 * 4)
        ->and($report['text'])->toContain('exploratory')
        ->toContain('It is not attention.')
        ->toContain('Only declared bots and the listed networks are left out.');
});

/**
 * @return array<string, array<string, int>>
 */
function homeCardPath(): array
{
    return [
        'games_random|soft|uz' => [
            'exposed|' => 10,
            'card_clicked|card:colors' => 12, 'card_arrived|card:colors' => 9, 'card_started|card:colors' => 6,
            'card_played_60s|card:colors' => 3, 'card_finished|card:colors' => 4,
            'repaired_card_clicked|' => 2, 'repaired_card_arrived|' => 1,
        ],
        'games_random|hard|de' => ['card_clicked|card:colors' => 8, 'card_arrived|card:colors' => 7, 'card_started|card:colors' => 2],
        'games_random||' => [
            'slot_seen|card_slot:colors:5' => 40, 'slot_seen|card_slot:colors:12' => 10, 'slot_seen|card_slot:tug_math:1' => 50,
            'slot_clicked|card_slot:colors:5' => 15, 'repaired_slot_clicked|' => 3,
        ],
    ];
}

it('prints the path of a card, its slots, and the same by day and by language', function (): void {
    homeCardStore($this, '2027-02-03', homeCardPath());
    homeCardStore($this, '2027-02-04', homeCardPath());
    $options = ['--from' => '2027-02-03', '--to' => '2027-02-04'];
    $plain = homeCardReport($options);
    $report = homeCardReport([...$options, '--cards' => true, '--daily' => true]);
    $term = 'Uzbekistan school term';
    $path = homeCardTable($report, $term, 'Clicked and not arrived');
    $byDay = homeCardTable($report, $term, 'Path of a card by day');
    $byLanguage = homeCardTable($report, $term, 'The same by the language');

    expect($path[0])->toBe([
        'Group', 'Card', 'Limit label', 'Seen', 'Clicked', 'Arrived / clicked', 'Started / arrived',
        'Played 60 s / started', 'Played 60 s / clicked', 'Finished / started', 'Finished / clicked',
    ])
        ->and(homeCardRowsOf($path, 'games_random', 'colors'))->toBe([
            ['games_random', 'colors', 'all', '100', '40', '32/40 80.0 %', '16/32 50.0 %', '6/16 37.5 %', '6/40 15.0 %', '8/16 50.0 %', '8/40 20.0 %'],
            ['games_random', 'colors', 'control', '', '0', '0/0 –', '0/0 –', '0/0 –', '0/0 –', '0/0 –', '0/0 –'],
            ['games_random', 'colors', 'soft', '', '24', '18/24 75.0 %', '12/18 66.7 %', '6/12 50.0 %', '6/24 25.0 %', '8/12 66.7 %', '8/24 33.3 %'],
            ['games_random', 'colors', 'hard', '', '16', '14/16 87.5 %', '4/14 28.6 %', '0/4 0.0 %', '0/16 0.0 %', '0/4 0.0 %', '0/16 0.0 %'],
            ['games_random', 'colors', 'member', '', '0', '0/0 –', '0/0 –', '0/0 –', '0/0 –', '0/0 –', '0/0 –'],
        ])
        ->and($path)->toHaveCount(1 + 4 * 12 * 5)
        ->and(homeCardTable($report, $term, 'Click rate of a card in a slot'))->toBe([
            ['Group', 'Card', 'Slot', 'Seen', 'Clicked', 'Share'],
            ['games_random', 'colors', '5', '80', '30', '37.5 %'],
            ['games_random', 'colors', '12', '20', '0', '0.0 %'],
            ['games_random', 'tug_math', '1', '100', '0', '0.0 %'],
        ])
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Repaired: steps', 1), 'games_random', 'all'))->toBe([['games_random', 'all', '4/40 10.0 %', '2/32 6.3 %', '0/16 0.0 %']])
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Repaired page views'), 'games_random'))->toBe([['games_random', '0/200 0.0 %', '6/30 20.0 %']])
        ->and(homeCardRowsOf($byDay, '2027-02-04', 'games_random', 'colors', 'all'))->toBe([
            ['2027-02-04', 'games_random', 'colors', 'all', '50', '20', '16/20 80.0 %', '8/16 50.0 %', '3/8 37.5 %', '3/20 15.0 %', '4/8 50.0 %', '4/20 20.0 %'],
        ])
        ->and(homeCardRowsOf($byLanguage, '2027-02-03', 'de', 'games_random', 'colors', 'all'))->toBe([
            ['2027-02-03', 'de', 'games_random', 'colors', 'all', '8', '7/8 87.5 %', '2/7 28.6 %', '0/2 0.0 %', '0/8 0.0 %', '0/2 0.0 %', '0/8 0.0 %'],
        ])
        ->and(homeCardRowsOf($byLanguage, '2027-02-03', 'uz', 'games_random', 'colors', 'all')[0][5])->toBe('12')
        ->and($plain['text'])->not->toContain('Path of a card');
});

it('leaves each unfinished day out of the totals and names its reason', function (): void {
    $rows = fn (int $browsers): array => ['games_random|soft|uz' => ['exposed|' => $browsers, 'card_clicked|card:colors' => $browsers]];
    homeCardStore($this, '2027-02-03', $rows(1));
    homeCardStore($this, '2027-02-05', $rows(20), ['incomplete|' => 1]);
    homeCardStore($this, '2027-02-06', $rows(300), ['cut|' => 1]);
    homeCardStore($this, '2027-02-07', $rows(4000), ['run|run:one' => null, 'run|run:two' => 1]);
    homeCardStore($this, '2027-02-08', $rows(50000), ['folded_through|' => 20270213]);
    homeCardStore($this, '2027-02-09', $rows(600000), ['folded_through|' => 20270210]);
    homeCardStore($this, '2027-02-10', $rows(7000000), ['folded_through|' => null]);
    homeCardStore($this, '2027-02-11', $rows(2), ['folded_through|' => 20270217]);
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-11', '--cards' => true]);
    $term = 'Uzbekistan school term';
    $cut = 'pending for good: the experiment was switched off inside the window';

    expect(homeCardTable($report, 'Days left out of the totals', ''))->toBe([
        ['Day', 'Figures of browsers', 'Cards and slots'],
        ['2027-02-04', 'no data', 'no data'],
        ['2027-02-05', 'incomplete', 'incomplete'],
        ['2027-02-06', $cut, $cut],
        ['2027-02-07', 'incomplete: new run', 'incomplete: new run'],
        ['2027-02-08', 'pending: open until the end of 2027-02-14 is folded', 'complete'],
        ['2027-02-09', 'pending: open until the end of 2027-02-15 is folded', 'pending: open until the end of 2027-02-11 is folded'],
        ['2027-02-10', 'pending: open until the end of 2027-02-16 is folded', 'pending: open until the end of 2027-02-12 is folded'],
    ])
        ->and($report['text'])->toContain('Figures of browsers: 2 finished days.')
        ->toContain('Cards and slots: 3 finished days.')
        ->toContain('The run must end and start again under a new experiment id, because browsers would be counted twice.')
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Browsers in the cohort'), 'games_random'))->toBe([['games_random', '0', '3', '0', '0', '3', '100.0 %']])
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Clicked and not arrived'), 'games_random', 'colors', 'all')[0][4])->toBe('50003');
});

it('has no totals without a finished day', function (): void {
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-04']);

    expect($report['text'])->toContain('No finished day for the figures of browsers, so no totals.')
        ->toContain('No finished day for the cards and slots, so no totals.')
        ->and(array_keys($report['tables']))->toBe(['Days left out of the totals'])
        ->and(homeCardTable($report, 'Days left out', '')[1])->toBe(['2027-02-03', 'no data', 'no data']);
});

it('gives the first 48 hours their figures while every day is pending', function (): void {
    $rows = [
        'subjects_fixed|soft|uz' => ['exposed|' => 1062],
        'subjects_random|soft|uz' => ['exposed|' => 938],
        'games_fixed|soft|uz' => ['exposed|' => 1008, 'clicked|' => 100, 'repaired_clicked|' => 7, 'card_clicked|card:colors' => 50, 'repaired_card_clicked|' => 1],
        'games_random|soft|uz' => ['exposed|' => 992],
        'games_fixed||' => ['substituted|pool:jeopardy_math' => 5, 'slot_seen|card_slot:colors:5' => 200, 'repaired_slot_seen|' => 8],
        '||' => ['events_accepted|' => 93, 'events_refused_context_invalid|' => 7],
    ];
    homeCardStore($this, '2027-02-18', $rows, ['folded_through|' => 20270219]);
    homeCardStore($this, '2027-02-19', ['subjects_fixed|soft|uz' => ['exposed|' => 5000]], ['incomplete|' => 1]);
    $report = homeCardReport(['--from' => '2027-02-18']);
    $health = 'Health of the run, unfinished days included';

    expect($report['text'])->toContain('Days: 2027-02-18.')
        ->toContain('three degrees of freedom: p = 0.0500.')
        ->toContain('No finished day for the figures of browsers, so no totals.')
        ->and(array_column(homeCardTable($report, $health, 'Browsers in the cohort'), 5))->toBe(['all', '1062', '938', '1008', '992'])
        ->and(homeCardRowsOf(homeCardTable($report, $health, 'Repaired: steps'), 'games_fixed', 'all')[0][3])->toBe('7/100 7.0 %')
        ->and(homeCardRowsOf(homeCardTable($report, $health, 'Repaired: steps', 1), 'games_fixed', 'all')[0][2])->toBe('1/50 2.0 %')
        ->and(homeCardRowsOf(homeCardTable($report, $health, 'Repaired page views'), 'games_fixed')[0][1])->toBe('8/200 4.0 %')
        ->and(homeCardRowsOf(homeCardTable($report, $health, 'Messages received'), 'refused, context_invalid'))->toBe([['refused, context_invalid', '7', '7.0 %']])
        ->and(homeCardTable($report, $health, 'Pool cards replaced'))->toBe([['Group', 'Pool', 'Page views'], ['games_fixed', 'jeopardy_math', '5']]);
});

it('splits a range at the start of term and adds nothing over it', function (): void {
    $this->cards->at('2027-02-01 10:00:00');
    homeCardStore($this, '2027-01-17', ['games_random|soft|uz' => ['exposed|' => 10, 'clicked|' => 1]], ['folded_through|' => 20270131]);
    homeCardStore($this, '2027-01-18', ['games_random|soft|uz' => ['exposed|' => 200, 'clicked|' => 100]], ['folded_through|' => 20270131]);
    $report = homeCardReport(['--from' => '2027-01-17', '--to' => '2027-01-18']);
    $clicked = fn (string $period): array => array_slice(homeCardRowsOf(homeCardTable($report, $period, 'Out of the browsers'), 'Clicked a card', 'games_random', 'all')[0], 3, 3);

    expect($clicked('Uzbekistan school holiday, 2027-01-17 to 2027-01-17'))->toBe(['1', '10', '10.0 %'])
        ->and($clicked('Uzbekistan school term, 2027-01-18 to 2027-01-18'))->toBe(['100', '200', '50.0 %']);
});

it('names the day and the pool of a replaced card, and the sets missing today', function (): void {
    $official = User::factory()->create();
    config()->set('edugames.official_sets.owner_id', $official->id);
    config()->set('home.cards.pools', ['jeopardy_math' => ['game' => 'jeopardy', 'sources' => ['uz' => ['set-one', 'set-two', 'set-three', 'set-four']]]]);
    $sets = array_map(fn (string $source): ContentSet => ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $official->id,
        'type' => 'game_questions',
        'title' => $source,
        'language' => 'uz',
        'visibility' => 'public',
        'status' => 'published',
        'config' => ['game_key' => 'jeopardy', 'supported_games' => ['jeopardy'], 'official_source' => $source],
        'items_count' => 20,
        'plays_count' => 0,
    ]), ['set-one', 'set-two', 'set-three', 'set-four']);
    $rows = ['games_fixed||' => ['substituted|pool:jeopardy_math' => 5], 'games_random||' => ['substituted|pool:jeopardy_math' => 2]];
    homeCardStore($this, '2027-02-03', $rows, ['incomplete|' => 1]);
    $options = ['--from' => '2027-02-03', '--to' => '2027-02-04'];

    expect(homeCardReport($options)['text'])
        ->toContain('2027-02-03: pool jeopardy_math was empty on 7 page views. An empty pool ends the run.')
        ->toContain('Today every set of the manifest is offered.');

    $sets[0]->update(['visibility' => 'private']);
    $sets[1]->update(['language' => 'ru']);
    $sets[2]->update(['items_count' => 19]);

    expect(homeCardReport($options)['text'])
        ->toContain('Missing today from pool jeopardy_math, uz: set-one, set-two, set-three.')
        ->not->toContain('Today every set of the manifest is offered.')
        ->and(homeCardReport(['--from' => '2027-02-04', '--to' => '2027-02-04'])['text'])->toContain('No day in this range has a counted replacement of a pool card.');
});

it('reads the experiment and the days it is given, and the last 28 days without any', function (): void {
    homeCardStore($this, '2027-02-03', ['games_random|soft|uz' => ['exposed|' => 7]]);

    expect(homeCardReport()['text'])->toContain('experiment '.$this->cards->id.', cohort days 2027-01-23 to 2027-02-19.')
        ->toContain('Figures of browsers: 1 finished days.')
        ->and(homeCardReport(['--experiment' => 'another'])['text'])->toContain('experiment another, cohort days')
        ->not->toContain('finished days.')
        ->and(homeCardReport(['--from' => '2027-02-05', '--to' => '2027-02-04'], 1)['text'])->toContain('--from is after --to.')
        ->and(homeCardReport(['--from' => '2027-02-30'], 1)['text'])->toContain('--from must be a date')
        ->and(homeCardReport(['--to' => 'today'], 1)['text'])->toContain('--to must be a date');
});

it('carries one played opening from the requests to one line of the report', function (): void {
    config()->set('home.cards.pools', $this->pools);
    $this->cards->at('2027-02-03 10:00:00');
    $context = $this->cards->context('one', '20270203');
    $card = ['slot' => 2, 'visit' => str_repeat('a1', 16)];
    $round = fn (string $id): array => ['game' => 'true_false', 'round' => str_repeat($id, 16)];

    $this->cards->send('one', $context, [
        ['event' => 'exposed'], ['event' => 'seen', 'slots' => [1, 2]], ['event' => 'click', ...$card],
        ['event' => 'arrived', ...$card], ['event' => 'round_started', ...$round('01'), ...$card],
        ['event' => 'played_60s', 'game' => 'true_false'], ['event' => 'card_played_60s', 'game' => 'true_false', ...$card],
        ['event' => 'finished', ...$round('01'), ...$card],
        ['event' => 'arrived', ...$card], ['event' => 'round_started', ...$round('02'), ...$card], ['event' => 'finished', ...$round('02'), ...$card],
    ])->assertOk();
    $this->cards->send('one', null, [
        ['event' => 'round_started', ...$round('03')], ['event' => 'finished', ...$round('03')],
    ])->assertOk();
    $this->cards->send('two', $this->cards->context('two', '20270203'), [['event' => 'exposed'], ['event' => 'click', 'slot' => 3, 'visit' => str_repeat('d4', 16)]])->assertOk();
    $this->cards->at('2027-02-09 00:05:00')->fold();
    $options = ['--from' => '2027-02-03', '--to' => '2027-02-04', '--cards' => true];
    $term = 'Uzbekistan school term';
    $pending = homeCardReport($options);
    $this->cards->at('2027-02-10 00:05:00')->fold();
    $report = homeCardReport($options);
    $path = homeCardTable($report, $term, 'Clicked and not arrived');

    expect(homeCardTable($pending, 'Days left out', '')[1])->toBe(['2027-02-03', 'pending: open until the end of 2027-02-09 is folded', 'complete'])
        ->and(homeCardRowsOf($path, 'games_random', 'true_false_math', 'all'))->toBe([
            ['games_random', 'true_false_math', 'all', '1', '1', '1/1 100.0 %', '1/1 100.0 %', '1/1 100.0 %', '1/1 100.0 %', '1/1 100.0 %', '1/1 100.0 %'],
        ])
        ->and(homeCardRowsOf($path, 'games_random', 'odd_one_out_math', 'all'))->toBe([
            ['games_random', 'odd_one_out_math', 'all', '1', '1', '0/1 0.0 %', '0/0 –', '0/0 –', '0/1 0.0 %', '0/0 –', '0/1 0.0 %'],
        ])
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Out of the browsers'), 'Finished a round, true_false', 'games_random', 'all')[0][3])->toBe('1')
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Rounds, plain counts'), 'true_false', 'games_random'))->toBe([['true_false', 'games_random', '3', '3']]);
});

it('prints what the fold found for a lost run number, and counts neither run', function (): void {
    foreach (['2027-02-03' => 'one', '2027-02-05' => 'two'] as $date => $browser) {
        $this->cards->at($date.' 10:00:00');
        $this->cards->send($browser, $this->cards->context($browser, str_replace('-', '', $date)), [['event' => 'exposed']])->assertOk();

        if ($browser === 'one') {
            Redis::del($this->cards->key('run'), $this->cards->keys('home-cards:*:cohort:*')[0]);
        }
    }

    $this->cards->at('2027-02-12 00:05:00')->fold();
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-05']);

    expect(homeCardTable($report, 'Days left out', ''))->toBe([
        ['Day', 'Figures of browsers', 'Cards and slots'],
        ['2027-02-03', 'incomplete', 'incomplete'],
        ['2027-02-04', 'no data', 'no data'],
        ['2027-02-05', 'incomplete: new run', 'incomplete: new run'],
    ])->and($report['text'])->toContain('This range has more than one run number.');
});
