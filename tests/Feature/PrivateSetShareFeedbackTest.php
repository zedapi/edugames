<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function shareFixtureSet(User $owner): ContentSet
{
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'title' => 'QA-SHARE-SECRET-TITLE',
    ]);

    auth()->logout();

    return $set;
}

function shareVisibilityUrl(ContentSet $set): string
{
    return route('games.visibility.update', ['locale' => 'uz', 'contentSet' => $set]);
}

it('names the missing publication instead of refusing a shared link generically', function (): void {
    config(['edugames.seo.index' => true]);
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->get('/uz/games/'.$set->uuid)
        ->assertNotFound()
        ->assertViewIs('pages.games.unpublished-set')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false)
        ->assertSee(__('games.unpublished.title', [], 'uz'))
        ->assertSee(__('games.unpublished.author_hint', [], 'uz'))
        ->assertDontSee(__('errors.not_found', [], 'uz'))
        ->assertDontSee('QA-SHARE-SECRET-TITLE')
        ->assertDontSee($owner->name);
});

it('answers a play link for an unpublished set with the same page', function (): void {
    config(['edugames.seo.index' => true]);
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->get(route('games.tug-of-war.play', ['locale' => 'uz', 'contentSet' => $set]))
        ->assertNotFound()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false)
        ->assertSee(__('games.unpublished.title', [], 'uz'));

    $this->getJson(route('games.tug-of-war.play', ['locale' => 'uz', 'contentSet' => $set]))->assertForbidden();
});

it('points a signed-in visitor at the author rather than at the sign-in form', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->actingAs($stranger)
        ->get('/uz/games/'.$set->uuid)
        ->assertNotFound()
        ->assertSee(__('games.unpublished.ask_author', [], 'uz'))
        ->assertDontSee(__('games.unpublished.author_hint', [], 'uz'));
});

it('answers the ordinary not-found page when the set is not merely unpublished', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $set->forceFill(['status' => 'draft'])->save();

    $this->get('/uz/games/'.$set->uuid)
        ->assertNotFound()
        ->assertSee(__('errors.not_found', [], 'uz'))
        ->assertDontSee(__('games.unpublished.title', [], 'uz'))
        ->assertDontSee('QA-SHARE-SECRET-TITLE')
        ->assertDontSee($owner->name);
});

it('answers the ordinary not-found page when the shared set is not a game set at all', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $set->forceFill(['type' => 'materials'])->save();

    $this->get('/uz/games/'.$set->uuid)
        ->assertNotFound()
        ->assertSee(__('errors.not_found', [], 'uz'))
        ->assertDontSee(__('games.unpublished.title', [], 'uz'))
        ->assertDontSee('QA-SHARE-SECRET-TITLE')
        ->assertDontSee($owner->name);
});

it('stops naming the publication gap once the set is soft-deleted', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);
    $games = app(GameContentService::class);

    expect($games->awaitingPublication($set))->toBeTrue();

    $set->delete();

    expect($games->awaitingPublication($set))->toBeFalse();

    $this->get('/uz/games/'.$set->uuid)->assertNotFound();
});

it('keeps a json refusal for an unpublished set instead of the html page', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->getJson('/uz/games/'.$set->uuid)
        ->assertForbidden()
        ->assertHeader('content-type', 'application/json')
        ->assertDontSee(__('games.unpublished.title', [], 'uz'));
});

// O-372: the set page offers a labelled Publish button beside Edit, and the old
// warning strip is gone from all five views. The button stays visible below the
// minimum and is disabled there, with the remaining count as the quiet reason.
it('offers the author a publish button on the set page and keeps the old notice out', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $set->forceFill(['items_count' => GameContentService::PUBLIC_MIN_ITEMS])->save();

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee(__('games.private_share.publish', [], 'uz'))
        ->assertSee(Js::from(shareVisibilityUrl($set))->toHtml(), false)
        ->assertSee('canPublish: true', false)
        ->assertDontSee(__('games.private_share.notice_text', [], 'uz'))
        ->assertDontSee(__('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS], 'uz'));

    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee("visibility: 'public'", false);
});

it('states the remaining count instead of the publish sentence when the set is too small', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $set->forceFill(['items_count' => GameContentService::PUBLIC_MIN_ITEMS - 1])->save();

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee(__('games.private_share.publish', [], 'uz'))
        ->assertSee('canPublish: false', false)
        ->assertSee(trans_choice('games.publish_remaining', 1, ['count' => 1], 'uz'))
        ->assertDontSee(__('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS], 'uz'))
        ->assertDontSee(__('games.private_share.notice_text', [], 'uz'));
});

it('shows no publish control to a visitor who does not own the set', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = shareFixtureSet($owner);

    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'items_count' => GameContentService::PUBLIC_MIN_ITEMS,
    ])->save();

    $this->actingAs($stranger)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertDontSee(__('games.private_share.publish', [], 'uz'));

    $this->actingAs($stranger)
        ->patchJson(shareVisibilityUrl($set), ['visibility' => GameContentService::VISIBILITY_PRIVATE])
        ->assertForbidden();
});

it('leaves the end-of-game panel without a publish sentence for the author of an unpublished set', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);
    $playUrl = route('games.tug-of-war.play', ['locale' => 'uz', 'contentSet' => $set]);

    $this->actingAs($owner)
        ->get($playUrl)
        ->assertOk()
        ->assertSee('id="playAgainBtn"', false)
        ->assertDontSee('id="privateShareNotice"', false)
        ->assertDontSee('id="privateSharePublishBtn"', false)
        ->assertDontSee(__('games.private_share.notice_text', [], 'uz'))
        ->assertDontSee(__('games.private_share.publish', [], 'uz'))
        ->assertDontSee(__('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS], 'uz'))
        ->assertDontSee(shareVisibilityUrl($set));

    $set->forceFill(['items_count' => GameContentService::PUBLIC_MIN_ITEMS - 1])->save();

    $this->actingAs($owner)
        ->get($playUrl)
        ->assertOk()
        ->assertDontSee('id="privateShareNotice"', false)
        ->assertDontSee(__('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS], 'uz'));
});

it('warns before handing over a link from the my-games list', function (): void {
    $owner = User::factory()->create();
    shareFixtureSet($owner);

    $this->actingAs($owner)
        ->get('/uz/my-games')
        ->assertOk()
        ->assertSee('open-private-share', false)
        ->assertSee(__('games.private_share.title', [], 'uz'))
        ->assertSee(__('games.private_share.publish_and_copy', [], 'uz'))
        ->assertSee(__('games.private_share.copy_anyway', [], 'uz'));
});

it('publishes through the existing visibility route and only for the author', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->actingAs($stranger)
        ->patchJson(shareVisibilityUrl($set), ['visibility' => GameContentService::VISIBILITY_PUBLIC])
        ->assertForbidden();

    expect($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);

    $this->actingAs($owner)
        ->patchJson(shareVisibilityUrl($set), ['visibility' => GameContentService::VISIBILITY_PUBLIC])
        ->assertOk()
        ->assertJsonPath('data.visibility', GameContentService::VISIBILITY_PUBLIC);

    auth()->logout();

    $this->get('/uz/games/'.$set->uuid)->assertOk();
});

// WP-7.4: the rows are a list with A/B/C/D markers, a boolean row renders its
// pair, and the old table chrome is gone.
it('renders the question list with markers and a true-false pair', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $html = (string) $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertDontSee('<table', false)
        ->assertDontSee('overflow-x-auto rounded-2xl border border-gray-200', false)
        ->getContent();

    expect($html)->toContain('<ul class="mt-4 space-y-3"')
        ->and($html)->toContain('>A<')
        ->and($html)->toContain('>B<')
        ->and($html)->not->toContain('type="radio"');
});

// WP-6 / O-368: Play opens a chooser of the games the set can be played in. The
// cards are server-rendered anchors on all five show views, and a set playable
// in one game only never gets the dialog.
it('renders the play chooser anchors on the set page when more than one game is offered', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $html = (string) $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertDontSee(__('games.switch.partial_items', ['playable' => 1, 'total' => 2], 'uz'))
        ->getContent();

    expect($html)->toContain('id="playChooserTitle"')
        ->and($html)->toContain('data-play-chooser-card')
        ->and($html)->toContain('playChooserOpen = true')
        ->and(substr_count($html, 'data-play-chooser-card'))->toBeGreaterThan(1)
        ->and($html)->toContain('aria-current="true"');
});
