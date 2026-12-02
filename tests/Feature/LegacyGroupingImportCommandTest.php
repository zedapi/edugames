<?php

use App\Services\Games\GameContentService;
use App\Support\LegacyGameMediaImporter;
use App\Support\LegacyGroupingSqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');

    \App\Models\User::factory()->create([
        'id' => 5,
        'name' => 'Owner Five',
        'username' => 'owner-five',
        'email' => 'owner-five@example.com',
        'locale' => 'uz',
        'is_verified' => true,
    ]);

    $this->legacyGroupingBasePath = storage_path('framework/testing/legacy-grouping-'.Str::uuid());
    $this->legacyGroupingSqlPath = $this->legacyGroupingBasePath.'/edugames.sql';

    File::ensureDirectoryExists($this->legacyGroupingBasePath.'/uploads/grouping');
    File::copy(base_path('tests/Fixtures/avatar-fixture.jpg'), $this->legacyGroupingBasePath.'/uploads/grouping/group-bg.jpg');
    File::copy(base_path('tests/Fixtures/avatar-fixture.png'), $this->legacyGroupingBasePath.'/uploads/grouping/element-image.png');

    File::put($this->legacyGroupingSqlPath, <<<'SQL'
CREATE TABLE `grouping_tasks` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `task_slug` varchar(100) NOT NULL,
  `task_name` varchar(200) NOT NULL,
  `task_description` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `grouping_tasks` (`id`, `user_id`, `task_slug`, `task_name`, `task_description`, `created_at`, `updated_at`) VALUES
(1, 5, 'animals', 'Animals', 'Sort the animals', '2026-01-10 10:00:00', '2026-01-10 10:00:00'),
(2, 999, 'missing-owner', 'Missing Owner', 'Should be skipped', '2026-01-11 10:00:00', '2026-01-11 10:00:00'),
(3, 5, 'too-small', 'Too Small', 'Not enough elements', '2026-01-12 10:00:00', '2026-01-12 10:00:00'),
(4, 5, 'big-set', 'Big Set', 'Has enough elements to be public', '2026-01-13 10:00:00', '2026-01-13 10:00:00');

CREATE TABLE `grouping_groups` (
  `id` int(11) NOT NULL,
  `task_id` int(11) NOT NULL,
  `group_name` varchar(200) NOT NULL,
  `group_order` int(11) NOT NULL DEFAULT 0,
  `background_image` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `grouping_groups` (`id`, `task_id`, `group_name`, `group_order`, `background_image`) VALUES
(11, 1, 'Domestic', 0, '/uploads/grouping/group-bg.jpg'),
(12, 1, 'Wild', 1, ''),
(21, 2, 'One', 0, ''),
(22, 2, 'Two', 1, ''),
(31, 3, 'Alpha', 0, ''),
(32, 3, 'Beta', 1, ''),
(41, 4, 'Numbers', 0, ''),
(42, 4, 'Letters', 1, ''),
(99, 77, 'Orphan', 0, '');

CREATE TABLE `grouping_elements` (
  `id` int(11) NOT NULL,
  `task_id` int(11) NOT NULL,
  `group_id` int(11) NOT NULL,
  `element_type` enum('image','text') NOT NULL,
  `element_content` text NOT NULL,
  `element_order` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `grouping_elements` (`id`, `task_id`, `group_id`, `element_type`, `element_content`, `element_order`) VALUES
(101, 1, 11, 'text', 'Cat', 0),
(102, 1, 12, 'image', '/uploads/grouping/element-image.png', 1),
(201, 2, 21, 'text', 'Skipped', 0),
(301, 3, 31, 'text', 'Only one', 0),
(401, 4, 41, 'text', 'One', 0),
(402, 4, 41, 'text', 'Two', 1),
(403, 4, 41, 'text', 'Three', 2),
(404, 4, 41, 'text', 'Four', 3),
(405, 4, 41, 'text', 'Five', 4),
(406, 4, 42, 'text', 'A', 5),
(407, 4, 42, 'text', 'B', 6),
(408, 4, 42, 'text', 'C', 7),
(409, 4, 42, 'text', 'D', 8),
(410, 4, 42, 'text', 'E', 9),
(999, 77, 99, 'text', 'Orphan element', 0);
SQL);
});

afterEach(function (): void {
    File::deleteDirectory($this->legacyGroupingBasePath);
});

it('previews importable grouping tasks without writes', function (): void {
    $importer = LegacyGroupingSqlImporter::make($this->legacyGroupingSqlPath);

    $report = $importer->preview();

    expect($report['tasks']['total'])->toBe(4)
        ->and($report['tasks']['importable'])->toBe(2)
        ->and($report['tasks']['missing_owner'])->toBe(1)
        ->and($report['tasks']['without_elements'])->toBe(1)
        ->and($report['groups']['total'])->toBe(9)
        ->and($report['groups']['orphaned'])->toBe(1)
        ->and($report['elements']['total'])->toBe(15)
        ->and($report['elements']['orphaned'])->toBe(1)
        ->and($report['elements']['image'])->toBe(1)
        ->and(DB::table('content_sets')->count())->toBe(0)
        ->and(DB::table('content_items')->count())->toBe(0);
});

it('imports grouping tasks and migrates legacy grouping images', function (): void {
    $importer = LegacyGroupingSqlImporter::make($this->legacyGroupingSqlPath);

    $first = $importer->apply();
    $second = $importer->apply();

    expect($first['tasks']['imported'])->toBe(2)
        ->and($second['tasks']['imported'])->toBe(2)
        ->and(DB::table('content_sets')->count())->toBe(2)
        ->and(DB::table('content_items')->count())->toBe(16)
        ->and(DB::table('content_item_options')->count())->toBe(0);

    $smallSet = DB::table('content_sets')->where('slug', 'grouping-animals-1')->first();
    $bigSet = DB::table('content_sets')->where('slug', 'grouping-big-set-4')->first();
    $groupItems = DB::table('content_items')
        ->where('set_id', $smallSet->id)
        ->where('type', GameContentService::ITEM_GROUPING_GROUP)
        ->orderBy('sort_order')
        ->get();
    $elementItems = DB::table('content_items')
        ->where('set_id', $smallSet->id)
        ->where('type', GameContentService::ITEM_GROUPING_ELEMENT)
        ->orderBy('sort_order')
        ->get();

    expect((string) $smallSet->visibility)->toBe('private')
        ->and((string) $smallSet->status)->toBe('published')
        ->and((int) $smallSet->items_count)->toBe(2)
        ->and((string) $bigSet->visibility)->toBe('public')
        ->and((int) $bigSet->items_count)->toBe(10)
        ->and($groupItems)->toHaveCount(2)
        ->and($elementItems)->toHaveCount(2);

    $firstGroupPayload = json_decode((string) $groupItems[0]->answer_payload, true, 512, JSON_THROW_ON_ERROR);
    $imageElementPayload = json_decode((string) $elementItems[1]->answer_payload, true, 512, JSON_THROW_ON_ERROR);

    expect($firstGroupPayload['pending_background_path'])->toBe('/uploads/grouping/group-bg.jpg')
        ->and($firstGroupPayload['key'])->toBe('group-11')
        ->and($imageElementPayload['pending_media_path'])->toBe('/uploads/grouping/element-image.png')
        ->and($imageElementPayload['content_type'])->toBe('image');

    $mediaReport = LegacyGameMediaImporter::make($this->legacyGroupingBasePath)->apply();

    expect($mediaReport['images']['migrated'])->toBe(2)
        ->and($mediaReport['by_game']['grouping_group'])->toBe(1)
        ->and($mediaReport['by_game']['grouping_element'])->toBe(1)
        ->and(DB::table('media_assets')->count())->toBe(2);

    $groupItems = DB::table('content_items')
        ->where('set_id', $smallSet->id)
        ->where('type', GameContentService::ITEM_GROUPING_GROUP)
        ->orderBy('sort_order')
        ->get();
    $elementItems = DB::table('content_items')
        ->where('set_id', $smallSet->id)
        ->where('type', GameContentService::ITEM_GROUPING_ELEMENT)
        ->orderBy('sort_order')
        ->get();

    $firstGroupPayload = json_decode((string) $groupItems[0]->answer_payload, true, 512, JSON_THROW_ON_ERROR);
    $imageElementPayload = json_decode((string) $elementItems[1]->answer_payload, true, 512, JSON_THROW_ON_ERROR);

    expect($groupItems[0]->media_id)->not->toBeNull()
        ->and($elementItems[1]->media_id)->not->toBeNull()
        ->and(isset($firstGroupPayload['pending_background_path']))->toBeFalse()
        ->and(isset($imageElementPayload['pending_media_path']))->toBeFalse();
});

it('imports only missing grouping tasks without replacing existing sets', function (): void {
    $importer = LegacyGroupingSqlImporter::make($this->legacyGroupingSqlPath);
    $importer->apply();

    $set = DB::table('content_sets')->where('slug', 'grouping-animals-1')->first();
    DB::table('content_sets')->where('id', $set->id)->update(['title' => 'Current grouping']);
    DB::table('content_items')->where('set_id', $set->id)->delete();

    $report = $importer->applyMissing();

    expect($report['tasks']['existing'])->toBe(2)
        ->and($report['tasks']['inserted'])->toBe(0)
        ->and(DB::table('content_sets')->where('id', $set->id)->value('title'))->toBe('Current grouping')
        ->and(DB::table('content_items')->where('set_id', $set->id)->count())->toBe(0);
});

it('requires confirmation before applying the grouping import command', function (): void {
    $this->artisan('legacy:import-grouping', [
        'source' => $this->legacyGroupingSqlPath,
        '--apply' => true,
    ])
        ->expectsOutputToContain('PREVIEW')
        ->expectsConfirmation('Apply the legacy grouping import?', 'no')
        ->expectsOutputToContain('Cancelled.')
        ->assertFailed();

    expect(DB::table('content_sets')->count())->toBe(0);

    $this->artisan('legacy:import-grouping', [
        'source' => $this->legacyGroupingSqlPath,
        '--apply' => true,
    ])
        ->expectsOutputToContain('PREVIEW')
        ->expectsConfirmation('Apply the legacy grouping import?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    expect(DB::table('content_sets')->count())->toBe(2)
        ->and(DB::table('content_items')->count())->toBe(16);
});
