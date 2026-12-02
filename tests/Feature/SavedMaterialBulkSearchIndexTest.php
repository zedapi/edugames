<?php

use App\Models\SavedItem;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Materials\SavedMaterialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function publicSavedMaterial(User $user): SavedItem
{
    return SavedItem::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'item_type' => 'topic',
        'title' => 'Ochiq material',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'payload' => ['data' => ['tasks' => [['text' => 'Bir misol']]]],
        'metadata' => [],
        'published_at' => now(),
    ]);
}

it('drops the public search document when a bulk action makes materials private', function (): void {
    $user = User::factory()->create();
    $item = publicSavedMaterial($user);

    $indexed = SearchDocument::query()
        ->where('searchable_type', 'saved_item')
        ->where('searchable_id', $item->getKey())
        ->first();

    expect($indexed)->not->toBeNull()
        ->and($indexed->visibility)->toBe('public');

    app(SavedMaterialService::class)->bulkAction($user, 'make_private', ['uuids' => [(string) $item->uuid]]);

    $refreshed = SearchDocument::query()
        ->where('searchable_type', 'saved_item')
        ->where('searchable_id', $item->getKey())
        ->first();

    expect($item->fresh()->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE)
        ->and($refreshed?->visibility)->not->toBe('public');
});
