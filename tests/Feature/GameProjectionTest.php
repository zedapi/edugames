<?php

use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Services\Games\Projection\ProjectionEligibility;
use App\Services\Games\Projection\StatementGenerator;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function projection(): GameProjectionService
{
    return app(GameProjectionService::class);
}

/* ---------------------------------------------------------------- native */

it('returns the native payload untouched for the set\'s own game', function (string $gameKey): void {
    $set = GameSetFactory::create(User::factory()->create(), $gameKey);
    $games = app(GameContentService::class);

    $native = match ($gameKey) {
        GameContentService::GAME_MATCH_PAIRS => $games->matchPairsCards($set, 'uz'),
        GameContentService::GAME_GROUPING => $games->groupingData($set, 'uz'),
        GameContentService::GAME_JEOPARDY => $games->jeopardyBoard($set, 'uz'),
        GameContentService::GAME_TICKETS => $games->ticketsBoard($set),
        GameContentService::GAME_TRUE_FALSE => $games->trueFalseQuestions($set, 'uz'),
        default => $games->tugOfWarQuestions($set),
    };

    $comparable = fn (mixed $payload): mixed => $gameKey === GameContentService::GAME_TUG_OF_WAR
        ? array_map(function (array $question): array {
            sort($question['options']);

            return $question;
        }, $payload)
        : $payload;

    expect($comparable(projection()->payloadFor($set, $gameKey, 'uz')))->toEqual($comparable($native));
})->with([
    GameContentService::GAME_TUG_OF_WAR,
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_GROUPING,
    GameContentService::GAME_JEOPARDY,
    GameContentService::GAME_TICKETS,
    GameContentService::GAME_TRUE_FALSE,
]);

/*
 * The guard that matters most. A play screen reads the payload verbatim — for
 * tickets it even keys its x-for on `ticket.id` — so a projector that omits a
 * key renders a broken game with no error. Comparing the projected payload's
 * key structure against the native one catches that class of defect.
 */
it('projects a payload whose structure matches the target game\'s native payload', function (string $source, string $target): void {
    $owner = User::factory()->create();
    $games = app(GameContentService::class);

    $projected = projection()->payloadFor(
        GameSetFactory::create($owner, $source),
        $target,
        'uz',
    );

    $nativeSet = GameSetFactory::create($owner, $target);
    $native = match ($target) {
        GameContentService::GAME_MATCH_PAIRS => $games->matchPairsCards($nativeSet, 'uz'),
        GameContentService::GAME_GROUPING => $games->groupingData($nativeSet, 'uz'),
        GameContentService::GAME_TICKETS => $games->ticketsBoard($nativeSet),
        default => $games->tugOfWarQuestions($nativeSet),
    };

    expect(GameSetFactory::signatureOf($projected))
        ->toEqual(GameSetFactory::signatureOf($native));
})->with([
    [GameContentService::GAME_MATCH_PAIRS, GameContentService::GAME_TICKETS],
    [GameContentService::GAME_GROUPING, GameContentService::GAME_TICKETS],
    [GameContentService::GAME_JEOPARDY, GameContentService::GAME_TICKETS],
    [GameContentService::GAME_GROUPING, GameContentService::GAME_MATCH_PAIRS],
    [GameContentService::GAME_GROUPING, GameContentService::GAME_TUG_OF_WAR],
    [GameContentService::GAME_JEOPARDY, GameContentService::GAME_GROUPING],
]);

/* ----------------------------------------------------------- eligibility */

it('offers a grouping set as match-pairs, tickets and a quiz', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);

    $offered = array_column(projection()->playableGames($set, $owner), 'game_key');

    expect($offered)->toContain(GameContentService::GAME_GROUPING)
        ->toContain(GameContentService::GAME_MATCH_PAIRS)
        ->toContain(GameContentService::GAME_TICKETS)
        ->toContain(GameContentService::GAME_TUG_OF_WAR);
});

it('never offers match-pairs for a true-false set', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE);

    $eligibility = projection()->eligibility($set, GameContentService::GAME_MATCH_PAIRS, $owner);

    expect($eligibility->allowed)->toBeFalse()
        ->and($eligibility->reason)->toBe(ProjectionEligibility::REASON_NOT_OFFERED);
});

it('refuses grouping when neither the answers nor true/false statements form groups', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_MATCH_PAIRS, [
        'questions' => array_map(fn (int $i): array => [
            'left_type' => 'text',
            'left_text' => sprintf('QA-LEFT-%02d', $i),
            'right_type' => 'text',
            'right_text' => 'QA-SAME-RIGHT',
        ], range(1, 10)),
    ]);

    $eligibility = projection()->eligibility($set, GameContentService::GAME_GROUPING, $owner);

    expect($eligibility->allowed)->toBeFalse()
        ->and($eligibility->reason)->toBe(ProjectionEligibility::REASON_BUCKET_COUNT_OUT_OF_RANGE);
});

it('refuses a jeopardy board below the smallest projected board', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TICKETS, [
        'questions' => array_map(fn (int $i): array => [
            'ticket' => 1,
            'question' => sprintf('QA-QUESTION-%02d', $i),
            'answer' => sprintf('QA-ANSWER-%02d', $i),
        ], range(1, 5)),
    ]);

    $eligibility = projection()->eligibility($set, GameContentService::GAME_JEOPARDY, $owner);

    expect($eligibility->allowed)->toBeFalse()
        ->and($eligibility->reason)->toBe(ProjectionEligibility::REASON_TOO_FEW_ITEMS);
});

it('keeps the protection check for a private set and lifts it for a public one', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);

    // grouping is server_graded; tickets is plaintext.
    $privateForStranger = projection()->eligibility($set, GameContentService::GAME_TICKETS, $stranger);
    $forOwner = projection()->eligibility($set, GameContentService::GAME_TICKETS, $owner);

    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();
    $publicForStranger = projection()->eligibility($set->fresh(), GameContentService::GAME_TICKETS, $stranger);

    expect($privateForStranger->allowed)->toBeFalse()
        ->and($privateForStranger->reason)->toBe(ProjectionEligibility::REASON_WEAKER_ANSWER_PROTECTION)
        ->and($forOwner->allowed)->toBeTrue()
        ->and($publicForStranger->allowed)->toBeTrue();
});

/* ------------------------------------------------------------ projectors */

it('projects a grouping set into match-pairs cards', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);

    $pairs = projection()->payloadFor($set, GameContentService::GAME_MATCH_PAIRS, 'uz');

    expect($pairs)->toHaveCount(10)
        ->and($pairs[0])->toHaveKeys(['id', 'left', 'right'])
        ->and($pairs[0]['left']['value'])->toBe('QA-ELEMENT-01')
        ->and($pairs[0]['right']['value'])->toBe('QA-GROUP-DOMESTIC');
});

it('projects a jeopardy set into tickets grouped by category', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_JEOPARDY);

    $board = projection()->payloadFor($set, GameContentService::GAME_TICKETS, 'uz');

    expect($board['ticketCount'])->toBe(4)
        ->and($board['questionCount'])->toBe(12)
        ->and($board['tickets'][0]['questions'][0]['answer'])->toStartWith('QA-ANSWER-');
});

it('projects a grouping set into a quiz with real distractors', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);

    $questions = projection()->payloadFor($set, GameContentService::GAME_TUG_OF_WAR, 'uz');

    expect($questions)->not->toBeEmpty();

    foreach ($questions as $question) {
        expect(count($question['options']))->toBeGreaterThanOrEqual(2)
            ->and(count($question['options']))->toBeLessThanOrEqual(GameContentService::TUG_MAX_OPTIONS)
            ->and(array_unique($question['options']))->toHaveCount(count($question['options']));
    }
});

it('offers the author\'s own wrong options when a choice set is projected', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);

    $bundle = projection()->payloadFor($set, GameContentService::GAME_BARABAN, 'uz');

    expect($bundle['questions'])->not->toBeEmpty();

    foreach ($bundle['questions'] as $question) {
        $index = substr((string) $question['prompt'], -2);
        $texts = array_column($question['options'], 'text');
        sort($texts);

        expect($texts)->toEqual([
            'QA-CORRECT-'.$index,
            'QA-WRONG-A-'.$index,
            'QA-WRONG-B-'.$index,
            'QA-WRONG-C-'.$index,
        ]);
    }
});

it('tops a projected question up from the set when its author wrote too few wrong options', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'questions' => array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => sprintf('QA-THIN-PROMPT-%02d', $i),
            'correct_option' => 0,
            'options' => [
                ['text' => sprintf('QA-THIN-CORRECT-%02d', $i)],
                ['text' => sprintf('QA-THIN-WRONG-%02d', $i)],
            ],
        ], range(1, 5)),
    ]);

    $bundle = projection()->payloadFor($set, GameContentService::GAME_BARABAN, 'uz');

    expect($bundle['questions'])->toHaveCount(5);

    foreach ($bundle['questions'] as $question) {
        $index = substr((string) $question['prompt'], -2);
        $texts = array_column($question['options'], 'text');

        expect($texts)->toHaveCount(GameContentService::TUG_MAX_OPTIONS)
            ->and($texts)->toContain('QA-THIN-CORRECT-'.$index)
            ->and($texts)->toContain('QA-THIN-WRONG-'.$index);

        $topUp = array_values(array_diff($texts, ['QA-THIN-CORRECT-'.$index, 'QA-THIN-WRONG-'.$index]));

        expect($topUp)->toHaveCount(2);

        foreach ($topUp as $text) {
            expect($text)->toStartWith('QA-THIN-CORRECT-');
        }
    }
});

it('builds a projected false statement from the item\'s own wrong option', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);

    $statements = projection()->payloadFor($set, GameContentService::GAME_TRUE_FALSE, 'uz');

    expect($statements)->not->toBeEmpty();

    $shownWrong = 0;

    foreach ($statements as $statement) {
        [$prompt, $shown] = explode(StatementGenerator::SEPARATOR, (string) $statement['content']);
        $index = substr($prompt, -2);

        expect($shown)->toBeIn([
            'QA-CORRECT-'.$index,
            'QA-WRONG-A-'.$index,
            'QA-WRONG-B-'.$index,
            'QA-WRONG-C-'.$index,
        ]);

        if ($shown !== 'QA-CORRECT-'.$index) {
            $shownWrong++;
        }
    }

    expect($shownWrong)->toBeGreaterThan(0);
});

it('never offers an authored option that is the answer in another case', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'questions' => array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => sprintf('QA-ECHO-PROMPT-%02d', $i),
            'correct_option' => 0,
            'options' => [
                ['text' => sprintf('QA-ECHO-ANSWER-%02d', $i)],
                ['text' => sprintf('qa-echo-answer-%02d', $i)],
            ],
        ], range(1, 5)),
    ]);

    $bundle = projection()->payloadFor($set, GameContentService::GAME_BARABAN, 'uz');

    foreach ($bundle['questions'] as $question) {
        $index = substr((string) $question['prompt'], -2);

        expect(array_column($question['options'], 'text'))
            ->not->toContain('qa-echo-answer-'.$index)
            ->and(array_filter(
                array_column($question['options'], 'text'),
                fn (string $text): bool => mb_strtolower($text) === 'qa-echo-answer-'.$index,
            ))->toHaveCount(1);
    }

    foreach (projection()->payloadFor($set, GameContentService::GAME_TRUE_FALSE, 'uz') as $statement) {
        [$prompt, $shown] = explode(StatementGenerator::SEPARATOR, (string) $statement['content']);

        expect($shown)->not->toBe('qa-echo-answer-'.substr($prompt, -2));
    }
});

it('keeps a projected baraban bundle free of a correctness marker', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);

    $bundle = projection()->payloadFor($set, GameContentService::GAME_BARABAN, 'uz');

    expect($bundle)->toHaveKeys(['questions', 'answer_salt'])
        ->and($bundle['questions'])->not->toBeEmpty();

    foreach ($bundle['questions'] as $question) {
        expect($question['grade_token'])->toBeString()->toHaveLength(40)
            ->and($question)->not->toHaveKey('answer_hashes');

        $encoded = (string) json_encode($question, JSON_UNESCAPED_UNICODE);

        foreach ($question['options'] as $option) {
            // Each option id appears exactly once — inside its own option. Any
            // second occurrence would be a marker the browser could match on.
            expect(GameSetFactory::shapeOf($option))->toBe(['id', 'text'])
                ->and(substr_count($encoded, $option['id']))->toBe(1);
        }
    }
});

/* --------------------------------------------------------- anti-cheat */

it('strips the answer key from a projected grouping play payload', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_JEOPARDY);

    $response = $this->actingAs($owner)->get('/uz/games/grouping/'.$set->uuid);

    // Jeopardy has 4 categories, inside grouping's 2-8 range, so it projects.
    $response->assertOk();

    expect($response->getContent())->not->toContain('group_key');
});

it('grades a projected grouping placement server-side', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_JEOPARDY);

    $payload = projection()->payloadFor($set, GameContentService::GAME_GROUPING, 'uz');
    $element = $payload['elements'][0];
    $correctKey = $element['group_key'];
    $wrongKey = collect($payload['groups'])->pluck('key')->first(fn ($k): bool => $k !== $correctKey);

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', [
            'element_id' => $element['id'],
            'group_key' => $correctKey,
        ])
        ->assertOk()
        ->assertJsonPath('data.correct', true);

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', [
            'element_id' => $element['id'],
            'group_key' => $wrongKey,
        ])
        ->assertOk()
        ->assertJsonPath('data.correct', false);
});

/* ------------------------------------------------------------ authoring */

it('still refuses to open a projected set in the wrong builder', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);
    $games = app(GameContentService::class);

    // Playable as match-pairs...
    expect(projection()->canPlayAs($set, GameContentService::GAME_MATCH_PAIRS, $owner))->toBeTrue()
        // ...but supportsGame stays strict, which is what guards the builder.
        ->and($games->supportsGame($set, GameContentService::GAME_MATCH_PAIRS))->toBeFalse();
});

it('refuses a projected play on a private set for a stranger', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);

    $this->actingAs($stranger)
        ->get('/uz/games/match-pairs/'.$set->uuid)
        ->assertForbidden();
});

it('records a projected play under the game that was actually played', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);

    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();
    keepBrowserSession($this);

    $html = (string) $this->actingAs($owner)->get('/uz/games/match-pairs/'.$set->uuid)->assertOk()->getContent();
    preg_match('/data-game-play-record>(.*?)<\/script>/s', $html, $matches);
    $boot = (array) json_decode((string) ($matches[1] ?? '[]'), true);

    $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'User-Agent' => 'Mozilla/5.0 Feature Test'])
        ->postJson((string) ($boot['url'] ?? ''), ['game' => $boot['game'] ?? '', 'play_token' => $boot['token'] ?? ''])
        ->assertOk();

    // The played game, not the game the set was authored for.
    $spy->shouldHaveReceived('tryRecordGamePlay')
        ->with(
            DailyAnalyticsService::CONTEXT_CONTENT_SET,
            GameContentService::GAME_MATCH_PAIRS,
            (string) $set->getKey(),
            $set->getKey(),
        )
        ->once();
});
