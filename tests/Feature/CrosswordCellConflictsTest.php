<?php

use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
});

function crosswordConflictFixture(string $key): array
{
    $fixtures = json_decode((string) file_get_contents(base_path('tests/js/fixtures/crossword-letter-token-layout.json')), true);

    return $fixtures[$key];
}

function grantCrosswordConflictAccess(User $user): void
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

function importedCrossword(User $owner, array $data, string $uuid = '175f01ed-6105-5b4f-ae2a-208f3b6a51c4'): SavedItem
{
    $item = new SavedItem;
    $item->forceFill([
        'uuid' => $uuid,
        'user_id' => $owner->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => "sun'iy intellekt",
        'payload' => ['data' => $data],
        'metadata' => ['topic' => "sun'iy intellekt", 'wordCount' => 10],
    ])->save();

    return $item;
}

function crosswordGridColumn(array $grid, int $x, int $from, int $length): array
{
    return array_map(fn (int $row) => $grid['cells'][$row][$x] ?? null, range($from, $from + $length - 1));
}

function crosswordWordNamed(array $grid, string $word): array
{
    return collect($grid['words'])->firstWhere('word', $word);
}

function conflictingCrosswordPayload(array $overrides = []): array
{
    return [
        'version' => 3,
        'data' => [
            'grid' => [
                'width' => 3,
                'height' => 3,
                'cells' => [['C', 'A', 'T'], [null, 'X', null], [null, 'E', null]],
                'words' => $overrides ?: [
                    ['word' => 'CAT', 'clue' => 'Pet', 'x' => 0, 'y' => 0, 'direction' => 'across', 'number' => 1, 'length' => 3],
                    ['word' => 'OXE', 'clue' => 'Broken', 'x' => 1, 'y' => 0, 'direction' => 'down', 'number' => 2, 'length' => 3],
                ],
            ],
            'metadata' => ['topic' => 'Pets', 'wordCount' => 2, 'placedWordCount' => 2],
        ],
    ];
}

dataset('letter token layouts', ['imported legacy row' => 'legacyStored', 'row re-saved after the faulty normalizer' => 'servedBeforeFix']);

it('serves a letter-token crossword with its down word on the crossings it was built for', function (string $fixture): void {
    $owner = User::factory()->create();
    $item = importedCrossword($owner, crosswordConflictFixture($fixture));

    $grid = $this->actingAs($owner)
        ->getJson('/api/v1/materials/saved-items/'.$item->uuid)
        ->assertOk()
        ->json('data.payload.data.grid');

    expect(crosswordWordNamed($grid, 'MASHINA')['y'])->toBe(0)
        ->and(crosswordGridColumn($grid, 12, 0, 7))->toBe(['M', 'A', 'S', 'H', 'I', 'N', 'A'])
        ->and(crosswordGridColumn($grid, 11, 1, 1))->toBe(['T']);
})->with('letter token layouts');

it('never moves a down word onto a crossing that disagrees with it', function (): void {
    $owner = User::factory()->create();
    $item = importedCrossword($owner, [
        'grid' => [
            'width' => 3,
            'height' => 5,
            'cells' => [['X', 'A', 'Y'], [null, 'Q', null], [null, 'A', null], ['P', 'B', 'R'], [null, 'C', null]],
            'words' => [
                ['word' => 'XAY', 'clue' => 'One', 'x' => 0, 'y' => 0, 'direction' => 'across', 'number' => 1, 'length' => 3],
                ['word' => 'ABC', 'clue' => 'Two', 'x' => 1, 'y' => 0, 'direction' => 'down', 'number' => 2, 'length' => 3],
                ['word' => 'PZR', 'clue' => 'Three', 'x' => 0, 'y' => 3, 'direction' => 'across', 'number' => 3, 'length' => 3],
            ],
        ],
        'metadata' => ['topic' => 'Letters'],
    ]);

    $grid = $this->actingAs($owner)
        ->getJson('/api/v1/materials/saved-items/'.$item->uuid)
        ->assertOk()
        ->json('data.payload.data.grid');

    expect(crosswordWordNamed($grid, 'ABC')['y'])->toBe(0)
        ->and(crosswordGridColumn($grid, 1, 0, 3))->toBe(['A', 'B', 'C'])
        ->and($grid['cells'][3])->toBe(['P', 'Z', 'R']);
});

it('refuses to save a crossword whose words disagree on a shared cell, in every locale', function (string $locale): void {
    $user = User::factory()->create();
    grantCrosswordConflictAccess($user);

    $this->actingAs($user)
        ->withHeaders(['X-Locale' => $locale])
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'title' => 'Pets',
            'payload' => conflictingCrosswordPayload(),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.payload.0.message', trans('materials.errors.intersection_mismatch', [], $locale));

    expect(trans('materials.errors.intersection_mismatch', [], $locale))->not->toBe('materials.errors.intersection_mismatch')
        ->and(SavedItem::query()->count())->toBe(0);
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('refuses to save a crossword whose stored length disagrees with its cells, in every locale', function (string $locale): void {
    $user = User::factory()->create();
    grantCrosswordConflictAccess($user);

    $this->actingAs($user)
        ->withHeaders(['X-Locale' => $locale])
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'title' => 'Pets',
            'payload' => conflictingCrosswordPayload([
                ['word' => 'CAT', 'clue' => 'Pet', 'x' => 0, 'y' => 0, 'direction' => 'across', 'number' => 1, 'length' => 4],
            ]),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.payload.0.message', trans('materials.errors.length_mismatch', [], $locale));

    expect(trans('materials.errors.length_mismatch', [], $locale))->not->toBe('materials.errors.length_mismatch')
        ->and(SavedItem::query()->count())->toBe(0);
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('still saves an imported letter-token crossword and a generated digraph crossword', function (): void {
    $user = User::factory()->create();
    grantCrosswordConflictAccess($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', [
            'item_type' => 'crossword',
            'title' => "sun'iy intellekt",
            'payload' => ['version' => 3, 'data' => crosswordConflictFixture('legacyStored')],
        ])
        ->assertOk();

    $generated = $this->actingAs($user)
        ->postJson('/api/v1/materials/crossword/generate', [
            'topic' => 'Kasblar',
            'word_count' => 5,
            'save_generated' => true,
            'custom_words' => [
                ['word' => 'shifokor', 'clue' => 'Davolaydi'],
                ['word' => 'oshpaz', 'clue' => 'Ovqat pishiradi'],
                ['word' => 'chilangar', 'clue' => 'Quvurlarni tuzatadi'],
                ['word' => 'haydovchi', 'clue' => 'Mashina boshqaradi'],
                ['word' => "o'qituvchi", 'clue' => 'Dars beradi'],
            ],
        ])
        ->assertOk();

    expect($generated->json('view_url'))->not->toBeNull()
        ->and(SavedItem::query()->count())->toBe(2);
});

it('reports conflicting and mis-sized stored crosswords without writing anything', function (): void {
    $owner = User::factory()->create();
    $resaved = importedCrossword($owner, crosswordConflictFixture('servedBeforeFix'));
    $broken = SavedItem::query()->create([
        'user_id' => $owner->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Pets',
        'payload' => conflictingCrosswordPayload(),
        'metadata' => ['topic' => 'Pets'],
    ]);
    $sized = SavedItem::query()->create([
        'user_id' => $owner->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Sized',
        'payload' => conflictingCrosswordPayload([
            ['word' => 'CAT', 'clue' => 'Pet', 'x' => 0, 'y' => 0, 'direction' => 'across', 'number' => 1, 'length' => 4],
        ]),
        'metadata' => ['topic' => 'Sized'],
    ]);
    $broken->delete();
    importedCrossword($owner, crosswordConflictFixture('legacyStored'), '7d2b6a3e-1f40-5c8e-9a51-3b0d4c2e8f17');

    $before = SavedItem::withTrashed()->orderBy('id')->get(['id', 'payload', 'updated_at', 'deleted_at'])->toArray();
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace|alter|drop|truncate)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    $exitCode = Artisan::call('materials:crossword-layout-report', ['--json' => true]);
    $report = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(0)
        ->and($writes)->toBe([])
        ->and(SavedItem::withTrashed()->orderBy('id')->get(['id', 'payload', 'updated_at', 'deleted_at'])->toArray())->toBe($before)
        ->and($report['summary'])->toBe([
            'scanned' => 4,
            'with_findings' => 3,
            'length_mismatch' => 1,
            'stored_conflict' => 2,
            'still_conflicting_when_viewed' => 1,
        ]);

    $byUuid = collect($report['findings'])->keyBy('uuid');

    expect($byUuid[$resaved->uuid]['legacy_import'])->toBeTrue()
        ->and($byUuid[$resaved->uuid]['rendered_conflicts'])->toBe([])
        ->and(collect($byUuid[$resaved->uuid]['stored_conflicts'])->pluck('entries.*.word')->flatten()->unique()->sort()->values()->all())->toBe(['ALGORITM', 'DASTUR', 'MASHINA', 'TAHLIL'])
        ->and($byUuid[$broken->uuid]['trashed'])->toBeTrue()
        ->and($byUuid[$broken->uuid]['rendered_conflicts'][0])->toMatchArray(['x' => 1, 'y' => 0])
        ->and($byUuid[$sized->uuid]['length_mismatches'][0])->toMatchArray(['word' => 'CAT', 'length' => 4, 'cells' => 3]);
});
