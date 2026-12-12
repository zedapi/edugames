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
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->get('/uz/games/'.$set->uuid)
        ->assertForbidden()
        ->assertSee(__('games.unpublished.title', [], 'uz'))
        ->assertSee(__('games.unpublished.author_hint', [], 'uz'))
        ->assertDontSee(__('errors.forbidden', [], 'uz'))
        ->assertDontSee('QA-SHARE-SECRET-TITLE')
        ->assertDontSee($owner->name);
});

it('answers a play link for an unpublished set with the same page', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->get(route('games.tug-of-war.play', ['locale' => 'uz', 'contentSet' => $set]))
        ->assertForbidden()
        ->assertSee(__('games.unpublished.title', [], 'uz'));
});

it('points a signed-in visitor at the author rather than at the sign-in form', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->actingAs($stranger)
        ->get('/uz/games/'.$set->uuid)
        ->assertForbidden()
        ->assertSee(__('games.unpublished.ask_author', [], 'uz'))
        ->assertDontSee(__('games.unpublished.author_hint', [], 'uz'));
});

it('keeps the generic refusal when the set is not merely unpublished', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $set->forceFill(['status' => 'draft'])->save();

    $this->get('/uz/games/'.$set->uuid)
        ->assertForbidden()
        ->assertSee(__('errors.forbidden', [], 'uz'))
        ->assertDontSee(__('games.unpublished.title', [], 'uz'));
});

it('keeps the generic refusal when the shared set is not a game set at all', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $set->forceFill(['type' => 'materials'])->save();

    $this->get('/uz/games/'.$set->uuid)
        ->assertForbidden()
        ->assertSee(__('errors.forbidden', [], 'uz'))
        ->assertDontSee(__('games.unpublished.title', [], 'uz'));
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

it('warns the author on the set page and offers the existing publish route', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee(__('games.private_share.notice_text', [], 'uz'))
        ->assertSee(__('games.private_share.publish', [], 'uz'))
        ->assertSee(Js::from(shareVisibilityUrl($set))->toHtml(), false);

    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertDontSee(__('games.private_share.notice_text', [], 'uz'));
});

it('replaces the publish button with the minimum-question reason when the set is too small', function (): void {
    $owner = User::factory()->create();
    $set = shareFixtureSet($owner);

    $set->forceFill(['items_count' => GameContentService::PUBLIC_MIN_ITEMS - 1])->save();

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee(__('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS], 'uz'))
        ->assertDontSee(__('games.private_share.notice_text', [], 'uz'));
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
