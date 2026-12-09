<?php

use App\Models\SavedItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function makePublicMaterial(User $owner, string $visibility, string $title = 'Cars'): SavedItem
{
    return SavedItem::query()->create([
        'user_id' => $owner->id,
        'item_type' => 'crossword',
        'visibility' => $visibility,
        'status' => 'published',
        'title' => $title,
        'payload' => ['version' => 3, 'data' => ['grid' => ['width' => 1, 'height' => 1, 'cells' => [['A']], 'words' => []], 'metadata' => ['topic' => 'Cars']]],
        'metadata' => ['topic' => 'Cars'],
    ]);
}

it('lists public materials to everyone including guests and hides private ones', function (): void {
    $owner = User::factory()->create();
    makePublicMaterial($owner, 'public', 'Public Puzzle');
    makePublicMaterial($owner, 'private', 'Private Puzzle');

    // Guest (unauthenticated) can browse the public feed.
    $this->get('/uz/materials/public')
        ->assertOk()
        ->assertSee('Public Puzzle')
        ->assertDontSee('Private Puzzle');
});

it('shows a verified badge beside a public material author', function (): void {
    $owner = User::factory()->create(['is_verified' => true, 'name' => 'Qobilbek | CEO']);
    makePublicMaterial($owner, 'public', 'Verified material');

    $this->get('/uz/materials/public')
        ->assertOk()
        ->assertSee('Verified material')
        ->assertSee(asset('images/icons/verified.svg'), false);
});

it('paginates the public material feed instead of silently truncating it', function (): void {
    $owner = User::factory()->create();
    $pageSize = \App\Services\Materials\SavedMaterialService::PAGE_SIZE;

    // The feed is ordered newest-first, so an explicitly older timestamp pins
    // this one to the last page (same-second rows would tie non-deterministically).
    makePublicMaterial($owner, 'public', 'Oldest Puzzle')
        ->forceFill(['created_at' => now()->subYear()])
        ->save();

    for ($i = 1; $i <= $pageSize; $i++) {
        makePublicMaterial($owner, 'public', 'Filler Puzzle '.$i);
    }

    // Page 1 is capped at the page size and hides the oldest item...
    $this->get('/uz/materials/public')
        ->assertOk()
        ->assertDontSee('Oldest Puzzle');

    // ...but it stays reachable on page 2, which the old hard limit prevented.
    $this->get('/uz/materials/public?page=2')
        ->assertOk()
        ->assertSee('Oldest Puzzle');
});

it('lets anyone open a public material read-only but 404s on private for non-owners', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $public = makePublicMaterial($owner, 'public', 'Public Puzzle');
    $private = makePublicMaterial($owner, 'private', 'Private Puzzle');

    // Guest opens the public material read-only (with hardened headers).
    $this->get('/uz/materials/public/'.$public->uuid)
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

    // Another logged-in user can also open it.
    $this->actingAs($other)->get('/uz/materials/public/'.$public->uuid)->assertOk();

    // Private material is not reachable by guests or by other users.
    $this->get('/uz/materials/public/'.$private->uuid)->assertNotFound();
    $this->actingAs($other)->get('/uz/materials/public/'.$private->uuid)->assertNotFound();

    // The owner may still open their own private material through the public route.
    $this->actingAs($owner)->get('/uz/materials/public/'.$private->uuid)->assertOk();
});

it('keeps editing and deleting owner-only even when a material is public', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $public = makePublicMaterial($owner, 'public', 'Public Puzzle');

    // The owner editor route stays owner-only (404 for others) despite being public.
    $this->actingAs($other)->get('/uz/materials/crossword/'.$public->uuid)->assertNotFound();

    // Another user cannot delete someone else's material.
    $this->actingAs($other)
        ->deleteJson(route('api.materials.saved.destroy', ['savedItem' => $public->uuid]))
        ->assertNotFound();

    expect(SavedItem::query()->whereKey($public->getKey())->exists())->toBeTrue();
});

it('excludes trashed public materials from the public feed', function (): void {
    $owner = User::factory()->create();
    $item = makePublicMaterial($owner, 'public', 'Trashed Puzzle');
    $item->delete();

    $this->get('/uz/materials/public')
        ->assertOk()
        ->assertDontSee('Trashed Puzzle');
});

it('serves the public materials tab as a fragment for client-side switching', function (): void {
    $owner = User::factory()->create();
    makePublicMaterial($owner, 'public', 'Fragment Puzzle');

    $this->get('/uz/materials/public?panel=1')
        ->assertOk()
        ->assertSee('data-materials-panel="public"', false)
        ->assertSee('Fragment Puzzle')
        ->assertDontSee('<!doctype html>', false);
});
