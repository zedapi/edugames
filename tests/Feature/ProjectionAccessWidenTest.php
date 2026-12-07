<?php

use App\Models\ContentSet;
use App\Models\FreeGameRanking;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Services\Games\OnlineGameService;
use App\Services\Games\Projection\ProjectionPolicy;
use Database\Seeders\EducationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    keepBrowserSession($this);
});

const ACCESS_SLUGS = [
    GameContentService::GAME_TUG_OF_WAR => 'tug-of-war',
    GameContentService::GAME_BARABAN => 'baraban',
    GameContentService::GAME_TRUE_FALSE => 'true-false',
    GameContentService::GAME_MATCH_PAIRS => 'match-pairs',
    GameContentService::GAME_GROUPING => 'grouping',
    GameContentService::GAME_JEOPARDY => 'jeopardy',
    GameContentService::GAME_TICKETS => 'tickets',
];

function accessSet(User $owner, string $gameKey, string $visibility, array $overrides = []): ContentSet
{
    $set = GameSetFactory::create($owner, $gameKey, $overrides);
    $set->forceFill(['visibility' => $visibility])->save();
    auth()->logout();

    return $set->fresh();
}

function accessChoiceQuestions(int $count): array
{
    return ['questions' => array_map(fn (int $i): array => [
        'type' => 'test',
        'prompt' => sprintf('QA-PROMPT-%02d', $i),
        'correct_option' => 0,
        'options' => [['text' => sprintf('QA-CORRECT-%02d', $i)], ['text' => 'QA-WRONG']],
    ], range(1, $count))];
}

/* -------------------------------------------------------- E1 private sets */

it('keeps every projected route of a private set closed to a stranger and a guest', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = accessSet($owner, GameContentService::GAME_GROUPING, GameContentService::VISIBILITY_PRIVATE);

    foreach (ACCESS_SLUGS as $gameKey => $slug) {
        $this->actingAs($stranger)->get('/uz/games/'.$slug.'/'.$set->uuid)->assertForbidden();
        auth()->logout();
        $this->get('/uz/games/'.$slug.'/'.$set->uuid)->assertForbidden();
    }

    $this->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => 1, 'answer' => true])->assertForbidden();
    $this->postJson('/uz/games/grouping/'.$set->uuid.'/check', ['element_id' => 1, 'group_key' => 'gabc'])->assertForbidden();
});

it('keeps the protection rule for a non-owner admin on a private set', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $admin->givePermissionTo(config('admin.permissions.content_manage'));
    $set = accessSet($owner, GameContentService::GAME_GROUPING, GameContentService::VISIBILITY_PRIVATE);

    $this->actingAs($admin->fresh())->get('/uz/games/true-false/'.$set->uuid)->assertOk();

    foreach ([GameContentService::GAME_TICKETS, GameContentService::GAME_MATCH_PAIRS, GameContentService::GAME_JEOPARDY, GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_BARABAN] as $gameKey) {
        $this->actingAs($admin->fresh())->get('/uz/games/'.ACCESS_SLUGS[$gameKey].'/'.$set->uuid)->assertNotFound();
    }
});

/* ---------------------------------------------- server-graded answer keys */

it('never ships a projected true-false or grouping answer key to a guest of a public set', function (): void {
    $owner = User::factory()->create();
    $grouping = accessSet($owner, GameContentService::GAME_GROUPING, GameContentService::VISIBILITY_PUBLIC);
    $tug = accessSet($owner, GameContentService::GAME_TUG_OF_WAR, GameContentService::VISIBILITY_PUBLIC);

    $trueFalse = (string) $this->get('/uz/games/true-false/'.$grouping->uuid)->assertOk()->getContent();
    preg_match('/questions:\s*(\[.*?\]),\s*\n/s', $trueFalse, $boot);
    $statements = json_decode((string) ($boot[1] ?? ''), true);

    expect($statements)->toHaveCount(10);

    foreach ($statements as $statement) {
        expect(array_keys($statement))->toEqualCanonicalizing(['id', 'type', 'content', 'caption']);
    }

    $groupingPage = (string) $this->get('/uz/games/grouping/'.$tug->uuid)->assertOk()->getContent();

    expect($groupingPage)->not->toContain('group_key')
        ->and($groupingPage)->not->toContain('"truth"');

    $first = $statements[0];
    preg_match('/^QA-ELEMENT-(\d{2}) — (QA-GROUP-\w+)$/u', $first['content'], $m);
    $truth = $m[2] === ((int) $m[1] <= 5 ? 'QA-GROUP-DOMESTIC' : 'QA-GROUP-WILD');

    $this->postJson('/uz/games/true-false/'.$grouping->uuid.'/check', ['question_id' => $first['id'], 'answer' => ! $truth])
        ->assertOk()
        ->assertJsonPath('data.correct', false);
});

/* ------------------------------------------------------------ E2 baraban */

it('lets a guest play baraban natively and projected without saving anything', function (): void {
    $owner = User::factory()->create();
    $native = accessSet($owner, GameContentService::GAME_BARABAN, GameContentService::VISIBILITY_PUBLIC);
    $projected = accessSet($owner, GameContentService::GAME_TUG_OF_WAR, GameContentService::VISIBILITY_PUBLIC);
    $spy = $this->spy(DailyAnalyticsService::class);

    foreach ([$native, $projected] as $set) {
        $html = (string) $this->get('/uz/games/baraban/'.$set->uuid)->assertOk()->getContent();

        expect($html)->toContain('rostersIndexUrl: null')
            ->and($html)->not->toContain('id="rosterManageBtn"')
            ->and($html)->not->toContain('id="tabGroupsBtn"')
            ->and($html)->not->toContain('data-wheel-source="students"');

        $bundle = $this->getJson('/uz/games/baraban/'.$set->uuid.'/questions')->assertOk()->json();

        expect($bundle['questions'])->not->toBeEmpty();

        $question = $bundle['questions'][0];

        $this->postJson('/uz/games/baraban/answer', ['grade_token' => $question['grade_token'], 'option_id' => $question['options'][0]['id']])
            ->assertOk()
            ->assertJsonStructure(['success', 'correct', 'correct_option_ids']);
    }

    $spy->shouldNotHaveReceived('recordGamePlay');
    $spy->shouldNotHaveReceived('recordUserEvent');

    $this->getJson('/uz/api/baraban/rosters')->assertUnauthorized();
    $this->postJson('/uz/api/baraban/rosters', ['name' => 'Guest roster', 'students' => "A\nB"])->assertUnauthorized();
});

it('keeps the roster controls for a signed-in baraban player and leaves the play count to the page rail', function (): void {
    $owner = User::factory()->create();
    $set = accessSet($owner, GameContentService::GAME_BARABAN, GameContentService::VISIBILITY_PUBLIC);
    $spy = $this->spy(DailyAnalyticsService::class);

    $this->actingAs(User::factory()->create())->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->assertSee('id="tabGroupsBtn"', false)
        ->assertSee('data-wheel-source="students"', false);

    $this->getJson('/uz/games/baraban/'.$set->uuid.'/questions')->assertOk();

    $spy->shouldHaveReceived('recordUserEvent')->atLeast()->once();
    $spy->shouldNotHaveReceived('recordGamePlay');
});

it('offers baraban to a guest in the switcher of a public set', function (): void {
    $owner = User::factory()->create();
    $set = accessSet($owner, GameContentService::GAME_TUG_OF_WAR, GameContentService::VISIBILITY_PUBLIC);

    expect(array_column(app(GameProjectionService::class)->playableGames($set, null), 'game_key'))
        ->toContain(GameContentService::GAME_BARABAN);
});

/* ------------------------------------------- result writers stay native */

it('never backs an online room or a ranking with a projected play', function (): void {
    $owner = User::factory()->create();
    $set = accessSet($owner, GameContentService::GAME_GROUPING, GameContentService::VISIBILITY_PUBLIC);

    expect(app(GameProjectionService::class)->canPlayAs($set, GameContentService::GAME_TUG_OF_WAR, null))->toBeTrue()
        ->and(app(OnlineGameService::class)->questionBundleForUser($owner, (int) $set->getKey(), true))
        ->toMatchArray(['ok' => false]);

    $this->get('/uz/games/tug-of-war/'.$set->uuid)->assertOk();
    $this->get('/uz/games/true-false/'.$set->uuid)->assertOk();
    $this->postJson('/uz/api/free-games/tug-of-war/rankings', ['score' => 999])->assertClientError();
    $this->postJson('/uz/api/free-games/true-false/rankings', ['score' => 999])->assertClientError();

    expect(FreeGameRanking::query()->count())->toBe(0);
});

/* ------------------------------------------------------------ E3 boards */

it('picks the largest legal board that fits, with two rows only below nine items', function (): void {
    $policy = app(ProjectionPolicy::class);

    expect($policy->boardShape(5))->toBeNull()
        ->and($policy->boardShape(6))->toBe(['categories' => 3, 'rows' => 2])
        ->and($policy->boardShape(7))->toBe(['categories' => 3, 'rows' => 2])
        ->and($policy->boardShape(8))->toBe(['categories' => 4, 'rows' => 2])
        ->and($policy->boardShape(9))->toBe(['categories' => 3, 'rows' => 3])
        ->and($policy->boardShape(10))->toBe(['categories' => 3, 'rows' => 3])
        ->and($policy->boardShape(14))->toBe(['categories' => 4, 'rows' => 3])
        ->and($policy->boardShape(31))->toBe(['categories' => 5, 'rows' => 6]);

    foreach (range(9, 60) as $count) {
        $shape = $policy->boardShape($count);

        expect($shape)->not->toBeNull()
            ->and($shape['rows'])->toBeGreaterThanOrEqual(3)
            ->and($shape['categories'] * $shape['rows'])->toBeLessThanOrEqual($count);
    }
});

it('rotates the items a projected board leaves out onto the next board', function (): void {
    config(['games.questions.free_max' => 60]);
    $owner = User::factory()->create();
    $set = accessSet($owner, GameContentService::GAME_TUG_OF_WAR, GameContentService::VISIBILITY_PUBLIC, accessChoiceQuestions(14));
    $player = User::factory()->create();
    $boards = [];

    foreach ([1, 2] as $play) {
        $this->actingAs($player)->get('/uz/games/jeopardy/'.$set->uuid)
            ->assertOk()
            ->assertSee('data-jeopardy-new-board', false);

        $board = $this->actingAs($player)->getJson('/uz/games/jeopardy/'.$set->uuid.'/board')->assertOk()->json();
        $ids = array_column($board['questions'], 'id');

        expect($board)->toMatchArray(['rows' => 3, 'questionCount' => 12])
            ->and($board['categories'])->toHaveCount(4)
            ->and(array_unique($ids))->toHaveCount(12);

        $boards[] = $ids;
    }

    expect($boards[0])->not->toBe($boards[1])
        ->and(array_unique([...$boards[0], ...$boards[1]]))->toHaveCount(14);
});

it('fills a two-row board from a small set and shows no new-board link when nothing is left out', function (): void {
    $owner = User::factory()->create();
    $set = accessSet($owner, GameContentService::GAME_TUG_OF_WAR, GameContentService::VISIBILITY_PUBLIC, accessChoiceQuestions(6));

    $this->get('/uz/games/jeopardy/'.$set->uuid)
        ->assertOk()
        ->assertDontSee('data-jeopardy-new-board', false);

    $board = $this->getJson('/uz/games/jeopardy/'.$set->uuid.'/board')->assertOk()->json();

    expect($board)->toMatchArray(['rows' => 2, 'questionCount' => 6])
        ->and($board['categories'])->toHaveCount(3);
});
