<?php

use App\Models\User;
use App\Services\Home\HomeCardStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Redis as RedisClient;
use Tests\Support\HomeCardRun;

uses(RefreshDatabase::class);

const HOME_CARD_VISIT = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
const HOME_CARD_ROUND = 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2';

beforeEach(function (): void {
    $this->cards = HomeCardRun::start($this)->at('2027-02-03 10:00:00');
    config()->set('home.cards.layout', 'daily');
});

afterEach(function (): void {
    $this->cards->stop();
});

/**
 * @return array<string, array<string, mixed>>
 */
function homeCardOpening(): array
{
    $visit = ['slot' => 2, 'visit' => HOME_CARD_VISIT];
    $game = ['game' => 'true_false'];
    $round = [...$game, 'round' => HOME_CARD_ROUND];

    return [
        'exposed' => ['event' => 'exposed'],
        'seen' => ['event' => 'seen', 'slots' => [1, 2, 3]],
        'click' => ['event' => 'click', ...$visit],
        'arrived' => ['event' => 'arrived', ...$visit],
        'round_started' => ['event' => 'round_started', ...$round, ...$visit],
        'played_60s' => ['event' => 'played_60s', ...$game],
        'card_played_60s' => ['event' => 'card_played_60s', ...$game, ...$visit],
        'finished' => ['event' => 'finished', ...$round, ...$visit],
    ];
}

/**
 * @return array<string, array<string, int>>
 */
function homeCardOpeningCounted(): array
{
    return [
        'five_games_daily|soft|ru' => [
            'exposed|' => 1,
            'clicked|' => 1,
            'started|' => 1,
            'started|game:true_false' => 1,
            'rounds_started|game:true_false' => 1,
            'played_60s|' => 1,
            'played_60s|game:true_false' => 1,
            'finished|' => 1,
            'finished|game:true_false' => 1,
            'rounds_finished|game:true_false' => 1,
            'card_clicked|card:true_false_math' => 1,
            'card_arrived|card:true_false_math' => 1,
            'card_started|card:true_false_math' => 1,
            'card_played_60s|card:true_false_math' => 1,
            'card_finished|card:true_false_math' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:tug_math:1' => 1,
            'slot_seen|card_slot:true_false_math:2' => 1,
            'slot_seen|card_slot:odd_one_out_math:3' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1,
        ],
        '||' => ['events_accepted|' => 8],
    ];
}

/**
 * @param  array<string, array<string, int>>  $changes
 * @return array<string, array<string, int>>
 */
function homeCardChanged(array $changes): array
{
    $counted = homeCardOpeningCounted();

    foreach ($changes as $group => $counters) {
        $counted[$group] = array_filter([...$counted[$group], ...$counters]);
    }

    return HomeCardRun::sorted($counted);
}

function homeCardSend(Tests\TestCase $test, string $names, string|int $browser = 'one'): void
{
    $context = $test->cards->context($browser, '20270203');

    foreach (explode(' ', $names) as $name) {
        $test->cards->send($browser, $context, [homeCardOpening()[$name]])->assertOk();
    }
}

it('counts one opening once in every step, sent message by message or in one request', function (): void {
    homeCardSend($this, 'exposed seen click arrived round_started played_60s card_played_60s finished');

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted(homeCardOpeningCounted()));

    $this->cards->send('two', $this->cards->context('two', '20270203'), array_values(homeCardOpening()))
        ->assertOk()
        ->assertExactJson(['accepted' => 8, 'ignored' => 0, 'refused' => 0, 'cohort' => $this->cards->id.'|20270203']);

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted(array_map(
        fn (array $group): array => array_map(fn (int $count): int => $count * 2, $group),
        homeCardOpeningCounted(),
    )));
});

it('counts a single message, and the same message again, as the step and the steps it proves', function (string $before, string $event, array $expected): void {
    homeCardSend($this, trim($before.' '.$event));

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted($expected));

    homeCardSend($this, $event.' '.$event);
    $expected['||']['events_accepted|'] += 2;

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted($expected));
})->with([
    'exposed' => ['', 'exposed', [
        'five_games_daily|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1],
    ]],
    'seen, without a cohort' => ['', 'seen', [
        'five_games_daily||' => [
            'slot_seen|card_slot:tug_math:1' => 1,
            'slot_seen|card_slot:true_false_math:2' => 1,
            'slot_seen|card_slot:odd_one_out_math:3' => 1,
        ],
        '||' => ['events_accepted|' => 1],
    ]],
    'click' => ['', 'click', [
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'repaired_exposed|' => 1,
            'clicked|' => 1,
            'card_clicked|card:true_false_math' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1,
        ],
        '||' => ['events_accepted|' => 1],
    ]],
    'arrived' => ['', 'arrived', [
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'repaired_exposed|' => 1,
            'clicked|' => 1, 'repaired_clicked|' => 1,
            'card_clicked|card:true_false_math' => 1, 'repaired_card_clicked|' => 1,
            'card_arrived|card:true_false_math' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1, 'repaired_slot_clicked|' => 1,
        ],
        '||' => ['events_accepted|' => 1],
    ]],
    'round_started' => ['exposed', 'round_started', [
        'five_games_daily|soft|ru' => [
            'exposed|' => 1,
            'clicked|' => 1, 'repaired_clicked|' => 1,
            'started|' => 1,
            'started|game:true_false' => 1,
            'rounds_started|game:true_false' => 1,
            'card_clicked|card:true_false_math' => 1, 'repaired_card_clicked|' => 1,
            'card_arrived|card:true_false_math' => 1, 'repaired_card_arrived|' => 1,
            'card_started|card:true_false_math' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1, 'repaired_slot_clicked|' => 1,
        ],
        '||' => ['events_accepted|' => 2],
    ]],
    'played_60s' => ['exposed', 'played_60s', [
        'five_games_daily|soft|ru' => [
            'exposed|' => 1,
            'started|' => 1, 'repaired_started|' => 1,
            'started|game:true_false' => 1,
            'played_60s|' => 1,
            'played_60s|game:true_false' => 1,
        ],
        '||' => ['events_accepted|' => 2],
    ]],
    'card_played_60s' => ['exposed', 'card_played_60s', [
        'five_games_daily|soft|ru' => [
            'exposed|' => 1,
            'clicked|' => 1, 'repaired_clicked|' => 1,
            'started|' => 1, 'repaired_started|' => 1,
            'started|game:true_false' => 1,
            'played_60s|' => 1, 'repaired_played_60s|' => 1,
            'played_60s|game:true_false' => 1,
            'card_clicked|card:true_false_math' => 1, 'repaired_card_clicked|' => 1,
            'card_arrived|card:true_false_math' => 1, 'repaired_card_arrived|' => 1,
            'card_started|card:true_false_math' => 1, 'repaired_card_started|' => 1,
            'card_played_60s|card:true_false_math' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1, 'repaired_slot_clicked|' => 1,
        ],
        '||' => ['events_accepted|' => 2],
    ]],
    'finished' => ['exposed', 'finished', [
        'five_games_daily|soft|ru' => [
            'exposed|' => 1,
            'clicked|' => 1, 'repaired_clicked|' => 1,
            'started|' => 1, 'repaired_started|' => 1,
            'started|game:true_false' => 1,
            'rounds_started|game:true_false' => 1, 'repaired_rounds_started|' => 1,
            'finished|' => 1,
            'finished|game:true_false' => 1,
            'rounds_finished|game:true_false' => 1,
            'card_clicked|card:true_false_math' => 1, 'repaired_card_clicked|' => 1,
            'card_arrived|card:true_false_math' => 1, 'repaired_card_arrived|' => 1,
            'card_started|card:true_false_math' => 1, 'repaired_card_started|' => 1,
            'card_finished|card:true_false_math' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1, 'repaired_slot_clicked|' => 1,
        ],
        '||' => ['events_accepted|' => 2],
    ]],
]);

it('counts the whole opening and names the added steps when one message is lost', function (string $sent, array $changes): void {
    homeCardSend($this, $sent);

    expect($this->cards->counted('20270203'))->toBe(homeCardChanged(['||' => ['events_accepted|' => 7], ...$changes]));
})->with([
    'without exposed' => ['seen click arrived round_started played_60s card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_exposed|' => 1],
    ]],
    'without seen' => ['exposed click arrived round_started played_60s card_played_60s finished', [
        'five_games_daily||' => ['slot_seen|card_slot:tug_math:1' => 0, 'slot_seen|card_slot:odd_one_out_math:3' => 0, 'repaired_slot_seen|' => 1],
    ]],
    'without click' => ['exposed seen arrived round_started played_60s card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_clicked|' => 1, 'repaired_card_clicked|' => 1],
        'five_games_daily||' => ['repaired_slot_clicked|' => 1],
    ]],
    'without arrived' => ['exposed seen click round_started played_60s card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_card_arrived|' => 1],
    ]],
    'without round_started' => ['exposed seen click arrived played_60s card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_started|' => 1, 'repaired_rounds_started|' => 1, 'repaired_card_started|' => 1],
    ]],
    'without played_60s' => ['exposed seen click arrived round_started card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_played_60s|' => 1],
    ]],
    'without card_played_60s' => ['exposed seen click arrived round_started played_60s finished', [
        'five_games_daily|soft|ru' => ['card_played_60s|card:true_false_math' => 0],
    ]],
    'without finished' => ['exposed seen click arrived round_started played_60s card_played_60s', [
        'five_games_daily|soft|ru' => [
            'finished|' => 0,
            'finished|game:true_false' => 0,
            'rounds_finished|game:true_false' => 0,
            'card_finished|card:true_false_math' => 0,
        ],
    ]],
]);

it('counts the whole opening once when messages change places', function (string $sent, array $changes): void {
    homeCardSend($this, $sent);

    expect($this->cards->counted('20270203'))->toBe(homeCardChanged($changes));
})->with([
    'seen, exposed' => ['seen exposed click arrived round_started played_60s card_played_60s finished', []],
    'click before exposed' => ['seen click exposed arrived round_started played_60s card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_exposed|' => 1],
    ]],
    'click before seen' => ['exposed click seen arrived round_started played_60s card_played_60s finished', [
        'five_games_daily||' => ['repaired_slot_seen|' => 1],
    ]],
    'arrived before click' => ['exposed seen arrived click round_started played_60s card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_clicked|' => 1, 'repaired_card_clicked|' => 1],
        'five_games_daily||' => ['repaired_slot_clicked|' => 1],
    ]],
    'round_started before arrived' => ['exposed seen click round_started arrived played_60s card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_card_arrived|' => 1],
    ]],
    'played_60s before round_started' => ['exposed seen click arrived played_60s round_started card_played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_started|' => 1],
    ]],
    'card_played_60s before played_60s' => ['exposed seen click arrived round_started card_played_60s played_60s finished', [
        'five_games_daily|soft|ru' => ['repaired_played_60s|' => 1],
    ]],
    'finished before card_played_60s' => ['exposed seen click arrived round_started played_60s finished card_played_60s', []],
    'finished before everything of the round' => ['exposed seen click arrived finished round_started played_60s card_played_60s', [
        'five_games_daily|soft|ru' => ['repaired_started|' => 1, 'repaired_rounds_started|' => 1, 'repaired_card_started|' => 1],
    ]],
    'backwards, the play steps before any cohort' => ['finished card_played_60s played_60s round_started arrived click seen exposed', [
        'five_games_daily|soft|ru' => [
            'repaired_exposed|' => 1, 'repaired_clicked|' => 1, 'repaired_card_clicked|' => 1,
            'started|' => 0, 'started|game:true_false' => 0, 'rounds_started|game:true_false' => 0,
            'played_60s|' => 0, 'played_60s|game:true_false' => 0,
            'finished|' => 0, 'finished|game:true_false' => 0, 'rounds_finished|game:true_false' => 0,
            'card_started|card:true_false_math' => 0, 'card_played_60s|card:true_false_math' => 0, 'card_finished|card:true_false_math' => 0,
        ],
        'five_games_daily||' => ['repaired_slot_seen|' => 1, 'repaired_slot_clicked|' => 1],
        '||' => ['events_accepted|' => 4, 'events_ignored|' => 4],
    ]],
]);

it('keeps every numerator within its denominator in lossy, repeated and shuffled traffic', function (int $seed, bool $idsUsedAgain): void {
    $random = new Randomizer(new Mt19937($seed));
    $slots = array_values(HomeCardRun::SLOTS);
    $games = ['tug_of_war', 'true_false', 'odd_one_out', 'jeopardy', 'baraban', 'tug_of_war', 'true_false', 'odd_one_out', 'jeopardy', 'tug_of_war', 'odd_one_out', 'baraban'];
    $ids = [HOME_CARD_VISIT, HOME_CARD_ROUND];
    $id = fn (): string => $idsUsedAgain ? $ids[$random->getInt(0, 1)] : bin2hex($random->getBytes(16));

    for ($browser = 0; $browser < 24; $browser++) {
        $order = $random->shuffleArray(range(0, 11));
        $context = $this->cards->context(
            $browser,
            '20270203',
            language: ['ru', 'de'][$browser % 2],
            render: bin2hex($random->getBytes(8)),
            slots: array_map(fn (int $position): string => $slots[$position], $order),
        );
        $messages = [['event' => 'exposed']];

        foreach (range(1, 12) as $slot) {
            $messages[] = ['event' => 'seen', 'slots' => [$slot]];
        }

        foreach (range(1, 3) as $opening) {
            $card = ['slot' => $random->getInt(1, 12), 'visit' => $id()];
            $game = ['game' => $games[$order[$card['slot'] - 1]]];
            $messages[] = ['event' => 'click', ...$card];
            $messages[] = ['event' => 'arrived', ...$card];

            foreach (range(1, 2) as $number) {
                $round = ['round' => $id()];
                $messages[] = ['event' => 'round_started', ...$game, ...$round, ...$card];
                $messages = $game['game'] === 'baraban' ? $messages : [...$messages, ['event' => 'finished', ...$game, ...$round, ...$card]];
            }

            $messages[] = ['event' => 'played_60s', ...$game];
            $messages[] = ['event' => 'card_played_60s', ...$game, ...$card];
        }

        $search = ['game' => 'colors', 'round' => $id()];
        $messages = [...$messages, ['event' => 'round_started', ...$search], ['event' => 'finished', ...$search], ['event' => 'opened', 'game' => 'chess']];
        $messages = array_filter($messages, fn (): bool => $random->getInt(1, 100) > 45);
        $repeated = array_filter($messages, fn (): bool => $random->getInt(1, 100) <= 25);

        foreach (array_chunk($random->shuffleArray([...$messages, ...$repeated]), 9) as $batch) {
            $this->cards->send($browser, $context, $batch)->assertOk();
        }
    }

    $counted = $this->cards->counted('20270203');
    $pairs = 0;
    $broken = [];
    $proofs = [
        'clicked|' => ['exposed|'],
        'started|' => ['exposed|'],
        'played_60s|' => ['started|'],
        'finished|' => ['started|'],
        'opened_other|' => ['exposed|'],
        'started|game:' => ['started|'],
        'played_60s|game:' => ['played_60s|', 'started|game:'],
        'finished|game:' => ['finished|', 'started|game:', 'rounds_finished|game:'],
        'opened_other|game:' => ['opened_other|'],
        'rounds_finished|game:' => ['rounds_started|game:'],
        'card_arrived|card:' => ['card_clicked|card:'],
        'card_started|card:' => ['card_arrived|card:'],
        'card_played_60s|card:' => ['card_started|card:'],
        'card_finished|card:' => ['card_started|card:'],
        'slot_clicked|card_slot:' => ['slot_seen|card_slot:'],
    ];

    foreach ($counted as $group => $counters) {
        foreach ($counters as $name => $count) {
            [$metric, $dimension] = explode('|', $name);
            [$kind, $rest] = [strstr($dimension, ':', true), substr((string) strstr($dimension, ':'), 1)];
            $bases = array_map(
                fn (string $base): string => str_ends_with($base, ':') ? $base.$rest : $base,
                $proofs[$metric.'|'.($kind === false ? '' : $kind.':')] ?? [],
            );

            if (str_starts_with($metric, 'repaired_')) {
                $step = substr($metric, strlen('repaired_')).'|';
                $counts = $counters[$step] ?? array_sum(array_filter($counters, fn (string $key): bool => str_starts_with($key, $step), ARRAY_FILTER_USE_KEY));
                $pairs++;
                $broken = $count <= $counts ? $broken : [...$broken, "{$group} {$name} {$count} > {$counts}"];
            }

            foreach ($bases as $base) {
                $pairs++;
                $broken = $count <= ($counters[$base] ?? 0) ? $broken : [...$broken, "{$group} {$name} {$count} > {$base} ".($counters[$base] ?? 0)];
            }
        }
    }

    expect($broken)->toBe([])
        ->and($pairs)->toBeGreaterThan(150)
        ->and($counted['five_games_daily|soft|ru']['repaired_clicked|'])->toBeGreaterThan(0)
        ->and($counted['five_games_daily|soft|de']['repaired_card_arrived|'])->toBeGreaterThan(0);
})->with([11, 2026, 90210])->with(['ids of their own' => false, 'two ids for everything' => true]);

it('counts every game of a card through its own card', function (int $slot, string $game, string $card): void {
    $visit = ['slot' => $slot, 'visit' => HOME_CARD_VISIT];
    $round = ['game' => $game, 'round' => HOME_CARD_ROUND];

    $this->cards->send('one', $this->cards->context('one', '20270203'), [
        ['event' => 'exposed'],
        ['event' => 'seen', 'slots' => [$slot]],
        ['event' => 'click', ...$visit],
        ['event' => 'arrived', ...$visit],
        ['event' => 'round_started', ...$round, ...$visit],
        ['event' => 'finished', ...$round, ...$visit],
    ])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'clicked|' => 1, 'started|' => 1, 'finished|' => 1,
            'started|game:'.$game => 1, 'finished|game:'.$game => 1,
            'rounds_started|game:'.$game => 1, 'rounds_finished|game:'.$game => 1,
            'card_clicked|card:'.$card => 1, 'card_arrived|card:'.$card => 1,
            'card_started|card:'.$card => 1, 'card_finished|card:'.$card => 1,
        ],
        'five_games_daily||' => ['slot_seen|card_slot:'.$card.':'.$slot => 1, 'slot_clicked|card_slot:'.$card.':'.$slot => 1],
        '||' => ['events_accepted|' => 6],
    ]));
})->with([
    'tug of war' => [1, 'tug_of_war', 'tug_math'],
    'true or false' => [7, 'true_false', 'true_false_other'],
    'odd one out' => [3, 'odd_one_out', 'odd_one_out_math'],
    'jeopardy' => [9, 'jeopardy', 'jeopardy_other'],
]);

it('counts a game that is not counted by rounds once for a browser, in all and for its game', function (): void {
    $games = ['match_pairs', 'grouping', 'tickets', 'flags', 'memory', 'mental-arithmetic', 'speed_reading', 'chess'];
    $opened = array_map(fn (string $game): array => ['event' => 'opened', 'game' => $game], $games);

    $this->cards->send('one', null, $opened)->assertOk()
        ->assertExactJson(['accepted' => 0, 'ignored' => 8, 'refused' => 0, 'cohort' => null]);
    homeCardSend($this, 'exposed');
    $this->cards->send('one', null, [...$opened, ...$opened])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1,
            'opened_other|' => 1,
            'opened_other|game:match_pairs' => 1,
            'opened_other|game:grouping' => 1,
            'opened_other|game:tickets' => 1,
            'opened_other|game:flags' => 1,
            'opened_other|game:memory' => 1,
            'opened_other|game:mental-arithmetic' => 1,
            'opened_other|game:speed_reading' => 1,
            'opened_other|game:chess' => 1,
        ],
        '||' => ['events_ignored|' => 8, 'events_accepted|' => 17],
    ]));
});

it('ignores what a browser played before it joined, and starts no cohort for it', function (): void {
    $before = ['round_started', 'played_60s', 'card_played_60s', 'finished'];

    foreach ($before as $name) {
        $this->cards->send('one', $this->cards->context('one', '20270203'), [homeCardOpening()[$name]])->assertOk()
            ->assertExactJson(['accepted' => 0, 'ignored' => 1, 'refused' => 0, 'cohort' => null]);
    }

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_ignored|' => 4]])
        ->and($this->cards->keys('home-cards:*:cohort:*'))->toBe([]);

    $this->cards->send('one', $this->cards->context('one', '20270203'), [homeCardOpening()['exposed']])->assertOk()
        ->assertExactJson(['accepted' => 1, 'ignored' => 0, 'refused' => 0, 'cohort' => $this->cards->id.'|20270203']);

    expect($this->cards->counted('20270203'))->toBe([
        'five_games_daily|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1, 'events_ignored|' => 4],
    ]);
});

it('starts no cohort with a seen slot', function (): void {
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'seen', 'slots' => [1]]])
        ->assertOk()->assertJsonPath('accepted', 1)->assertJsonPath('cohort', null);

    expect($this->cards->keys('home-cards:*:cohort:*'))->toBe([]);
});

it('counts a play reached from search for the cohort and for no card', function (): void {
    homeCardSend($this, 'exposed');
    $round = ['game' => 'true_false', 'round' => HOME_CARD_ROUND];
    $this->cards->send('one', null, [
        ['event' => 'round_started', ...$round],
        ['event' => 'played_60s', 'game' => 'true_false'],
        ['event' => 'finished', ...$round],
    ])->assertOk()->assertExactJson(['accepted' => 3, 'ignored' => 0, 'refused' => 0, 'cohort' => $this->cards->id.'|20270203']);

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'started|' => 1, 'started|game:true_false' => 1, 'rounds_started|game:true_false' => 1,
            'played_60s|' => 1, 'played_60s|game:true_false' => 1,
            'finished|' => 1, 'finished|game:true_false' => 1, 'rounds_finished|game:true_false' => 1,
        ],
        '||' => ['events_accepted|' => 4],
    ]));
});

it('counts two different finished messages of one round once, and a second round of the visit as a round only', function (): void {
    homeCardSend($this, 'exposed seen click arrived round_started played_60s card_played_60s finished');
    $this->cards->send('one', null, [['event' => 'finished', 'game' => 'true_false', 'round' => HOME_CARD_ROUND]])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(homeCardChanged(['||' => ['events_accepted|' => 9]]));

    $second = ['game' => 'true_false', 'round' => str_repeat('c3', 16), 'slot' => 2, 'visit' => HOME_CARD_VISIT];
    $this->cards->send('one', $this->cards->context('one', '20270203'), [
        ['event' => 'arrived', 'slot' => 2, 'visit' => HOME_CARD_VISIT],
        ['event' => 'round_started', ...$second],
        ['event' => 'finished', ...$second],
    ])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(homeCardChanged([
        'five_games_daily|soft|ru' => ['rounds_started|game:true_false' => 2, 'rounds_finished|game:true_false' => 2],
        '||' => ['events_accepted|' => 12],
    ]));
});

it('keeps the games apart that use one round id', function (): void {
    $round = ['round' => HOME_CARD_ROUND];
    $this->cards->send('one', $this->cards->context('one', '20270203'), [
        ['event' => 'exposed'],
        ['event' => 'round_started', 'game' => 'true_false', ...$round],
        ['event' => 'finished', 'game' => 'colors', ...$round],
        ['event' => 'finished', 'game' => 'colors', ...$round],
    ])->assertOk();

    expect($this->cards->counted('20270203')['five_games_daily|soft|ru'])->toBe(HomeCardRun::sorted([[
        'exposed|' => 1, 'started|' => 1, 'started|game:true_false' => 1, 'started|game:colors' => 1,
        'rounds_started|game:true_false' => 1, 'rounds_started|game:colors' => 1, 'repaired_rounds_started|' => 1,
        'finished|' => 1, 'finished|game:colors' => 1, 'rounds_finished|game:colors' => 1,
    ]])[0]);
});

it('keeps the cards apart that use one visit id, by slot and by page view', function (): void {
    $visit = ['visit' => HOME_CARD_VISIT];
    $turned = $this->cards->context('one', '20270203', render: '00000000000000bb', slots: array_replace(HomeCardRun::SLOTS, [2 => 'tug_of_war_other']));
    $this->cards->send('one', $this->cards->context('one', '20270203'), [
        ['event' => 'exposed'],
        ['event' => 'click', 'slot' => 2, ...$visit],
        ['event' => 'arrived', 'slot' => 3, ...$visit],
    ])->assertOk();
    $this->cards->send('one', $turned, [
        ['event' => 'arrived', 'slot' => 2, ...$visit],
        ['event' => 'arrived', 'slot' => 2, ...$visit],
    ])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'clicked|' => 1, 'repaired_card_clicked|' => 2,
            'card_clicked|card:true_false_math' => 1,
            'card_clicked|card:odd_one_out_math' => 1, 'card_arrived|card:odd_one_out_math' => 1,
            'card_clicked|card:tug_of_war_other' => 1, 'card_arrived|card:tug_of_war_other' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'slot_clicked|card_slot:true_false_math:2' => 1,
            'slot_seen|card_slot:odd_one_out_math:3' => 1, 'slot_clicked|card_slot:odd_one_out_math:3' => 1,
            'slot_seen|card_slot:tug_of_war_other:2' => 1, 'slot_clicked|card_slot:tug_of_war_other:2' => 1,
            'repaired_slot_seen|' => 3, 'repaired_slot_clicked|' => 2,
        ],
        '||' => ['events_accepted|' => 5],
    ]));
});

it('counts two cards of one page with the same key as two openings', function (): void {
    $visit = ['visit' => HOME_CARD_VISIT];

    $this->cards->send('one', $this->cards->context('one', '20270203'), [
        ['event' => 'exposed'],
        ['event' => 'click', 'slot' => 3, ...$visit],
        ['event' => 'click', 'slot' => 11, ...$visit],
    ])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => ['exposed|' => 1, 'clicked|' => 1, 'card_clicked|card:odd_one_out_math' => 2],
        'five_games_daily||' => [
            'slot_seen|card_slot:odd_one_out_math:3' => 1, 'slot_clicked|card_slot:odd_one_out_math:3' => 1,
            'slot_seen|card_slot:odd_one_out_math:11' => 1, 'slot_clicked|card_slot:odd_one_out_math:11' => 1,
            'repaired_slot_seen|' => 2,
        ],
        '||' => ['events_accepted|' => 3],
    ]));
});

it('counts a round of the wheel through its card and without one', function (): void {
    $this->cards->send('one', $this->cards->context('one', '20270203'), [
        ['event' => 'exposed'],
        ['event' => 'round_started', 'game' => 'baraban', 'round' => HOME_CARD_ROUND, 'slot' => 5, 'visit' => HOME_CARD_VISIT],
    ])->assertOk()->assertJsonPath('accepted', 2);
    $this->cards->send('one', null, [['event' => 'round_started', 'game' => 'baraban', 'round' => str_repeat('c3', 16)]])
        ->assertOk()->assertJsonPath('accepted', 1);

    $counted = $this->cards->counted('20270203')['five_games_daily|soft|ru'];

    expect($counted['started|game:baraban'])->toBe(1)
        ->and($counted['rounds_started|game:baraban'])->toBe(2)
        ->and($counted['card_started|card:baraban_math'])->toBe(1)
        ->and($counted)->not->toHaveKey('opened_other|');
});

it('counts a double click as one opening and a second click as a second one', function (): void {
    homeCardSend($this, 'exposed seen click click');
    $expected = [
        'five_games_daily|soft|ru' => ['exposed|' => 1, 'clicked|' => 1, 'card_clicked|card:true_false_math' => 1],
        'five_games_daily||' => [
            'slot_seen|card_slot:tug_math:1' => 1,
            'slot_seen|card_slot:true_false_math:2' => 1,
            'slot_seen|card_slot:odd_one_out_math:3' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1,
        ],
        '||' => ['events_accepted|' => 4],
    ];

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted($expected));

    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'click', 'slot' => 2, 'visit' => str_repeat('d4', 16)]])->assertOk();
    $expected['five_games_daily|soft|ru']['card_clicked|card:true_false_math'] = 2;
    $expected['||']['events_accepted|'] = 5;

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted($expected));
});

it('reads the card from the order of the page that was clicked', function (): void {
    $turned = [1 => 'baraban_other', 2 => 'tug_of_war_other', ...array_slice(HomeCardRun::SLOTS, 2)];
    $first = $this->cards->context('one', '20270203');
    $second = $this->cards->context('one', '20270203', render: '00000000000000bb', slots: $turned);

    $this->cards->send('one', $first, [['event' => 'click', 'slot' => 1, 'visit' => HOME_CARD_VISIT]])->assertOk();
    $this->cards->send('one', $second, [['event' => 'click', 'slot' => 1, 'visit' => str_repeat('e5', 16)]])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'repaired_exposed|' => 1, 'clicked|' => 1,
            'card_clicked|card:tug_math' => 1, 'card_clicked|card:baraban_other' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:tug_math:1' => 1, 'slot_seen|card_slot:baraban_other:1' => 1, 'repaired_slot_seen|' => 2,
            'slot_clicked|card_slot:tug_math:1' => 1, 'slot_clicked|card_slot:baraban_other:1' => 1,
        ],
        '||' => ['events_accepted|' => 2],
    ]));
});

it('counts slot 12 for a page scrolled to the end and not for one that was not', function (): void {
    $this->cards->send('stays', $this->cards->context('stays', '20270203'), [['event' => 'seen', 'slots' => [1]]])->assertOk();
    $this->cards->send('scrolls', $this->cards->context('scrolls', '20270203'), [
        ['event' => 'seen', 'slots' => [1, 2, 3, 4, 5, 6]],
        ['event' => 'seen', 'slots' => [6, 7, 8, 9, 10, 11, 12]],
    ])->assertOk();
    $counted = $this->cards->counted('20270203')['five_games_daily||'];

    expect($counted['slot_seen|card_slot:tug_math:1'])->toBe(2)
        ->and($counted['slot_seen|card_slot:tug_of_war_math:6'])->toBe(1)
        ->and($counted['slot_seen|card_slot:baraban_other:12'])->toBe(1)
        ->and($counted)->toHaveCount(12);
});

it('counts an empty pool once for each render, with its first counted event', function (): void {
    $context = fn (string $render): string => $this->cards->context('one', '20270203', render: $render, pools: ['jeopardy_math', 'true_false_math']);

    $this->cards->send('one', $context('00000000000000aa'), [
        ['event' => 'finished', 'game' => 'true_false', 'round' => HOME_CARD_ROUND, 'slot' => 2, 'visit' => HOME_CARD_VISIT],
        ['event' => 'click', 'slot' => 13, 'visit' => HOME_CARD_VISIT],
    ]);

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_ignored|' => 1, 'events_refused_event_invalid|' => 1]]);

    $this->cards->send('one', $context('00000000000000aa'), [['event' => 'exposed'], ['event' => 'seen', 'slots' => [1]]])->assertOk();
    $this->cards->send('one', $context('00000000000000bb'), [['event' => 'exposed']])->assertOk();

    expect($this->cards->counted('20270203')['five_games_daily||'])->toBe([
        'slot_seen|card_slot:tug_math:1' => 1,
        'substituted|pool:jeopardy_math' => 2,
        'substituted|pool:true_false_math' => 2,
    ]);
});

it('keeps the first group, limit label, language and day of a browser', function (): void {
    homeCardSend($this, 'exposed');
    config()->set('edugames.guest_round_quota.experiment.shares', ['soft' => 0, 'hard' => 10000]);
    $this->actingAs(User::factory()->create());
    $this->cards->at('2027-02-05 10:00:00');

    $this->cards->send('one', $this->cards->context('one', '20270205', language: 'de'), [
        ['event' => 'exposed'],
        ['event' => 'click', 'slot' => 5, 'visit' => HOME_CARD_VISIT],
        ['event' => 'finished', 'game' => 'colors', 'round' => HOME_CARD_ROUND],
    ])->assertOk()->assertJsonPath('cohort', $this->cards->id.'|20270203');

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'clicked|' => 1,
            'started|' => 1, 'repaired_started|' => 1, 'started|game:colors' => 1,
            'rounds_started|game:colors' => 1, 'repaired_rounds_started|' => 1,
            'finished|' => 1, 'finished|game:colors' => 1, 'rounds_finished|game:colors' => 1,
        ],
        '||' => ['events_accepted|' => 1],
    ]))->and($this->cards->counted('20270205'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|de' => ['card_clicked|card:baraban_math' => 1],
        'five_games_daily||' => [
            'slot_seen|card_slot:baraban_math:5' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:baraban_math:5' => 1,
        ],
        '||' => ['events_accepted|' => 3],
    ]));
});

it('keeps the first of two cohort records written at the same moment', function (): void {
    $store = app(HomeCardStore::class);
    $first = $store->join('browser', 'five_games_daily', 'soft', 'ru', '20270203');
    $second = $store->join('browser', 'another_group', 'hard', 'uz', '20270204');

    expect([$first['group'], $first['gate'], $first['language'], $first['day']])->toBe(['five_games_daily', 'soft', 'ru', '20270203'])
        ->and($second)->toBe($first)
        ->and($this->cards->keys('home-cards:*:limits:*'))->toBe([$this->cards->key('limits:20270203')])
        ->and(Redis::ttl($this->cards->key('limits:20270203')))->toBeGreaterThan(172740)->toBeLessThanOrEqual(172800);
});

it('labels a browser by the guest limit it stands under', function (bool $gate, array $shares, bool $member, string $label): void {
    config()->set('edugames.guest_round_quota.gate_enabled', $gate);
    config()->set('edugames.guest_round_quota.experiment.shares', $shares);

    if ($member) {
        $this->actingAs(User::factory()->create());
    }

    homeCardSend($this, 'exposed');

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|'.$label.'|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1],
    ]));
})->with([
    'the gate is off' => [false, ['soft' => 10000, 'hard' => 0], false, 'control'],
    'outside both shares' => [true, ['soft' => 0, 'hard' => 0], false, 'control'],
    'soft' => [true, ['soft' => 10000, 'hard' => 0], false, 'soft'],
    'hard' => [true, ['soft' => 0, 'hard' => 10000], false, 'hard'],
    'signed in' => [true, ['soft' => 0, 'hard' => 10000], true, 'member'],
]);

it('counts a round over midnight on the day of its cohort and its card on the day of its page', function (): void {
    $this->cards->at('2027-02-03 23:59:59');
    homeCardSend($this, 'exposed seen click arrived round_started');
    $this->cards->at('2027-02-04 00:00:00');
    homeCardSend($this, 'played_60s card_played_60s finished');

    expect($this->cards->counted('20270203'))->toBe(homeCardChanged(['||' => ['events_accepted|' => 5]]))
        ->and($this->cards->counted('20270204'))->toBe(['||' => ['events_accepted|' => 3]]);
});

it('gives a browser first seen after midnight the new day and its page the old one', function (): void {
    $this->cards->at('2027-02-04 00:00:00');
    homeCardSend($this, 'click');

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => ['card_clicked|card:true_false_math' => 1],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1,
        ],
    ]))->and($this->cards->counted('20270204'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => ['exposed|' => 1, 'repaired_exposed|' => 1, 'clicked|' => 1],
        '||' => ['events_accepted|' => 1],
    ]));
});

it('takes a click until the last second of the day after the page, and its card steps one day longer', function (): void {
    $context = $this->cards->context('one', '20270203');
    $visit = ['slot' => 2, 'visit' => HOME_CARD_VISIT];
    $round = ['game' => 'true_false', 'round' => HOME_CARD_ROUND];

    $this->cards->at('2027-02-04 23:59:59');
    $this->cards->send('one', $context, [['event' => 'exposed'], ['event' => 'seen', 'slots' => [2]], ['event' => 'click', ...$visit]])->assertOk();

    $this->cards->at('2027-02-05 00:00:00');
    $this->cards->send('one', $context, [['event' => 'exposed'], ['event' => 'seen', 'slots' => [3]], ['event' => 'click', 'slot' => 3, 'visit' => str_repeat('d4', 16)]])
        ->assertStatus(422)
        ->assertExactJson(['accepted' => 0, 'ignored' => 0, 'refused' => 3, 'cohort' => $this->cards->id.'|20270204']);

    $this->cards->at('2027-02-05 23:59:59');
    $this->cards->send('one', $context, [
        ['event' => 'arrived', ...$visit],
        ['event' => 'round_started', ...$round, ...$visit],
        ['event' => 'card_played_60s', 'game' => 'true_false', ...$visit],
    ])->assertOk()->assertJsonPath('accepted', 3);

    $this->cards->at('2027-02-06 00:00:00');
    $this->cards->send('one', $context, [
        ['event' => 'finished', ...$round, ...$visit],
        ['event' => 'card_played_60s', 'game' => 'true_false', ...$visit],
    ])->assertOk()->assertJsonPath('accepted', 1)->assertJsonPath('refused', 1);

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'card_clicked|card:true_false_math' => 1,
            'card_arrived|card:true_false_math' => 1,
            'card_started|card:true_false_math' => 1,
            'card_played_60s|card:true_false_math' => 1,
        ],
        'five_games_daily||' => ['slot_seen|card_slot:true_false_math:2' => 1, 'slot_clicked|card_slot:true_false_math:2' => 1],
    ]))->and($this->cards->counted('20270204'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'clicked|' => 1, 'started|' => 1, 'started|game:true_false' => 1, 'rounds_started|game:true_false' => 1,
            'played_60s|' => 1, 'repaired_played_60s|' => 1, 'played_60s|game:true_false' => 1,
            'finished|' => 1, 'finished|game:true_false' => 1, 'rounds_finished|game:true_false' => 1,
        ],
        '||' => ['events_accepted|' => 3],
    ]))->and($this->cards->counted('20270205'))->toBe(['||' => ['events_accepted|' => 3, 'events_refused_context_expired|' => 3]])
        ->and($this->cards->counted('20270206'))->toBe(HomeCardRun::sorted(['||' => [
            'events_accepted|' => 1, 'events_card_refused_context_expired|' => 1, 'events_refused_context_expired|' => 1,
        ]]));
});

it('starts a cohort with an arrival in the last second of the second day after the page', function (): void {
    $this->cards->at('2027-02-05 23:59:59');
    $this->cards->send('one', $this->cards->context('one', '20270203'), [homeCardOpening()['arrived']])
        ->assertOk()
        ->assertExactJson(['accepted' => 1, 'ignored' => 0, 'refused' => 0, 'cohort' => $this->cards->id.'|20270205']);

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'card_clicked|card:true_false_math' => 1, 'repaired_card_clicked|' => 1, 'card_arrived|card:true_false_math' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1, 'repaired_slot_clicked|' => 1,
        ],
    ]))->and($this->cards->counted('20270205'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => ['exposed|' => 1, 'repaired_exposed|' => 1, 'clicked|' => 1, 'repaired_clicked|' => 1],
        '||' => ['events_accepted|' => 1],
    ]));
});

it('starts no cohort from an expired page', function (string $moment, string $event): void {
    $this->cards->at($moment);
    $this->cards->send('one', $this->cards->context('one', '20270203'), [homeCardOpening()[$event]])
        ->assertStatus(422)
        ->assertExactJson(['accepted' => 0, 'ignored' => 0, 'refused' => 1, 'cohort' => null]);

    expect($this->cards->counted(str_replace('-', '', substr($moment, 0, 10))))->toBe(['||' => ['events_refused_context_expired|' => 1]])
        ->and($this->cards->keys('home-cards:*:cohort:*'))->toBe([]);
})->with([
    'exposed' => ['2027-02-05 00:00:00', 'exposed'],
    'click' => ['2027-02-05 00:00:00', 'click'],
    'arrived' => ['2027-02-06 00:00:00', 'arrived'],
]);

it('counts browser results through cohort day plus six and only the card path after it', function (): void {
    homeCardSend($this, 'exposed');
    $round = fn (string $id): array => ['event' => 'round_started', 'game' => 'tug_of_war', 'round' => $id];

    $this->cards->at('2027-02-09 23:59:59');
    $this->cards->send('one', null, [$round(str_repeat('01', 16)), ['event' => 'opened', 'game' => 'chess']])->assertOk()->assertJsonPath('accepted', 2);

    $this->cards->at('2027-02-10 00:00:00');
    $this->cards->send('one', null, [$round(str_repeat('02', 16)), ['event' => 'opened', 'game' => 'flags'], ['event' => 'played_60s', 'game' => 'tug_of_war']])
        ->assertOk()
        ->assertExactJson(['accepted' => 0, 'ignored' => 3, 'refused' => 0, 'cohort' => $this->cards->id.'|20270203']);
    $this->cards->send('one', $this->cards->context('one', '20270210', render: '00000000000000bb'), [
        ['event' => 'click', 'slot' => 1, 'visit' => HOME_CARD_VISIT],
        ['event' => 'arrived', 'slot' => 1, 'visit' => HOME_CARD_VISIT],
    ])->assertOk()->assertJsonPath('accepted', 2);

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'started|' => 1, 'started|game:tug_of_war' => 1, 'rounds_started|game:tug_of_war' => 1,
            'opened_other|' => 1, 'opened_other|game:chess' => 1,
        ],
        '||' => ['events_accepted|' => 1],
    ]))->and($this->cards->counted('20270210'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => ['card_clicked|card:tug_math' => 1, 'card_arrived|card:tug_math' => 1],
        'five_games_daily||' => [
            'slot_seen|card_slot:tug_math:1' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:tug_math:1' => 1,
        ],
        '||' => ['events_accepted|' => 2, 'events_ignored|' => 3],
    ]));
});

it('counts a write that failed and was sent again once', function (): void {
    $count = $this->cards->key('count:20270203');
    Redis::set($count, 'not a hash');
    $context = $this->cards->context('one', '20270203');
    $click = [homeCardOpening()['click']];

    $this->cards->send('one', $context, $click)->assertStatus(503);

    expect($this->cards->keys('home-cards:*:cohort:*'))->toHaveCount(1)
        ->and($this->cards->keys('home-cards:*:visit:*'))->toBe([])
        ->and($this->cards->keys('home-cards:*:render:*'))->toBe([]);

    Redis::del($count);
    $this->cards->send('one', $context, $click)->assertOk();
    $this->cards->send('one', $context, $click)->assertOk();

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => [
            'exposed|' => 1, 'repaired_exposed|' => 1, 'clicked|' => 1, 'card_clicked|card:true_false_math' => 1,
        ],
        'five_games_daily||' => [
            'slot_seen|card_slot:true_false_math:2' => 1, 'repaired_slot_seen|' => 1,
            'slot_clicked|card_slot:true_false_math:2' => 1,
        ],
        '||' => ['events_accepted|' => 2],
    ]));
});

it('counts a cohort whose own exposed was never counted with the next result', function (string $event, array $counted): void {
    Redis::set($this->cards->key('count:20270203'), 'not a hash');
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']])->assertStatus(503);
    Redis::del($this->cards->key('count:20270203'));

    $this->cards->send('one', null, [['event' => $event, 'game' => $event === 'opened' ? 'flags' : 'colors']])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'five_games_daily|soft|ru' => ['exposed|' => 1, 'repaired_exposed|' => 1, ...$counted],
        '||' => ['events_accepted|' => 1],
    ]));
})->with([
    'opened' => ['opened', ['opened_other|' => 1, 'opened_other|game:flags' => 1]],
    'played_60s' => ['played_60s', ['started|' => 1, 'repaired_started|' => 1, 'started|game:colors' => 1, 'played_60s|' => 1, 'played_60s|game:colors' => 1]],
]);

it('keeps each key for its own time and writes under the prefix only', function (): void {
    homeCardSend($this, 'exposed seen click arrived round_started');
    $patterns = [
        'run' => 10368000,
        'cohort:*' => 7776000,
        'count:20270203' => 1382400,
        'render:*:00000000000000aa' => 259200,
        'round:*:'.HOME_CARD_ROUND => 259200,
        'visit:*:'.HOME_CARD_VISIT => 259200,
    ];
    $times = [];

    foreach ($patterns as $pattern => $seconds) {
        $keys = $this->cards->keys($this->cards->key($pattern));

        expect($keys)->toHaveCount(1)
            ->and(Redis::ttl($keys[0]))->toBeGreaterThan($seconds - 60)->toBeLessThanOrEqual($seconds);

        Redis::expire($keys[0], 1000);
        $times[$keys[0]] = $pattern;
    }

    homeCardSend($this, 'click finished');

    foreach (array_keys(array_diff($times, ['run'])) as $key) {
        expect(Redis::ttl($key))->toBeLessThanOrEqual(1000);
    }

    expect(Redis::ttl($this->cards->key('run')))->toBeGreaterThan(10367000)
        ->and(Redis::ttl('home-cards:experiments'))->toBe(-1)
        ->and(Redis::sMembers('home-cards:experiments'))->toBe([$this->cards->id])
        ->and($this->cards->rawKeys('home-cards:*'.$this->cards->id.'*'))->toBe([])
        ->and(Redis::hGet($this->cards->key('count:20270203'), '__run'))->toBe(Redis::get($this->cards->key('run')));
});

it('names no browser in what it keeps', function (): void {
    homeCardSend($this, 'exposed seen click arrived round_started card_played_60s finished');
    $kept = '';

    foreach ($this->cards->keys('home-cards:*') as $key) {
        $kept .= $key.json_encode(match (Redis::command('type', [$key])) {
            RedisClient::REDIS_HASH => Redis::hGetAll($key),
            RedisClient::REDIS_SET => Redis::sMembers($key),
            default => Redis::get($key),
        });
    }

    $first = $this->cards->keys('home-cards:*:cohort:*');
    config()->set('home.cards.experiment.salt', 'another-salt');
    homeCardSend($this, 'exposed');

    expect($kept)->not->toContain($this->cards->hash('one'))
        ->not->toContain($this->cards->binding('one'))
        ->not->toContain('127.0.0.1')
        ->and($first)->toHaveCount(1)
        ->and($this->cards->keys('home-cards:*:cohort:*'))->toHaveCount(2);
});

it('names the run even when only an ignored or a refused message arrived', function (): void {
    $this->cards->send('one', null, [['event' => 'opened', 'game' => 'chess']])->assertOk();
    $run = Redis::get($this->cards->key('run'));
    $this->cards->at('2027-02-04 10:00:00');
    $this->cards->send('one', null, [['event' => 'exposed']])->assertStatus(422);

    expect($run)->toMatch('/\A[0-9a-f]{16}\z/')
        ->and(Redis::get($this->cards->key('run')))->toBe($run)
        ->and(Redis::hGetAll($this->cards->key('count:20270203')))->toBe(['__run' => $run, '|||events_ignored|' => '1'])
        ->and(Redis::hGetAll($this->cards->key('count:20270204')))->toBe(['__run' => $run, '|||events_refused_context_invalid|' => '1']);
});
