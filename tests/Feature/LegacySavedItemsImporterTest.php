<?php

use App\Models\SavedItem;
use App\Models\User;
use App\Support\LegacySavedItemsSqlImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('imports only materials with at least ten elements as public and preserves user changes on rerun', function (): void {
    User::factory()->create([
        'id' => 7,
        'email' => 'saved@example.com',
        'username' => 'savedowner',
    ]);

    $path = storage_path('framework/testing/legacy-saved-items-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `saved_items` (`id`, `user_id`, `item_type`, `title`, `payload`, `meta`, `created_at`, `updated_at`) VALUES
(10, 7, 'worksheet', 'Short worksheet', '{"success":true,"data":{"problems":[{"id":1},{"id":2},{"id":3},{"id":4},{"id":5},{"id":6},{"id":7},{"id":8},{"id":9}],"config":{"problemCount":9},"metadata":{"problemCount":9}}}', '{"problemCount":9}', '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
(11, 7, 'crossword', 'Long crossword', '{"data":{"grid":{"words":[{"n":1},{"n":2},{"n":3},{"n":4},{"n":5},{"n":6},{"n":7},{"n":8},{"n":9},{"n":10}]},"metadata":{"placedWordCount":10,"wordCount":10}}}', '{"placedWordCount":10,"wordCount":10}', '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    $importer = new LegacySavedItemsSqlImporter(
        $path,
        CarbonImmutable::parse('2026-07-05 12:00:00', 'Asia/Tashkent'),
    );

    $report = $importer->apply();

    expect($report['items']['imported'])->toBe(2)
        ->and(SavedItem::query()->where('title', 'Short worksheet')->value('visibility'))->toBe(SavedItem::VISIBILITY_PRIVATE)
        ->and(SavedItem::query()->where('title', 'Long crossword')->value('visibility'))->toBe(SavedItem::VISIBILITY_PUBLIC);

    $crossword = SavedItem::query()->where('title', 'Long crossword')->firstOrFail();
    $crossword->forceFill([
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'folder' => 'teacher',
        'tags' => ['keep'],
    ])->save();
    $crossword->delete();

    $importer->apply();

    expect($crossword->fresh()->trashed())->toBeTrue()
        ->and($crossword->fresh()->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE)
        ->and($crossword->fresh()->folder)->toBe('teacher')
        ->and($crossword->fresh()->tags)->toBe(['keep']);

    File::delete($path);
});
