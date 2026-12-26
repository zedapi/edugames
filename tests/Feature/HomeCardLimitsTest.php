<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\Support\HomeCardRun;

uses(RefreshDatabase::class);

const HOME_CARD_LIMIT_VISIT = 'c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3';

beforeEach(function (): void {
    $this->cards = HomeCardRun::start($this)->at('2027-02-03 10:00:00');
    config()->set('home.cards.layout', 'daily');
});

afterEach(function (): void {
    $this->cards->stop();
});

/**
 * @return array{event: string, game: string, round: string}
 */
function homeCardRound(int $number, string $event = 'round_started'): array
{
    return ['event' => $event, 'game' => 'colors', 'round' => sprintf('%032x', $number)];
}

it('counts three hundred new keys of a browser in a day and not the next one', function (): void {
    $warnings = $this->cards->warnings();
    $context = $this->cards->context('one', '20270203');
    $card = ['slot' => 2, 'visit' => HOME_CARD_LIMIT_VISIT];
    $this->cards->send('one', $context, [['event' => 'exposed'], ['event' => 'click', ...$card]])->assertOk();

    foreach (array_chunk(range(1, 298), 20) as $numbers) {
        $this->cards->send('one', $context, array_map(homeCardRound(...), $numbers))->assertOk();
    }

    $before = $this->cards->counted('20270203');

    expect($before['||'])->toBe(['events_accepted|' => 300])
        ->and($before['five_games_daily|soft|ru']['rounds_started|game:colors'])->toBe(298);

    $this->cards->send('one', $context, [
        homeCardRound(299),
        homeCardRound(1, 'finished'),
        ['event' => 'arrived', ...$card],
        ['event' => 'seen', 'slots' => [5]],
    ])->assertOk()->assertExactJson(['accepted' => 4, 'ignored' => 0, 'refused' => 0, 'cohort' => $this->cards->id.'|20270203']);

    $expected = $before;
    $expected['five_games_daily|soft|ru'] = [
        ...$before['five_games_daily|soft|ru'],
        'finished|' => 1, 'finished|game:colors' => 1, 'rounds_finished|game:colors' => 1, 'card_arrived|card:true_false_math' => 1,
    ];
    $expected['five_games_daily||']['slot_seen|card_slot:baraban_math:5'] = 1;
    $expected['||'] = ['events_accepted|' => 304, 'events_over_limit|' => 1];

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted($expected))
        ->and($this->cards->keys('home-cards:*:round:*'))->toHaveCount(298)
        ->and($this->cards->limited('20270203'))->toBeFalse()
        ->and($warnings->getArrayCopy())->toBe([]);

    $this->cards->send('two', $this->cards->context('two', '20270203'), [['event' => 'exposed'], homeCardRound(299)])->assertOk();
    $this->cards->at('2027-02-04 00:00:00')->send('one', $context, [homeCardRound(299)])->assertOk();

    expect($this->cards->counted('20270203')['five_games_daily|soft|ru']['rounds_started|game:colors'])->toBe(300)
        ->and($this->cards->keys('home-cards:*:round:*'))->toHaveCount(300);
});

it('counts one hundred thousand new keys of the experiment in a day and marks the day that lost one', function (): void {
    $warnings = $this->cards->warnings();
    $yesterday = $this->cards->context('one', '20270203');
    $this->cards->send('one', $yesterday, [['event' => 'exposed']])->assertOk();
    $this->cards->at('2027-02-04 10:00:00');
    Redis::hSet($this->cards->key('limits:20270204'), 'keys', 99999);

    $this->cards->send('one', $yesterday, [homeCardRound(1)])->assertOk();

    expect($this->cards->counted('20270203')['five_games_daily|soft|ru']['rounds_started|game:colors'])->toBe(1)
        ->and($this->cards->limited('20270203'))->toBeFalse()
        ->and($warnings->getArrayCopy())->toBe([]);

    $this->cards->send('one', $yesterday, [homeCardRound(2), homeCardRound(1, 'finished')])->assertOk()->assertJsonPath('accepted', 2);
    $this->cards->send('one', $yesterday, [homeCardRound(3)])->assertOk();

    expect($this->cards->counted('20270203'))->toBe([
        'five_games_daily|soft|ru' => HomeCardRun::sorted([[
            'exposed|' => 1, 'started|' => 1, 'started|game:colors' => 1, 'rounds_started|game:colors' => 1,
            'finished|' => 1, 'finished|game:colors' => 1, 'rounds_finished|game:colors' => 1,
        ]])[0],
        '||' => ['events_accepted|' => 1],
    ])
        ->and($this->cards->counted('20270204'))->toBe(['||' => ['events_accepted|' => 4, 'events_over_limit|' => 2]])
        ->and($this->cards->keys('home-cards:*:round:*'))->toHaveCount(1)
        ->and([$this->cards->limited('20270203'), $this->cards->limited('20270204')])->toBe([true, false])
        ->and($warnings->getArrayCopy())->toBe([['warning', 'home_cards.limit_reached', []]]);

    $this->cards->at('2027-02-10 01:00:00')->fold();

    expect($this->cards->stored('2027-02-03')['||']['incomplete|'])->toBe(1)
        ->and($this->cards->stored('2027-02-04')['||'])->toMatchArray(['incomplete|' => 0, 'events_over_limit|' => 2]);
});

it('counts each new card under one visit id as a new key at the limit', function (int $before, array $lost): void {
    Redis::hSet($this->cards->key('limits:20270203'), 'keys', $before);
    $context = $this->cards->context('one', '20270203');
    $click = fn (int $slot, string $event = 'click'): array => ['event' => $event, 'slot' => $slot, 'visit' => HOME_CARD_LIMIT_VISIT];
    $this->cards->send('one', $context, array_map($click, range(1, 12)))->assertOk()->assertJsonPath('accepted', 12);
    $this->cards->send('one', $context, [$click(1, 'arrived')])->assertOk();

    $counted = $this->cards->counted('20270203');
    $cards = array_filter($counted['five_games_daily|soft|ru'], fn (string $name): bool => str_starts_with($name, 'card_'), ARRAY_FILTER_USE_KEY);
    $expected = ['card_arrived|card:tug_math' => 1];

    foreach (array_count_values(array_diff(HomeCardRun::SLOTS, $lost)) as $card => $openings) {
        $expected['card_clicked|card:'.$card] = $openings;
    }

    ksort($expected);

    expect($cards)->toBe($expected)
        ->and($counted['||'])->toBe(['events_accepted|' => 13, ...($lost === [] ? [] : ['events_over_limit|' => count($lost)])])
        ->and($this->cards->limited('20270203'))->toBe($lost !== [])
        ->and(Redis::hGet($this->cards->key('limits:20270203'), 'keys'))->toBe('100000')
        ->and($this->cards->keys('home-cards:*:visit:*'))->toHaveCount(1);
})->with([
    'room for the page view and twelve cards' => [99987, []],
    'room for one less' => [99988, ['baraban_other']],
]);

it('starts twenty thousand cohorts in a day and marks the day that lost one', function (): void {
    $warnings = $this->cards->warnings();
    Redis::hSet($this->cards->key('limits:20270203'), 'cohorts', 19999);
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']])->assertOk();

    expect($this->cards->limited('20270203'))->toBeFalse();

    $context = $this->cards->context('two', '20270203');

    foreach ([1, 2] as $request) {
        $this->cards->send('two', $context, [['event' => 'exposed'], ['event' => 'click', 'slot' => 2, 'visit' => HOME_CARD_LIMIT_VISIT]])
            ->assertOk()->assertJsonPath('cohort', null)->assertJsonPath('refused', 0);
    }

    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'opened', 'game' => 'chess']])->assertOk();
    $counted = $this->cards->counted('20270203');

    expect($counted['five_games_daily|soft|ru'])->toBe(['exposed|' => 1, 'opened_other|' => 1, 'opened_other|game:chess' => 1])
        ->and($counted['||']['events_over_limit|'])->toBe(2)
        ->and($this->cards->keys('home-cards:*:cohort:*'))->toHaveCount(1)
        ->and($this->cards->limited('20270203'))->toBeTrue()
        ->and($warnings->getArrayCopy())->toBe([['warning', 'home_cards.limit_reached', []]]);

    $this->cards->at('2027-02-04 01:00:00')->send('two', $this->cards->context('two', '20270204'), [['event' => 'exposed']])
        ->assertOk()->assertJsonPath('cohort', $this->cards->id.'|20270204');
    $this->cards->fold();

    expect($this->cards->stored('2027-02-03')['||']['incomplete|'])->toBe(1);
});

it('refuses a new browser at three hundred thousand cohorts of the run, also on the next day', function (): void {
    $warnings = $this->cards->warnings();
    Redis::set($this->cards->key('cohorts'), 299999);
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']])
        ->assertOk()->assertJsonPath('cohort', $this->cards->id.'|20270203');

    expect(Redis::get($this->cards->key('cohorts')))->toBe('300000')
        ->and($this->cards->limited('20270203'))->toBeFalse();

    $this->cards->send('two', $this->cards->context('two', '20270203'), [['event' => 'exposed']])
        ->assertOk()->assertJsonPath('cohort', null)->assertJsonPath('refused', 0);
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'opened', 'game' => 'chess']])
        ->assertOk()->assertJsonPath('cohort', $this->cards->id.'|20270203');

    $counted = $this->cards->counted('20270203');

    expect($counted['five_games_daily|soft|ru'])->toBe(['exposed|' => 1, 'opened_other|' => 1, 'opened_other|game:chess' => 1])
        ->and($counted['||']['events_over_limit|'])->toBe(1)
        ->and($this->cards->limited('20270203'))->toBeTrue()
        ->and($warnings->getArrayCopy())->toBe([['warning', 'home_cards.limit_reached', []]]);

    $this->cards->at('2027-02-04 10:00:00')->send('two', $this->cards->context('two', '20270204'), [['event' => 'exposed']])
        ->assertOk()->assertJsonPath('cohort', null);

    expect($this->cards->limited('20270204'))->toBeTrue()
        ->and(Redis::get($this->cards->key('cohorts')))->toBe('300000')
        ->and($this->cards->keys('home-cards:*:cohort:*'))->toHaveCount(1);
});

it('counts the cohorts of the run over days and keeps the number as long as the run', function (): void {
    foreach (['one' => '03', 'two' => '04'] as $browser => $day) {
        $this->cards->at("2027-02-{$day} 10:00:00")
            ->send($browser, $this->cards->context($browser, '202702'.$day), [['event' => 'exposed']])->assertOk();
    }

    expect(Redis::get($this->cards->key('cohorts')))->toBe('2');

    Redis::expire($this->cards->key('cohorts'), 60);
    Redis::expire($this->cards->key('run'), 60);
    $this->cards->send('one', $this->cards->context('one', '20270204'), [['event' => 'opened', 'game' => 'chess']])->assertOk();

    expect(Redis::ttl($this->cards->key('cohorts')))->toBeGreaterThan(10367940)->toBeLessThanOrEqual(10368000)
        ->and(Redis::ttl($this->cards->key('run')))->toBeGreaterThan(10367940)->toBeLessThanOrEqual(10368000)
        ->and(Redis::get($this->cards->key('cohorts')))->toBe('2');
});

it('keeps the numbers of new keys for two days', function (array $event): void {
    $this->cards->send('one', $this->cards->context('one', '20270203'), [$event])->assertOk();

    expect(Redis::ttl($this->cards->key('limits:20270203')))->toBeGreaterThan(172740)->toBeLessThanOrEqual(172800);
})->with([
    'a cohort' => [['event' => 'exposed']],
    'a page view' => [['event' => 'seen', 'slots' => [1]]],
]);
