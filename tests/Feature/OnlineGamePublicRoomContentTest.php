<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The PHP side of a public room: which sets the realtime server may read for
 * one, and which cached variants survive a visibility flip.
 *
 * Not covered here and nowhere else committed: the realtime server's own write
 * of `online_game_rooms.visibility`. `upsertRoomSnapshot()`
 * (realtime/online-game-server.cjs:728) is raw `ON DUPLICATE KEY UPDATE`, so it
 * cannot run under sqlite/:memory:, and `realtime/tests/` are DB-free; a case
 * needs `buildRoomSnapshot()` moved to `realtime/lib/` first. Until then the
 * boot readiness probe is the only thing enforcing that column.
 */
uses(RefreshDatabase::class);

const PUBLIC_ROOM_INTERNAL_SECRET = 'internal-secret-public-room-77';

beforeEach(function (): void {
    Cache::flush();
    config()->set('edugames.game_online.internal_secret', PUBLIC_ROOM_INTERNAL_SECRET);
    config()->set('edugames.game_online.token_secret', 'token-secret-public-room');
    config()->set('edugames.game_online.internal_allowlist', '');
});

/**
 * A published tug-of-war set with two answerable questions — the minimum both
 * catalogForUser() and questionBundleForUser() require before either exposes
 * it, so a refusal can only come from the visibility branch and not from the
 * "fewer than 2 questions" or "game not supported" branch next to it.
 *
 * `updated_at` is pinned to a caller-chosen second because catalogForUser()
 * sorts on it; sets sharing a timestamp would hide the ordering seam.
 */
function publicRoomContentSet(
    User $owner,
    string $visibility,
    string $title,
    string $updatedAt = '2026-09-16 10:00:00',
    int $questionCount = 2,
): ContentSet {
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => [
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'supported_games' => [GameContentService::GAME_TUG_OF_WAR],
        ],
    ]);

    foreach (range(1, $questionCount) as $index) {
        $item = ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'type' => GameContentService::ITEM_TEST,
            'prompt' => $title.' savol '.$index,
            'language' => 'uz',
            'sort_order' => $index - 1,
        ]);

        foreach ([$title.' javob A '.$index, $title.' javob B '.$index] as $optionIndex => $text) {
            ContentItemOption::query()->create([
                'item_id' => $item->getKey(),
                'text' => $text,
                'is_correct' => $optionIndex === 1,
                'sort_order' => $optionIndex,
            ]);
        }
    }

    // Eloquent keeps an explicitly dirty updated_at, so the fixture second survives the save.
    $set->forceFill(['items_count' => $questionCount, 'updated_at' => Carbon::parse($updatedAt)])->save();

    return $set->fresh();
}

function publicRoomHeaders(): array
{
    return ['X-Game-Online-Secret' => PUBLIC_ROOM_INTERNAL_SECRET];
}

function publicRoomBundleUrl(ContentSet $set, User $user, ?int $publicRoom = null): string
{
    return '/api/game-online/content-sets/'.$set->getKey()
        .'?user_id='.$user->getKey()
        .($publicRoom === null ? '' : '&public_room='.$publicRoom);
}

function publicRoomCatalogUrl(User $user, ?int $publicRoom = null): string
{
    return '/api/game-online/catalog?user_id='.$user->getKey()
        .($publicRoom === null ? '' : '&public_room='.$publicRoom);
}

/**
 * The payload the owner's save path sends when it only flips visibility: the
 * existing questions, by id, so update() keeps them instead of rebuilding them.
 */
function publicRoomUpdatePayload(ContentSet $set, string $visibility): array
{
    $questions = $set->items()
        ->with('options')
        ->orderBy('sort_order')
        ->get()
        ->map(function (ContentItem $item): array {
            $options = $item->options->sortBy('sort_order')->values();

            return [
                'id' => $item->getKey(),
                'type' => 'test',
                'prompt' => (string) $item->prompt,
                'correct_option' => (int) $options->search(
                    fn (ContentItemOption $option): bool => (bool) $option->is_correct,
                ),
                'options' => $options
                    ->map(fn (ContentItemOption $option): array => ['text' => (string) $option->text])
                    ->all(),
            ];
        })
        ->all();

    return [
        'title' => (string) $set->title,
        'language' => (string) $set->language,
        'visibility' => $visibility,
        'game_key' => GameContentService::GAME_TUG_OF_WAR,
        'questions' => $questions,
    ];
}

/**
 * The three live writers of `content_sets.visibility`. The four legacy SQL
 * importers write it too, but they are a pre-cutover offline runbook, not a
 * path a running room can observe.
 */
const PUBLIC_ROOM_WRITER_SERVICE = 'GameContentService::update()';
const PUBLIC_ROOM_WRITER_CONTROLLER = 'GamePlayController::updateVisibility()';
const PUBLIC_ROOM_WRITER_COMMAND = 'games:apply-visibility-rule --apply';

/**
 * Flips one set's visibility through the named writer. The command only ever
 * demotes, so it appears in the public -> private direction alone.
 */
function publicRoomFlipVisibility(
    object $test,
    string $writer,
    User $owner,
    ContentSet $set,
    string $visibility,
): void {
    match ($writer) {
        PUBLIC_ROOM_WRITER_SERVICE => app(GameContentService::class)->update(
            $owner,
            $set->fresh(),
            publicRoomUpdatePayload($set->fresh(), $visibility),
            revision: null,
        ),
        PUBLIC_ROOM_WRITER_CONTROLLER => $test->actingAs($owner)
            ->patchJson('/uz/games/'.$set->uuid.'/visibility', ['visibility' => $visibility])
            ->assertOk()
            ->assertJsonPath('data.visibility', $visibility),
        PUBLIC_ROOM_WRITER_COMMAND => $test->artisan(PUBLIC_ROOM_WRITER_COMMAND)->assertExitCode(0),
    };

    // A writer that did not actually persist the flip would make every
    // assertion below pass for the wrong reason.
    expect($set->fresh()->visibility)->toBe($visibility);
}

/**
 * @return list<bool> the four variants a live room could be holding, read in a
 *                    fixed order: bundle/catalog for the private then the
 *                    public room.
 */
function publicRoomCachedVariants(ContentSet $set, User $owner): array
{
    $variants = [];

    foreach ([false, true] as $publicRoom) {
        $variants[] = Cache::has(OnlineGameService::questionBundleCacheKey((int) $set->getKey(), (int) $owner->getKey(), $publicRoom));
        $variants[] = Cache::has(OnlineGameService::catalogCacheKey((int) $owner->getKey(), $publicRoom));
    }

    return $variants;
}

function publicRoomWarmEveryVariant(object $test, ContentSet $set, User $owner): void
{
    foreach ([0, 1] as $publicRoom) {
        $test->withHeaders(publicRoomHeaders())->getJson(publicRoomBundleUrl($set, $owner, $publicRoom));
        $test->withHeaders(publicRoomHeaders())->getJson(publicRoomCatalogUrl($owner, $publicRoom))->assertOk();
    }

    expect(publicRoomCachedVariants($set, $owner))->toBe([true, true, true, true]);
}

it('refuses a private owned set when the room is public', function (): void {
    $owner = User::factory()->create();
    $set = publicRoomContentSet($owner, GameContentService::VISIBILITY_PRIVATE, 'Maxfiy toplam');

    $expectedError = __('online-game.internal.set_not_public');
    // A missing translation key would make the assertion below vacuous.
    expect($expectedError)->not->toBe('online-game.internal.set_not_public');

    $response = $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner, 1))
        ->assertStatus(422)
        ->assertJsonPath('ok', false)
        // The refusal names the visibility branch, not the ownership/status one.
        ->assertJsonPath('error', $expectedError);

    // The boundary is the content itself: no question text may reach a stranger's room.
    expect($response->json('questions'))->toBeNull();
    expect($response->json('subject'))->toBeNull();
    $response->assertDontSee('Maxfiy toplam savol 1', false);
    $response->assertDontSee('Maxfiy toplam javob B 1', false);
});

it('serves a public owned set to a public room', function (): void {
    $owner = User::factory()->create();
    $set = publicRoomContentSet($owner, GameContentService::VISIBILITY_PUBLIC, 'Ochiq toplam');

    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner, 1))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('subject.id', (int) $set->getKey())
        ->assertJsonCount(2, 'questions');
});

it('serves a private owned set to a private room unchanged', function (): void {
    $owner = User::factory()->create();
    $set = publicRoomContentSet($owner, GameContentService::VISIBILITY_PRIVATE, 'Maxfiy toplam');

    // public_room=0 is the explicit private room.
    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner, 0))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('subject.id', (int) $set->getKey())
        ->assertJsonCount(2, 'questions');

    // An absent flag is the same private room: the gate must not default to closed
    // for the caller that predates it.
    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(2, 'questions');
});

// Red proof: letting a public room resolve any public set — `orWhere('visibility', 'public')` beside
// the owner scope in questionBundleForUser() — fails this case alone, 200 where 422 is asserted, the
// owner's questions served into a stranger's room; the other 13 cases stay green.
it('refuses another users public set in both room kinds', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = publicRoomContentSet($owner, GameContentService::VISIBILITY_PUBLIC, 'Boshqaning toplami');

    foreach ([null, 0, 1] as $publicRoom) {
        $response = $this->withHeaders(publicRoomHeaders())
            ->getJson(publicRoomBundleUrl($set, $stranger, $publicRoom))
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        // Unchanged behaviour: the ownership branch refuses, not the new visibility one,
        // so making a set public never hands it to a room another account opened.
        expect($response->json('error'))->not->toBe(__('online-game.internal.set_not_public'));
        expect($response->json('questions'))->toBeNull();
        $response->assertDontSee('Boshqaning toplami savol 1', false);
    }
});

it('omits a private set from the catalog under the public flag and keeps it without one', function (): void {
    $owner = User::factory()->create();
    $private = publicRoomContentSet($owner, GameContentService::VISIBILITY_PRIVATE, 'Maxfiy toplam', '2026-09-16 10:05:00');
    $public = publicRoomContentSet($owner, GameContentService::VISIBILITY_PUBLIC, 'Ochiq toplam', '2026-09-16 10:00:00');

    $publicRoomCatalog = $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 1))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(1, 'subjects')
        ->assertJsonPath('subjects.0.id', (int) $public->getKey());

    $publicRoomCatalog->assertDontSee('Maxfiy toplam', false);

    // Without the flag the create modal still offers both, newest updated_at first.
    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 0))
        ->assertOk()
        ->assertJsonCount(2, 'subjects')
        ->assertJsonPath('subjects.0.id', (int) $private->getKey())
        ->assertJsonPath('subjects.1.id', (int) $public->getKey());
});

it('does not serve a private bundle warmed by a private room to a public one', function (): void {
    $owner = User::factory()->create();
    $set = publicRoomContentSet($owner, GameContentService::VISIBILITY_PRIVATE, 'Maxfiy toplam');

    // The private-room lookup runs first and warms its own cache entry.
    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner, 0))
        ->assertOk()
        ->assertJsonPath('ok', true);

    // The public-room lookup must miss that entry and re-evaluate the gate.
    $response = $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner, 1))
        ->assertStatus(422)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('error', __('online-game.internal.set_not_public'));

    $response->assertDontSee('Maxfiy toplam savol 1', false);

    // Two entries, two verdicts: the flag partitions the cache instead of sharing one.
    expect(Cache::get(OnlineGameService::questionBundleCacheKey((int) $set->getKey(), (int) $owner->getKey(), false))['ok'])->toBeTrue();
    expect(Cache::get(OnlineGameService::questionBundleCacheKey((int) $set->getKey(), (int) $owner->getKey(), true))['ok'])->toBeFalse();
});

it('does not serve a private catalog warmed by a private room to a public one', function (): void {
    $owner = User::factory()->create();
    $private = publicRoomContentSet($owner, GameContentService::VISIBILITY_PRIVATE, 'Maxfiy toplam');

    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 0))
        ->assertOk()
        ->assertJsonCount(1, 'subjects')
        ->assertJsonPath('subjects.0.id', (int) $private->getKey());

    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 1))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('subjects', []);

    // Two entries, two answers: the flag partitions the cache instead of sharing one.
    expect(Cache::get(OnlineGameService::catalogCacheKey((int) $owner->getKey(), false)))->toHaveCount(1);
    expect(Cache::get(OnlineGameService::catalogCacheKey((int) $owner->getKey(), true)))->toBe([]);
});

/**
 * `content_sets.visibility` has three live writers and the online-game caches
 * hold the flipped set for two minutes, so closing the seam on one writer
 * closes nothing: the case iterates them (retro-13).
 */
it('closes the public room the moment a public set is flipped to private', function (string $writer): void {
    $owner = User::factory()->create();
    $set = publicRoomContentSet($owner, GameContentService::VISIBILITY_PUBLIC, 'Ochiq toplam');

    publicRoomWarmEveryVariant($this, $set, $owner);

    publicRoomFlipVisibility($this, $writer, $owner, $set, GameContentService::VISIBILITY_PRIVATE);

    // Read the post-flip cache state now, before the lookups below re-warm it;
    // the assertions on it run at the end so the user-visible refusal fails first.
    $survivors = publicRoomCachedVariants($set, $owner);

    $refused = $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner, 1))
        ->assertStatus(422)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('error', __('online-game.internal.set_not_public'));

    // The boundary: a stranger already in the room must not receive the question
    // and option text of a set the owner has just made private.
    $refused->assertDontSee('Ochiq toplam savol 1', false);
    $refused->assertDontSee('Ochiq toplam javob B 1', false);

    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 1))
        ->assertOk()
        ->assertJsonPath('subjects', []);

    // The owner's own private room still plays the set.
    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner, 0))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(2, 'questions');

    // Every variant was forgotten, so none could have survived the 2-minute TTL.
    expect($survivors)->toBe([false, false, false, false]);
})->with([
    PUBLIC_ROOM_WRITER_SERVICE,
    PUBLIC_ROOM_WRITER_CONTROLLER,
    PUBLIC_ROOM_WRITER_COMMAND,
]);

/**
 * The same seam in reverse: a cached `ok:false` refusal outlives the publish and
 * locks the owner out of the room they just opened. Only the two writers that
 * can publish appear here — the command never promotes a private set.
 */
it('reopens the public room the moment a private set is published', function (string $writer): void {
    $owner = User::factory()->create();
    $set = publicRoomContentSet(
        $owner,
        GameContentService::VISIBILITY_PRIVATE,
        'Maxfiy toplam',
        '2026-09-16 10:00:00',
        GameContentService::PUBLIC_MIN_ITEMS,
    );

    publicRoomWarmEveryVariant($this, $set, $owner);

    // What the public room cached while the set was still private.
    expect(Cache::get(OnlineGameService::questionBundleCacheKey((int) $set->getKey(), (int) $owner->getKey(), true))['ok'])->toBeFalse();
    expect(Cache::get(OnlineGameService::catalogCacheKey((int) $owner->getKey(), true)))->toBe([]);

    publicRoomFlipVisibility($this, $writer, $owner, $set, GameContentService::VISIBILITY_PUBLIC);

    $survivors = publicRoomCachedVariants($set, $owner);

    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($set, $owner, 1))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('subject.id', (int) $set->getKey())
        ->assertJsonCount(GameContentService::PUBLIC_MIN_ITEMS, 'questions');

    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 1))
        ->assertOk()
        ->assertJsonCount(1, 'subjects')
        ->assertJsonPath('subjects.0.id', (int) $set->getKey());

    expect($survivors)->toBe([false, false, false, false]);
})->with([
    PUBLIC_ROOM_WRITER_SERVICE,
    PUBLIC_ROOM_WRITER_CONTROLLER,
]);

/**
 * The question bundle is keyed by set id, the catalog by owner id, so an
 * owner-wide flush clears the catalog and leaves the demoted set's question text
 * serving a public room for the TTL. The command flushes per set for that reason.
 */
it('forgets the demoted sets own bundle, not only the owners catalog', function (): void {
    $owner = User::factory()->create();
    $demoted = publicRoomContentSet($owner, GameContentService::VISIBILITY_PUBLIC, 'Kichik toplam', '2026-09-16 10:00:00');
    $kept = publicRoomContentSet(
        $owner,
        GameContentService::VISIBILITY_PUBLIC,
        'Katta toplam',
        '2026-09-16 10:05:00',
        GameContentService::PUBLIC_MIN_ITEMS,
    );

    foreach ([$demoted, $kept] as $set) {
        $this->withHeaders(publicRoomHeaders())->getJson(publicRoomBundleUrl($set, $owner, 1))->assertOk();
    }
    $this->withHeaders(publicRoomHeaders())->getJson(publicRoomCatalogUrl($owner, 1))->assertOk();

    $this->artisan(PUBLIC_ROOM_WRITER_COMMAND)->assertExitCode(0);

    expect($demoted->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
    expect($kept->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC);

    $demotedBundleSurvived = Cache::has(OnlineGameService::questionBundleCacheKey((int) $demoted->getKey(), (int) $owner->getKey(), true));
    $catalogSurvived = Cache::has(OnlineGameService::catalogCacheKey((int) $owner->getKey(), true));

    $refused = $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($demoted, $owner, 1))
        ->assertStatus(422)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('error', __('online-game.internal.set_not_public'));

    $refused->assertDontSee('Kichik toplam savol 1', false);

    // The set that stayed public keeps backing its room.
    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomBundleUrl($kept, $owner, 1))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(GameContentService::PUBLIC_MIN_ITEMS, 'questions');

    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 1))
        ->assertOk()
        ->assertJsonCount(1, 'subjects')
        ->assertJsonPath('subjects.0.id', (int) $kept->getKey());

    expect($demotedBundleSurvived)->toBeFalse();
    expect($catalogSurvived)->toBeFalse();
});

/**
 * The host's create modal marks an ineligible set before submit by reading
 * `subject.visibility`; without the field the guard reads undefined and is
 * inert, so the catalog is where it has to be pinned.
 */
it('reports each sets visibility in the catalog', function (): void {
    $owner = User::factory()->create();
    $private = publicRoomContentSet($owner, GameContentService::VISIBILITY_PRIVATE, 'Maxfiy toplam', '2026-09-16 10:05:00');
    $public = publicRoomContentSet($owner, GameContentService::VISIBILITY_PUBLIC, 'Ochiq toplam', '2026-09-16 10:00:00');

    $catalog = $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 0))
        ->assertOk()
        ->assertJsonPath('subjects.0.id', (int) $private->getKey())
        ->assertJsonPath('subjects.0.visibility', GameContentService::VISIBILITY_PRIVATE)
        ->assertJsonPath('subjects.1.id', (int) $public->getKey())
        ->assertJsonPath('subjects.1.visibility', GameContentService::VISIBILITY_PUBLIC);

    expect($catalog->json('subjects.0'))->toHaveKey('visibility');

    $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 1))
        ->assertOk()
        ->assertJsonCount(1, 'subjects')
        ->assertJsonPath('subjects.0.visibility', GameContentService::VISIBILITY_PUBLIC);

    // An unexpected stored value is reported as private: the modal must not read
    // an absent or unknown visibility as eligible.
    $private->forceFill(['visibility' => ''])->save();
    app(GameContentService::class)->invalidateOnlineGameCaches((int) $owner->getKey(), (int) $private->getKey());

    // Located by id, not by position: the save above rewrites updated_at, which
    // is what the catalog sorts on.
    $subjects = $this->withHeaders(publicRoomHeaders())
        ->getJson(publicRoomCatalogUrl($owner, 0))
        ->assertOk()
        ->json('subjects');

    $stored = collect($subjects)->firstWhere('id', (int) $private->getKey());

    expect($stored)->not->toBeNull();
    expect($stored['visibility'])->toBe(GameContentService::VISIBILITY_PRIVATE);
});
