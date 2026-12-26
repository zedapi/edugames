<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineGameService;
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

/**
 * @param  list<string>  $texts
 */
function zeroAnswerOptions(ContentItem $item, array $texts, int $correct): void
{
    $item->options()->delete();

    foreach ($texts as $index => $text) {
        ContentItemOption::query()->create([
            'item_id' => $item->getKey(),
            'text' => $text,
            'is_correct' => $index === $correct,
            'sort_order' => $index,
        ]);
    }
}

function zeroAnswerSet(?User $owner = null): ContentSet
{
    return GameSetFactory::create($owner ?? User::factory()->create(), GameContentService::GAME_TUG_OF_WAR);
}

/**
 * @param  list<string>  $texts
 * @return array<string, mixed>|null
 */
function zeroAnswerTugQuestion(array $texts, int $correct): ?array
{
    $set = zeroAnswerSet();
    $item = $set->items->sortBy('sort_order')->first();
    zeroAnswerOptions($item, $texts, $correct);

    return collect(app(GameContentService::class)->tugOfWarQuestions($set->fresh()))
        ->firstWhere('question', 'QA-PROMPT-01');
}

it('keeps a zero key in tug of war', function (): void {
    expect(zeroAnswerTugQuestion(['0', '5', '7'], 0)['options'] ?? [])->toEqualCanonicalizing(['0', '5', '7']);
});

it('keeps a zero wrong option in tug of war', function (): void {
    expect(zeroAnswerTugQuestion(['5', '0', '7'], 0)['options'] ?? [])->toEqualCanonicalizing(['0', '5', '7']);
});

it('gives exactly two options when three wrong options are zero', function (): void {
    expect(zeroAnswerTugQuestion(['5', '0', '0', '0'], 0)['options'] ?? [])->toEqualCanonicalizing(['0', '5']);
});

it('trims a padded zero and drops blank options', function (): void {
    expect(zeroAnswerTugQuestion(['5', ' 0 ', '', '   '], 0)['options'] ?? [])->toEqualCanonicalizing(['0', '5']);
});

it('keeps the arabic zero digit', function (): void {
    expect(zeroAnswerTugQuestion(['5', '٠'], 0)['options'] ?? [])->toEqualCanonicalizing(['٠', '5']);
});

it('still holds a zero key after the four option limit', function (): void {
    $options = zeroAnswerTugQuestion(['1', '2', '3', '4', '0'], 4)['options'] ?? [];

    expect($options)->toHaveCount(4)->toContain('0');
});

it('gives every question online when the keys include zero', function (bool $everyKey): void {
    $owner = User::factory()->create();
    $set = zeroAnswerSet($owner);

    foreach ($set->items->sortBy('sort_order')->values() as $index => $item) {
        if ($everyKey || $index < 3) {
            zeroAnswerOptions($item, ['0', '5', '7'], 0);
        }
    }

    $service = app(OnlineGameService::class);
    $catalog = collect($service->catalogForUser($owner))->firstWhere('id', (int) $set->getKey());
    $bundle = $service->questionBundleForUser($owner, (int) $set->getKey());

    expect($catalog['questionCount'] ?? 0)->toBe(10)
        ->and($bundle['ok'])->toBeTrue()
        ->and($bundle['questions'])->toHaveCount(10)
        ->and($bundle['questions'][0]['correct'])->toBe('0')
        ->and($bundle['questions'][0]['options'])->toContain('0');
})->with(['some keys' => false, 'every key' => true]);

it('serves a typed baraban question whose only accepted answer is zero', function (): void {
    $set = zeroAnswerSet();
    $item = $set->items->sortBy('sort_order')->first();
    $item->forceFill(['type' => 'open', 'answer_payload' => ['accepted_answers' => ['0']]])->save();
    $item->options()->delete();

    $question = collect(app(GameContentService::class)->barabanQuestionBundle($set->fresh())['questions'])
        ->firstWhere('question', 'QA-PROMPT-01');

    expect($question['answer_hashes'] ?? [])->toHaveCount(1);
});

it('keeps an online question whose options compare loosely equal', function (): void {
    $owner = User::factory()->create();
    $set = zeroAnswerSet($owner);
    zeroAnswerOptions($set->items->sortBy('sort_order')->first(), ['0', '0.0', '1'], 1);

    $bundle = app(OnlineGameService::class)->questionBundleForUser($owner, (int) $set->getKey());

    expect($bundle['questions'])->toHaveCount(10)
        ->and($bundle['questions'][0]['correct'])->toBe('0.0')
        ->and($bundle['questions'][0]['options'])->toEqualCanonicalizing(['0', '0.0', '1'])
        ->and($bundle['questions'][0]['options'])->toContain('0.0');
});
