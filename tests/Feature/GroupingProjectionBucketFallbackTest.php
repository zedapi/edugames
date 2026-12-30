<?php

use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
        ->and(preg_match('/"statement_day":"([^"]+)"/', $page->getContent(), $dealt))->toBe(1)
        ->and($dealt[1])->toBe(now()->toDateString());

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
            'statement_day' => $dealt[1],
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

    $state = $projection->groupingState($set);
    $result = $state->grade(collect($payload['elements'])
        ->map(fn (array $element): array => ['element_id' => $element['id'], 'group_key' => $element['group_key']])
        ->all());

    expect($state->isWholeDeck(array_column($payload['elements'], 'id')))->toBeTrue()
        ->and($result['correct_count'])->toBe($tickets * 3)
        ->and($result['incorrect_count'])->toBe(0)
        ->and($this->actingAs($owner)->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent())
        ->not->toContain('statement_day');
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

    $state = $projection->groupingState($set);
    $result = $state->grade(collect($payload['elements'])
        ->map(fn (array $element): array => ['element_id' => $element['id'], 'group_key' => $element['group_key']])
        ->all());

    expect($state->isWholeDeck(array_column($payload['elements'], 'id')))->toBeTrue()
        ->and($result['correct_count'])->toBe(18)
        ->and($result['incorrect_count'])->toBe(0);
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

    expect($projection->groupingState($set)->isRight($element['id'], $element['group_key']))->toBeTrue()
        ->and($projection->groupingState($set)->isRight($element['id'], $wrongKey))->toBeFalse();
});

function groupingPlacements(ContentSet $set): array
{
    return collect(app(GameProjectionService::class)->payloadFor($set, GameContentService::GAME_GROUPING, 'uz')['elements'])
        ->map(fn (array $element): array => ['element_id' => $element['id'], 'group_key' => $element['group_key']])
        ->sortBy('element_id')
        ->values()
        ->all();
}

function openedAcrossMidnight(User $owner): array
{
    $set = ticketsSetWith($owner, 9, 2);
    $url = '/uz/games/grouping/'.$set->uuid;
    keepBrowserSession(test());

    test()->travelTo(Carbon::parse('2026-12-25 23:59:00'));
    $first = groupingPlacements($set);
    test()->actingAs($owner)->get($url)->assertOk();

    test()->travelTo(Carbon::parse('2026-12-26 00:01:00'));
    $second = groupingPlacements($set);
    test()->actingAs($owner)->get($url)->assertOk();

    expect($second)->not->toBe($first);

    return [$set, $url.'/check', $first, $second];
}

it('grades a page opened before midnight by the day it was dealt', function (): void {
    $owner = User::factory()->create();
    [, $check, $first] = openedAcrossMidnight($owner);

    $this->actingAs($owner)
        ->postJson($check, ['placements' => $first, 'statement_day' => '2026-12-25'])
        ->assertOk()
        ->assertJsonPath('data.all_correct', true)
        ->assertJsonPath('data.correct_count', 18);

    $this->actingAs($owner)
        ->postJson($check, ['placements' => $first])
        ->assertOk()
        ->assertJsonPath('data.all_correct', false);
});

it('grades a page that sends no day by the day pinned when it was opened', function (): void {
    $owner = User::factory()->create();
    $set = ticketsSetWith($owner, 9, 2);
    $url = '/uz/games/grouping/'.$set->uuid;
    keepBrowserSession($this);

    $this->travelTo(Carbon::parse('2026-12-25 23:59:00'));
    $placements = groupingPlacements($set);
    $this->actingAs($owner)->get($url)->assertOk();

    $this->travelTo(Carbon::parse('2026-12-26 00:01:00'));

    $this->actingAs($owner)
        ->postJson($url.'/check', ['placements' => $placements])
        ->assertOk()
        ->assertJsonPath('data.all_correct', true);
});

it('grades by the sent day after the pinned day is gone from the session', function (): void {
    $owner = User::factory()->create();
    [, $check, $first] = openedAcrossMidnight($owner);

    Cache::flush();

    $this->actingAs($owner)
        ->postJson($check, ['placements' => $first, 'statement_day' => '2026-12-25'])
        ->assertOk()
        ->assertJsonPath('data.all_correct', true);
});

it('grades a single card by the sent day', function (): void {
    $owner = User::factory()->create();
    [, $check, $first, $second] = openedAcrossMidnight($owner);

    $card = collect($first)->first(fn (array $placement, int $index): bool => $placement['group_key'] !== $second[$index]['group_key']);

    expect($card)->not->toBeNull();

    $this->actingAs($owner)
        ->postJson($check, $card + ['statement_day' => '2026-12-25'])
        ->assertOk()
        ->assertJsonPath('data.correct', true);

    $this->actingAs($owner)
        ->postJson($check, $card)
        ->assertOk()
        ->assertJsonPath('data.correct', false);
});

it('refuses a day it cannot grade without grading anything', function (mixed $day, int $status): void {
    $owner = User::factory()->create();
    $this->travelTo(Carbon::parse('2026-12-26 00:01:00'));
    $set = ticketsSetWith($owner, 1, 5);
    $placements = groupingPlacements($set);

    foreach ([['placements' => $placements], $placements[0]] as $body) {
        $response = $this->actingAs($owner)
            ->postJson('/uz/games/grouping/'.$set->uuid.'/check', $body + ['statement_day' => $day])
            ->assertStatus($status)
            ->assertJsonMissingPath('data');

        if ($status === 409) {
            $response->assertJsonPath('code', 'statement_day_closed')
                ->assertJsonPath('message_key', 'grouping.play_ui.check_stale')
                ->assertJsonPath('message', __('grouping.play_ui.check_stale', [], 'uz'));

            expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
        }
    }
})->with([
    'the day before yesterday' => ['2026-12-24', 409],
    'tomorrow' => ['2026-12-27', 409],
    'an impossible date' => ['2030-13-40', 422],
    'a word' => ['yesterday', 422],
    'an array' => [['2026-12-26'], 422],
]);

it('ignores the statement day for a native grouping set', function (string $day): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING);
    $placements = collect(app(GameContentService::class)->groupingData($set, 'uz')['elements'])
        ->map(fn (array $element): array => ['element_id' => $element['id'], 'group_key' => $element['group_key']])
        ->all();
    $check = '/uz/games/grouping/'.$set->uuid.'/check';

    expect($this->actingAs($owner)->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent())
        ->not->toContain('statement_day');

    $this->actingAs($owner)
        ->postJson($check, ['placements' => $placements, 'statement_day' => $day])
        ->assertOk()
        ->assertJsonPath('data.all_correct', true);

    $this->actingAs($owner)
        ->postJson($check, $placements[0] + ['statement_day' => $day])
        ->assertOk()
        ->assertJsonPath('data.correct', true);
})->with(['2020-01-01', 'yesterday']);
