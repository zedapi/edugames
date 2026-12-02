<?php

use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\MathCrosswordGeneratorService;
use App\Services\Materials\SavedMaterialService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
});

function grantMathCrosswordGuardAccess(User $user): void
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => now(),
        'ends_at' => now()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth()->endOfDay(),
    ]);
}

function mathCrosswordGuardPayload(array $words): array
{
    return [
        'version' => 1,
        'builder' => ['operations' => ['addition', 'subtraction'], 'digits' => 2, 'question_count' => 15, 'hide_mode' => 'random'],
        'data' => [
            'grid' => [
                'width' => 5,
                'height' => 5,
                'cells' => [],
                'words' => $words,
                'unplacedWords' => [],
                'hiddenCells' => ['0:0'],
            ],
            'metadata' => ['topic' => 'Hand-crafted'],
        ],
    ];
}

function mathCrosswordAcross(array $overrides = []): array
{
    return array_merge(['word' => '12+3=15', 'clue' => '__ + 3 = 15', 'x' => 0, 'y' => 0, 'direction' => 'across', 'length' => 5, 'number' => 1, 'operation' => 'addition'], $overrides);
}

function mathCrosswordDown(array $overrides = []): array
{
    return array_merge(['word' => '15-3=12', 'clue' => '15 - 3 = 12', 'x' => 4, 'y' => 0, 'direction' => 'down', 'length' => 5, 'number' => 2, 'operation' => 'subtraction'], $overrides);
}

it('refuses a math crossword whose expressions disagree on a shared cell, in every locale', function (string $locale): void {
    $user = User::factory()->create();
    grantMathCrosswordGuardAccess($user);

    $this->actingAs($user)
        ->withHeaders(['X-Locale' => $locale])
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'math-crossword',
            'title' => 'Hand-crafted',
            'payload' => mathCrosswordGuardPayload([mathCrosswordAcross(), mathCrosswordDown(['word' => '16-4=12', 'clue' => '16 - 4 = 12'])]),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.payload.0.message', trans('materials.errors.math_intersection_mismatch', [], $locale));

    expect(trans('materials.errors.math_intersection_mismatch', [], $locale))->not->toBe('materials.errors.math_intersection_mismatch')
        ->and(SavedItem::query()->count())->toBe(0);
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('refuses a math crossword whose declared length is not its token count, in every locale', function (string $locale): void {
    $user = User::factory()->create();
    grantMathCrosswordGuardAccess($user);

    $this->actingAs($user)
        ->withHeaders(['X-Locale' => $locale])
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'math-crossword',
            'title' => 'Hand-crafted',
            'payload' => mathCrosswordGuardPayload([mathCrosswordAcross(['length' => 7])]),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.payload.0.message', trans('materials.errors.math_length_mismatch', [], $locale));

    expect(trans('materials.errors.math_length_mismatch', [], $locale))->not->toBe('materials.errors.math_length_mismatch')
        ->and(SavedItem::query()->count())->toBe(0);
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('refuses a conflicting edit of a saved math crossword and keeps the stored layout', function (): void {
    $user = User::factory()->create();
    grantMathCrosswordGuardAccess($user);
    $saved = app(SavedMaterialService::class)->save($user, 'math-crossword', 'Hand-crafted', mathCrosswordGuardPayload([mathCrosswordAcross(), mathCrosswordDown()]));
    $before = $saved->payload;

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'math-crossword',
            'saved_uuid' => $saved->uuid,
            'title' => 'Hand-crafted',
            'payload' => mathCrosswordGuardPayload([mathCrosswordAcross(), mathCrosswordDown(['word' => '16-4=12', 'clue' => '16 - 4 = 12'])]),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.payload.0.message', trans('materials.errors.math_intersection_mismatch'));

    expect(SavedItem::query()->count())->toBe(1)
        ->and($saved->fresh()->payload)->toBe($before)
        ->and(data_get($before, 'data.grid.cells.0.4'))->toBe('15');
});

it('still saves and re-saves a hand-crafted math crossword whose crossing agrees', function (): void {
    $user = User::factory()->create();
    grantMathCrosswordGuardAccess($user);
    $payload = mathCrosswordGuardPayload([mathCrosswordAcross(['length' => null]), mathCrosswordDown(['word' => '15 - 3 = 12'])]);

    $created = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', ['item_type' => 'math-crossword', 'title' => 'Hand-crafted', 'payload' => $payload])
        ->assertOk();

    $uuid = (string) $created->json('data.uuid');
    $stored = SavedItem::query()->where('uuid', $uuid)->firstOrFail()->payload;

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', ['item_type' => 'math-crossword', 'saved_uuid' => $uuid, 'title' => 'Hand-crafted', 'payload' => $stored])
        ->assertOk();

    expect(SavedItem::query()->count())->toBe(1)
        ->and(data_get($stored, 'data.grid.cells.0.4'))->toBe('15')
        ->and(data_get($stored, 'data.grid.cells.4.4'))->toBe('12');
});

it('gives the math crossword usage back when a created or generated save is refused', function (): void {
    $user = User::factory()->create();
    grantMathCrosswordGuardAccess($user);
    $conflicting = mathCrosswordGuardPayload([mathCrosswordAcross(), mathCrosswordDown(['word' => '16-4=12', 'clue' => '16 - 4 = 12'])]);

    $this->app->instance(MathCrosswordGeneratorService::class, new class($conflicting['data']) extends MathCrosswordGeneratorService
    {
        public function __construct(private readonly array $data) {}

        public function generate(array $config): array
        {
            return $this->data;
        }
    });

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', ['item_type' => 'math-crossword', 'title' => 'Hand-crafted', 'payload' => $conflicting])
        ->assertStatus(422);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/math-crossword/generate', [
            'operations' => ['addition', 'subtraction'],
            'digits' => 2,
            'question_count' => 15,
            'hide_mode' => 'random',
            'save_generated' => true,
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.payload.0.message', trans('materials.errors.math_intersection_mismatch'));

    expect((int) FeatureUsage::query()->where('user_id', $user->id)->where('feature_key', 'math_crossword')->sum('used_count'))->toBe(0)
        ->and(SavedItem::query()->count())->toBe(0);
});

it('splits every expression into the tokens the player fixture expects', function (): void {
    $service = app(SavedMaterialService::class);
    $cases = json_decode((string) file_get_contents(base_path('tests/js/fixtures/math-crossword-tokens.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach ($cases as [$input, $expected]) {
        expect((fn (string $value): array => $this->splitMathCrosswordTokens($value))->call($service, $input))->toBe($expected, json_encode($input));
    }

    expect(count($cases))->toBeGreaterThan(10);
});

function storedMathCrossword(User $owner, array $words, ?string $uuid = null): SavedItem
{
    $item = new SavedItem;
    $item->forceFill([
        'uuid' => $uuid ?? (string) Str::uuid(),
        'user_id' => $owner->id,
        'item_type' => 'math-crossword',
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Stored',
        'payload' => mathCrosswordGuardPayload($words),
        'metadata' => ['topic' => 'Stored'],
    ])->save();

    return $item;
}

it('reports conflicting and mis-sized stored math crosswords without writing anything', function (): void {
    $owner = User::factory()->create();
    $conflicting = storedMathCrossword($owner, [mathCrosswordAcross(), mathCrosswordDown(['word' => '16-4=12', 'clue' => '16 - 4 = 12'])], '3f0c2a71-9b4e-5d1a-8c6f-2e7b9a4d1c05');
    $sized = storedMathCrossword($owner, [mathCrosswordAcross(['length' => 7])]);
    $trashed = storedMathCrossword($owner, [mathCrosswordAcross(), mathCrosswordDown(['word' => '16-4=12', 'clue' => '16 - 4 = 12'])]);
    $trashed->delete();
    storedMathCrossword($owner, [mathCrosswordAcross(), mathCrosswordDown(['word' => '15 - 3 = 12'])]);

    $before = SavedItem::withTrashed()->orderBy('id')->get(['id', 'payload', 'updated_at', 'deleted_at'])->toArray();
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|alter|drop|truncate)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    $exitCode = Artisan::call('materials:crossword-layout-report', ['--json' => true]);
    $report = json_decode(Artisan::output(), true);
    $byUuid = collect($report['findings'])->keyBy('uuid');

    expect($exitCode)->toBe(0)
        ->and($writes)->toBe([])
        ->and(SavedItem::withTrashed()->orderBy('id')->get(['id', 'payload', 'updated_at', 'deleted_at'])->toArray())->toBe($before)
        ->and($report['summary'])->toBe([
            'scanned' => 4,
            'with_findings' => 3,
            'length_mismatch' => 1,
            'stored_conflict' => 2,
            'still_conflicting_when_viewed' => 2,
        ])
        ->and($byUuid[$conflicting->uuid])->toMatchArray(['item_type' => 'math-crossword', 'legacy_import' => true, 'trashed' => false])
        ->and($byUuid[$conflicting->uuid]['stored_conflicts'][0])->toMatchArray(['x' => 4, 'y' => 0])
        ->and(array_column($byUuid[$conflicting->uuid]['stored_conflicts'][0]['entries'], 'letter'))->toBe(['15', '16'])
        ->and($byUuid[$trashed->uuid])->toMatchArray(['legacy_import' => false, 'trashed' => true])
        ->and($byUuid[$sized->uuid]['length_mismatches'][0])->toMatchArray(['word' => '12+3=15', 'length' => 7, 'cells' => 5])
        ->and($byUuid[$sized->uuid]['stored_conflicts'])->toBe([]);
});

function mathCrosswordOperationSubsets(): array
{
    $operations = MathCrosswordGeneratorService::OPERATIONS;
    $subsets = [];

    for ($mask = 1; $mask < 2 ** count($operations); $mask++) {
        $subsets[] = array_values(array_filter($operations, fn (string $operation, int $index): bool => ($mask >> $index & 1) === 1, ARRAY_FILTER_USE_BOTH));
    }

    return $subsets;
}

function saveGeneratedMathCrosswords(User $user, array $configs): array
{
    $generator = app(MathCrosswordGeneratorService::class);
    $materials = app(SavedMaterialService::class);
    $sharedCells = 0;

    foreach ($configs as $config) {
        $data = $generator->generate($config);
        $words = $data['grid']['words'];
        $cells = [];

        foreach ($words as $word) {
            expect($word['length'])->toBeInt()->toBeGreaterThan(0);
            preg_match_all('/\d+|[^\d]/u', $word['word'], $tokens);

            foreach ($tokens[0] as $index => $token) {
                $key = $word['direction'] === 'down' ? $word['x'].':'.($word['y'] + $index) : ($word['x'] + $index).':'.$word['y'];
                $cells[$key] = ($cells[$key] ?? 0) + 1;
            }
        }

        $sharedCells += count(array_filter($cells, fn (int $count): bool => $count > 1));
        $saved = $materials->save($user, 'math-crossword', 'Generated', ['version' => 1, 'builder' => $config, 'data' => $data]);

        expect(count(data_get($saved->payload, 'data.grid.words')))->toBe(count($words));
    }

    return ['generated' => count($configs), 'shared_cells' => $sharedCells];
}

it('saves a generated math crossword for every operation set at every digit level, size and hide mode', function (): void {
    $user = User::factory()->create();
    $configs = [];

    foreach (mathCrosswordOperationSubsets() as $index => $subset) {
        $configs[] = [
            'operations' => $subset,
            'digits' => 1 + $index % 3,
            'question_count' => [15, 20, 25, 30][$index % 4],
            'hide_mode' => $index % 2 === 0 ? 'random' : 'all',
        ];
    }

    $result = saveGeneratedMathCrosswords($user, $configs);

    expect($result['generated'])->toBe(15)
        ->and($result['shared_cells'])->toBeGreaterThan(0)
        ->and(SavedItem::query()->where('item_type', 'math-crossword')->count())->toBe(15);
});
