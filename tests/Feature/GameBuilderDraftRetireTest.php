<?php

use App\Models\GameBuilderDraft;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameBuilderDraftService;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
});

function retireDraftPayload(string $title): array
{
    return [
        'game_key' => GameContentService::GAME_TUG_OF_WAR,
        'content_set_uuid' => null,
        'payload' => [
            'v' => 2,
            'form' => ['title' => $title, 'game_key' => GameContentService::GAME_TUG_OF_WAR],
            'questions' => [],
        ],
    ];
}

function retireDraftOwner(): User
{
    $owner = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($owner);
    $owner->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);

    return $owner;
}

function nowMs(): int
{
    return (int) floor(microtime(true) * 1000);
}

it('refuses a draft write from a builder page issued before the set was saved', function (): void {
    $owner = retireDraftOwner();
    $issuedBeforeSave = nowMs() - 1;

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.$issuedBeforeSave, retireDraftPayload('Before save'))
        ->assertOk();

    $this->actingAs($owner)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.$issuedBeforeSave, retireDraftPayload('Late write'))
        ->assertStatus(409);

    $this->actingAs($owner)
        ->getJson('/uz/games/drafts?game_key='.GameContentService::GAME_TUG_OF_WAR)
        ->assertOk()
        ->assertJsonPath('data.payload', null);
});

it('accepts drafts from a builder page issued after the save', function (): void {
    $owner = retireDraftOwner();

    $this->actingAs($owner)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect();

    usleep(2000);

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.nowMs(), retireDraftPayload('Next set'))
        ->assertOk();

    $this->actingAs($owner)
        ->getJson('/uz/games/drafts?game_key='.GameContentService::GAME_TUG_OF_WAR)
        ->assertJsonPath('data.payload.form.title', 'Next set');
});

it('retires an edit draft on update so a page opened before the update cannot recreate it', function (): void {
    $owner = retireDraftOwner();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $issuedBeforeUpdate = nowMs() - 1;
    $payload = [...retireDraftPayload('Edit draft'), 'content_set_uuid' => $set->uuid];

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.$issuedBeforeUpdate, $payload)
        ->assertOk();

    $this->actingAs($owner)
        ->post('/uz/games/'.$set->uuid, GameSetEdit::opened($set, [...GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR), '_method' => 'PUT']))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.$issuedBeforeUpdate, $payload)
        ->assertStatus(409);

    expect(app(GameBuilderDraftService::class)->load($owner, GameContentService::GAME_TUG_OF_WAR, $set))->toBeNull();
});

it('keeps deleting a draft the teacher discards, so the same page can keep drafting', function (): void {
    $owner = retireDraftOwner();
    $issued = nowMs();

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.$issued, retireDraftPayload('First'))
        ->assertOk();

    $this->actingAs($owner)
        ->deleteJson('/uz/games/drafts', ['game_key' => GameContentService::GAME_TUG_OF_WAR])
        ->assertOk();

    expect(GameBuilderDraft::query()->count())->toBe(0);

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.$issued, retireDraftPayload('After discard'))
        ->assertOk();
});

it('refuses a draft write that carries no issued time', function (): void {
    $this->actingAs(retireDraftOwner())
        ->putJson('/uz/games/drafts', retireDraftPayload('No issued'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(GameBuilderDraftService::ISSUED_PARAMETER);
});

it('hands every builder a draft url that carries the page issue time', function (string $url): void {
    $owner = retireDraftOwner();
    $before = nowMs();
    $html = str_replace('\\', '', $this->actingAs($owner)->get($url)->assertOk()->getContent());

    expect(preg_match('#/uz/games/drafts\?issued=(\d+)#', $html, $match))->toBe(1)
        ->and((int) $match[1])->toBeGreaterThanOrEqual($before);
})->with([
    'tug of war' => '/uz/games/create?game=tug-of-war',
    'match pairs' => '/uz/games/create?game=match-pairs',
    'grouping' => '/uz/games/create?game=grouping',
    'jeopardy' => '/uz/games/create?game=jeopardy',
]);

it('hands every edit builder a draft url that carries the page issue time', function (string $gameKey): void {
    $owner = retireDraftOwner();
    $set = GameSetFactory::create($owner, $gameKey);
    $before = nowMs();
    $html = str_replace('\\', '', $this->actingAs($owner)->get('/uz/games/'.$set->uuid.'/edit')->assertOk()->getContent());

    expect(preg_match('#/uz/games/drafts\?issued=(\d+)#', $html, $match))->toBe(1)
        ->and((int) $match[1])->toBeGreaterThanOrEqual($before);
})->with([
    GameContentService::GAME_TUG_OF_WAR,
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_GROUPING,
    GameContentService::GAME_JEOPARDY,
]);

function deadlockDraftSelects(): Closure
{
    $attempts = 0;

    DB::listen(function (QueryExecuted $query) use (&$attempts): void {
        if (str_starts_with($query->sql, 'select * from "game_builder_drafts"')) {
            $attempts++;
            $deadlock = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
            $deadlock->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

            throw new QueryException($query->connectionName, $query->sql, $query->bindings, $deadlock);
        }
    });

    return function () use (&$attempts): int {
        return $attempts;
    };
}

it('answers a draft write that keeps deadlocking with a retryable 503, never a fake save or a superseded 409', function (): void {
    $owner = retireDraftOwner();
    $attempts = deadlockDraftSelects();

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.nowMs(), retireDraftPayload('Deadlocked'))
        ->assertStatus(503)
        ->assertJsonPath('message', __('errors.server_error'));

    expect($attempts())->toBeGreaterThan(0)
        ->and(GameBuilderDraft::query()->count())->toBe(0);
});

it('still saves the set when retiring its draft keeps deadlocking', function (): void {
    $owner = retireDraftOwner();
    $attempts = deadlockDraftSelects();

    $this->actingAs($owner)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($attempts())->toBeGreaterThan(0)
        ->and($owner->contentSets()->count())->toBe(1);
});

it('treats only a missing table as a missing drafts table', function (array $errorInfo, bool $missing): void {
    $previous = new PDOException((string) $errorInfo[2]);
    $previous->errorInfo = $errorInfo;
    $exception = new QueryException('mysql', 'select * from `game_builder_drafts` for update', [], $previous);

    $check = (new ReflectionMethod(GameBuilderDraftService::class, 'isMissingDraftsTable'))->invoke(app(GameBuilderDraftService::class), $exception);

    expect($check)->toBe($missing);
})->with([
    'missing table' => [['42S02', 1146, "Table 'edugames.game_builder_drafts' doesn't exist"], true],
    'deadlock' => [['40001', 1213, 'Deadlock found when trying to get lock'], false],
    'lock wait timeout' => [['HY000', 1205, 'Lock wait timeout exceeded'], false],
    'server gone' => [['HY000', 2006, 'MySQL server has gone away'], false],
]);

it('answers a first draft write that loses the insert race with a retryable 503', function (): void {
    $owner = retireDraftOwner();

    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert into "game_builder_drafts"')) {
            $duplicate = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry');
            $duplicate->errorInfo = ['23000', 1062, 'Duplicate entry'];

            throw new UniqueConstraintViolationException($query->connectionName, $query->sql, $query->bindings, $duplicate);
        }
    });

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.nowMs(), retireDraftPayload('Raced'))
        ->assertStatus(503);
});

function outermostDeadlock(): QueryException
{
    $deadlock = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
    $deadlock->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

    return new QueryException('mysql', 'select * from `game_builder_drafts` for update', [], $deadlock);
}

function failOutermostDraftTransaction(): void
{
    $database = Mockery::mock(DB::getFacadeRoot());
    $database->shouldReceive('transaction')->once()->andThrow(outermostDeadlock());
    DB::swap($database);
}

it('answers a draft write whose outermost transaction gives up on a deadlock with a retryable 503', function (): void {
    $owner = retireDraftOwner();
    failOutermostDraftTransaction();

    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.nowMs(), retireDraftPayload('Deadlocked at the top'))
        ->assertStatus(503);
});

it('still saves the set when the outermost retire transaction gives up on a deadlock', function (): void {
    $owner = retireDraftOwner();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $draftsBefore = GameBuilderDraft::query()->count();
    failOutermostDraftTransaction();

    app(GameBuilderDraftService::class)->retire($owner, GameContentService::GAME_TUG_OF_WAR, $set);

    expect(GameBuilderDraft::query()->count())->toBe($draftsBefore);
});
