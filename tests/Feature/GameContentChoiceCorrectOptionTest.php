<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function choiceSetWithBlankMiddleOption(User $owner, string $gameKey): ContentSet
{
    $questions = GameSetFactory::payload($gameKey)['questions'];
    $questions[0]['options'] = [['text' => 'Alfa'], ['text' => ''], ['text' => 'Gamma'], ['text' => 'Delta']];
    $questions[0]['correct_option'] = 2;

    return GameSetFactory::create($owner, $gameKey, ['questions' => $questions]);
}

function editorSeedQuestions(string $html): array
{
    preg_match("/questions: JSON\\.parse\\('(.+?)'\\)/", $html, $matches);

    return json_decode((string) json_decode('"'.($matches[1] ?? '').'"'), true) ?? [];
}

it('stores the correct option as its position among the saved options', function (string $gameKey) {
    $set = choiceSetWithBlankMiddleOption(User::factory()->create(), $gameKey);

    $item = $set->items->sortBy('sort_order')->first();
    $options = $item->options->sortBy('sort_order')->values();

    expect($options->pluck('text')->all())->toBe(['Alfa', 'Gamma', 'Delta'])
        ->and($options[$item->answer_payload['correct_option']]->text)->toBe('Gamma');
})->with([GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_BARABAN]);

it('reopens a stored choice question on the option flagged correct, not the raw answer index', function (string $gameKey) {
    $owner = User::factory()->create();
    $set = choiceSetWithBlankMiddleOption($owner, $gameKey);
    $item = $set->items->sortBy('sort_order')->first();
    $item->forceFill(['answer_payload' => ['kind' => 'single_choice', 'correct_option' => 2]])->save();

    $html = $this->actingAs($owner)->get('/uz/games/'.$set->uuid.'/edit')->assertOk()->getContent();
    $first = editorSeedQuestions($html)[0];

    expect($first['prompt'])->toBe($item->prompt)
        ->and($first['options'][$first['correct_option']]['text'])->toBe('Gamma');
})->with([GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_BARABAN]);
