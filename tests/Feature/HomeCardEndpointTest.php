<?php

use App\Models\User;
use App\Services\Auth\IpLocationService;
use App\Services\Games\GameContentService;
use App\Services\Home\HomeCardExperiment;
use App\Services\Reading\ReadingPassageText;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;
use Tests\Support\HomeCardRun;

uses(RefreshDatabase::class);

const HOME_CARD_OPENING = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
const HOME_CARD_GAME_ROUND = 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2';

beforeEach(function (): void {
    $this->cards = HomeCardRun::start($this)->at('2027-02-03 10:00:00');
    config()->set('home.cards.layout', 'daily');
});

afterEach(function (): void {
    $this->cards->stop();
});

function homeCardBrowserIn(Tests\TestCase $test, string $group): string
{
    foreach (range(1, 200) as $number) {
        if (app(HomeCardExperiment::class)->variantFor($test->cards->hash('visitor-'.$number)) === $group) {
            return 'visitor-'.$number;
        }
    }

    throw new RuntimeException('No browser of group '.$group);
}

function homeCardPageAttribute(string $html, string $name): ?string
{
    return preg_match('/ '.$name.'="([^"]*)"/', $html, $found) === 1 ? html_entity_decode($found[1]) : null;
}

/**
 * @return list<string>
 */
function homeCardScripts(string $html): array
{
    $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);
    preg_match_all('#<script[^>]+src="[^"]*/build/([^"]+)"#', $html, $scripts);

    return array_values(array_filter(
        ['resources/js/home-cards.js', 'resources/js/home-cards-play.js'],
        fn (string $entry): bool => in_array($manifest[$entry]['file'] ?? null, $scripts[1], true),
    ));
}

it('prints on the home page a context of its own cards, signed for this browser', function (string $group): void {
    $browser = homeCardBrowserIn($this, $group);
    $html = $this->cards->browse($browser)->get('/de')->assertOk()->getContent();
    $context = (string) homeCardPageAttribute($html, 'data-home-cards');
    [$encoded, $signature] = explode('.', $context);
    $json = base64_decode(strtr($encoded, '-_', '+/'));
    $fields = json_decode($json, true);
    preg_match_all('/<a href="([^"]+)" data-home-card-slot="(\d+)"/', $html, $links);

    expect($signature)->toBe(hash_hmac('sha256', 'home-cards|context|'.$json.'|'.$this->cards->hash($browser), 'home-cards-test-salt'))
        ->and($fields['experiment'])->toBe($this->cards->id)
        ->and($fields['group'])->toBe($group)
        ->and($fields['day'])->toBe('20270203')
        ->and($fields['language'])->toBe('de')
        ->and($fields['render'])->toMatch('/\A[0-9a-f]{16}\z/')
        ->and($fields['slots'])->toHaveCount(12)
        ->and($links[2])->toBe(['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12'])
        ->and(array_map(fn (string $url): string => basename((string) parse_url($url, PHP_URL_PATH)), $links[1]))->toBe(array_column($fields['slots'], 1))
        ->and($fields['pools'])->toBe(str_starts_with($group, 'games')
            ? ['true_false_math', 'odd_one_out_math', 'jeopardy_math', 'true_false_english', 'odd_one_out_english', 'jeopardy_english']
            : [])
        ->and(homeCardPageAttribute($html, 'data-home-cards-day'))->toBe('20270203')
        ->and((string) homeCardPageAttribute($html, 'data-home-cards-url'))->toEndWith('/api/v1/home-cards/events')
        ->and(homeCardScripts($html))->toBe(['resources/js/home-cards.js']);

    $this->cards->send($browser, $context, [['event' => 'click', 'slot' => 12, 'visit' => HOME_CARD_OPENING]])->assertOk();

    expect($this->cards->counted('20270203')[$group.'|soft|de'])->toBe([
        'card_clicked|card:'.$fields['slots'][11][0] => 1,
        'clicked|' => 1,
        'exposed|' => 1,
        'repaired_exposed|' => 1,
    ]);
})->with(['subjects_fixed', 'subjects_random', 'games_fixed', 'games_random']);

it('prints nothing of the counter without a group', function (string $setting, mixed $value, string $agent): void {
    config()->set($setting, $value);

    foreach (['/uz', '/uz/games/colors'] as $path) {
        $html = $this->cards->browse('one')->get($path, ['User-Agent' => $agent])->assertOk()->getContent();

        expect(preg_match('#data-home-card#', $html))->toBe(0)
            ->and(homeCardScripts($html))->toBe([]);
    }

    expect($this->cards->keys('home-cards:*'))->toBe([]);
})->with([
    'the switch is off' => ['home.cards.enabled', false, HomeCardRun::AGENT],
    'no salt' => ['home.cards.experiment.salt', '', HomeCardRun::AGENT],
    'no visitor cookie' => ['edugames.analytics.visitor_cookie_enabled', false, HomeCardRun::AGENT],
    'a declared bot' => ['home.cards.enabled', true, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
]);

it('names its game to the counter on every play page', function (): void {
    config()->set('chess.enabled', true);
    $this->seed(EducationSeeder::class);
    $owner = User::factory()->create();
    $body = "Bir kuni kichkina quyon ormonga chiqdi va do'stlarini qidirdi.";
    $passage = App\Models\ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'title' => 'Counter passage',
        'language' => 'uz',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => App\Models\ReadingPassage::VISIBILITY_PUBLIC,
        'source' => App\Models\ReadingPassage::SOURCE_MANUAL,
    ]);
    $set = fn (string $game): string => GameSetFactory::create($owner, $game)->uuid;
    $pages = [
        'tug_of_war' => '/uz/games/tug-of-war/math',
        'baraban' => '/uz/games/baraban/'.$set(GameContentService::GAME_BARABAN),
        'match_pairs' => '/uz/games/match-pairs/'.$set(GameContentService::GAME_MATCH_PAIRS),
        'grouping' => '/uz/games/grouping/'.$set(GameContentService::GAME_GROUPING),
        'jeopardy' => '/uz/games/jeopardy/'.$set(GameContentService::GAME_JEOPARDY),
        'tickets' => '/uz/games/tickets/'.$set(GameContentService::GAME_TICKETS),
        'true_false' => '/uz/games/true-false/'.$set(GameContentService::GAME_TRUE_FALSE),
        'odd_one_out' => '/uz/games/odd-one-out/'.$set(GameContentService::GAME_ODD_ONE_OUT),
        'colors' => '/uz/games/colors',
        'flags' => '/uz/games/flags',
        'memory' => '/uz/games/memory',
        'mental-arithmetic' => '/uz/games/mental-arithmetic',
        'speed_reading' => '/uz/games/speed-reading/'.$passage->public_id,
        'chess' => '/uz/games/chess/bot?level=2',
    ];
    $printed = [];

    foreach ($pages as $game => $path) {
        $html = $this->actingAs($owner)->get($path, ['User-Agent' => HomeCardRun::AGENT])->getContent();

        expect([$game, preg_match_all('#<script type="application/json" data-home-cards-play>(.*?)</script>#s', $html, $found)])->toBe([$game, 1])
            ->and(homeCardScripts($html))->toBe(['resources/js/home-cards-play.js']);

        $values = json_decode($found[1][0], true);
        expect($values['url'])->toEndWith('/api/v1/home-cards/events');
        $printed[$game] = [$values['game'], $values['counted']];
    }

    expect($printed)->toBe([
        'tug_of_war' => ['tug_of_war', true],
        'baraban' => ['baraban', false],
        'match_pairs' => ['match_pairs', false],
        'grouping' => ['grouping', false],
        'jeopardy' => ['jeopardy', true],
        'tickets' => ['tickets', false],
        'true_false' => ['true_false', true],
        'odd_one_out' => ['odd_one_out', true],
        'colors' => ['colors', true],
        'flags' => ['flags', false],
        'memory' => ['memory', false],
        'mental-arithmetic' => ['mental-arithmetic', false],
        'speed_reading' => ['speed_reading', false],
        'chess' => ['chess', false],
    ]);
});

it('refuses every event that needs a context when the context is not its own', function (Closure $context): void {
    $visit = ['slot' => 2, 'visit' => HOME_CARD_OPENING];

    $this->cards->send('one', $context($this->cards), [
        ['event' => 'exposed'],
        ['event' => 'seen', 'slots' => [1]],
        ['event' => 'click', ...$visit],
        ['event' => 'arrived', ...$visit],
        ['event' => 'card_played_60s', 'game' => 'true_false', ...$visit],
        ['event' => 'round_started', 'game' => 'true_false', 'round' => HOME_CARD_GAME_ROUND, ...$visit],
        ['event' => 'finished', 'game' => 'true_false', 'round' => HOME_CARD_GAME_ROUND, ...$visit],
    ])->assertStatus(422)->assertExactJson(['accepted' => 0, 'ignored' => 0, 'refused' => 7, 'cohort' => null]);

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_refused_context_invalid|' => 7]])
        ->and($this->cards->keys('home-cards:*:cohort:*'))->toBe([]);
})->with([
    'missing' => [fn (HomeCardRun $cards) => null],
    'empty' => [fn (HomeCardRun $cards) => ''],
    'no signature' => [fn (HomeCardRun $cards) => strstr($cards->context('one', '20270203'), '.', true)],
    'of another browser' => [fn (HomeCardRun $cards) => $cards->context('two', '20270203')],
    'signature changed' => [function (HomeCardRun $cards): string {
        $context = $cards->context('one', '20270203');

        return substr($context, 0, -1).($context[-1] === '0' ? '1' : '0');
    }],
    'cards changed under the old signature' => [function (HomeCardRun $cards): string {
        [$encoded, $signature] = explode('.', $cards->context('one', '20270203'));
        $json = str_replace('"tug_math"', '"tug_what"', base64_decode(strtr($encoded, '-_', '+/')));

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=').'.'.$signature;
    }],
    'of another experiment under the same salt' => [function (HomeCardRun $cards): string {
        config()->set('home.cards.experiment.id', 'another-run');
        $context = $cards->context('one', '20270203');
        config()->set('home.cards.experiment.id', $cards->id);

        return $context;
    }],
]);

it('counts a round for the cohort when only its card part is refused', function (): void {
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']])->assertOk();
    $round = ['game' => 'true_false', 'round' => HOME_CARD_GAME_ROUND, 'slot' => 2, 'visit' => HOME_CARD_OPENING];

    $this->cards->send('one', $this->cards->context('two', '20270203'), [
        ['event' => 'round_started', ...$round],
        ['event' => 'finished', ...$round],
        ['event' => 'card_played_60s', 'game' => 'true_false', 'slot' => 2, 'visit' => HOME_CARD_OPENING],
    ])->assertOk()->assertExactJson(['accepted' => 2, 'ignored' => 0, 'refused' => 1, 'cohort' => $this->cards->id.'|20270203']);

    expect($this->cards->counted('20270203'))->toBe(HomeCardRun::sorted([
        'games_random|soft|ru' => [
            'exposed|' => 1, 'started|' => 1, 'started|game:true_false' => 1, 'rounds_started|game:true_false' => 1,
            'finished|' => 1, 'finished|game:true_false' => 1, 'rounds_finished|game:true_false' => 1,
        ],
        '||' => ['events_accepted|' => 3, 'events_card_refused_context_invalid|' => 2, 'events_refused_context_invalid|' => 1],
    ]));
});

it('refuses a card step whose game is not the game of the slot', function (int $slot, string $game): void {
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']])->assertOk();
    $card = ['slot' => $slot, 'visit' => HOME_CARD_OPENING, 'game' => $game];

    $this->cards->send('one', $this->cards->context('one', '20270203'), [
        ['event' => 'round_started', 'round' => HOME_CARD_GAME_ROUND, ...$card],
        ['event' => 'finished', 'round' => HOME_CARD_GAME_ROUND, ...$card],
        ['event' => 'card_played_60s', ...$card],
    ])->assertStatus(422)->assertJsonPath('refused', 3);

    expect($this->cards->counted('20270203'))->toBe([
        'games_random|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1, 'events_refused_event_invalid|' => 3],
    ]);
})->with([
    'a demo is tug of war' => [1, 'true_false'],
    'true or false is not odd one out' => [2, 'odd_one_out'],
    'jeopardy is not tug of war' => [4, 'tug_of_war'],
    'colors is not jeopardy' => [5, 'jeopardy'],
]);

it('refuses each malformed event and lets the good one of the same request count', function (): void {
    $click = ['event' => 'click', 'slot' => 2, 'visit' => HOME_CARD_OPENING];
    $round = ['event' => 'round_started', 'game' => 'true_false', 'round' => HOME_CARD_GAME_ROUND];
    $malformed = [
        'no name' => ['slot' => 2],
        'an unknown name' => ['event' => 'opened_twice'],
        'a name that is no text' => ['event' => ['exposed']],
        'no slots' => ['event' => 'seen'],
        'an empty list of slots' => ['event' => 'seen', 'slots' => []],
        'a slot twice' => ['event' => 'seen', 'slots' => [3, 3]],
        'slot 13 seen' => ['event' => 'seen', 'slots' => [12, 13]],
        'slots with names' => ['event' => 'seen', 'slots' => ['a' => 1]],
        'thirteen slots' => ['event' => 'seen', 'slots' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 1]],
        'slot 0' => [...$click, 'slot' => 0],
        'slot 13' => [...$click, 'slot' => 13],
        'a slot as text' => [...$click, 'slot' => '2'],
        'no slot' => ['event' => 'click', 'visit' => HOME_CARD_OPENING],
        'no visit' => ['event' => 'arrived', 'slot' => 2],
        'a short visit' => [...$click, 'visit' => substr(HOME_CARD_OPENING, 1)],
        'upper case' => [...$click, 'visit' => strtoupper(HOME_CARD_OPENING)],
        'no round' => ['event' => 'round_started', 'game' => 'true_false'],
        'a round that is a list' => [...$round, 'round' => [HOME_CARD_GAME_ROUND]],
        'a round of a game outside the five' => [...$round, 'game' => 'chess'],
        'a round of no game' => ['event' => 'finished', 'round' => HOME_CARD_GAME_ROUND],
        'a slot without its visit' => [...$round, 'slot' => 2],
        'a visit without its slot' => [...$round, 'visit' => HOME_CARD_OPENING],
        '60 seconds of a game outside the five' => ['event' => 'played_60s', 'game' => 'flags'],
        '60 seconds of a card without a visit' => ['event' => 'card_played_60s', 'game' => 'true_false', 'slot' => 2],
        'one of the five as opened' => ['event' => 'opened', 'game' => 'colors'],
        'an unknown game' => ['event' => 'opened', 'game' => 'edu_quiz'],
        'opened without a game' => ['event' => 'opened'],
    ];
    $context = $this->cards->context('one', '20270203');

    foreach ($malformed as $name => $event) {
        $answer = $this->cards->send('one', $context, [$event]);

        expect([$name, $answer->status(), $answer->json('refused'), $answer->json('cohort')])->toBe([$name, 422, 1, null]);
    }

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_refused_event_invalid|' => 27]])
        ->and($this->cards->keys('home-cards:*'))->toBe(['home-cards:experiments', $this->cards->key('count:20270203'), $this->cards->key('run')]);

    $this->cards->send('one', $context, [$malformed['slot 13'], ['event' => 'exposed']])->assertOk()
        ->assertExactJson(['accepted' => 1, 'ignored' => 0, 'refused' => 1, 'cohort' => $this->cards->id.'|20270203']);

    expect($this->cards->counted('20270203'))->toBe([
        'games_random|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1, 'events_refused_event_invalid|' => 28],
    ]);
});

it('refuses a malformed body and counts it as one refused message', function (Closure $body): void {
    $this->cards->browse('one')->postJson(HomeCardRun::URL, $body($this->cards), ['X-Requested-With' => 'XMLHttpRequest', 'Origin' => 'http://localhost'])
        ->assertStatus(422)
        ->assertJsonMissingPath('accepted');

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_refused_event_invalid|' => 1]])
        ->and($this->cards->keys('home-cards:*:cohort:*'))->toBe([]);
})->with([
    'no events' => [fn (HomeCardRun $cards) => ['context' => null]],
    'an empty list' => [fn (HomeCardRun $cards) => ['context' => null, 'events' => []]],
    'twenty-one events' => [fn (HomeCardRun $cards) => ['context' => $cards->context('one', '20270203'), 'events' => array_fill(0, 21, ['event' => 'exposed'])]],
    'events with names' => [fn (HomeCardRun $cards) => ['context' => null, 'events' => ['first' => ['event' => 'exposed']]]],
    'an event that is text' => [fn (HomeCardRun $cards) => ['context' => null, 'events' => ['exposed']]],
    'a context that is a list' => [fn (HomeCardRun $cards) => ['context' => ['a'], 'events' => [['event' => 'exposed']]]],
    'a context of 4,097 characters' => [fn (HomeCardRun $cards) => ['context' => str_repeat('a', 4097), 'events' => [['event' => 'exposed']]]],
]);

it('reads a context of 4,096 characters', function (): void {
    $this->cards->send('one', str_repeat('a', 4096), [['event' => 'exposed']])
        ->assertStatus(422)->assertJsonPath('refused', 1);

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_refused_context_invalid|' => 1]]);
});

it('takes a body of 65,536 bytes and refuses one more byte', function (): void {
    $body = ['context' => $this->cards->context('one', '20270203'), 'events' => [['event' => 'exposed']], 'padding' => ''];
    $body['padding'] = str_repeat('a', 65536 - strlen(json_encode($body)));
    $headers = ['X-Requested-With' => 'XMLHttpRequest', 'Origin' => 'http://localhost'];

    $this->cards->browse('one')->postJson(HomeCardRun::URL, $body, $headers)->assertOk()->assertJsonPath('accepted', 1);
    $this->cards->browse('two')->postJson(HomeCardRun::URL, [...$body, 'padding' => $body['padding'].'a'], $headers)->assertStatus(413);
    $this->cards->browse('two')->postJson(HomeCardRun::URL, [...$body, 'padding' => $body['padding'].'a'], [...$headers, 'User-Agent' => 'bingbot/2.0'])->assertStatus(413);

    expect($this->cards->counted('20270203'))->toBe([
        'games_random|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1, 'events_ignored|' => 1, 'events_refused_event_invalid|' => 1],
    ]);
});

it('gives a refused body its own answer while Redis is away', function (): void {
    $this->cards->breakRedis();

    $this->cards->send('one', null, [])->assertStatus(422);
    $this->cards->send('one', null, [['event' => 'exposed', 'padding' => str_repeat('a', 65536)]])->assertStatus(413);
});

it('refuses an event with a field its row does not list', function (array $event): void {
    $context = $this->cards->context('one', '20270203');

    $this->cards->send('one', $context, [$event])->assertStatus(422)
        ->assertExactJson(['accepted' => 0, 'ignored' => 0, 'refused' => 1, 'cohort' => null]);
    $this->cards->send('one', $context, [['event' => 'exposed']])->assertOk();
    $this->cards->send('one', $context, [$event])->assertStatus(422);

    expect($this->cards->counted('20270203'))->toBe([
        'games_random|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1, 'events_refused_event_invalid|' => 2],
    ])->and($this->cards->keys('home-cards:*:round:*'))->toBe([]);
})->with(function (): array {
    $card = ['slot' => 2, 'visit' => HOME_CARD_OPENING];
    $game = ['game' => 'true_false'];
    $round = ['round' => HOME_CARD_GAME_ROUND];

    return [
        '60 seconds with a round' => [['event' => 'played_60s', ...$game, ...$round]],
        '60 seconds with a round that is a list' => [['event' => 'played_60s', ...$game, 'round' => [HOME_CARD_GAME_ROUND]]],
        '60 seconds with a card' => [['event' => 'played_60s', ...$game, ...$card]],
        '60 seconds of a card with a round' => [['event' => 'card_played_60s', ...$game, ...$card, ...$round]],
        '60 seconds of a card with a round that is a list' => [['event' => 'card_played_60s', ...$game, ...$card, 'round' => [HOME_CARD_GAME_ROUND]]],
        'exposed with slots' => [['event' => 'exposed', 'slots' => [1]]],
        'seen with a visit' => [['event' => 'seen', 'slots' => [1], 'visit' => HOME_CARD_OPENING]],
        'a click with a game' => [['event' => 'click', ...$card, ...$game]],
        'arrived with a round' => [['event' => 'arrived', ...$card, ...$round]],
        'a start with slots' => [['event' => 'round_started', ...$game, ...$round, ...$card, 'slots' => [2]]],
        'an end with a field nobody knows' => [['event' => 'finished', ...$game, ...$round, 'score' => 7]],
        'opened with an empty round' => [['event' => 'opened', 'game' => 'chess', 'round' => null]],
    ];
});

it('takes twenty events', function (): void {
    $this->cards->send('one', $this->cards->context('one', '20270203'), array_fill(0, 20, ['event' => 'exposed']))
        ->assertOk()->assertJsonPath('accepted', 20);
});

it('ignores a declared bot and a request without a browser id', function (): void {
    $context = $this->cards->context('one', '20270203');
    $ignored = ['accepted' => 0, 'ignored' => 2, 'refused' => 0, 'cohort' => null];
    $events = [['event' => 'exposed'], ['event' => 'click', 'slot' => 2, 'visit' => HOME_CARD_OPENING]];

    $this->postJson(HomeCardRun::URL, ['context' => $context, 'events' => $events], ['User-Agent' => HomeCardRun::AGENT, 'X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()->assertExactJson($ignored);
    $this->cards->send('one', $context, $events, ['User-Agent' => 'Mozilla/5.0 (compatible; bingbot/2.0)'])
        ->assertOk()->assertExactJson($ignored);

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_ignored|' => 4]])
        ->and($this->cards->keys('home-cards:*:cohort:*'))->toBe([]);
});

it('counts nothing from an excluded network', function (): void {
    config()->set('edugames.analytics.guest_excluded_asns', [64496]);
    $this->mock(IpLocationService::class, fn ($mock) => $mock->shouldReceive('asn')
        ->andReturnUsing(fn (string $ip): ?int => ['203.0.113.9' => 64496, '198.51.100.7' => 64500][$ip] ?? null));
    $context = $this->cards->context('one', '20270203');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    $this->cards->send('one', $context, [['event' => 'exposed']])->assertOk()
        ->assertExactJson(['accepted' => 0, 'ignored' => 1, 'refused' => 0, 'cohort' => null]);

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_ignored|' => 1]]);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
    $this->cards->send('one', $context, [['event' => 'exposed']])->assertOk()->assertJsonPath('accepted', 1);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    $this->cards->send('one', $context, [['event' => 'opened', 'game' => 'chess']])->assertOk()
        ->assertExactJson(['accepted' => 0, 'ignored' => 1, 'refused' => 0, 'cohort' => $this->cards->id.'|20270203']);

    expect($this->cards->counted('20270203'))->toBe([
        'games_random|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1, 'events_ignored|' => 2],
    ]);
});

it('does not exist while the experiment is off', function (string $setting, mixed $value): void {
    $context = $this->cards->context('one', '20270203');
    config()->set($setting, $value);

    $this->cards->send('one', $context, [['event' => 'exposed']])->assertNotFound();
    $this->cards->send('one', $context, [])->assertNotFound();

    expect($this->cards->keys('home-cards:*'))->toBe([]);
})->with([
    'the switch' => ['home.cards.enabled', false],
    'no id' => ['home.cards.experiment.id', ''],
    'no salt' => ['home.cards.experiment.salt', ''],
    'no visitor cookie' => ['edugames.analytics.visitor_cookie_enabled', false],
]);

it('is switched off by an experiment id that is not of small letters, digits and hyphens', function (string $id, bool $valid): void {
    $warnings = $this->cards->warnings();
    config()->set('home.cards.experiment.id', $id);

    $this->cards->send('one', null, [['event' => 'opened', 'game' => 'chess']])->assertStatus($valid ? 200 : 404);

    expect($warnings->getArrayCopy())->toBe($valid ? [] : [['warning', 'home_cards.misconfigured', ['id_present' => true, 'id_valid' => false, 'salt_present' => true, 'visitor_cookie' => true]]])
        ->and($this->cards->keys('home-cards:'.$id.':count:*'))->toHaveCount($valid ? 1 : 0);
})->with([
    'one character' => ['a', true],
    '64 characters' => [str_repeat('home-9-a', 8), true],
    '65 characters' => [str_repeat('home-9-a', 8).'b', false],
    'a capital' => ['Home-cards', false],
    'an underscore' => ['home_cards', false],
    'the separator of a key' => ['home:cards', false],
    'the separator of a counter' => ['home|cards', false],
    'a space inside' => ['home cards', false],
    'a letter outside a to z' => ['höme', false],
]);

it('takes sixty requests a minute from one browser and holds back no other', function (): void {
    foreach (range(1, 60) as $message) {
        $this->cards->send('one', null, [['event' => 'opened', 'game' => 'chess']])->assertOk();
    }

    $this->cards->send('one', null, [['event' => 'opened', 'game' => 'chess']])->assertStatus(429);
    $this->cards->send('two', null, [['event' => 'opened', 'game' => 'chess']])->assertOk();
    $this->cards->at('2027-02-03 10:01:01')->send('one', null, [['event' => 'opened', 'game' => 'chess']])->assertOk();

    expect($this->cards->counted('20270203'))->toBe(['||' => ['events_ignored|' => 62]]);
});

it('gives each browser of one account its own sixty requests a minute', function (): void {
    $this->actingAs(User::factory()->create());

    foreach (range(1, 60) as $message) {
        $this->cards->send('one', null, [['event' => 'opened', 'game' => 'chess']])->assertOk();
    }

    $this->cards->send('one', null, [['event' => 'opened', 'game' => 'chess']])->assertStatus(429);
    $this->cards->send('two', null, [['event' => 'opened', 'game' => 'chess']])->assertOk();
});

it('limits an account without a browser id by the account', function (): void {
    $send = fn (string $address) => $this->withServerVariables(['REMOTE_ADDR' => $address])->postJson(
        HomeCardRun::URL,
        ['context' => null, 'events' => [['event' => 'opened', 'game' => 'chess']]],
        ['Origin' => 'http://localhost', 'X-Requested-With' => 'XMLHttpRequest', 'User-Agent' => HomeCardRun::AGENT],
    );
    $this->actingAs(User::factory()->create());

    foreach (range(1, 60) as $message) {
        $send('198.51.100.7')->assertOk();
    }

    $send('198.51.100.8')->assertStatus(429);
});

it('writes one warning for a request when the store that throttles it is of no use', function (string $store): void {
    config()->set('database.redis.home_cards_away', [...config('database.redis.default'), 'port' => 1]);
    config()->set('cache.stores.home_cards_away', ['driver' => 'redis', 'connection' => 'home_cards_away']);
    config()->set('cache.stores.home_cards_none', ['driver' => 'null']);
    config()->set('home.cards.experiment.salt', '');
    $warnings = $this->cards->warnings();
    config()->set('cache.default', $store);

    foreach ([1, 2] as $request) {
        $this->cards->browse('one')->get('/uz')->assertOk();

        expect(array_count_values(array_column($warnings->getArrayCopy(), 1)))->toBe(['home_cards.misconfigured' => $request]);
    }
})->with(['home_cards_away', 'home_cards_none']);

it('refuses a request that is not from a page of the site', function (array $headers, int $status): void {
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']], $headers)->assertStatus($status);

    expect($this->cards->keys('home-cards:*'))->toBe([]);
})->with([
    'a foreign origin' => [['Origin' => 'https://example.org'], 403],
    'a cross-site fetch' => [['Sec-Fetch-Site' => 'cross-site'], 403],
    'no request header of ours' => [['X-Requested-With' => ''], 403],
    'a form body' => [['Content-Type' => 'text/plain'], 415],
]);

it('serves a class behind one address', function (): void {
    foreach (range(1, 30) as $pupil) {
        foreach (range(1, 5) as $message) {
            $this->cards->send($pupil, $this->cards->context($pupil, '20270203'), [['event' => 'exposed']])->assertOk();
        }
    }

    expect($this->cards->counted('20270203'))->toBe([
        'games_random|soft|ru' => ['exposed|' => 30],
        '||' => ['events_accepted|' => 150],
    ]);
});

it('answers 503 when a script or a read ends in an error, and writes nothing', function (string $key): void {
    $context = $this->cards->context('one', '20270203');
    $click = [['event' => 'click', 'slot' => 2, 'visit' => HOME_CARD_OPENING]];
    $this->cards->send('one', $context, [['event' => 'exposed']])->assertOk();
    $counted = $this->cards->counted('20270203');
    $name = $this->cards->keys('home-cards:*'.$key)[0] ?? null;

    if ($name === null) {
        $this->cards->send('one', $context, $click)->assertOk();
        $counted = $this->cards->counted('20270203');
        $name = $this->cards->keys('home-cards:*'.$key.'*')[0];
    }

    Redis::del($name);
    in_array($key, [':run', ':cohorts'], true) ? Redis::sAdd($name, 'broken') : Redis::set($name, 'broken');

    $answer = $this->cards->send('one', $context, [['event' => 'click', 'slot' => 3, 'visit' => HOME_CARD_OPENING]])->assertStatus(503);

    expect($answer->getContent())->not->toContain('WRONGTYPE')
        ->and($key === ':count:20270203' ? $counted : $this->cards->counted('20270203'))->toBe($counted);
})->with([
    'the cohort' => [':cohort:*'],
    'the counters' => [':count:20270203'],
    'the run number' => [':run'],
    'the number of cohorts' => [':cohorts'],
    'the list of experiments' => ['experiments'],
    'a marker' => [':visit:'],
]);

it('answers 503 while Redis is away, warns once without personal data, and the pages stay', function (): void {
    $context = $this->cards->context('one', '20270203');
    $this->cards->send('one', $context, [['event' => 'exposed']])->assertOk();
    $this->cards->breakRedis();
    $warnings = $this->cards->warnings();

    $this->cards->send('one', $context, [['event' => 'opened', 'game' => 'chess']])->assertStatus(503);
    $this->cards->send('two', $this->cards->context('two', '20270203'), [['event' => 'exposed']])->assertStatus(503);

    expect($warnings->getArrayCopy())->toBe([['warning', 'home_cards.events_unavailable', [
        'exception' => App\Services\Home\HomeCardStoreUnavailable::class,
        'reason' => 'home_cards.store_unreachable',
    ]]]);

    $this->cards->at('2027-02-04 10:00:00');

    foreach (['/uz', '/ru', '/uz/pricing', '/uz/games/colors', '/uz/games/flags', '/uz/games/tug-of-war/math'] as $path) {
        $this->cards->browse('one')->get($path)->assertOk();
    }

    $home = (string) $this->cards->browse('one')->get('/uz')->getContent();
    expect(substr_count($home, 'data-home-card-slot='))->toBe(12);
});
