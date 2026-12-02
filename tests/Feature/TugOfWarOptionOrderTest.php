<?php

use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(EducationSeeder::class));

function tugOrderSet(array $questions)
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->firstOrFail();

    return app(GameContentService::class)->create(User::factory()->create(), [
        'game_key' => GameContentService::GAME_TUG_OF_WAR,
        'title' => 'Option order set',
        'description' => 'Option order regression',
        'language' => 'en',
        'grade_ids' => [$subject->grades->first()->getKey()],
        'subject_id' => (string) $subject->getKey(),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => $questions,
    ]);
}

it('does not always show the stored correct option first', function (): void {
    $set = tugOrderSet([
        ['type' => GameContentService::ITEM_TEST, 'prompt' => '9 × 9', 'correct_option' => 0, 'options' => [['text' => '81'], ['text' => '71'], ['text' => '91'], ['text' => '80']]],
    ]);

    $positions = collect(range(1, 40))
        ->map(fn (): array => app(GameContentService::class)->tugOfWarQuestions($set->fresh())[0]['options'])
        ->each(fn (array $options) => expect($options)->toEqualCanonicalizing(['81', '71', '91', '80']))
        ->map(fn (array $options): int => array_search('81', $options, true))
        ->unique();

    expect($positions->count())->toBeGreaterThan(1);
});

it('keeps true and false in their fixed order', function (): void {
    $set = tugOrderSet([
        ['type' => GameContentService::ITEM_TRUE_FALSE, 'prompt' => 'The sun is a star.', 'correct_bool' => true],
    ]);

    $orders = collect(range(1, 20))
        ->map(fn (): array => app(GameContentService::class)->tugOfWarQuestions($set->fresh())[0]['options'])
        ->unique(fn (array $options): string => implode('|', $options));

    expect($orders)->toHaveCount(1)
        ->and($orders->first())->toBe([__('games.true_label', [], 'en'), __('games.false_label', [], 'en')]);
});
