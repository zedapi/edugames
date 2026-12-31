<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

/*
 * Pins the shape every play screen is fed today. The switch-game projection
 * layer must reproduce these shapes exactly for a projected set, so any drift
 * here is a breaking change to a play screen, not a test to relax.
 */

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

it('pins the tug-of-war question shape', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR);

    $questions = app(GameContentService::class)->tugOfWarQuestions($set);

    expect($questions)->toHaveCount(10)
        ->and(GameSetFactory::shapeOf($questions[0]))->toBe(['h', 'options', 'question'])
        ->and($questions[0]['options'])->toBeArray()
        ->and(count($questions[0]['options']))->toBeGreaterThanOrEqual(2)
        ->and($questions[0]['options'])->toContain('QA-CORRECT-01');
});

it('pins the baraban bundle shape and keeps answers hashed', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_BARABAN);

    $bundle = app(GameContentService::class)->barabanQuestionBundle($set);

    expect(GameSetFactory::shapeOf($bundle))->toBe(['answer_salt', 'questions'])
        ->and($bundle['answer_salt'])->toBeString()->toHaveLength(32)
        ->and($bundle['questions'])->toHaveCount(10);

    $question = $bundle['questions'][0];

    // Option texts must ship — the player picks one. Nothing else in the payload
    // may identify the right one: a choice key the browser can compare against is
    // always derivable, so the correct ids stay server-side behind grade_token.
    expect(GameSetFactory::shapeOf($question))->toBe(['format', 'grade_token', 'id', 'options', 'prompt', 'question', 'revision', 'type'])
        ->and($question['grade_token'])->toBeString()->toHaveLength(40)
        ->and(GameSetFactory::shapeOf($question['options'][0]))->toBe(['id', 'text']);

    $encoded = json_encode($question, JSON_UNESCAPED_UNICODE);
    $optionIds = array_column($question['options'], 'id');

    // Nothing in the payload lets the browser single out one option: no digest of
    // an option id, and no id repeated anywhere outside the option list itself.
    foreach ($optionIds as $optionId) {
        expect(substr_count((string) $encoded, $optionId))->toBe(1);
    }
});

it('pins the true-false statement shape and withholds the answer', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TRUE_FALSE);

    $questions = app(GameContentService::class)->trueFalseQuestions($set, 'uz');

    expect($questions)->toHaveCount(10)
        ->and(GameSetFactory::shapeOf($questions[0]))->toBe(['caption', 'content', 'id', 'type'])
        ->and($questions[0]['type'])->toBe('text');
});

it('pins the match-pairs card shape', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_MATCH_PAIRS);

    $pairs = app(GameContentService::class)->matchPairsCards($set, 'uz');

    expect($pairs)->toHaveCount(10)
        ->and($pairs[0])->toHaveKeys(['left', 'right'])
        ->and($pairs[0]['left'])->toHaveKey('type');
});

it('pins the grouping payload shape', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_GROUPING);

    $data = app(GameContentService::class)->groupingData($set, 'uz');

    expect(GameSetFactory::shapeOf($data))->toBe(['elements', 'groups'])
        ->and($data['groups'])->toHaveCount(2)
        ->and($data['elements'])->toHaveCount(10)
        ->and($data['groups'][0])->toHaveKeys(['key', 'name'])
        ->and($data['elements'][0])->toHaveKeys(['id', 'group_key']);
});

it('pins the jeopardy board shape', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_JEOPARDY);

    $board = app(GameContentService::class)->jeopardyBoard($set, 'uz');

    expect($board)->toHaveKeys(['categories', 'questions', 'rows', 'pointStep'])
        ->and($board['categories'])->toHaveCount(4)
        ->and($board['rows'])->toBe(3)
        ->and($board['pointStep'])->toBe(100)
        ->and($board['questions'])->toHaveCount(12)
        ->and($board['questions'][0])->toHaveKeys(['category', 'points', 'answer']);
});

it('pins the tickets board shape', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TICKETS);

    $board = app(GameContentService::class)->ticketsBoard($set);

    expect($board)->toHaveKeys(['tickets', 'ticketCount', 'questionCount'])
        ->and($board['ticketCount'])->toBe(2)
        ->and($board['questionCount'])->toBe(10)
        ->and($board['tickets'][0])->toHaveKeys(['number', 'questions'])
        ->and($board['tickets'][0]['questions'][0])->toHaveKeys(['number', 'question', 'answer']);
});
