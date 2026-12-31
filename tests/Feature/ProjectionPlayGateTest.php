<?php

use App\Http\Controllers\GamePlayController;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    keepBrowserSession($this);
    config(['edugames.games.play_cooldown_seconds' => 0]);
});

const PLAY_GATE_UNKNOWN_DEMO = 'no-such-demo';

function playGateSet(string $gameKey, ?User $owner = null): ContentSet
{
    $set = GameSetFactory::create($owner ?? User::factory()->create(), $gameKey);
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();
    Auth::logout();

    return $set->fresh();
}

function playGateHide(ContentSet $set): void
{
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PRIVATE])->save();
}

function playGateRepurpose(ContentSet $set, string $gameKey): void
{
    $set->forceFill(['config' => array_replace((array) $set->config, [
        'game_key' => $gameKey,
        'supported_games' => [$gameKey],
    ])])->save();
}

function playGatePage(object $test, string $url): TestResponse
{
    return $test->flushHeaders()->get($url);
}

function playGateGet(object $test, string $url): TestResponse
{
    return $test->flushHeaders()->withHeaders(guestQuotaTrustedHeaders())->getJson($url);
}

function playGatePost(object $test, string $url, array $body = []): TestResponse
{
    return $test->flushHeaders()->withHeaders(guestQuotaTrustedHeaders())->postJson($url, $body);
}

function playGatePatch(object $test, string $url, array $body): TestResponse
{
    return $test->flushHeaders()->withHeaders(guestQuotaTrustedHeaders())->patchJson($url, $body);
}

function playGateOnSet(object $test, string $gameKey, int $hiddenStatus, Closure $arrange): void
{
    $set = playGateSet($gameKey);
    $arrange($test, $set)()->assertOk();

    $hidden = playGateSet($gameKey);
    $send = $arrange($test, $hidden);
    playGateHide($hidden);
    $send()->assertStatus($hiddenStatus);

    $ineligible = playGateSet($gameKey);
    $send = $arrange($test, $ineligible);
    playGateRepurpose($ineligible, $gameKey === GameContentService::GAME_ODD_ONE_OUT
        ? GameContentService::GAME_TUG_OF_WAR
        : GameContentService::GAME_ODD_ONE_OUT);
    $send()->assertNotFound();
}

function playGateOnPage(object $test, string $gameKey, string $path): void
{
    playGateOnSet($test, $gameKey, 404, fn (object $test, ContentSet $set): Closure => fn (): TestResponse => playGatePage($test, '/uz/games/'.$path.'/'.$set->uuid));
}

function playGateTugToken(object $test, string $base): string
{
    return (string) playGateGet($test, $base.'/play-token')->assertOk()->json('play_token');
}

function playGateTugResult(array $round): array
{
    return [
        'play_token' => (string) $round['play_token'],
        'round_token' => (string) $round['round_token'],
        'winner' => 'left',
        'reason' => 'rope',
    ];
}

function playGateOddOneOutQuestions(object $test, ContentSet $set): array
{
    return (array) playGatePage($test, '/uz/games/odd-one-out/'.$set->uuid)->assertOk()->viewData('questions');
}

function playGateOddOneOutCheck(object $test, ContentSet $set, array $question): TestResponse
{
    return playGatePost($test, '/uz/games/odd-one-out/'.$set->uuid.'/check', [
        'question_id' => $question['id'],
        'option_id' => $question['options'][0]['id'],
    ]);
}

function playGateStranger(): User
{
    $stranger = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($stranger);

    return $stranger;
}

function playGateRoutes(): array
{
    return [
        'GET {locale}/games/{contentSet}' => ['show', function (object $test): void {
            $set = playGateSet(GameContentService::GAME_TUG_OF_WAR);

            playGatePage($test, '/uz/games/'.$set->uuid)->assertOk();
            playGateHide($set);
            playGatePage($test, '/uz/games/'.$set->uuid)->assertNotFound();
        }],
        'PATCH {locale}/games/{contentSet}/visibility' => ['updateVisibility', function (object $test): void {
            $owner = User::factory()->create();
            $set = playGateSet(GameContentService::GAME_TUG_OF_WAR, $owner);
            $url = '/uz/games/'.$set->uuid.'/visibility';
            $body = ['visibility' => GameContentService::VISIBILITY_PRIVATE];

            $test->actingAs(playGateStranger());
            playGatePatch($test, $url, $body)->assertForbidden();
            expect($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC);

            $test->actingAs($owner);
            playGatePatch($test, $url, $body)->assertOk();
            expect($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
        }],
        'PATCH {locale}/games/jeopardy/{contentSet}/category' => ['updateJeopardyCategory', function (object $test): void {
            $owner = User::factory()->create();
            $set = playGateSet(GameContentService::GAME_JEOPARDY, $owner);
            $url = '/uz/games/jeopardy/'.$set->uuid.'/category';
            $body = ['old_name' => 'Tarix', 'new_name' => 'Adabiyot'];

            $test->actingAs(playGateStranger());
            playGatePatch($test, $url, $body)->assertForbidden();

            $test->actingAs($owner);
            expect((array) playGatePatch($test, $url, $body)->assertOk()->json('data.categories'))->toContain('Adabiyot');
        }],
        'POST api/v1/games/{contentSet}/plays' => ['storePlay', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_MATCH_PAIRS, 403, function (object $test, ContentSet $set): Closure {
                $game = GameContentService::GAME_MATCH_PAIRS;
                $token = (string) playGateGet($test, '/api/v1/games/'.$set->uuid.'/play-token?game='.$game)->assertOk()->json('data.play_token');

                return fn (): TestResponse => playGatePost($test, '/api/v1/games/'.$set->uuid.'/plays', ['game' => $game, 'play_token' => $token]);
            });
        }],
        'GET api/v1/games/{contentSet}/play-token' => ['playCountToken', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_MATCH_PAIRS, 403, fn (object $test, ContentSet $set): Closure => fn (): TestResponse => playGateGet($test, '/api/v1/games/'.$set->uuid.'/play-token?game='.GameContentService::GAME_MATCH_PAIRS));
        }],
        'GET {locale}/games/tug-of-war/{contentSet}' => ['playTugOfWar', function (object $test): void {
            playGateOnPage($test, GameContentService::GAME_TUG_OF_WAR, 'tug-of-war');
        }],
        'GET {locale}/games/tug-of-war/{contentSet}/questions' => ['tugOfWarQuestions', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_TUG_OF_WAR, 403, fn (object $test, ContentSet $set): Closure => fn (): TestResponse => playGateGet($test, '/uz/games/tug-of-war/'.$set->uuid.'/questions'));
        }],
        'GET|POST {locale}/games/tug-of-war/{contentSet}/play-token' => ['tugOfWarPlayToken', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_TUG_OF_WAR, 403, fn (object $test, ContentSet $set): Closure => fn (): TestResponse => playGateGet($test, '/uz/games/tug-of-war/'.$set->uuid.'/play-token'));
        }],
        'POST {locale}/games/tug-of-war/{contentSet}/rounds' => ['startTugOfWarRound', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_TUG_OF_WAR, 403, function (object $test, ContentSet $set): Closure {
                $base = '/uz/games/tug-of-war/'.$set->uuid;
                $token = playGateTugToken($test, $base);

                return fn (): TestResponse => playGatePost($test, $base.'/rounds', ['play_token' => $token]);
            });
        }],
        'POST {locale}/games/tug-of-war/{contentSet}/results' => ['completeTugOfWarRound', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_TUG_OF_WAR, 403, function (object $test, ContentSet $set): Closure {
                $base = '/uz/games/tug-of-war/'.$set->uuid;
                $round = playGatePost($test, $base.'/rounds', ['play_token' => playGateTugToken($test, $base)])->assertOk()->json();

                return fn (): TestResponse => playGatePost($test, $base.'/results', playGateTugResult($round));
            });
        }],
        'GET {locale}/games/baraban/{contentSet}' => ['playBaraban', function (object $test): void {
            playGateOnPage($test, GameContentService::GAME_BARABAN, 'baraban');
        }],
        'GET {locale}/games/baraban/{contentSet}/questions' => ['barabanQuestions', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_BARABAN, 403, fn (object $test, ContentSet $set): Closure => fn (): TestResponse => playGateGet($test, '/uz/games/baraban/'.$set->uuid.'/questions'));
        }],
        'POST {locale}/games/baraban/answer' => ['barabanAnswer', function (object $test): void {
            $set = playGateSet(GameContentService::GAME_BARABAN);
            $question = playGateGet($test, '/uz/games/baraban/'.$set->uuid.'/questions')->assertOk()->json('questions.0');
            $option = $question['options'][0]['id'];

            playGatePost($test, '/uz/games/baraban/answer', ['grade_token' => str_repeat('a', 40), 'option_id' => $option])->assertStatus(409);
            playGatePost($test, '/uz/games/baraban/answer', ['grade_token' => $question['grade_token'], 'option_id' => $option])->assertOk();
            playGatePost($test, '/uz/games/baraban/answer', ['grade_token' => $question['grade_token'], 'option_id' => $option])->assertStatus(409);
        }],
        'GET {locale}/games/match-pairs/{contentSet}' => ['playMatchPairs', function (object $test): void {
            playGateOnPage($test, GameContentService::GAME_MATCH_PAIRS, 'match-pairs');
        }],
        'GET {locale}/games/grouping/{contentSet}' => ['playGrouping', function (object $test): void {
            playGateOnPage($test, GameContentService::GAME_GROUPING, 'grouping');
        }],
        'POST {locale}/games/grouping/{contentSet}/check' => ['checkGroupingPlacement', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_GROUPING, 403, function (object $test, ContentSet $set): Closure {
                $grouping = app(GameContentService::class)->groupingData($set, 'uz');
                $body = ['element_id' => $grouping['elements'][0]['id'], 'group_key' => $grouping['groups'][0]['key']];

                return fn (): TestResponse => playGatePost($test, '/uz/games/grouping/'.$set->uuid.'/check', $body);
            });
        }],
        'GET {locale}/games/jeopardy/{contentSet}' => ['playJeopardy', function (object $test): void {
            playGateOnPage($test, GameContentService::GAME_JEOPARDY, 'jeopardy');
        }],
        'GET {locale}/games/jeopardy/{contentSet}/board' => ['jeopardyBoard', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_JEOPARDY, 403, fn (object $test, ContentSet $set): Closure => fn (): TestResponse => playGateGet($test, '/uz/games/jeopardy/'.$set->uuid.'/board'));
        }],
        'GET {locale}/games/tickets/{contentSet}' => ['playTickets', function (object $test): void {
            playGateOnPage($test, GameContentService::GAME_TICKETS, 'tickets');
        }],
        'GET {locale}/games/true-false/{contentSet}' => ['playTrueFalse', function (object $test): void {
            playGateOnPage($test, GameContentService::GAME_TRUE_FALSE, 'true-false');
        }],
        'POST {locale}/games/true-false/{contentSet}/check' => ['checkTrueFalseAnswer', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_TRUE_FALSE, 403, function (object $test, ContentSet $set): Closure {
                $body = ['question_id' => $set->items()->orderBy('sort_order')->firstOrFail()->getKey(), 'answer' => true];

                return fn (): TestResponse => playGatePost($test, '/uz/games/true-false/'.$set->uuid.'/check', $body);
            });
        }],
        'POST {locale}/games/true-false/{contentSet}/restart' => ['restartTrueFalsePass', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_TRUE_FALSE, 403, fn (object $test, ContentSet $set): Closure => fn (): TestResponse => playGatePost($test, '/uz/games/true-false/'.$set->uuid.'/restart'));
        }],
        'GET {locale}/games/odd-one-out/{contentSet}' => ['playOddOneOut', function (object $test): void {
            playGateOnPage($test, GameContentService::GAME_ODD_ONE_OUT, 'odd-one-out');
        }],
        'POST {locale}/games/odd-one-out/{contentSet}/check' => ['checkOddOneOutAnswer', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_ODD_ONE_OUT, 403, function (object $test, ContentSet $set): Closure {
                $question = playGateOddOneOutQuestions($test, $set)[0];

                return fn (): TestResponse => playGateOddOneOutCheck($test, $set, $question);
            });
        }],
        'POST {locale}/games/odd-one-out/{contentSet}/result' => ['submitOddOneOutResult', function (object $test): void {
            playGateOnSet($test, GameContentService::GAME_ODD_ONE_OUT, 403, function (object $test, ContentSet $set): Closure {
                foreach (playGateOddOneOutQuestions($test, $set) as $question) {
                    playGateOddOneOutCheck($test, $set, $question)->assertOk();
                }

                return fn (): TestResponse => playGatePost($test, '/uz/games/odd-one-out/'.$set->uuid.'/result', ['username' => 'Guest Player']);
            });
        }],
        'GET {locale}/games/tug-of-war/{slug}' => ['playTugOfWarDemo', function (object $test): void {
            playGatePage($test, '/uz/games/tug-of-war/'.PLAY_GATE_UNKNOWN_DEMO)->assertNotFound();
            playGatePage($test, '/uz/games/tug-of-war/biology')->assertOk();
        }],
        'GET {locale}/games/tug-of-war/{slug}/questions' => ['tugOfWarDemoQuestions', function (object $test): void {
            playGateGet($test, '/uz/games/tug-of-war/'.PLAY_GATE_UNKNOWN_DEMO.'/questions')->assertNotFound();
            playGateGet($test, '/uz/games/tug-of-war/biology/questions')->assertOk();
        }],
        'GET|POST {locale}/games/tug-of-war/{slug}/play-token' => ['tugOfWarDemoPlayToken', function (object $test): void {
            playGateGet($test, '/uz/games/tug-of-war/'.PLAY_GATE_UNKNOWN_DEMO.'/play-token')->assertNotFound();
            playGateGet($test, '/uz/games/tug-of-war/biology/play-token')->assertOk();
        }],
        'POST {locale}/games/tug-of-war/{slug}/rounds' => ['startTugOfWarDemoRound', function (object $test): void {
            $token = playGateTugToken($test, '/uz/games/tug-of-war/biology');

            playGatePost($test, '/uz/games/tug-of-war/'.PLAY_GATE_UNKNOWN_DEMO.'/rounds', ['play_token' => $token])->assertNotFound();
            playGatePost($test, '/uz/games/tug-of-war/biology/rounds', ['play_token' => str_repeat('a', 40)])->assertForbidden();
            playGatePost($test, '/uz/games/tug-of-war/biology/rounds', ['play_token' => $token])->assertOk();
        }],
        'POST {locale}/games/tug-of-war/{slug}/results' => ['completeTugOfWarDemoRound', function (object $test): void {
            $base = '/uz/games/tug-of-war/biology';
            $round = playGatePost($test, $base.'/rounds', ['play_token' => playGateTugToken($test, $base)])->assertOk()->json();
            $result = playGateTugResult($round);

            playGatePost($test, '/uz/games/tug-of-war/'.PLAY_GATE_UNKNOWN_DEMO.'/results', $result)->assertNotFound();
            playGatePost($test, $base.'/results', array_replace($result, ['play_token' => str_repeat('a', 40)]))->assertForbidden();
            playGatePost($test, $base.'/results', $result)->assertOk();
        }],
    ];
}

it('inventories every route and public action of the play controller', function (): void {
    $routed = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => is_a((string) $route->getControllerClass(), GamePlayController::class, true))
        ->mapWithKeys(fn (RoutingRoute $route): array => [
            implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri() => $route->getActionMethod(),
        ])
        ->all();

    expect($routed)->toEqual(array_map(fn (array $case): string => $case[0], playGateRoutes()));

    $public = collect((new ReflectionClass(GamePlayController::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->filter(fn (ReflectionMethod $method): bool => $method->class === GamePlayController::class && ! $method->isConstructor())
        ->map(fn (ReflectionMethod $method): string => $method->getName())
        ->all();

    expect(array_values($public))->toEqualCanonicalizing(array_values(array_unique($routed)));
});

it('refuses what must be refused and serves what must be served', function (string $route): void {
    playGateRoutes()[$route][1]($this);
})->with(array_keys(playGateRoutes()));

it('builds a projected payload only behind that gate', function (): void {
    $callers = [];

    foreach (['app', 'resources/views', 'routes'] as $tree) {
        $directory = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($tree)));

        foreach ($directory as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), 'payloadFor(')) {
                $callers[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
    }

    expect($callers)->toEqualCanonicalizing([
        'app/Services/Games/GameProjectionService.php',
        'app/Http/Controllers/GamePlayController.php',
    ]);
});
