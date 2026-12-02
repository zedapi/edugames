<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Services\Games\Projection\ProjectionEligibility;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function projectionCoverage(array $options = []): array
{
    Artisan::call('games:projection-coverage', ['--json' => true] + $options);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('counts owner and non-owner access per source and target exactly as the projection service decides', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $tug = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $grouping = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);
    $grouping->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    $report = projectionCoverage();
    $projection = app(GameProjectionService::class);

    expect($report['summary']['scanned'])->toBe(2)
        ->and($report['matrix'])->toHaveCount(7)
        ->and($report['matrix'][GameContentService::GAME_JEOPARDY][GameContentService::GAME_TUG_OF_WAR]['sets'])->toBe(0)
        ->and($report['matrix'][GameContentService::GAME_TUG_OF_WAR][GameContentService::GAME_MATCH_PAIRS])->toMatchArray([
            'owner_allowed' => 1,
            'non_owner_allowed' => 0,
            'non_owner_denied' => [ProjectionEligibility::REASON_WEAKER_ANSWER_PROTECTION => 1],
        ]);

    foreach ([$tug, $grouping] as $set) {
        $source = (string) data_get($set->config, 'game_key');

        foreach (array_keys((array) config('games.supported_games')) as $target) {
            $cell = $report['matrix'][$source][$target];
            $expected = ['sets' => 1, 'owner_allowed' => 0, 'non_owner_allowed' => 0, 'owner_denied' => [], 'non_owner_denied' => []];

            foreach (['owner' => $owner, 'non_owner' => $stranger] as $viewer => $user) {
                $eligibility = $projection->eligibility($set->fresh(), (string) $target, $user);

                if ($eligibility->allowed) {
                    $expected[$viewer.'_allowed'] = 1;
                } else {
                    $expected[$viewer.'_denied'] = [(string) $eligibility->reason => 1];
                }
            }

            expect($cell)->toBe($expected, "{$source} -> {$target}");
        }
    }
});

it('limits the scan to public sets when asked', function (): void {
    $owner = User::factory()->create();
    GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $public = GameSetFactory::create($owner, GameContentService::GAME_TICKETS);
    $public->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    $report = projectionCoverage(['--public-only' => true]);

    expect($report['summary'])->toMatchArray(['scanned' => 1, 'public_only' => true])
        ->and($report['matrix'][GameContentService::GAME_TUG_OF_WAR][GameContentService::GAME_TUG_OF_WAR]['sets'])->toBe(0)
        ->and($report['matrix'][GameContentService::GAME_TICKETS][GameContentService::GAME_TICKETS]['sets'])->toBe(1);
});

it('skips unpublished sets', function (): void {
    $owner = User::factory()->create();
    GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR)->forceFill(['status' => 'draft'])->save();

    expect(projectionCoverage()['summary']['scanned'])->toBe(0);
});

it('only reads and keeps its query count flat as the set count grows', function (): void {
    $owner = User::factory()->create();
    $games = [GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_GROUPING, GameContentService::GAME_JEOPARDY];

    foreach ($games as $game) {
        GameSetFactory::create($owner, $game);
    }

    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    projectionCoverage();
    $smallRun = $statements;

    foreach ($games as $game) {
        GameSetFactory::create($owner, $game);
    }

    $statements = [];
    $report = projectionCoverage();

    expect($report['summary']['scanned'])->toBe(6)
        ->and(count($statements))->toBe(count($smallRun));

    foreach ([...$smallRun, ...$statements] as $sql) {
        expect(strtolower(ltrim($sql)))->toStartWith('select');
    }
});

it('prints the matrix and the refusal reasons as tables', function (): void {
    GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR);

    $this->artisan('games:projection-coverage')
        ->expectsOutputToContain('Cell: owner allowed / non-owner allowed / sets')
        ->expectsOutputToContain(ProjectionEligibility::REASON_WEAKER_ANSWER_PROTECTION)
        ->assertSuccessful();
});
