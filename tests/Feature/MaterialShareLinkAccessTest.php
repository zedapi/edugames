<?php

use App\Models\SavedItem;
use App\Models\SavedItemShareLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function shareableMaterial(User $owner, string $visibility = SavedItem::VISIBILITY_PUBLIC): SavedItem
{
    return SavedItem::query()->create([
        'user_id' => $owner->id,
        'item_type' => 'crossword',
        'visibility' => $visibility,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Shared Puzzle',
        'payload' => ['version' => 3, 'data' => ['grid' => ['width' => 1, 'height' => 1, 'cells' => [['A']], 'words' => []], 'metadata' => ['topic' => 'Cars']]],
        'metadata' => ['topic' => 'Cars'],
    ]);
}

function makeShareLink(SavedItem $item, array $overrides = []): SavedItemShareLink
{
    $token = $overrides['token'] ?? 'sharetoken'.str_repeat('a', 20);

    return SavedItemShareLink::query()->create(array_merge([
        'saved_item_id' => $item->id,
        'user_id' => $item->user_id,
        'token' => $token,
        'token_hash' => hash('sha256', $token),
        'expires_at' => now()->addDays(10),
    ], $overrides));
}

function shareTokenUrl(string $token): string
{
    return route('materials.shared.token', ['locale' => 'uz', 'shareToken' => $token]);
}

it('serves a public material through a valid share token', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    $link = makeShareLink($item);

    $this->get(shareTokenUrl($link->token))
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee('Shared Puzzle', false);

    expect($link->fresh()->last_accessed_at)->not->toBeNull();
});

// The share page embeds the material as JSON for the client. `mapDetail` is the owner's
// dashboard shape: it carries their filing, their reading activity and the internal row
// id, none of which describes the material. A visitor gets the narrow projection.
it('withholds the owner private fields from a share-link visitor', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    $item->forceFill([
        'folder' => 'Sinf 5 / choraklik',
        'last_opened_at' => now()->subDay(),
        'tags' => ['maxfiy-teg'],
        'views_count' => 7,
    ])->save();
    $link = makeShareLink($item);

    $body = $this->get(shareTokenUrl($link->token))->assertOk()->getContent();

    expect($body)->not->toContain('Sinf 5 / choraklik')
        ->and($body)->not->toContain('maxfiy-teg')
        ->and($body)->not->toContain('last_opened_at')
        ->and($body)->not->toContain('is_trashed')
        ->and($body)->not->toContain('&quot;id&quot;:'.$item->getKey())
        ->and($body)->toContain($item->uuid);
});

it('returns 404 for an expired share token', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    $link = makeShareLink($item, ['expires_at' => now()->subMinute()]);

    $this->get(shareTokenUrl($link->token))->assertNotFound();
});

it('returns 404 for a revoked share token', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    $link = makeShareLink($item, ['revoked_at' => now()]);

    $this->get(shareTokenUrl($link->token))->assertNotFound();
});

it('returns 404 for an unknown share token', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    makeShareLink($item);

    $this->get(shareTokenUrl('unknowntoken'.str_repeat('z', 20)))->assertNotFound();
});

it('revokes share links and 404s once the owner deletes the material', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    $link = makeShareLink($item);

    $this->actingAs($owner)
        ->deleteJson('/api/v1/materials/saved-items/'.$item->uuid)
        ->assertOk();

    expect($link->fresh()->revoked_at)->not->toBeNull();

    $this->get(shareTokenUrl($link->token))->assertNotFound();
});

function legacySharedUrl(SavedItem $item): string
{
    return route('materials.shared', ['locale' => 'uz', 'savedItem' => $item->uuid]);
}

it('lets the owner open the legacy shared url of their own material without a signature', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);

    $this->actingAs($owner)
        ->get(legacySharedUrl($item))
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee('Shared Puzzle', false);
});

it('lets the owner open the legacy shared url of their own private material', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner, SavedItem::VISIBILITY_PRIVATE);

    $this->actingAs($owner)
        ->get(legacySharedUrl($item))
        ->assertOk()
        ->assertSee('Shared Puzzle', false);
});

it('refuses the legacy shared url for a guest without a signature', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);

    $this->get(legacySharedUrl($item))->assertForbidden();
});

it('refuses the legacy shared url for a signed-in stranger without a signature', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $item = shareableMaterial($owner);

    $this->actingAs($stranger)
        ->get(legacySharedUrl($item))
        ->assertForbidden();
});

it('keeps a private material hidden from a stranger holding a valid signed legacy url', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $item = shareableMaterial($owner, SavedItem::VISIBILITY_PRIVATE);

    $signedUrl = URL::temporarySignedRoute('materials.shared', now()->addDays(7), [
        'locale' => 'uz',
        'savedItem' => $item->uuid,
        'v' => 'legacy',
    ]);

    $this->actingAs($stranger)->get($signedUrl)->assertNotFound();
    $this->get($signedUrl)->assertNotFound();
});

it('still serves a public material to a stranger holding a valid signed legacy url', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $item = shareableMaterial($owner);

    $signedUrl = URL::temporarySignedRoute('materials.shared', now()->addDays(7), [
        'locale' => 'uz',
        'savedItem' => $item->uuid,
        'v' => 'legacy',
    ]);

    $this->actingAs($stranger)
        ->get($signedUrl)
        ->assertOk()
        ->assertSee('Shared Puzzle', false);
});

it('returns 404 for a share token whose material has been made private', function (): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    $link = makeShareLink($item);

    $item->forceFill(['visibility' => SavedItem::VISIBILITY_PRIVATE])->save();

    $this->get(shareTokenUrl($link->token))->assertNotFound();
});

// Regression: the share-link lifetime is admin-managed; a non-positive value
// must clamp to the default window, never mint a permanent bearer URL.
it('clamps a non-positive configured share window to the default lifetime', function (): void {
    config(['edugames.materials.share_links.default_days' => 0]);

    $owner = User::factory()->create();
    $item = shareableMaterial($owner);

    app(\App\Services\Materials\SavedMaterialService::class)->shareLink($owner, $item, 'uz');

    $link = SavedItemShareLink::query()->where('saved_item_id', $item->id)->latest('id')->firstOrFail();

    expect($link->expires_at)->not->toBeNull()
        ->and($link->expires_at->isFuture())->toBeTrue();
});

it('clamps the non-positive share window to the published thirty-day default', function (): void {
    config(['edugames.materials.share_links.default_days' => -5]);

    $owner = User::factory()->create();
    $item = shareableMaterial($owner);

    app(\App\Services\Materials\SavedMaterialService::class)->shareLink($owner, $item, 'uz');

    $link = SavedItemShareLink::query()->where('saved_item_id', $item->id)->latest('id')->firstOrFail();

    expect($link->expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()))->toBeTrue();
});

it('marks every share and public material page noindex in the head when indexing is on', function (): void {
    // The suite runs with indexing off, where every page is noindex already;
    // only with it on does the route list behind the meta tag become observable.
    config(['edugames.seo.index' => true]);

    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    $link = makeShareLink($item);
    $robotsMeta = '<meta name="robots" content="noindex, nofollow, noarchive">';

    $this->get(shareTokenUrl($link->token))
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee($robotsMeta, false);

    $this->get(route('materials.public.show', ['locale' => 'uz', 'savedItem' => $item->uuid]))
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee($robotsMeta, false);

    $this->actingAs($owner)
        ->get(legacySharedUrl($item))
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee($robotsMeta, false);
});

it('goes back to the public list from a public material and home from a private share', function (string $type): void {
    $owner = User::factory()->create();
    $item = shareableMaterial($owner);
    $item->forceFill(['item_type' => $type])->save();
    $back = function (string $url): string {
        $html = (string) $this->get($url)->assertOk()->getContent();
        preg_match_all('#<a href="([^"]+)"[^>]*aria-label="'.preg_quote(__('materials.back'), '#').'"#', $html, $matches);

        return implode(' ', $matches[1]);
    };

    expect($back('/uz/materials/public/'.$item->uuid))->toBe('/uz/materials/public')
        ->and($back(shareTokenUrl(makeShareLink($item)->token)))->toBe('/uz')
        ->and($back(URL::temporarySignedRoute('materials.shared', now()->addDay(), ['locale' => 'uz', 'savedItem' => $item])))->toBe('/uz');

    $this->actingAs($owner);

    expect($back(route('materials.'.$type.'.show', ['locale' => 'uz', 'savedItem' => $item])))->toBe('/uz/materials/saved');
})->with(['crossword', 'math-crossword', 'worksheet', 'topic']);
