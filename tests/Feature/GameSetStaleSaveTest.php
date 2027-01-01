<?php

use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->owner = User::factory()->create();
});

it('writes every chosen value over a save that came after the set was loaded', function (string $gameKey): void {
    $loaded = GameSetFactory::create($this->owner, $gameKey);
    $chosen = $loaded->only(['title', 'description', 'language', 'visibility', 'grade_id']);
    $loaded->fresh()->forceFill([
        'title' => 'Boshqa oynada yozilgan nom',
        'description' => 'Boshqa oynada yozilgan, yetarlicha uzun tavsif.',
        'language' => 'ru',
        'visibility' => 'public',
        'grade_id' => null,
    ])->save();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload($gameKey));

    expect($loaded->fresh()->only(array_keys($chosen)))->toBe($chosen);
})->with([GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_MATCH_PAIRS, GameContentService::GAME_GROUPING]);

it('keeps the background another save chose when this one names none', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    $set->forceFill(['config' => [...(array) $set->config, 'ground' => 'ocean']])->save();
    $loaded = $set->fresh();
    $set->forceFill(['config' => [...(array) $set->config, 'ground' => 'forest']])->save();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_GROUPING));

    expect(data_get($set->fresh()->config, 'ground'))->toBe('forest');
});

it('writes the chosen background over another save that came after the set was loaded', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    app(GameContentService::class)->update($this->owner, $set, GameSetFactory::payload(GameContentService::GAME_GROUPING, ['ground' => 'ocean']));
    $loaded = $set->fresh();
    $set->fresh()->forceFill(['config' => [...(array) $loaded->config, 'ground' => 'forest']])->save();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_GROUPING, ['ground' => 'ocean']));

    expect(data_get($set->fresh()->config, 'ground'))->toBe('ocean');
});

it('never brings back a cover another save removed after the set was loaded', function (): void {
    Storage::fake('local');
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $cover = MediaAsset::query()->create([
        'user_id' => $this->owner->getKey(),
        'disk' => 'local',
        'path' => 'covers/old.webp',
        'original_name' => 'old.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'content-set-cover',
    ]);
    $set->forceFill(['cover_media_id' => $cover->getKey()])->save();
    $loaded = $set->fresh('coverMedia');
    $set->fresh()->forceFill(['cover_media_id' => null])->save();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR));

    expect($set->fresh()->cover_media_id)->toBeNull();
});

it('refreshes the public lists when it hides a set another save made public', function (): void {
    $loaded = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $loaded->fresh()->forceFill(['visibility' => 'public'])->save();
    $generation = app(GameHubCacheService::class)->publicGeneration();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR));

    expect($loaded->fresh()->visibility)->toBe('private')
        ->and(app(GameHubCacheService::class)->publicGeneration())->not->toBe($generation);
});

it('answers not found when the set is gone before its row is locked', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    $bound = false;
    $removed = false;
    ContentSet::retrieved(function (ContentSet $read) use ($set, &$bound): void {
        $bound = $bound || $read->is($set);
    });
    Event::listen(TransactionBeginning::class, function () use ($set, &$bound, &$removed): void {
        if ($bound && ! $removed) {
            $removed = true;
            DB::table('content_sets')->where('id', $set->getKey())->delete();
        }
    });

    $this->actingAs($this->owner)
        ->put('/uz/games/'.$set->uuid, GameSetFactory::payload(GameContentService::GAME_GROUPING))
        ->assertNotFound();

    expect($removed)->toBeTrue();
});

it('saves a set that was deleted after it was loaded and leaves it deleted', function (): void {
    $loaded = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    $loaded->fresh()->delete();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_GROUPING, ['title' => 'Yangi nom']));

    $stored = ContentSet::withTrashed()->findOrFail($loaded->getKey());

    expect($stored->title)->toBe('Yangi nom')
        ->and($stored->trashed())->toBeTrue();
});
