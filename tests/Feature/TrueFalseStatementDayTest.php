<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Support\Json;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config(['games.questions.free_max' => 60]);
    keepBrowserSession($this);
});

function trueFalseTruthDealtOn(ContentSet $set, string $moment): array
{
    test()->travelTo(Carbon::parse($moment));

    return app(GameProjectionService::class)->projectedTrueFalseKey($set);
}

function trueFalseOpenedAcrossMidnight(User $owner, string $secondGame = 'true-false'): array
{
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $url = '/uz/games/true-false/'.$set->uuid;

    $yesterday = trueFalseTruthDealtOn($set, '2026-12-25 23:59:00');
    test()->actingAs($owner)->get($url)->assertOk();

    $today = trueFalseTruthDealtOn($set, '2026-12-26 00:01:00');
    test()->actingAs($owner)->get('/uz/games/'.$secondGame.'/'.$set->uuid)->assertOk();

    $differing = array_keys(array_diff_assoc(
        array_map(intval(...), $yesterday),
        array_map(intval(...), $today),
    ));

    expect($differing)->not->toBeEmpty()
        ->and(app(GameProjectionService::class)->projectedTrueFalseKey($set, null, '2026-12-25'))->toBe($yesterday);

    return [$set, $url.'/check', $differing[0], $yesterday[$differing[0]]];
}

it('grades a page opened before midnight by the day it was dealt', function (string $secondGame): void {
    $owner = User::factory()->create();
    [$set, $check, $id, $truth] = trueFalseOpenedAcrossMidnight($owner, $secondGame);

    if ($secondGame === 'grouping') {
        expect(app(GameProjectionService::class)->canPlayAs($set, GameContentService::GAME_GROUPING, $owner))->toBeTrue();
    }

    $this->actingAs($owner)
        ->postJson($check, ['question_id' => $id, 'answer' => $truth, 'statement_day' => '2026-12-25'])
        ->assertOk()
        ->assertJsonPath('data.correct', true);
})->with(['true-false', 'grouping']);

it('grades an answer that sends no day by the pin the second visit moved', function (string $secondGame): void {
    $owner = User::factory()->create();
    [, $check, $id, $truth] = trueFalseOpenedAcrossMidnight($owner, $secondGame);

    $this->actingAs($owner)
        ->postJson($check, ['question_id' => $id, 'answer' => $truth])
        ->assertOk()
        ->assertJsonPath('data.correct', false);
})->with(['true-false', 'grouping']);

it('grades by the sent day after the pinned day is gone from the session', function (): void {
    $owner = User::factory()->create();
    [, $check, $id, $truth] = trueFalseOpenedAcrossMidnight($owner);

    Cache::flush();

    $this->actingAs($owner)
        ->postJson($check, ['question_id' => $id, 'answer' => $truth, 'statement_day' => '2026-12-25'])
        ->assertOk()
        ->assertJsonPath('data.correct', true);
});

it('grades a page that sends no day by the day pinned when it was opened', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $url = '/uz/games/true-false/'.$set->uuid;

    $yesterday = trueFalseTruthDealtOn($set, '2026-12-25 23:59:00');
    $this->actingAs($owner)->get($url)->assertOk();

    $today = trueFalseTruthDealtOn($set, '2026-12-26 00:01:00');
    $differing = collect($yesterday)->keys()->first(fn (int $id): bool => $yesterday[$id] !== $today[$id]);

    expect($differing)->not->toBeNull();

    $this->actingAs($owner)
        ->postJson($url.'/check', ['question_id' => $differing, 'answer' => $yesterday[$differing]])
        ->assertOk()
        ->assertJsonPath('data.correct', true);
});

it('refuses a day it cannot grade without grading anything', function (mixed $day, int $status): void {
    $owner = User::factory()->create();
    $this->travelTo(Carbon::parse('2026-12-26 00:01:00'));
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $url = '/uz/games/true-false/'.$set->uuid;
    $this->actingAs($owner)->get($url)->assertOk();
    $truth = app(GameProjectionService::class)->projectedTrueFalseKey($set);
    $id = array_key_first($truth);
    $body = ['question_id' => $id, 'answer' => $truth[$id]];

    $response = $this->actingAs($owner)
        ->postJson($url.'/check', $body + ['statement_day' => $day])
        ->assertStatus($status)
        ->assertJsonMissingPath('data');

    if ($status === 409) {
        $response->assertJsonPath('code', 'statement_day_closed')
            ->assertJsonPath('message_key', 'true_false.play.check_stale')
            ->assertJsonPath('message', __('true_false.play.check_stale', [], 'uz'));

        expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    }

    $this->actingAs($owner)
        ->postJson($url.'/check', $body)
        ->assertOk()
        ->assertJsonPath('data.correct', true);
})->with([
    'the day before yesterday' => ['2026-12-24', 409],
    'tomorrow' => ['2026-12-27', 409],
    'an impossible date' => ['2030-13-40', 422],
    'a word' => ['yesterday', 422],
    'an array' => [['2026-12-26'], 422],
]);

it('allows one attempt per statement whatever day is sent', function (): void {
    $owner = User::factory()->create();
    [, $check, $id, $truth] = trueFalseOpenedAcrossMidnight($owner);
    $body = ['question_id' => $id, 'answer' => $truth];

    $this->actingAs($owner)
        ->postJson($check, $body + ['statement_day' => '2026-12-25'])
        ->assertOk();

    $response = $this->actingAs($owner)
        ->postJson($check, $body + ['statement_day' => '2026-12-26'])
        ->assertStatus(409)
        ->assertJsonMissingPath('data');

    expect($response->json('code'))->not->toBe('statement_day_closed');
});

it('ignores the statement day for a native true or false set', function (string $day): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE);
    $url = '/uz/games/true-false/'.$set->uuid;

    expect($this->actingAs($owner)->get($url)->assertOk()->getContent())
        ->toContain('statementDay: null');

    $item = $set->items->first();

    $this->actingAs($owner)
        ->postJson($url.'/check', [
            'question_id' => $item->getKey(),
            'answer' => app(GameContentService::class)->trueFalseAnswerIsCorrect($set, $item->getKey(), true),
            'statement_day' => $day,
        ])
        ->assertOk()
        ->assertJsonPath('data.correct', true);
})->with(['2020-01-01', 'yesterday']);

it('says that the page is out of date in the language of the page', function (string $locale, string $sentence, string $button): void {
    $owner = User::factory()->create();
    $this->travelTo(Carbon::parse('2026-12-26 00:01:00'));
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['language' => $locale]);
    $url = '/'.$locale.'/games/true-false/'.$set->uuid;

    expect($this->actingAs($owner)->get($url)->assertOk()->getContent())
        ->toContain('checkStale: '.json_encode($sentence, Json::SCRIPT))
        ->toContain('data-check-status-reload hidden>'.$button.'</button>');

    $this->actingAs($owner)
        ->postJson($url.'/check', ['question_id' => $set->items->first()->getKey(), 'answer' => true, 'statement_day' => '2026-12-24'])
        ->assertStatus(409)
        ->assertJsonPath('message', $sentence);
})->with([
    'uz' => ['uz', 'Sahifa eskirgan. Uni yangilang.', 'Yangilash'],
    'en' => ['en', 'This page is out of date. Reload it.', 'Reload'],
    'ru' => ['ru', 'Страница устарела. Обновите её.', 'Обновить'],
    'de' => ['de', 'Diese Seite ist veraltet. Lade sie neu.', 'Neu laden'],
    'es' => ['es', 'Esta página ya no está al día. Vuelve a cargarla.', 'Recargar'],
]);

it('puts the day on a projected page without the answers', function (): void {
    $owner = User::factory()->create();
    $this->travelTo(Carbon::parse('2026-12-25 12:00:00'));
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);

    $response = $this->actingAs($owner)->get('/uz/games/true-false/'.$set->uuid)->assertOk();

    expect($response->getContent())->toContain('statementDay: "2026-12-25"')
        ->and($response->viewData('questions'))->not->toBeEmpty();

    foreach ($response->viewData('questions') as $question) {
        expect($question)->not->toHaveKey('answer')->not->toHaveKey('truth');
    }
});
