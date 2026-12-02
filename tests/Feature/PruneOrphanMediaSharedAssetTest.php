<?php

use App\Console\Commands\PruneOrphanMediaCommand;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function trashedContentSetMedia(string $disk, int $days): array
{
    $command = new PruneOrphanMediaCommand;
    $method = new ReflectionMethod($command, 'trashedContentSetMedia');

    return $method->invoke($command, $disk, $days);
}

it('never purges a media asset still referenced by live content', function (): void {
    $user = User::factory()->create();
    $now = now();

    // shared = backs both a long-trashed set and a live set; trashedOnly = backs
    // only the long-trashed set.
    $sharedMediaId = DB::table('media_assets')->insertGetId([
        'user_id' => $user->id,
        'disk' => 'local',
        'path' => 'content/covers/shared.webp',
        'mime_type' => 'image/webp',
        'kind' => 'image',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $trashedOnlyMediaId = DB::table('media_assets')->insertGetId([
        'user_id' => $user->id,
        'disk' => 'local',
        'path' => 'content/covers/trashed-only.webp',
        'mime_type' => 'image/webp',
        'kind' => 'image',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::table('content_sets')->insert([
        'public_id' => 'set-trashed',
        'owner_id' => $user->id,
        'type' => 'tug_of_war',
        'title' => 'Trashed set',
        'cover_media_id' => $trashedOnlyMediaId,
        'deleted_at' => $now->copy()->subDays(40),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // A second long-trashed set that shares the asset with a live one.
    DB::table('content_sets')->insert([
        'public_id' => 'set-trashed-shared',
        'owner_id' => $user->id,
        'type' => 'tug_of_war',
        'title' => 'Trashed set sharing media',
        'cover_media_id' => $sharedMediaId,
        'deleted_at' => $now->copy()->subDays(40),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::table('content_sets')->insert([
        'public_id' => 'set-live',
        'owner_id' => $user->id,
        'type' => 'tug_of_war',
        'title' => 'Live set',
        'cover_media_id' => $sharedMediaId,
        'deleted_at' => null,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $purgeable = trashedContentSetMedia('local', 30);

    expect($purgeable)->toContain($trashedOnlyMediaId)
        ->and($purgeable)->not->toContain($sharedMediaId);
});
