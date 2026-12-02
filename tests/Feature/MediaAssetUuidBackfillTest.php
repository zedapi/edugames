<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('backfills null uuids without touching existing rows and stays idempotent', function (): void {
    $migration = require database_path('migrations/2026_07_13_090000_backfill_media_asset_uuids_and_enforce_unique_index.php');

    $keptUuid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    $frozen = '2020-01-01 00:00:00';

    // Multiple NULL uuids coexist under the unique index (proves NULLs are permitted).
    $nullA = DB::table('media_assets')->insertGetId([
        'uuid' => null, 'disk' => 'local', 'path' => 'a.jpg', 'mime_type' => 'image/jpeg',
        'size_bytes' => 1, 'kind' => 'question_image', 'created_at' => $frozen, 'updated_at' => $frozen,
    ]);
    $nullB = DB::table('media_assets')->insertGetId([
        'uuid' => null, 'disk' => 'local', 'path' => 'b.jpg', 'mime_type' => 'image/jpeg',
        'size_bytes' => 1, 'kind' => 'question_image', 'created_at' => $frozen, 'updated_at' => $frozen,
    ]);
    // Soft-deleted row with a NULL uuid must be backfilled too.
    $trashed = DB::table('media_assets')->insertGetId([
        'uuid' => null, 'disk' => 'local', 'path' => 'c.jpg', 'mime_type' => 'image/jpeg',
        'size_bytes' => 1, 'kind' => 'question_image', 'created_at' => $frozen, 'updated_at' => $frozen,
        'deleted_at' => $frozen,
    ]);
    $existing = DB::table('media_assets')->insertGetId([
        'uuid' => $keptUuid, 'disk' => 'local', 'path' => 'd.jpg', 'mime_type' => 'image/jpeg',
        'size_bytes' => 1, 'kind' => 'question_image', 'created_at' => $frozen, 'updated_at' => $frozen,
    ]);

    expect(DB::table('media_assets')->whereNull('uuid')->count())->toBe(3);

    $migration->up();

    $rows = DB::table('media_assets')->whereIn('id', [$nullA, $nullB, $trashed, $existing])->get()->keyBy('id');

    expect(DB::table('media_assets')->whereNull('uuid')->count())->toBe(0)
        ->and($rows[$existing]->uuid)->toBe($keptUuid)
        ->and($rows[$existing]->updated_at)->toBe($frozen)
        ->and($rows[$nullA]->updated_at)->toBe($frozen)
        ->and($rows[$trashed]->uuid)->not->toBeNull()
        ->and($rows[$trashed]->deleted_at)->toBe($frozen);

    foreach ([$nullA, $nullB, $trashed] as $id) {
        expect($rows[$id]->uuid)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i');
    }

    expect(collect([$nullA, $nullB, $trashed, $existing])->map(fn ($id) => $rows[$id]->uuid)->unique()->count())->toBe(4)
        ->and(Schema::hasIndex('media_assets', 'media_assets_uuid_unique'))->toBeTrue();

    // Re-runnable: second pass must not throw (index guard) and must not rewrite uuids.
    $migration->up();

    expect(DB::table('media_assets')->where('id', $nullA)->value('uuid'))->toBe($rows[$nullA]->uuid);
});

it('rejects a duplicate uuid once the unique index is enforced', function (): void {
    $dupe = '11111111-2222-4333-8444-555555555555';

    DB::table('media_assets')->insert([
        'uuid' => $dupe, 'disk' => 'local', 'path' => 'x.jpg', 'mime_type' => 'image/jpeg',
        'size_bytes' => 1, 'kind' => 'question_image',
    ]);

    expect(fn () => DB::table('media_assets')->insert([
        'uuid' => $dupe, 'disk' => 'local', 'path' => 'y.jpg', 'mime_type' => 'image/jpeg',
        'size_bytes' => 1, 'kind' => 'question_image',
    ]))->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});

it('refuses to roll back the uuid backfill migration', function (): void {
    $migration = require database_path('migrations/2026_07_13_090000_backfill_media_asset_uuids_and_enforce_unique_index.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(Schema::hasIndex('media_assets', 'media_assets_uuid_unique'))->toBeTrue();
});
