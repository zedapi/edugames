<?php

use App\Models\SavedItem;
use App\Models\SavedItemShareLink;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Materials\SavedMaterialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function exposedMaterial(User $user, array $overrides = []): SavedItem
{
    return SavedItem::query()->create(array_merge([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'item_type' => 'topic',
        'title' => 'Ochiq material',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'folder' => 'folderword',
        'tags' => ['tagword'],
        'payload' => ['version' => 1, 'data' => ['tasks' => array_fill(0, GameContentService::PUBLIC_MIN_ITEMS, ['text' => 'Bir misol'])]],
        'metadata' => [],
        'published_at' => now(),
    ], $overrides));
}

function exposedShareLink(SavedItem $item): SavedItemShareLink
{
    $token = Str::random(32);

    return SavedItemShareLink::query()->create([
        'saved_item_id' => $item->getKey(),
        'user_id' => $item->user_id,
        'token' => $token,
        'token_hash' => hash('sha256', $token),
    ]);
}

it('makes a material private when it is bulk unpublished or archived', function (string $action): void {
    $user = User::factory()->create();
    $item = exposedMaterial($user);
    $link = exposedShareLink($item);

    app(SavedMaterialService::class)->bulkAction($user, $action, ['uuids' => [$item->uuid]]);

    expect($item->fresh()->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE)
        ->and($link->fresh()->revoked_at)->not->toBeNull();
})->with(['unpublish', 'archive']);

it('keeps a material public when it is bulk published', function (): void {
    $user = User::factory()->create();
    $item = exposedMaterial($user);
    $link = exposedShareLink($item);

    app(SavedMaterialService::class)->bulkAction($user, 'publish', ['uuids' => [$item->uuid]]);

    expect($item->fresh()->visibility)->toBe(SavedItem::VISIBILITY_PUBLIC)
        ->and($link->fresh()->revoked_at)->toBeNull();
});

it('revokes share links on a bulk action that makes private or deletes', function (string $action): void {
    $user = User::factory()->create();
    $item = exposedMaterial($user);
    $link = exposedShareLink($item);
    $other = exposedShareLink(exposedMaterial($user));

    app(SavedMaterialService::class)->bulkAction($user, $action, ['uuids' => [$item->uuid]]);

    expect($link->fresh()->revoked_at)->not->toBeNull()
        ->and($other->fresh()->revoked_at)->toBeNull();
})->with(['make_private', 'delete']);

it('applies the same rules when a material is saved on its own', function (array $options): void {
    $user = User::factory()->create();
    $item = exposedMaterial($user);
    $link = exposedShareLink($item);

    app(SavedMaterialService::class)->save($user, 'topic', 'Ochiq material', $item->payload, $item, $options);

    expect($item->fresh()->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE)
        ->and($link->fresh()->revoked_at)->not->toBeNull();
})->with([
    'unpublish' => [['status' => 'draft']],
    'archive' => [['status' => 'archived']],
    'make private' => [['visibility' => 'private']],
]);

it('keeps a published material public and shared when it is saved again', function (): void {
    $user = User::factory()->create();
    $item = exposedMaterial($user);
    $link = exposedShareLink($item);

    app(SavedMaterialService::class)->save($user, 'topic', 'Ochiq material', $item->payload, $item);

    expect($item->fresh()->visibility)->toBe(SavedItem::VISIBILITY_PUBLIC)
        ->and($link->fresh()->revoked_at)->toBeNull();
});

it('leaves folder and tags out of the public search document only', function (): void {
    $user = User::factory()->create();
    $public = exposedMaterial($user);
    $private = exposedMaterial($user, ['visibility' => SavedItem::VISIBILITY_PRIVATE]);
    $keywords = fn (SavedItem $item): string => (string) SearchDocument::query()
        ->where('searchable_type', 'saved_item')
        ->where('searchable_id', $item->getKey())
        ->firstOrFail()
        ->keywords;

    expect($keywords($public))->not->toContain('folderword')->not->toContain('tagword')
        ->and($keywords($private))->toContain('folderword')->toContain('tagword');
});
