<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use Database\Seeders\EducationSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config(['games.questions.free_max' => 60]);
});

function checkContractSet(User $owner, string $kind): ContentSet
{
    return match ($kind) {
        'own' => GameSetFactory::create($owner, GameContentService::GAME_GROUPING),
        'tickets' => GameSetFactory::create($owner, GameContentService::GAME_TICKETS),
        'true and false' => GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE),
        'daily statements' => GameSetFactory::create($owner, GameContentService::GAME_TICKETS, [
            'questions' => array_map(fn (int $i): array => [
                'ticket' => intdiv($i, 2) + 1,
                'question' => sprintf('QA-QUESTION-%02d', $i),
                'answer' => sprintf('QA-ANSWER-%02d', $i),
            ], range(0, 17)),
        ]),
    };
}

/**
 * @return array<string, mixed>
 */
function checkContractPage(object $test, ContentSet $set): array
{
    $html = (string) $test->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent();
    expect(preg_match('/<script type="application\/json" data-game-payload>(.*?)<\/script>/s', $html, $payload))->toBe(1)
        ->and(preg_match('/data-check-url="([^"]+)"/', $html, $url))->toBe(1);

    return json_decode($payload[1], true, flags: JSON_THROW_ON_ERROR) + ['check_url' => html_entity_decode($url[1])];
}

/**
 * @return list<array{element_id: int, group_key: string}>
 */
function checkContractAnswers(ContentSet $set, string $locale = 'uz'): array
{
    app()->setLocale($locale);

    return collect(app(GameProjectionService::class)->payloadFor($set->fresh(), GameContentService::GAME_GROUPING, $locale)['elements'])
        ->map(fn (array $element): array => ['element_id' => $element['id'], 'group_key' => $element['group_key']])
        ->sortBy('element_id')
        ->values()
        ->all();
}

function checkContractRevision(object $test, ContentSet $set): string
{
    return (string) (checkContractPage($test, $set)['play_revision'] ?? '');
}

function checkContractPost(object $test, array $page, array $body): TestResponse
{
    return $test->postJson($page['check_url'], $body
        + ['play_revision' => $page['play_revision'] ?? 'not on the page']
        + (isset($page['statement_day']) ? ['statement_day' => $page['statement_day']] : []));
}

function checkContractWrongKey(array $page, string $right): string
{
    return (string) collect($page['groups'])->pluck('key')->first(fn (string $key): bool => $key !== $right);
}

function checkContractPicture(User $owner): MediaAsset
{
    $uuid = (string) Str::uuid();
    Storage::disk('local')->put('content/questions/'.$uuid.'.webp', 'question-image-bytes');

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'content/questions/'.$uuid.'.webp',
        'original_name' => 'rasm.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 20,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);
}

function checkContractRow(ContentSet $set, string $type, int $index = 0): ContentItem
{
    return $set->items()->where('type', $type)->orderBy('id')->get()->get($index);
}

dataset('checked sets', ['own', 'tickets', 'true and false', 'daily statements']);

it('stops a page whose card was given another text and group under the same id', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'own');
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);
    $editor = app(GameContentService::class)->groupingEditorData($set, 'uz');

    checkContractPost($this, $page, $cards[0])->assertOk()->assertExactJson(['data' => ['correct' => true]]);

    $questions = collect($editor['elements'])->map(fn (array $element): array => [
        'id' => $element['id'], 'group_key' => $element['group_key'], 'type' => 'text', 'text' => $element['text'],
    ])->all();
    $questions[0] = [...$questions[0], 'text' => 'Boshqa karta', 'group_key' => 'wild'];
    $this->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, GameSetFactory::payload(GameContentService::GAME_GROUPING, [
        'groups' => collect($editor['groups'])->map(fn (array $group): array => [
            'id' => $group['id'], 'key' => $group['key'], 'name' => $group['name'], 'color' => $group['color'],
        ])->all(),
        'questions' => $questions,
    ])))->assertSessionHasNoErrors()->assertRedirect();

    expect(checkContractAnswers($set)[0])->toBe(['element_id' => $cards[0]['element_id'], 'group_key' => 'wild']);

    foreach ([$cards[0], ['placements' => $cards], ['scope' => 'partial', 'placements' => [$cards[0]]]] as $body) {
        checkContractPost($this, $page, $body)
            ->assertStatus(409)
            ->assertExactJson([
                'success' => false,
                'code' => 'set_changed',
                'message_key' => 'grouping.round.set_changed',
                'message' => __('grouping.round.set_changed', [], 'uz'),
            ]);
    }

    checkContractPost($this, checkContractPage($this, $set), checkContractAnswers($set)[0])
        ->assertOk()
        ->assertJsonPath('data.correct', true);
});

it('stops a page of a projected set whose question was changed', function (string $kind): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, $kind);
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);

    checkContractPost($this, $page, $cards[0])->assertOk()->assertJsonPath('data.correct', true);
    $set->items()->whereKey($cards[0]['element_id'])->update(['prompt' => 'Boshqa savol']);

    foreach ([$cards[0], ['placements' => $cards], ['scope' => 'partial', 'placements' => [$cards[0]]]] as $body) {
        checkContractPost($this, $page, $body)->assertStatus(409)->assertJsonPath('code', 'set_changed');
    }
})->with(['tickets', 'true and false', 'daily statements']);

it('answers the present page in all three forms', function (string $kind): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, $kind);
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);
    $wrong = [...$cards[0], 'group_key' => checkContractWrongKey($page, $cards[0]['group_key'])];
    $verdicts = fn (array $placements, bool $first): array => collect($placements)
        ->map(fn (array $card, int $index): array => ['element_id' => $card['element_id'], 'correct' => $index > 0 || $first])
        ->all();

    checkContractPost($this, $page, $cards[0])->assertOk()->assertExactJson(['data' => ['correct' => true]]);
    checkContractPost($this, $page, $wrong)->assertOk()->assertExactJson(['data' => ['correct' => false]]);
    checkContractPost($this, $page, [...$cards[0], 'element_id' => (string) $cards[0]['element_id']])->assertOk()->assertJsonPath('data.correct', true);

    checkContractPost($this, $page, ['placements' => $cards])->assertOk()->assertExactJson(['data' => [
        'results' => $verdicts($cards, true), 'correct_count' => count($cards), 'incorrect_count' => 0, 'all_correct' => true,
    ]]);
    $mixed = array_replace($cards, [$wrong]);
    checkContractPost($this, $page, ['placements' => $mixed])->assertOk()->assertExactJson(['data' => [
        'results' => $verdicts($cards, false), 'correct_count' => count($cards) - 1, 'incorrect_count' => 1, 'all_correct' => false,
    ]]);

    foreach ([1, count($cards) - 1] as $size) {
        $part = array_slice($mixed, 0, $size);
        checkContractPost($this, $page, ['scope' => 'partial', 'placements' => $part])->assertOk()->assertExactJson(['data' => [
            'results' => $verdicts($part, false), 'correct_count' => $size - 1, 'incorrect_count' => 1,
        ]]);
    }
})->with('checked sets');

it('refuses what the set does not hold when the page names its revision', function (string $kind): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, $kind);
    $foreign = checkContractAnswers(checkContractSet($owner, 'own'))[0]['element_id'];
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);
    $id = $cards[0]['element_id'];
    $key = $cards[0]['group_key'];

    foreach ([
        'unknown card' => ['element_id' => $foreign, 'group_key' => $key],
        'unknown group' => ['element_id' => $id, 'group_key' => 'retired_key'],
        'no group' => ['element_id' => $id],
        'blank group' => ['element_id' => $id, 'group_key' => ' '],
        'no card' => ['group_key' => $key],
        'nothing' => [],
        'full with an unknown group' => ['placements' => array_replace($cards, [['element_id' => $id, 'group_key' => 'retired_key']])],
        'full with an unknown card' => ['placements' => array_replace($cards, [['element_id' => $foreign, 'group_key' => $key]])],
        'full with a repeated card' => ['placements' => array_replace($cards, [$cards[1]])],
        'full with a card too few' => ['placements' => array_slice($cards, 1)],
        'full that is a word' => ['placements' => 'all'],
        'part with none' => ['scope' => 'partial', 'placements' => []],
        'part without a list' => ['scope' => 'partial', ...$cards[0]],
        'part with all' => ['scope' => 'partial', 'placements' => $cards],
        'part with a repeated card' => ['scope' => 'partial', 'placements' => [$cards[0], $cards[0]]],
        'part with a card repeated as text' => ['scope' => 'partial', 'placements' => [$cards[0], [...$cards[0], 'element_id' => (string) $id]]],
        'part with a foreign card' => ['scope' => 'partial', 'placements' => [['element_id' => $foreign, 'group_key' => $key]]],
        'part with an unknown group' => ['scope' => 'partial', 'placements' => [['element_id' => $id, 'group_key' => 'retired_key']]],
        'unknown scope' => ['scope' => 'everything', 'placements' => $cards],
        'empty scope' => ['scope' => '', 'placements' => $cards],
        'null scope' => ['scope' => null, 'placements' => $cards],
        'scope as a list' => ['scope' => ['partial'], 'placements' => $cards],
    ] as $case => $body) {
        $response = checkContractPost($this, $page, $body);

        expect($response->status())->toBe(422, $case);
        $response->assertJsonPath('code', 'validation_failed')->assertJsonMissingPath('data');
    }
})->with('checked sets');

it('refuses a scope without a revision and a revision that is not a text', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'own');
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);

    foreach ([
        ['scope' => 'partial', 'placements' => [$cards[0]]],
        ['scope' => 'everything', 'placements' => $cards],
        ['placements' => $cards, 'play_revision' => null],
        ['placements' => $cards, 'play_revision' => ''],
        ['placements' => $cards, 'play_revision' => [$page['play_revision'] ?? '']],
        [...$cards[0], 'play_revision' => null],
    ] as $body) {
        $this->postJson($page['check_url'], $body)->assertStatus(422)->assertJsonValidationErrors('play_revision');
    }

    $this->postJson($page['check_url'], $cards[0] + ['play_revision' => 'abc'])->assertStatus(409)->assertJsonPath('code', 'set_changed');
    $this->postJson($page['check_url'], ['scope' => 'everything', 'placements' => $cards, 'play_revision' => 'abc'])->assertStatus(409);
});

it('answers a page opened before the release as it did', function (string $kind): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, $kind);
    $foreign = checkContractAnswers(checkContractSet($owner, 'own'))[0]['element_id'];
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);
    $id = $cards[0]['element_id'];
    $post = fn (array $body): TestResponse => $this->postJson('/uz/games/grouping/'.$set->uuid.'/check', $body);

    $post($cards[0])->assertOk()->assertExactJson(['data' => ['correct' => true]]);
    $post(['element_id' => $id, 'group_key' => 'retired_key'])->assertOk()->assertExactJson(['data' => ['correct' => false]]);
    $post(['element_id' => $foreign, 'group_key' => $cards[0]['group_key']])->assertOk()->assertExactJson(['data' => ['correct' => false]]);
    $post(['element_id' => $id])->assertStatus(422)->assertJsonValidationErrors('group_key');

    $full = $post(['placements' => $cards])->assertOk();
    expect(array_keys($full->json('data')))->toBe(['results', 'correct_count', 'incorrect_count', 'all_correct'])
        ->and($full->json('data.all_correct'))->toBeTrue();

    $post(['placements' => array_slice($cards, 1)])->assertStatus(422)->assertExactJson([
        'success' => false,
        'code' => 'validation_failed',
        'message_key' => 'validation.failed',
        'message' => __('validation.failed', [], 'uz'),
        'errors' => ['placements' => [[
            'code' => 'invalid',
            'message_key' => 'validation.invalid',
            'message' => __('grouping.validation.complete_submission', [], 'uz'),
        ]]],
    ]);

    $retired = $post(['placements' => array_replace($cards, [['element_id' => $id, 'group_key' => 'retired_key']])]);
    $kind === 'own'
        ? $retired->assertStatus(422)->assertJsonValidationErrors('placements')
        : $retired->assertOk()->assertJsonPath('data.results.0.correct', false)->assertJsonPath('data.incorrect_count', 1);
})->with('checked sets');

it('gives one revision for one graded state and another for every change of it', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'own');
    $this->actingAs($owner);
    $first = checkContractRevision($this, $set);
    $group = checkContractRow($set, GameContentService::ITEM_GROUPING_GROUP);
    $card = checkContractRow($set, GameContentService::ITEM_GROUPING_ELEMENT);

    expect($first)->toMatch('/^[0-9a-f]{64}$/')
        ->and(checkContractRevision($this, $set))->toBe($first);

    foreach ([
        'colour' => [$group, ['answer_payload' => [...$group->answer_payload, 'color' => 'rose']]],
        'picture key' => [$group, ['answer_payload' => [...$group->answer_payload, 'picture' => 'savanna']]],
        'uploaded ground' => [$group, ['media_id' => checkContractPicture($owner)->getKey()]],
        'order' => [$card, ['sort_order' => 90]],
        'plays' => [$set, ['plays_count' => 90]],
        'title' => [$set, ['title' => 'Boshqa nom']],
    ] as $case => [$row, $change]) {
        $row->forceFill($change)->save();
        expect(checkContractRevision($this, $set))->toBe($first, $case);
    }

    $seen = [$first];

    foreach ([
        'text of a card' => [$card, ['prompt' => 'Boshqa matn']],
        'picture of a card' => [$card, ['media_id' => checkContractPicture($owner)->getKey()]],
        'another picture of a card' => [$card, ['media_id' => checkContractPicture($owner)->getKey()]],
        'group of a card' => [$card, ['answer_payload' => [...$card->answer_payload, 'group_key' => 'wild']]],
        'name of a group' => [$group, ['prompt' => 'Boshqa guruh']],
        'key of a group' => [$group, ['answer_payload' => [...$group->answer_payload, 'key' => 'other']]],
    ] as $case => [$row, $change]) {
        $row->forceFill($change)->save();
        $revision = checkContractRevision($this, $set);
        expect(in_array($revision, $seen, true))->toBeFalse($case);
        $seen[] = $revision;
    }

    $card->delete();
    expect(checkContractRevision($this, $set))->not->toBeIn($seen);
});

it('changes the revision of a projected set with its picture and never with the address of it', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'tickets');
    $this->actingAs($owner);
    $plain = checkContractRevision($this, $set);
    $card = checkContractRow($set, GameContentService::ITEM_TICKETS);
    $picture = checkContractPicture($owner);
    $card->forceFill(['media_id' => $picture->getKey()])->save();
    $pictured = checkContractPage($this, $set);

    expect($pictured['play_revision'])->not->toBe($plain);

    $picture->forceFill(['path' => 'content/questions/elsewhere.webp', 'uuid' => (string) Str::uuid()])->save();
    $moved = checkContractPage($this, $set);

    expect(collect($moved['elements'])->pluck('image_url', 'id')->get($card->getKey()))
        ->not->toBe(collect($pictured['elements'])->pluck('image_url', 'id')->get($card->getKey()))
        ->and($moved['play_revision'])->toBe($pictured['play_revision']);
});

it('cannot be worked out without the application key', function (string $kind): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, $kind);
    $projection = app(GameProjectionService::class);
    $revision = $projection->groupingState($set->fresh())->revision();

    expect($projection->groupingState($set->fresh())->revision())->toBe($revision);

    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

    expect($projection->groupingState($set->fresh())->revision())->not->toBe($revision);
})->with('checked sets');

it('keeps the day of a daily set in the revision and out of every other one', function (): void {
    $owner = User::factory()->create();
    $projection = app(GameProjectionService::class);
    $revision = fn (ContentSet $set, string $day): string => $projection->groupingState($set->fresh(), day: $day)->revision();
    $daily = checkContractSet($owner, 'daily statements');

    expect($revision($daily, '2026-12-25'))->toBe($revision($daily, '2026-12-25'))
        ->not->toBe($revision($daily, '2026-12-26'));

    foreach (['own', 'tickets', 'true and false'] as $kind) {
        $set = checkContractSet($owner, $kind);
        expect($revision($set, '2026-12-25'))->toBe($revision($set, '2026-12-26'), $kind);
    }
});

it('tells two days apart that happen to deal the same statements', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TICKETS, [
        'questions' => array_map(fn (int $i): array => ['ticket' => 1, 'question' => 'QA-QUESTION-'.$i, 'answer' => 'QA-ANSWER-'.$i], range(1, 5)),
    ])->fresh();
    $projection = app(GameProjectionService::class);
    $deals = [];
    $revisions = [];

    foreach (range(1, 200) as $offset) {
        $this->travelTo(Carbon::parse('2026-12-25')->addDays($offset));
        $deals[] = json_encode($projection->payloadFor($set, GameContentService::GAME_GROUPING, 'uz')['elements']);
        $revisions[] = $projection->groupingState($set)->revision();
    }

    expect(count(array_unique($deals)))->toBeLessThan(200)
        ->and(array_unique($revisions))->toHaveCount(200);
});

it('keeps the revision of a projected set whose questions were put in another order', function (string $kind): void {
    $set = checkContractSet(User::factory()->create(), $kind);
    $projection = app(GameProjectionService::class);
    $before = $projection->payloadFor($set->fresh(), GameContentService::GAME_GROUPING, 'uz');
    $revision = $projection->groupingState($set->fresh())->revision();
    $set->items()->get()->each(fn (ContentItem $item): bool => $item->forceFill(['sort_order' => 100 - $item->sort_order])->save());
    $after = $projection->payloadFor($set->fresh(), GameContentService::GAME_GROUPING, 'uz');

    expect(array_column($after['elements'], 'id'))->toBe(array_reverse(array_column($before['elements'], 'id')))
        ->and($projection->groupingState($set->fresh())->revision())->toBe($revision);
})->with(['tickets', 'true and false']);

it('accepts a page opened before midnight and names a closed day before a stale revision', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'daily statements');
    $this->actingAs($owner);

    $this->travelTo(Carbon::parse('2026-12-25 23:59:30'));
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);
    expect($page['statement_day'])->toBe('2026-12-25');

    $this->travelTo(Carbon::parse('2026-12-26 00:00:30'));
    Cache::flush();
    checkContractPost($this, $page, $cards[0])->assertOk()->assertJsonPath('data.correct', true);
    checkContractPost($this, $page, ['placements' => $cards])->assertOk()->assertJsonPath('data.all_correct', true);
    checkContractPost($this, $page, ['scope' => 'partial', 'placements' => [$cards[0]]])->assertOk()->assertJsonPath('data.correct_count', 1);
    expect(checkContractRevision($this, $set))->not->toBe($page['play_revision'] ?? '');

    $this->travelTo(Carbon::parse('2026-12-27 00:00:30'));
    $set->items()->whereKey($cards[0]['element_id'])->update(['prompt' => 'Boshqa savol']);
    checkContractPost($this, $page, $cards[0])
        ->assertStatus(409)
        ->assertJsonPath('code', 'statement_day_closed')
        ->assertJsonPath('message_key', 'grouping.play_ui.check_stale');
});

it('grades a reader whose interface is not in the language of the set', function (string $kind): void {
    $set = checkContractSet(User::factory()->create(), $kind);
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();
    $this->actingAs(User::factory()->create(['locale' => 'ru']));

    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set, 'ru');
    expect(collect($cards)->pluck('group_key')->diff(collect($page['groups'])->pluck('key')))->toBeEmpty();

    $this->postJson($page['check_url'], ['placements' => $cards] + (isset($page['statement_day']) ? ['statement_day' => $page['statement_day']] : []))
        ->assertOk()
        ->assertJsonPath('data.all_correct', true);
    checkContractPost($this, $page, ['placements' => $cards])->assertOk()->assertJsonPath('data.all_correct', true);
})->with('checked sets');

it('checks the right to play before it looks at the revision', function (): void {
    $set = checkContractSet(User::factory()->create(), 'own');
    $cards = checkContractAnswers($set);

    $this->actingAs(User::factory()->create())
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', $cards[0] + ['play_revision' => 'abc'])
        ->assertForbidden();
});

it('forbids storing any answer of the check', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'daily statements');
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);

    foreach ([
        [200, $cards[0]],
        [200, ['placements' => $cards]],
        [200, ['scope' => 'partial', 'placements' => [$cards[0]]]],
        [409, [...$cards[0], 'play_revision' => 'abc']],
        [409, [...$cards[0], 'statement_day' => '2020-01-01']],
        [422, ['element_id' => $cards[0]['element_id']]],
        [422, [...$cards[0], 'statement_day' => 'yesterday']],
        [422, ['scope' => 'everything', 'placements' => $cards]],
    ] as [$status, $body]) {
        $header = checkContractPost($this, $page, $body)->assertStatus($status)->headers->get('Cache-Control');
        expect($header)->toContain('no-store')->toContain('private');
    }
});

it('takes an empty group for a real one and never a card without a group', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'own');
    $blank = checkContractRow($set, GameContentService::ITEM_GROUPING_ELEMENT);
    $blank->forceFill(['answer_payload' => ['group_key' => '', 'content_type' => 'text', 'caption' => '']])->save();
    $set->items()->create(['type' => GameContentService::ITEM_GROUPING_GROUP, 'prompt' => 'Bo\'sh guruh', 'language' => 'uz', 'answer_payload' => ['key' => 'empty', 'color' => 'blue'], 'sort_order' => 50]);
    $set->items()->create(['type' => GameContentService::ITEM_GROUPING_GROUP, 'prompt' => 'Kalitsiz guruh', 'language' => 'uz', 'answer_payload' => ['color' => 'blue'], 'sort_order' => 51]);
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $card = checkContractRow($set, GameContentService::ITEM_GROUPING_ELEMENT, 1);

    checkContractPost($this, $page, ['element_id' => $card->getKey(), 'group_key' => 'empty'])->assertOk()->assertJsonPath('data.correct', false);
    checkContractPost($this, $page, ['element_id' => $blank->getKey(), 'group_key' => 'domestic'])->assertOk()->assertJsonPath('data.correct', false);
    checkContractPost($this, $page, ['element_id' => $blank->getKey(), 'group_key' => ''])->assertStatus(422);
    checkContractPost($this, $page, ['scope' => 'partial', 'placements' => [['element_id' => $blank->getKey(), 'group_key' => 'domestic']]])
        ->assertOk()
        ->assertExactJson(['data' => ['results' => [['element_id' => $blank->getKey(), 'correct' => false]], 'correct_count' => 0, 'incorrect_count' => 1]]);
});

it('reads the cards once for the digest and the verdict', function (string $kind): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, $kind);
    $this->actingAs($owner);
    $page = checkContractPage($this, $set);
    $cards = checkContractAnswers($set);

    foreach ([$cards[0], ['placements' => $cards], ['scope' => 'partial', 'placements' => [$cards[0]]]] as $body) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        checkContractPost($this, $page, $body)->assertOk();
        $reads = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'from "content_items"'));
        DB::disableQueryLog();

        expect($reads)->toHaveCount(1);
    }
})->with('checked sets');

it('shows the cards of the state its revision names when a card is changed right after they were read', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'own');
    $this->actingAs($owner);
    $card = checkContractRow($set, GameContentService::ITEM_GROUPING_ELEMENT);
    $old = ['prompt' => $card->prompt, 'answer_payload' => $card->answer_payload];
    $new = ['prompt' => 'Boshqa karta', 'answer_payload' => [...$card->answer_payload, 'group_key' => 'wild']];
    $keys = [$old['prompt'] => $old['answer_payload']['group_key'], $new['prompt'] => 'wild'];
    $revision = checkContractRevision($this, $set);
    $changed = false;

    expect($keys[$old['prompt']])->not->toBe('wild');

    DB::listen(function (QueryExecuted $query) use (&$changed, $card, $new): void {
        if (! $changed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "content_items"')) {
            $changed = true;
            $card->forceFill($new)->save();
        }
    });

    $page = checkContractPage($this, $set);
    $shown = collect($page['elements'])->firstWhere('id', $card->getKey())['text'];
    $answer = fn (): TestResponse => checkContractPost($this, $page, ['element_id' => $card->getKey(), 'group_key' => $keys[$shown]]);

    expect($changed)->toBeTrue()
        ->and(['shown' => $shown, 'revision' => $page['play_revision']])->toBe(['shown' => $old['prompt'], 'revision' => $revision]);
    $answer()->assertStatus(409)->assertJsonPath('code', 'set_changed');

    $card->forceFill($old)->save();
    $answer()->assertOk()->assertExactJson(['data' => ['correct' => true]]);

    $card->forceFill(['prompt' => 'Yana boshqa karta'])->save();
    $answer()->assertStatus(409)->assertJsonPath('code', 'set_changed');
});

it('reads the items of an own set once for the whole page', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'own');
    $this->actingAs($owner);
    DB::enableQueryLog();
    DB::flushQueryLog();
    checkContractPage($this, $set);
    $reads = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'from "content_items"'));
    DB::disableQueryLog();

    expect($reads)->toHaveCount(1);
});

it('never hands a new revision to a page that shows the old cards', function (): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'own');
    $this->actingAs($owner);
    $card = checkContractAnswers($set)[0];
    $edited = false;

    DB::listen(function ($query) use (&$edited, $card): void {
        if ($edited || ! str_contains($query->sql, 'from "content_items"')) {
            return;
        }

        $edited = true;
        DB::table('content_items')->where('id', $card['element_id'])->update(['prompt' => 'Boshqa karta', 'answer_payload' => json_encode(['group_key' => 'wild', 'content_type' => 'text', 'caption' => ''])]);
    });

    $page = checkContractPage($this, $set);
    expect($edited)->toBeTrue();
    checkContractPost($this, $page, $card)->assertStatus(409)->assertJsonPath('code', 'set_changed');
});

it('tells the play page nothing about the group of a card', function (string $kind): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, $kind);
    $this->actingAs($owner);
    $html = (string) $this->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent();
    $page = checkContractPage($this, $set);
    $ids = collect($page['elements'])->pluck('id');

    expect($html)->not->toContain('group_key')
        ->and(array_keys($page))->toEqualCanonicalizing([
            'groups', 'elements', 'second_order', 'play_revision', 'labels', 'check_url',
            ...($kind === 'daily statements' ? ['statement_day'] : []),
        ])
        ->and($page['play_revision'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(array_is_list($page['second_order']))->toBeTrue()
        ->and(array_is_list($page['elements']))->toBeTrue()
        ->and($page['second_order'])->toEqualCanonicalizing($ids->all())
        ->and($page['second_order'])->not->toBe($ids->all())
        ->and($page['second_order'])->each->toBeInt();

    foreach ($page['groups'] as $group) {
        expect(array_keys($group))->toEqualCanonicalizing(['id', 'key', 'name', 'color', 'background_url', 'background_srcset']);
    }

    foreach ($page['elements'] as $element) {
        expect(array_keys($element))->toEqualCanonicalizing(['id', 'type', 'text', 'image_url', 'image_thumb_url', 'image_srcset', 'image_unavailable']);
    }
})->with('checked sets');

it('opens both teams with mixed cards in orders of their own', function (string $groups, bool $mixed): void {
    $owner = User::factory()->create();
    $set = checkContractSet($owner, 'own');
    $rows = $set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->orderBy('id')->get();
    $rows->slice(strlen($groups))->each->delete();
    $rows->take(strlen($groups))->each(fn (ContentItem $row, int $index): bool => $row->forceFill([
        'answer_payload' => [...$row->answer_payload, 'group_key' => $groups[$index] === 'd' ? 'domestic' : 'wild'],
    ])->save());
    $groupOf = $rows->take(strlen($groups))->mapWithKeys(fn (ContentItem $row, int $index): array => [$row->getKey() => $groups[$index]]);
    $this->actingAs($owner);
    $orders = [];

    foreach (range(1, 25) as $visit) {
        $page = checkContractPage($this, $set);
        $first = collect($page['elements'])->pluck('id')->all();
        $second = $page['second_order'] ?? [];

        foreach ([$first, $second] as $order) {
            expect($order)->toEqualCanonicalizing($groupOf->keys()->all());

            if ($mixed) {
                expect(collect($order)->take(3)->map(fn (int $id): string => $groupOf[$id])->unique()->count())->toBeGreaterThan(1);
            }
        }

        count($groupOf) > 1 ? expect($second)->not->toBe($first) : expect($second)->toBe($first);
        $orders[] = implode(',', $first);
    }

    count($groupOf) > 1 && expect(count(array_unique($orders)))->toBeGreaterThan(1);
})->with([
    'five and five' => ['dddddwwwww', true],
    'one odd card at the end' => ['dddddddddw', true],
    'three and one' => ['dddw', true],
    'one group only' => ['dddd', false],
    'three cards' => ['ddw', false],
    'two cards' => ['dw', false],
    'one card' => ['d', false],
]);

it('draws every order that opens mixed and no other', function (): void {
    $projection = app(GameProjectionService::class);
    $draw = new ReflectionMethod($projection, 'openingOrder');
    $drawn = [];

    foreach (range(1, 2000) as $time) {
        $order = $draw->invoke($projection, ['d', 'd', 'd', 'w']);
        $drawn[implode($order)] = array_search(3, $order, true);
    }

    expect($drawn)->toHaveCount(18)
        ->and(array_count_values($drawn))->toEqual([0 => 6, 1 => 6, 2 => 6]);
});

it('refuses an oversized list by its size alone', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_GROUPING);
    $placements = array_fill(0, (int) config('games.grouping.max_elements', 100) + 1, ['element_id' => 'x', 'group_key' => '?']);

    $errors = $this->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', ['placements' => $placements])
        ->assertStatus(422)
        ->json('errors');

    expect(array_keys($errors))->toBe(['placements']);
});
