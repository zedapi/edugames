<?php

use App\Models\SavedItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function publicMaterialFor(User $owner): SavedItem
{
    return SavedItem::query()->create([
        'user_id' => $owner->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Public puzzle',
        'payload' => ['version' => 3, 'data' => ['grid' => ['width' => 1, 'height' => 1, 'cells' => [['A']], 'words' => []], 'metadata' => ['topic' => 'Cars']]],
        'metadata' => ['topic' => 'Cars'],
    ]);
}

it('counts a view of a public material without moving the date the sitemap publishes', function (): void {
    config(['app.public_url' => 'https://edugames.uz']);

    $material = publicMaterialFor(User::factory()->create());

    SavedItem::query()->whereKey($material->getKey())->toBase()->update(['updated_at' => '2026-11-10 08:00:00']);

    $this->get('/uz/materials/public/'.$material->uuid)->assertOk();

    $fresh = SavedItem::query()->findOrFail($material->getKey());

    expect($fresh->views_count)->toBe(1)
        ->and($fresh->last_opened_at)->not->toBeNull()
        ->and($fresh->updated_at->format('Y-m-d H:i:s'))->toBe('2026-11-10 08:00:00');

    $xml = $this->get('/sitemap.xml')->assertOk()->getContent();

    expect($xml)->toContain('<loc>https://edugames.uz/uz/materials/public</loc><lastmod>2026-11-10');
});
