<?php

use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config(['games.questions.free_max' => 60]);
});

function ticketsSetWith(User $owner, int $tickets, int $perTicket, ?int $distinctAnswers = null): ContentSet
{
    $questions = [];

    for ($i = 0; $i < $tickets * $perTicket; $i++) {
        $questions[] = [
            'ticket' => intdiv($i, $perTicket) + 1,
            'question' => sprintf('QA-QUESTION-%02d', $i + 1),
            'answer' => sprintf('QA-ANSWER-%02d', $distinctAnswers === null ? $i + 1 : $i % $distinctAnswers + 1),
        ];
    }

    return GameSetFactory::create($owner, GameContentService::GAME_TICKETS, ['questions' => $questions]);
}

function attachQuestionImages(User $owner, ContentSet $set): ContentSet
{
    foreach ($set->items()->where('type', GameContentService::ITEM_TICKETS)->get() as $item) {
        $uuid = (string) Str::uuid();
        $path = 'content/questions/'.$uuid.'.webp';
        Storage::disk('local')->put($path, 'question-image-bytes');

        $asset = MediaAsset::query()->create([
            'uuid' => $uuid,
            'user_id' => $owner->getKey(),
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'savol.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 20,
            'kind' => GameContentService::QUESTION_IMAGE_KIND,
        ]);

        $item->forceFill(['media_id' => $asset->getKey()])->save();
    }

    Cache::flush();

    return $set->fresh();
}

it('offers a one-ticket image set as true and false statement groups graded server-side', function (): void {
    $owner = User::factory()->create();
    $set = attachQuestionImages($owner, ticketsSetWith($owner, 1, 5));
    $projection = app(GameProjectionService::class);

    expect($projection->eligibility($set, GameContentService::GAME_GROUPING, $owner)->allowed)->toBeTrue();

    $payload = $projection->payloadFor($set, GameContentService::GAME_GROUPING, 'uz');
    $groupKeys = collect($payload['groups'])->pluck('key')->all();

    expect(collect($payload['groups'])->pluck('name')->all())
        ->toBe([(string) __('games.builder.true'), (string) __('games.builder.false')])
        ->and($payload['elements'])->toHaveCount(5)
        ->and(collect($payload['elements'])->every(fn (array $element): bool => $element['image_url'] !== ''))->toBeTrue()
        ->and(collect($payload['elements'])->pluck('group_key')->unique()->sort()->values()->all())
        ->toBe(collect($groupKeys)->sort()->values()->all());

    $page = $this->actingAs($owner)->get('/uz/games/grouping/'.$set->uuid);
    $page->assertOk();
    expect($page->getContent())->not->toContain('group_key')
        ->toContain('"day_zone":'.json_encode(config('app.timezone')));

    foreach ($payload['elements'] as $element) {
        $wrongKey = collect($groupKeys)->first(fn (string $key): bool => $key !== $element['group_key']);

        $this->actingAs($owner)
            ->postJson('/uz/games/grouping/'.$set->uuid.'/check', ['element_id' => $element['id'], 'group_key' => $element['group_key']])
            ->assertOk()
            ->assertJsonPath('data.correct', true);

        $this->actingAs($owner)
            ->postJson('/uz/games/grouping/'.$set->uuid.'/check', ['element_id' => $element['id'], 'group_key' => $wrongKey])
            ->assertOk()
            ->assertJsonPath('data.correct', false);
    }

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', [
            'placements' => collect($payload['elements'])
                ->map(fn (array $element): array => ['element_id' => $element['id'], 'group_key' => $element['group_key']])
                ->all(),
        ])
        ->assertOk()
        ->assertJsonPath('data.all_correct', true)
        ->assertJsonPath('data.correct_count', 5);
});

it('still groups a set of two to eight tickets by ticket', function (int $tickets): void {
    $owner = User::factory()->create();
    $set = ticketsSetWith($owner, $tickets, 3);
    $projection = app(GameProjectionService::class);

    expect($projection->eligibility($set, GameContentService::GAME_GROUPING, $owner)->allowed)->toBeTrue();

    $payload = $projection->payloadFor($set, GameContentService::GAME_GROUPING, 'uz');
    $names = collect($payload['groups'])->pluck('name')->all();

    expect($names)->toHaveCount($tickets)
        ->and($names)->not->toContain((string) __('games.builder.true'))
        ->and($payload['elements'])->toHaveCount($tickets * 3)
        ->and(collect($payload['elements'])->countBy('group_key')->unique()->values()->all())->toBe([3]);

    $result = $projection->projectedGroupingPlacementResults($set, collect($payload['elements'])
        ->map(fn (array $element): array => ['element_id' => $element['id'], 'group_key' => $element['group_key']])
        ->all());

    expect($result['all_correct'])->toBeTrue()
        ->and($this->actingAs($owner)->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent())
        ->not->toContain('day_zone');
})->with([2, 8]);

it('falls back to statement groups for nine tickets with distinct answers', function (): void {
    $owner = User::factory()->create();
    $set = ticketsSetWith($owner, 9, 2);
    $projection = app(GameProjectionService::class);

    expect($projection->eligibility($set, GameContentService::GAME_GROUPING, $owner)->allowed)->toBeTrue();

    $payload = $projection->payloadFor($set, GameContentService::GAME_GROUPING, 'uz');

    expect(collect($payload['groups'])->pluck('name')->all())
        ->toBe([(string) __('games.builder.true'), (string) __('games.builder.false')])
        ->and($payload['elements'])->toHaveCount(18);

    $result = $projection->projectedGroupingPlacementResults($set, collect($payload['elements'])
        ->map(fn (array $element): array => ['element_id' => $element['id'], 'group_key' => $element['group_key']])
        ->all());

    expect($result['valid_submission'])->toBeTrue()
        ->and($result['all_correct'])->toBeTrue();
});

it('groups nine tickets by answer before falling back to statements', function (): void {
    $owner = User::factory()->create();
    $set = ticketsSetWith($owner, 9, 2, 3);
    $projection = app(GameProjectionService::class);

    expect($projection->eligibility($set, GameContentService::GAME_GROUPING, $owner)->allowed)->toBeTrue();

    $payload = $projection->payloadFor($set, GameContentService::GAME_GROUPING, 'uz');

    expect(collect($payload['groups'])->pluck('name')->sort()->values()->all())
        ->toBe(['QA-ANSWER-01', 'QA-ANSWER-02', 'QA-ANSWER-03'])
        ->and($payload['elements'])->toHaveCount(18);

    $element = $payload['elements'][0];
    $wrongKey = collect($payload['groups'])->pluck('key')->first(fn (string $key): bool => $key !== $element['group_key']);

    expect($projection->projectedGroupingPlacementIsCorrect($set, $element['id'], $element['group_key']))->toBeTrue()
        ->and($projection->projectedGroupingPlacementIsCorrect($set, $element['id'], $wrongKey))->toBeFalse();
});
