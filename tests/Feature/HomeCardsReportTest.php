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
    config()->set('home.cards.layout', 'daily');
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
            'opened_other|' => 5, 'opened_other|game:chess' => 3, 'opened_other|game:flags' => 4, 'opened_other|game:baraban' => 2,
        ],
        'games_random|hard|uz' => ['exposed|' => 40, 'clicked|' => 20, 'registered|' => 3],
        '||' => [
            'events_accepted|' => 900, 'events_ignored|' => 50,
            'events_refused_context_invalid|' => 20, 'events_refused_context_expired|' => 10, 'events_refused_event_invalid|' => 20,
            'events_card_refused_context_expired|' => 4, 'events_over_limit|' => 6,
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
        ['subjects_fixed', '0', '80', '0', '20', '100', '20.00 %'],
        ['subjects_random', '0', '90', '0', '10', '100', '20.00 %'],
        ['games_fixed', '200', '0', '0', '0', '200', '40.00 %'],
        ['games_random', '0', '60', '40', '0', '100', '20.00 %'],
    ])
        ->and($report['text'])->toContain('three degrees of freedom: p < 0.001.')
        ->and($figures[0])->toBe(['Figure', 'Group', 'Limit label', 'Browsers', 'Out of', 'Share', '95 % interval'])
        ->and($figures)->toHaveCount(1 + 15 * 4 * 5)
        ->and(homeCardRowsOf($figures, 'Clicked a card'))->toBe([
            ['Clicked a card', 'subjects_fixed', 'all', '10', '100', '10.00 %', '5.52 to 17.44 %'],
            ['Clicked a card', 'subjects_fixed', 'control', '0', '0', '–', '–'],
            ['Clicked a card', 'subjects_fixed', 'soft', '8', '80', '10.00 %', '5.15 to 18.51 %'],
            ['Clicked a card', 'subjects_fixed', 'hard', '0', '0', '–', '–'],
            ['Clicked a card', 'subjects_fixed', 'member', '2', '20', '10.00 %', '2.79 to 30.10 %'],
            ['Clicked a card', 'subjects_random', 'all', '20', '100', '20.00 %', '13.34 to 28.88 %'],
            ['Clicked a card', 'subjects_random', 'control', '0', '0', '–', '–'],
            ['Clicked a card', 'subjects_random', 'soft', '20', '90', '22.22 %', '14.87 to 31.85 %'],
            ['Clicked a card', 'subjects_random', 'hard', '0', '0', '–', '–'],
            ['Clicked a card', 'subjects_random', 'member', '0', '10', '0.00 %', '0.00 to 27.75 %'],
            ['Clicked a card', 'games_fixed', 'all', '30', '200', '15.00 %', '10.71 to 20.61 %'],
            ['Clicked a card', 'games_fixed', 'control', '30', '200', '15.00 %', '10.71 to 20.61 %'],
            ['Clicked a card', 'games_fixed', 'soft', '0', '0', '–', '–'],
            ['Clicked a card', 'games_fixed', 'hard', '0', '0', '–', '–'],
            ['Clicked a card', 'games_fixed', 'member', '0', '0', '–', '–'],
            ['Clicked a card', 'games_random', 'all', '50', '100', '50.00 %', '40.38 to 59.62 %'],
            ['Clicked a card', 'games_random', 'control', '0', '0', '–', '–'],
            ['Clicked a card', 'games_random', 'soft', '30', '60', '50.00 %', '37.74 to 62.26 %'],
            ['Clicked a card', 'games_random', 'hard', '20', '40', '50.00 %', '35.20 to 64.80 %'],
            ['Clicked a card', 'games_random', 'member', '0', '0', '–', '–'],
        ])
        ->and(homeCardRowsOf($figures, 'Registered', 'subjects_fixed'))->toBe([
            ['Registered', 'subjects_fixed', 'all', '4', '80', '5.00 %', '1.96 to 12.16 %'],
            ['Registered', 'subjects_fixed', 'control', '0', '0', '–', '–'],
            ['Registered', 'subjects_fixed', 'soft', '4', '80', '5.00 %', '1.96 to 12.16 %'],
            ['Registered', 'subjects_fixed', 'hard', '0', '0', '–', '–'],
            ['Registered', 'subjects_fixed', 'member', '0', '0', '–', '–'],
        ])
        ->and(homeCardRowsOf($figures, 'Registered', 'games_random', 'hard'))->toBe([['Registered', 'games_random', 'hard', '3', '40', '7.50 %', '2.58 to 19.86 %']])
        ->and(homeCardRowsOf($figures, 'Returned the next day', 'subjects_random', 'all'))->toBe([['Returned the next day', 'subjects_random', 'all', '25', '100', '25.00 %', '17.55 to 34.30 %']])
        ->and(homeCardRowsOf($figures, 'Finished a round', 'games_random', 'all'))->toBe([['Finished a round', 'games_random', 'all', '5', '100', '5.00 %', '2.15 to 11.18 %']])
        ->and(homeCardRowsOf($figures, 'Finished a round, jeopardy', 'games_random', 'all'))->toBe([['Finished a round, jeopardy', 'games_random', 'all', '5', '100', '5.00 %', '2.15 to 11.18 %']])
        ->and(homeCardRowsOf($figures, 'Finished a round', 'subjects_random', 'all'))->toBe([['Finished a round', 'subjects_random', 'all', '0', '100', '0.00 %', '0.00 to 3.70 %']])
        ->and(homeCardRowsOf($figures, 'Played 60 s, colors', 'games_fixed', 'all'))->toBe([['Played 60 s, colors', 'games_fixed', 'all', '5', '200', '2.50 %', '1.07 to 5.72 %']])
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
        ->and($order[1])->toBe(['Clicked a card', 'all', '70/200 35.00 %', '40/300 13.33 %', '+21.67', '+14.06 to +29.30'])
        ->and(homeCardRowsOf($order, 'Clicked a card', 'hard'))->toBe([['Clicked a card', 'hard', '20/40 50.00 %', '0/0 –', '–', '–']])
        ->and(homeCardRowsOf($order, 'Registered', 'all'))->toBe([['Registered', 'all', '3/190 1.58 %', '4/280 1.43 %', '+0.15', '-2.27 to +3.24']])
        ->and($list[0])->toBe(['Figure', 'Limit label', 'Games', 'Subjects', 'Difference, points', '95 % interval'])
        ->and($list[1])->toBe(['Clicked a card', 'all', '80/300 26.67 %', '30/200 15.00 %', '+11.67', '+4.36 to +18.46'])
        ->and($interaction[0])->toBe(['Figure', 'Limit label', 'Difference, points', '95 % interval'])
        ->and($interaction[1])->toBe(['Clicked a card', 'all', '+25.00', '+10.07 to +39.51'])
        ->and(homeCardRowsOf($interaction, 'Clicked a card', 'soft'))->toBe([['Clicked a card', 'soft', '–', '–']]);
});

it('prints repaired shares, answers, games outside the five and rounds of the four-group run', function (): void {
    homeCardStore($this, '2027-02-03', homeCardResult());
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-03']);
    $term = 'Uzbekistan school term';
    $repaired = homeCardTable($report, $term, 'Repaired: steps');
    $other = homeCardTable($report, $term, 'Opened a game outside');
    $rounds = homeCardTable($report, $term, 'Rounds, plain counts');

    expect($repaired[0])->toBe(['Group', 'Limit label', 'exposed', 'clicked', 'started', 'rounds_started', 'played_60s'])
        ->and(homeCardRowsOf($repaired, 'games_random', 'all'))->toBe([['games_random', 'all', '0/100 0.00 %', '6/50 12.00 %', '1/20 5.00 %', '5/50 10.00 %', '0/0 –']])
        ->and(homeCardRowsOf($repaired, 'games_random', 'soft'))->toBe([['games_random', 'soft', '0/60 0.00 %', '6/30 20.00 %', '1/20 5.00 %', '5/50 10.00 %', '0/0 –']])
        ->and(homeCardTable($report, $term, 'Messages received'))->toBe([
            ['Answer', 'Messages', 'Share'],
            ['accepted', '900', '90.00 %'],
            ['ignored', '50', '5.00 %'],
            ['refused, context_invalid', '20', '2.00 %'],
            ['refused, context_expired', '10', '1.00 %'],
            ['refused, event_invalid', '20', '2.00 %'],
            ['accepted, but its card part refused, context_invalid', '0', '0.00 %'],
            ['accepted, but its card part refused, context_expired', '4', '0.40 %'],
            ['steps not counted, over a limit on new keys', '6', ''],
        ])
        ->and(array_column(homeCardRowsOf($other, 'all'), 2))->toBe(['0', '0', '0', '5'])
        ->and(homeCardRowsOf($other, 'chess', 'games_random'))->toBe([['chess', 'games_random', '3', '100', '3.00 %', '1.03 to 8.45 %']])
        ->and(homeCardRowsOf($other, 'flags', 'games_random')[0][2])->toBe('4')
        ->and($other)->toHaveCount(1 + 10 * 4)
        ->and(array_values(array_unique(array_column(array_slice($other, 1), 0))))->toBe([
            'all', 'baraban', 'match_pairs', 'grouping', 'tickets', 'flags', 'memory', 'mental-arithmetic', 'speed_reading', 'chess',
        ])
        ->and(homeCardRowsOf($other, 'baraban', 'games_random'))->toBe([['baraban', 'games_random', '2', '100', '2.00 %', '0.55 to 7.00 %']])
        ->and($report['text'])->not->toContain('Click rate by')
        ->and(homeCardRowsOf($rounds, 'jeopardy', 'games_random'))->toBe([['jeopardy', 'games_random', '40', '25']])
        ->and(homeCardRowsOf($rounds, 'colors', 'games_random'))->toBe([['colors', 'games_random', '10', '0']])
        ->and($rounds)->toHaveCount(1 + 5 * 4)
        ->and($report['text'])->toContain('exploratory')
        ->toContain('It is not attention.')
        ->toContain('Only declared bots and the listed networks are left out.')
        ->toContain('An outage of the counting store marks no day');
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
            ['games_random', 'colors', 'all', '100', '40', '32/40 80.00 %', '16/32 50.00 %', '6/16 37.50 %', '6/40 15.00 %', '8/16 50.00 %', '8/40 20.00 %'],
            ['games_random', 'colors', 'control', '', '0', '0/0 –', '0/0 –', '0/0 –', '0/0 –', '0/0 –', '0/0 –'],
            ['games_random', 'colors', 'soft', '', '24', '18/24 75.00 %', '12/18 66.67 %', '6/12 50.00 %', '6/24 25.00 %', '8/12 66.67 %', '8/24 33.33 %'],
            ['games_random', 'colors', 'hard', '', '16', '14/16 87.50 %', '4/14 28.57 %', '0/4 0.00 %', '0/16 0.00 %', '0/4 0.00 %', '0/16 0.00 %'],
            ['games_random', 'colors', 'member', '', '0', '0/0 –', '0/0 –', '0/0 –', '0/0 –', '0/0 –', '0/0 –'],
        ])
        ->and($path)->toHaveCount(1 + 2 * 5)
        ->and($report['text'])->toContain('Compare a card with the same card in another group, not with another game.')
        ->toContain('Inside the two random groups this is an observation, not a ranking of games or slots.')
        ->not->toContain('Click rate by')
        ->and(homeCardTable($report, $term, 'Click rate of a card in a slot'))->toBe([
            ['Group', 'Card', 'Slot', 'Seen', 'Clicked', 'Share'],
            ['games_random', 'colors', '5', '80', '30', '37.50 %'],
            ['games_random', 'colors', '12', '20', '0', '0.00 %'],
            ['games_random', 'tug_math', '1', '100', '0', '0.00 %'],
        ])
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Repaired: steps', 1), 'games_random', 'all'))->toBe([['games_random', 'all', '4/40 10.00 %', '2/32 6.25 %', '0/16 0.00 %']])
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Repaired page views'), 'games_random'))->toBe([['games_random', '0/200 0.00 %', '6/30 20.00 %']])
        ->and(homeCardRowsOf($byDay, '2027-02-04', 'games_random', 'colors', 'all'))->toBe([
            ['2027-02-04', 'games_random', 'colors', 'all', '50', '20', '16/20 80.00 %', '8/16 50.00 %', '3/8 37.50 %', '3/20 15.00 %', '4/8 50.00 %', '4/20 20.00 %'],
        ])
        ->and(homeCardRowsOf($byLanguage, '2027-02-03', 'de', 'games_random', 'colors', 'all'))->toBe([
            ['2027-02-03', 'de', 'games_random', 'colors', 'all', '8', '7/8 87.50 %', '2/7 28.57 %', '0/2 0.00 %', '0/8 0.00 %', '0/2 0.00 %', '0/8 0.00 %'],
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
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Browsers in the cohort'), 'games_random'))->toBe([['games_random', '0', '3', '0', '0', '3', '100.00 %']])
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Clicked and not arrived'), 'games_random', 'colors', 'all')[0][4])->toBe('50003');
});

it('finds a second run outside the range it is asked for', function (): void {
    $rows = ['games_random|soft|uz' => ['exposed|' => 10]];
    homeCardStore($this, '2027-02-03', $rows);
    homeCardStore($this, '2027-02-10', $rows, ['run|run:one' => null, 'run|run:two' => 1]);
    $warning = 'This experiment has more than one run number. The run must end and start again under a new experiment id, because browsers would be counted twice.';
    $before = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-04']);
    $after = homeCardReport(['--from' => '2027-02-09', '--to' => '2027-02-10']);

    expect($before['text'])->toContain($warning)->toContain('Figures of browsers: 1 finished days.')
        ->and($after['text'])->toContain($warning)->not->toContain('finished days.')
        ->and(homeCardTable($after, 'Days left out', '')[2])->toBe(['2027-02-10', 'incomplete: new run', 'incomplete: new run']);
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
        ->and(homeCardRowsOf(homeCardTable($report, $health, 'Repaired: steps'), 'games_fixed', 'all')[0][3])->toBe('7/100 7.00 %')
        ->and(homeCardRowsOf(homeCardTable($report, $health, 'Repaired: steps', 1), 'games_fixed', 'all')[0][2])->toBe('1/50 2.00 %')
        ->and(homeCardRowsOf(homeCardTable($report, $health, 'Repaired page views'), 'games_fixed')[0][1])->toBe('8/200 4.00 %')
        ->and(homeCardRowsOf(homeCardTable($report, $health, 'Messages received'), 'refused, context_invalid'))->toBe([['refused, context_invalid', '7', '7.00 %']])
        ->and(homeCardTable($report, $health, 'Page views where a pool fell short'))->toBe([['Group', 'Pool', 'Page views'], ['games_fixed', 'jeopardy_math', '5']]);
});

it('prints a p-value on the side of the limit where it lies', function (array $browsers, string $p): void {
    homeCardStore($this, '2027-02-03', array_combine(
        ['subjects_fixed|soft|uz', 'subjects_random|soft|uz', 'games_fixed|soft|uz', 'games_random|soft|uz'],
        array_map(fn (int $count): array => ['exposed|' => $count], $browsers),
    ));
    $text = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-03'])['text'];
    preg_match_all('/^Chi-square test .*$/m', $text, $lines);

    expect($lines[0])->toBe(array_fill(0, 2, 'Chi-square test against 25 % each, three degrees of freedom: p '.$p.'. Below 0.001 the groups are not equal beyond chance.'));
})->with([
    '0.000997 is below' => [[1090, 910, 1006, 994], '< 0.001'],
    '0.001008 is not' => [[1090, 910, 1005, 995], '= 0.0010'],
]);

it('keeps a day of a second run out of the first 48 hours', function (): void {
    $expose = function (string $browser, string $day): void {
        $this->cards->send($browser, $this->cards->context($browser, $day), [['event' => 'exposed']])->assertOk();
    };
    $this->cards->at('2027-02-03 10:00:00');
    $expose('one', '20270203');
    $this->cards->at('2027-02-10 00:05:00')->fold();
    Redis::del(...$this->cards->keys('home-cards:*'));

    $this->cards->at('2027-02-11 10:00:00');
    $expose('two', '20270211');
    $expose('three', '20270211');
    $this->cards->at('2027-02-12 00:05:00')->fold();
    $report = homeCardReport(['--from' => '2027-02-03']);

    expect($this->cards->stored('2027-02-11')['five_games_daily|soft|ru'])->toMatchArray(['exposed|' => 2])
        ->and(homeCardRowsOf(homeCardTable($report, 'Days left out', ''), '2027-02-11'))->toBe([['2027-02-11', 'incomplete: new run', 'incomplete: new run']])
        ->and(preg_match('/^Days: .*$/m', $report['text'], $days))->toBe(1)
        ->and($days[0])->toBe('Days: 2027-02-03.')
        ->and(array_column(homeCardTable($report, 'Health of the run', 'Browsers in the cohort'), 5))->toBe(['all', '1']);
});

it('splits a range at the start of term and adds nothing over it', function (): void {
    $this->cards->at('2027-02-01 10:00:00');
    homeCardStore($this, '2027-01-17', ['games_random|soft|uz' => ['exposed|' => 10, 'clicked|' => 1]], ['folded_through|' => 20270131]);
    homeCardStore($this, '2027-01-18', ['games_random|soft|uz' => ['exposed|' => 200, 'clicked|' => 100]], ['folded_through|' => 20270131]);
    $report = homeCardReport(['--from' => '2027-01-17', '--to' => '2027-01-18']);
    $clicked = fn (string $period): array => array_slice(homeCardRowsOf(homeCardTable($report, $period, 'Out of the browsers'), 'Clicked a card', 'games_random', 'all')[0], 3, 3);

    expect($clicked('Uzbekistan school holiday, 2027-01-17 to 2027-01-17'))->toBe(['1', '10', '10.00 %'])
        ->and($clicked('Uzbekistan school term, 2027-01-18 to 2027-01-18'))->toBe(['100', '200', '50.00 %']);
});

it('names the day and the pool of a replaced card, and the sets missing today', function (): void {
    $official = User::factory()->create();
    config()->set('edugames.official_sets.owner_id', $official->id);
    config()->set('home.cards.pools', ['jeopardy' => ['math' => ['uz' => ['set-one', 'set-two', 'set-three', 'set-four']]]]);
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
        ->toContain('2027-02-03: pool jeopardy_math fell short on 7 page views.')
        ->toContain('Today every set of the manifest is offered.');

    $sets[0]->update(['visibility' => 'private']);
    $sets[1]->update(['language' => 'ru']);
    $sets[2]->update(['items_count' => 9]);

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

it('reads nothing of another experiment on the same day', function (): void {
    $empty = 'substituted|pool:jeopardy_math';
    homeCardStore($this, '2027-02-03', ['games_random|soft|uz' => ['exposed|' => 40], 'games_random||' => [$empty => 9]], ['incomplete|' => 1, 'run|run:one' => null, 'run|run:other' => 1]);
    DB::table('daily_home_card_stats')->update(['experiment' => 'another']);
    homeCardStore($this, '2027-02-03', ['games_random|soft|uz' => ['exposed|' => 7], 'games_random||' => [$empty => 2]]);
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-03']);

    expect($report['text'])->toContain('Figures of browsers: 1 finished days.')
        ->toContain('pool jeopardy_math fell short on 2 page views.')
        ->not->toContain('more than one run number')
        ->and(collect($report['tables'])->flatten(1)->pluck('rows')->flatten(1)->contains(fn (array $row): bool => in_array('7', $row, true)))->toBeTrue()
        ->and(collect($report['tables'])->flatten(1)->pluck('rows')->flatten(1)->contains(fn (array $row): bool => in_array('47', $row, true)))->toBeFalse();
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
        ->and(homeCardRowsOf($path, 'five_games_daily', 'true_false_math', 'all'))->toBe([
            ['five_games_daily', 'true_false_math', 'all', '1', '1', '1/1 100.00 %', '1/1 100.00 %', '1/1 100.00 %', '1/1 100.00 %', '1/1 100.00 %', '1/1 100.00 %'],
        ])
        ->and(homeCardRowsOf($path, 'five_games_daily', 'odd_one_out_math', 'all'))->toBe([
            ['five_games_daily', 'odd_one_out_math', 'all', '1', '1', '0/1 0.00 %', '0/0 –', '0/0 –', '0/1 0.00 %', '0/0 –', '0/1 0.00 %'],
        ])
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Out of the browsers'), 'Finished a round, true_false', 'five_games_daily', 'all')[0][3])->toBe('1')
        ->and(homeCardRowsOf(homeCardTable($report, $term, 'Rounds, plain counts'), 'true_false', 'five_games_daily'))->toBe([['true_false', 'five_games_daily', '3', '3']]);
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
    ])->and($report['text'])->toContain('This experiment has more than one run number.');
});

/**
 * @return array<string, array<string, int>>
 */
function homeCardDaily(): array
{
    return [
        'five_games_daily|soft|uz' => [
            'exposed|' => 10, 'clicked|' => 6, 'started|' => 3, 'started|game:baraban' => 3,
            'rounds_started|game:baraban' => 7, 'rounds_finished|game:baraban' => 1,
            'opened_other|' => 1, 'opened_other|game:chess' => 1,
            'card_clicked|card:tug_math' => 5, 'card_started|card:tug_math' => 4, 'card_played_60s|card:tug_math' => 1, 'card_finished|card:tug_math' => 2,
            'card_clicked|card:tug_chemistry' => 3, 'card_started|card:tug_chemistry' => 1,
            'card_clicked|card:true_false_other' => 2, 'card_started|card:true_false_other' => 2, 'card_finished|card:true_false_other' => 1,
            'card_clicked|card:baraban_math' => 4, 'card_arrived|card:baraban_math' => 4, 'card_started|card:baraban_math' => 3,
            'card_played_60s|card:baraban_math' => 2, 'card_finished|card:baraban_math' => 1,
        ],
        'five_games_daily|hard|de' => [
            'card_clicked|card:baraban_other' => 2, 'card_started|card:baraban_other' => 2, 'card_played_60s|card:baraban_other' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:tug_math:1' => 40, 'slot_clicked|card_slot:tug_math:1' => 10,
            'slot_seen|card_slot:tug_chemistry:2' => 10, 'slot_clicked|card_slot:tug_chemistry:2' => 5,
            'slot_seen|card_slot:true_false_other:2' => 10, 'slot_clicked|card_slot:true_false_other:2' => 1,
            'slot_seen|card_slot:odd_one_out_math:3' => 8, 'slot_seen|card_slot:jeopardy_math:4' => 4,
            'slot_seen|card_slot:baraban_math:5' => 20, 'slot_clicked|card_slot:baraban_math:5' => 5,
            'slot_seen|card_slot:baraban_other:12' => 30, 'slot_clicked|card_slot:baraban_other:12' => 3,
        ],
    ];
}

it('prints the one-look run without groups to compare, with clicks by game and by place', function (): void {
    homeCardStore($this, '2027-02-03', homeCardResult());
    DB::table('daily_home_card_stats')->update(['experiment' => 'the-old-run']);
    homeCardStore($this, '2027-02-03', homeCardDaily());
    $report = homeCardReport(['--from' => '2027-02-03', '--to' => '2027-02-03', '--cards' => true, '--daily' => true]);
    $term = 'Uzbekistan school term';
    $figures = homeCardTable($report, $term, 'Out of the browsers that saw the cards');
    $names = array_values(array_unique(array_column(array_slice($figures, 1), 0)));
    $rounds = homeCardTable($report, $term, 'Rounds, plain counts');
    $path = homeCardTable($report, $term, 'Clicked and not arrived');
    $places = array_map(fn (int $place): array => [(string) $place, '0', '0', '–'], range(1, 12));
    $places[0] = ['1', '40', '10', '25.00 %'];
    $places[1] = ['2', '20', '6', '30.00 %'];
    $places[2] = ['3', '8', '0', '0.00 %'];
    $places[3] = ['4', '4', '0', '0.00 %'];
    $places[4] = ['5', '20', '5', '25.00 %'];
    $places[11] = ['12', '30', '3', '10.00 %'];

    expect(homeCardTable($report, $term, 'Browsers in the cohort'))->toBe([
        ['Group', 'control', 'soft', 'hard', 'member', 'all', 'Share'],
        ['five_games_daily', '0', '10', '0', '0', '10', '100.00 %'],
    ])
        ->and($report['text'])->not->toContain('Chi-square')
        ->not->toContain('Order:')
        ->not->toContain('Card list:')
        ->not->toContain('Interaction:')
        ->not->toContain('games_random')
        ->not->toContain('subjects_fixed')
        ->not->toContain('Compare a card with')
        ->not->toContain('random groups')
        ->toContain('Cards of one page view are not independent, and a game stands in two or three places of a page. Clicked counts a card once for a page view, opened counts every opening. The row tug_of_war holds the demo cards too.')
        ->toContain('Click rate of a card in a slot, out of the page views where that slot was seen. A pair that is not listed was never seen.')
        ->toContain('Opened a game whose rounds are not counted, out of the browsers that saw the cards:')
        ->and($names)->toBe([
            'Clicked a card',
            'Played 60 s', 'Played 60 s, tug_of_war', 'Played 60 s, colors', 'Played 60 s, true_false', 'Played 60 s, jeopardy', 'Played 60 s, odd_one_out', 'Played 60 s, baraban',
            'Finished a round', 'Finished a round, tug_of_war', 'Finished a round, colors', 'Finished a round, true_false', 'Finished a round, jeopardy', 'Finished a round, odd_one_out',
            'Registered', 'Returned the next day',
        ])
        ->and(homeCardTable($report, $term, 'Opened a game whose'))->toHaveCount(1 + 9)
        ->and(homeCardRowsOf($rounds, 'baraban'))->toBe([['baraban', 'five_games_daily', '7', '–']])
        ->and($rounds)->toHaveCount(1 + 6)
        ->and(homeCardTable($report, $term, 'Click rate by game'))->toBe([
            ['Game', 'Seen', 'Clicked', 'Share', 'Started / opened', 'Played 60 s / started', 'Finished / started'],
            ['tug_of_war', '50', '15', '30.00 %', '5/8 62.50 %', '1/5 20.00 %', '2/5 40.00 %'],
            ['true_false', '10', '1', '10.00 %', '2/2 100.00 %', '0/2 0.00 %', '1/2 50.00 %'],
            ['odd_one_out', '8', '0', '0.00 %', '0/0 –', '0/0 –', '0/0 –'],
            ['jeopardy', '4', '0', '0.00 %', '0/0 –', '0/0 –', '0/0 –'],
            ['baraban', '50', '8', '16.00 %', '5/6 83.33 %', '3/5 60.00 %', '–'],
        ])
        ->and(homeCardTable($report, $term, 'Click rate by place'))->toBe([['Place', 'Seen', 'Clicked', 'Share'], ...$places])
        ->and(homeCardRowsOf($path, 'five_games_daily', 'baraban_math', 'all'))->toBe([
            ['five_games_daily', 'baraban_math', 'all', '20', '4', '4/4 100.00 %', '3/4 75.00 %', '2/3 66.67 %', '2/4 50.00 %', '–', '–'],
        ])
        ->and(array_slice(homeCardRowsOf($path, 'five_games_daily', 'baraban_other', 'all')[0], 9))->toBe(['–', '–'])
        ->and(array_slice(homeCardRowsOf($path, 'five_games_daily', 'tug_math', 'all')[0], 9))->toBe(['2/4 50.00 %', '2/5 40.00 %'])
        ->and(array_slice(homeCardRowsOf(homeCardTable($report, $term, 'Path of a card by day'), '2027-02-03', 'five_games_daily', 'baraban_math', 'all')[0], 10))->toBe(['–', '–'])
        ->and(array_slice(homeCardRowsOf(homeCardTable($report, $term, 'The same by the language'), '2027-02-03', 'de', 'five_games_daily', 'baraban_other', 'all')[0], 10))->toBe(['–', '–']);
});

it('prints the presses in the hero by item below everything else, and changes nothing above', function (): void {
    homeCardStore($this, '2027-02-02', []);
    homeCardStore($this, '2027-02-03', homeCardDaily());
    homeCardStore($this, '2027-02-04', [], ['incomplete|' => 1]);
    config(['home.hero.count_until' => '2027-02-16']);
    $options = ['--from' => '2027-02-03', '--to' => '2027-02-04'];
    $heading = 'Presses in the hero, 2027-02-03 to 2027-02-04';
    $before = homeCardReport($options)['text'];
    $press = fn (string $date, string $item, int $value, ?string $experiment = null) => DB::table('daily_home_card_stats')->insert([
        'stat_date' => $date, 'experiment' => $experiment ?? $this->cards->id, 'metric' => 'hero_pressed', 'dimension' => $item, 'value' => $value,
    ]);
    $press('2027-02-02', 'search', 100);
    $press('2027-02-03', 'search', 4);
    $press('2027-02-04', 'search', 5);
    $press('2027-02-05', 'search', 1000);
    $press('2027-02-03', 'game:tug_of_war', 12);
    $press('2027-02-03', 'pause', 1);
    $press('2027-02-03', 'pause', 30, 'five-games-other');
    $report = homeCardReport($options);

    expect($before)->toEndWith($heading."\nLast day counted: 2027-02-16.\nNo presses.\n")
        ->and(strstr($report['text'], $heading, true))->toBe(strstr($before, $heading, true))
        ->and(array_key_last($report['tables']))->toBe($heading)
        ->and(homeCardTable($report, $heading, 'Plain counts of every folded day'))->toBe([
            ['Item', 'Presses', 'Largest day'], ['game:tug_of_war', '12', '12'], ['search', '9', '5'], ['pause', '1', '1'],
        ]);
});

it('takes a run with one old group for the four-group run', function (): void {
    homeCardStore($this, '2027-02-03', ['subjects_fixed|soft|uz' => ['exposed|' => 10]]);
    homeCardStore($this, '2027-02-04', ['five_games_daily|soft|uz' => ['exposed|' => 10]]);
    $text = homeCardReport(['--from' => '2027-02-04', '--to' => '2027-02-04'])['text'];

    expect($text)->toContain('Chi-square test')->not->toContain('Click rate by');
});
