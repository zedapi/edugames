<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Services\Games\Projection\ProjectionEligibility;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    keepBrowserSession($this);
});

const WIDEN_SLUGS = [
    GameContentService::GAME_TUG_OF_WAR => 'tug-of-war',
    GameContentService::GAME_BARABAN => 'baraban',
    GameContentService::GAME_TRUE_FALSE => 'true-false',
    GameContentService::GAME_MATCH_PAIRS => 'match-pairs',
    GameContentService::GAME_GROUPING => 'grouping',
    GameContentService::GAME_JEOPARDY => 'jeopardy',
    GameContentService::GAME_TICKETS => 'tickets',
];

function widenPublicSet(User $owner, string $gameKey, array $overrides = []): ContentSet
{
    $set = GameSetFactory::create($owner, $gameKey, $overrides);
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    return $set->fresh();
}

function widenImage(): MediaAsset
{
    return MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'disk' => 'local',
        'path' => 'games/'.Str::random(8).'.png',
        'mime_type' => 'image/png',
        'size' => 1024,
        'width' => 64,
        'height' => 64,
    ]);
}

function widenPlay(object $test, ?User $viewer, string $gameKey, ContentSet $set): \Illuminate\Testing\TestResponse
{
    if ($viewer !== null) {
        $test->actingAs($viewer);
    } else {
        auth()->logout();
    }

    return $test->get('/uz/games/'.WIDEN_SLUGS[$gameKey].'/'.$set->uuid);
}

/*
 * Every one of the 42 directions for the default fixture of each source game. A public
 * set opens for the owner, a signed-in stranger and a guest alike (E1, E2).
 */
it('opens each projection direction of a public set for every viewer', function (string $source, array $targets): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = widenPublicSet($owner, $source);

    foreach (array_keys(WIDEN_SLUGS) as $target) {
        if ($target === $source) {
            continue;
        }

        $status = in_array($target, $targets, true) ? 200 : 404;

        widenPlay($this, $owner, $target, $set)->assertStatus($status);
        widenPlay($this, $stranger, $target, $set)->assertStatus($status);
        widenPlay($this, null, $target, $set)->assertStatus($status);
    }
})->with([
    'tug_of_war' => [GameContentService::GAME_TUG_OF_WAR, ['baraban', 'true_false', 'match_pairs', 'grouping', 'jeopardy', 'tickets']],
    'true_false' => [GameContentService::GAME_TRUE_FALSE, ['tug_of_war', 'baraban', 'grouping', 'jeopardy', 'tickets']],
    'match_pairs' => [GameContentService::GAME_MATCH_PAIRS, ['tug_of_war', 'baraban', 'true_false', 'grouping', 'jeopardy', 'tickets']],
    'grouping' => [GameContentService::GAME_GROUPING, ['tug_of_war', 'baraban', 'true_false', 'match_pairs', 'jeopardy', 'tickets']],
    'jeopardy' => [GameContentService::GAME_JEOPARDY, ['tug_of_war', 'baraban', 'true_false', 'match_pairs', 'grouping', 'tickets']],
    'tickets' => [GameContentService::GAME_TICKETS, ['tug_of_war', 'baraban', 'true_false', 'match_pairs', 'grouping', 'jeopardy']],
]);

it('opens a true-false set as jeopardy once its statements fill a legal board', function (): void {
    config(['games.questions.free_max' => 60]);
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE, [
        'questions' => array_map(fn (int $i): array => [
            'type' => 'yes_no',
            'prompt' => sprintf('QA-STATEMENT-%02d', $i),
            'correct_bool' => $i % 2 === 0,
        ], range(1, 12)),
    ]);

    widenPlay($this, $owner, GameContentService::GAME_JEOPARDY, $set)->assertOk();

    $board = app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_JEOPARDY, 'uz');

    expect($board['questionCount'])->toBe(12)
        ->and(collect($board['questions'])->pluck('answer')->unique()->sort()->values()->all())
        ->toBe([__('games.builder.false'), __('games.builder.true')]);
});

/* ------------------------------------------------------- R3 statements */

it('turns choice questions into server-graded statements with a stable half-true split', function (): void {
    $owner = User::factory()->create();
    $set = widenPublicSet($owner, GameContentService::GAME_TUG_OF_WAR);

    $html = (string) widenPlay($this, User::factory()->create(), GameContentService::GAME_TRUE_FALSE, $set)->assertOk()->getContent();
    $questions = app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_TRUE_FALSE, 'uz');

    expect($questions)->toHaveCount(10);

    $truths = [];

    foreach ($questions as $question) {
        expect(GameSetFactory::shapeOf($question))->toBe(['caption', 'content', 'id', 'type']);
        preg_match('/^QA-PROMPT-(\d{2}) — QA-(CORRECT|WRONG-[ABC])-(\d{2})$/u', $question['content'], $m);
        expect($m)->not->toBeEmpty();
        $truths[$question['id']] = $m[2] === 'CORRECT' && $m[1] === $m[3];
    }

    $split = array_count_values(array_map(fn (bool $t): string => $t ? 'true' : 'false', $truths));
    ksort($split);

    expect($split)
        ->toBe(['false' => 5, 'true' => 5])
        ->and(app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_TRUE_FALSE, 'uz'))->toBe($questions)
        ->and($html)->not->toContain('"answer"')
        ->and($html)->not->toContain('"truth"');
});

it('grades each projected statement on the server and refuses a second attempt', function (): void {
    $owner = User::factory()->create();
    $set = widenPublicSet($owner, GameContentService::GAME_MATCH_PAIRS);
    $player = User::factory()->create();

    widenPlay($this, $player, GameContentService::GAME_TRUE_FALSE, $set)->assertOk();
    $questions = app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_TRUE_FALSE, 'uz');

    foreach ($questions as $index => $question) {
        preg_match('/^QA-LEFT-(\d{2}) — QA-RIGHT-(\d{2})$/u', $question['content'], $m);
        $truth = $m[1] === $m[2];
        $answer = $index % 3 === 0 ? ! $truth : $truth;

        $this->actingAs($player)
            ->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $question['id'], 'answer' => $answer])
            ->assertOk()
            ->assertJsonPath('data.correct', $answer === $truth);
    }

    $this->actingAs($player)->get('/uz/games/true-false/'.$set->uuid)->assertOk();

    $first = $questions[0];
    $this->actingAs($player)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $first['id'], 'answer' => true])
        ->assertOk();
    $this->actingAs($player)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $first['id'], 'answer' => false])
        ->assertStatus(409);

    $this->actingAs($player)
        ->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => 999999, 'answer' => true])
        ->assertOk()
        ->assertJsonPath('data.correct', false);
});

it('grades a statement against the day the pass began, even after midnight', function (): void {
    $owner = User::factory()->create();
    $set = widenPublicSet($owner, GameContentService::GAME_TICKETS);
    $player = User::factory()->create();

    $this->travelTo(now()->setTime(23, 59));
    widenPlay($this, $player, GameContentService::GAME_TRUE_FALSE, $set)->assertOk();
    $html = (string) $this->actingAs($player)->get('/uz/games/true-false/'.$set->uuid)->getContent();
    preg_match('/questions:\s*(\[.*?\]),\s*\n/s', $html, $boot);
    $shown = json_decode((string) ($boot[1] ?? '[]'), true);

    expect($shown)->toHaveCount(10);

    $this->travel(2)->minutes();
    $shiftedSeed = app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_TRUE_FALSE, 'uz');

    foreach ($shown as $question) {
        preg_match('/^QA-QUESTION-(\d{2}) — QA-ANSWER-(\d{2})$/u', $question['content'], $m);

        $this->actingAs($player)
            ->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $question['id'], 'answer' => $m[1] === $m[2]])
            ->assertOk()
            ->assertJsonPath('data.correct', true);
    }

    expect($shiftedSeed)->not->toBe($shown);
});

/* --------------------------------------------------- R4 grouping fallback */

it('falls back to true and false groups when a set has no buckets and grades them on the server', function (): void {
    $owner = User::factory()->create();
    $set = widenPublicSet($owner, GameContentService::GAME_TUG_OF_WAR);
    $player = User::factory()->create();

    $html = (string) widenPlay($this, $player, GameContentService::GAME_GROUPING, $set)->assertOk()->getContent();
    $payload = app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_GROUPING, 'uz');

    expect($html)->not->toContain('group_key')
        ->and(collect($payload['groups'])->pluck('name')->all())->toBe([__('games.builder.true'), __('games.builder.false')])
        ->and($payload['elements'])->toHaveCount(10);

    $keyFor = collect($payload['groups'])->pluck('key', 'name');
    $placements = [];

    foreach ($payload['elements'] as $element) {
        preg_match('/^QA-PROMPT-(\d{2}) — QA-(CORRECT|WRONG-[ABC])-(\d{2})$/u', $element['text'], $m);
        $truth = $m[2] === 'CORRECT' && $m[1] === $m[3];
        $placements[] = ['element_id' => $element['id'], 'group_key' => $keyFor[$truth ? __('games.builder.true') : __('games.builder.false')]];
    }

    $this->actingAs($player)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', ['placements' => $placements])
        ->assertOk()
        ->assertJsonPath('data.all_correct', true);

    $wrong = $placements[0];
    $wrong['group_key'] = $keyFor->first(fn (string $key): bool => $key !== $placements[0]['group_key']);

    $this->actingAs($player)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', $wrong)
        ->assertOk()
        ->assertJsonPath('data.correct', false);
});

/* ------------------------------------------------ item-level filtering */

it('plays only the compatible items, notes how many, and refuses below the minimum', function (): void {
    $owner = User::factory()->create();
    $set = widenPublicSet($owner, GameContentService::GAME_MATCH_PAIRS);
    $items = ContentItem::query()->where('set_id', $set->getKey())->orderBy('sort_order')->get();

    foreach ($items->take(2) as $item) {
        $item->forceFill(['answer_payload' => ['left' => ['type' => 'text'], 'right' => ['type' => 'image']]])->save();
        $item->options()->first()->forceFill(['text' => '', 'media_id' => widenImage()->getKey()])->save();
    }

    $set = $set->fresh();
    $projection = app(GameProjectionService::class);

    expect($projection->payloadFor($set, GameContentService::GAME_TUG_OF_WAR, 'uz'))->toHaveCount(8)
        ->and($projection->payloadFor($set, GameContentService::GAME_TICKETS, 'uz')['questionCount'])->toBe(8)
        ->and($projection->payloadFor($set, GameContentService::GAME_MATCH_PAIRS, 'uz'))->toBe(
            app(GameContentService::class)->matchPairsCards($set, 'uz'),
        )
        ->and($projection->partialCoverage($set, GameContentService::GAME_TUG_OF_WAR))->toBe(['playable' => 8, 'total' => 10])
        ->and($projection->partialCoverage($set, GameContentService::GAME_MATCH_PAIRS))->toBeNull();

    widenPlay($this, $owner, GameContentService::GAME_TUG_OF_WAR, $set)
        ->assertOk()
        ->assertSee(__('games.switch.partial_items', ['playable' => 8, 'total' => 10]));

    widenPlay($this, $owner, GameContentService::GAME_MATCH_PAIRS, $set)
        ->assertOk()
        ->assertDontSee('data-game-projection-note', false);

    foreach ($items->slice(2, 6) as $item) {
        $item->forceFill(['answer_payload' => ['left' => ['type' => 'text'], 'right' => ['type' => 'image']]])->save();
        $item->options()->first()->forceFill(['text' => '', 'media_id' => widenImage()->getKey()])->save();
    }

    $eligibility = $projection->eligibility($set->fresh(), GameContentService::GAME_TICKETS, $owner);

    expect($eligibility->allowed)->toBeFalse()
        ->and($eligibility->reason)->toBe(ProjectionEligibility::REASON_TOO_FEW_COMPATIBLE_ITEMS);
});

it('keeps only the boolean questions of a mixed set when statements cannot be generated', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'questions' => [
            ...array_map(fn (int $i): array => ['type' => 'yes_no', 'prompt' => 'QA-BOOL-'.$i, 'correct_bool' => $i % 2 === 0], range(1, 4)),
            [
                'type' => 'test',
                'prompt' => 'QA-CHOICE',
                'correct_option' => 0,
                'options' => [['text' => 'QA-ONLY-ANSWER'], ['text' => 'QA-WRONG']],
            ],
        ],
    ]);

    $questions = app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_TRUE_FALSE, 'uz');

    expect(collect($questions)->pluck('content')->all())->toBe(['QA-BOOL-1', 'QA-BOOL-2', 'QA-BOOL-3', 'QA-BOOL-4'])
        ->and(app(GameProjectionService::class)->partialCoverage($set, GameContentService::GAME_TRUE_FALSE))
        ->toBe(['playable' => 4, 'total' => 5]);
});

/* ---------------------------------------------------- R6 images */

it('carries a question image with its text into match-pairs, jeopardy and tickets', function (): void {
    config(['games.questions.free_max' => 60]);
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'questions' => array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => sprintf('QA-PROMPT-%02d', $i),
            'correct_option' => 0,
            'options' => [['text' => sprintf('QA-CORRECT-%02d', $i)], ['text' => 'QA-WRONG']],
        ], range(1, 12)),
    ]);
    $item = ContentItem::query()->where('set_id', $set->getKey())->orderBy('sort_order')->firstOrFail();
    $item->forceFill(['media_id' => widenImage()->getKey()])->save();
    $set = $set->fresh();
    $projection = app(GameProjectionService::class);

    foreach ([GameContentService::GAME_MATCH_PAIRS, GameContentService::GAME_JEOPARDY, GameContentService::GAME_TICKETS] as $target) {
        widenPlay($this, $owner, $target, $set)->assertOk();
    }

    $pair = collect($projection->payloadFor($set, GameContentService::GAME_MATCH_PAIRS, 'uz'))->firstWhere('id', $item->getKey());
    $cell = collect($projection->payloadFor($set, GameContentService::GAME_JEOPARDY, 'uz')['questions'])->firstWhere('id', $item->getKey());
    $ticket = $projection->payloadFor($set, GameContentService::GAME_TICKETS, 'uz')['tickets'][0]['questions'][0];

    expect($pair['left'])->toMatchArray(['type' => 'image', 'caption' => 'QA-PROMPT-01'])
        ->and($pair['left']['value'])->toContain('/images/')
        ->and($pair['right'])->toMatchArray(['type' => 'text', 'value' => 'QA-CORRECT-01', 'caption' => ''])
        ->and($cell)->toMatchArray(['type' => 'image', 'caption' => 'QA-PROMPT-01', 'answer' => 'QA-CORRECT-01'])
        ->and($ticket)->toMatchArray(['question' => 'QA-PROMPT-01', 'answer' => 'QA-CORRECT-01'])
        ->and($ticket['imageUrl'])->toBe($pair['left']['value']);
});
