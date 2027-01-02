<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(EducationSeeder::class);
});

function interleavedBuilderQuestions(): array
{
    return [
        ['type' => 'test', 'prompt' => 'P-T1'],
        ['type' => 'test', 'prompt' => 'P-T2'],
        ['type' => 'yes_no', 'prompt' => 'P-Y1'],
        ['type' => 'yes_no', 'prompt' => 'P-Y2'],
        ['type' => 'test', 'prompt' => 'P-T3'],
        ['type' => 'yes_no', 'prompt' => 'P-Y3'],
    ];
}

function builderSubmission(array $questions, string $activeTab, array $meta): array
{
    $pairs = [];

    foreach ($meta as $name => $value) {
        foreach ((array) $value as $item) {
            $pairs[] = [is_array($value) ? $name.'[]' : $name, (string) $item];
        }
    }

    $emit = function (int $index, array $question) use (&$pairs): void {
        $field = fn (string $name): string => "questions[$index]$name";
        $pairs[] = [$field('[id]'), (string) ($question['id'] ?? '')];
        $pairs[] = [$field('[type]'), $question['type']];
        $pairs[] = [$field('[prompt]'), $question['prompt']];

        if ($question['type'] === 'test') {
            $pairs[] = [$field('[correct_option]'), '0'];
            $pairs[] = [$field('[options][0][text]'), $question['prompt'].'-a'];
            $pairs[] = [$field('[options][1][text]'), $question['prompt'].'-b'];

            return;
        }

        $pairs[] = [$field('[correct_bool]'), '1'];
    };

    foreach ($questions as $index => $question) {
        if ($question['type'] === $activeTab) {
            $emit($index, $question);
        }
    }

    foreach ($questions as $index => $question) {
        if ($question['type'] !== $activeTab) {
            $emit($index, $question);
        }
    }

    parse_str(implode('&', array_map(
        fn (array $pair): string => urlencode($pair[0]).'='.urlencode($pair[1]),
        $pairs,
    )), $payload);

    return $payload;
}

function questionOrderMeta(string $gameKey): array
{
    $base = GameSetFactory::payload($gameKey);

    return array_intersect_key($base, array_flip(['game_key', 'title', 'description', 'language', 'grade_ids', 'subject_id', 'visibility']));
}

function storedPromptOrder(ContentSet $set): array
{
    return $set->items()->orderBy('sort_order')->pluck('prompt')->all();
}

function questionOrderOwner(): User
{
    $owner = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($owner);
    $owner->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);

    return $owner;
}

it('stores the builder order whichever tab is active when the set is created', function (string $gameKey, string $activeTab) {
    $owner = questionOrderOwner();
    $payload = builderSubmission(interleavedBuilderQuestions(), $activeTab, questionOrderMeta($gameKey));

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    expect(storedPromptOrder($set))->toBe(['P-T1', 'P-T2', 'P-Y1', 'P-Y2', 'P-T3', 'P-Y3']);
})->with([
    'tug of war' => GameContentService::GAME_TUG_OF_WAR,
    'baraban' => GameContentService::GAME_BARABAN,
])->with(['test', 'yes_no']);

it('keeps the stored order when an interleaved set is re-saved from either tab', function (string $activeTab) {
    $owner = questionOrderOwner();
    $questions = array_map(fn (array $question): array => $question['type'] === 'test'
        ? [...$question, 'correct_option' => 0, 'options' => [['text' => $question['prompt'].'-a'], ['text' => $question['prompt'].'-b']]]
        : [...$question, 'correct_bool' => 1], interleavedBuilderQuestions());
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['questions' => $questions]);

    expect(storedPromptOrder($set))->toBe(['P-T1', 'P-T2', 'P-Y1', 'P-Y2', 'P-T3', 'P-Y3']);

    $reopened = $set->items()->orderBy('sort_order')->get()
        ->map(fn ($item): array => [
            'id' => $item->getKey(),
            'type' => $item->type === GameContentService::ITEM_TEST ? 'test' : 'yes_no',
            'prompt' => $item->prompt,
        ])
        ->all();
    $payload = builderSubmission($reopened, $activeTab, questionOrderMeta(GameContentService::GAME_TUG_OF_WAR));
    $payload['_method'] = 'PUT';

    $this->actingAs($owner)
        ->post('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(storedPromptOrder($set->fresh()))->toBe(['P-T1', 'P-T2', 'P-Y1', 'P-Y2', 'P-T3', 'P-Y3'])
        ->and($set->items()->count())->toBe(6);
})->with(['test', 'yes_no']);

it('re-seeds a refused save in the builder order whichever tab was active', function (string $activeTab) {
    $owner = questionOrderOwner();
    $payload = builderSubmission(interleavedBuilderQuestions(), $activeTab, [
        ...questionOrderMeta(GameContentService::GAME_TUG_OF_WAR),
        'title' => '',
    ]);

    $this->actingAs($owner)
        ->from('/uz/games/create?game=tug-of-war')
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('title');

    $this->actingAs($owner)
        ->get('/uz/games/create?game=tug-of-war')
        ->assertOk()
        ->assertSeeInOrder(['P-T1', 'P-T2', 'P-Y1', 'P-Y2', 'P-T3', 'P-Y3'], false);
})->with(['test', 'yes_no']);

it('leaves a dedicated builder in the order it posted', function () {
    $owner = questionOrderOwner();
    $payload = GameSetFactory::payload(GameContentService::GAME_MATCH_PAIRS);
    $posted = array_reverse($payload['questions'], true);
    $payload['questions'] = $posted;

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    expect(storedPromptOrder($set))->toBe(array_values(array_map(fn (array $row): string => (string) $row['left_text'], $posted)));
});

it('leaves questions with a non-integer key in the order they were posted', function () {
    $owner = questionOrderOwner();
    $payload = builderSubmission(interleavedBuilderQuestions(), 'test', questionOrderMeta(GameContentService::GAME_TUG_OF_WAR));
    $questions = $payload['questions'];
    $last = $questions[5];
    unset($questions[5]);
    $payload['questions'] = ['x' => $last] + $questions;

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    expect(storedPromptOrder($set))->toBe(['P-Y3', 'P-T1', 'P-T2', 'P-T3', 'P-Y1', 'P-Y2']);
});
