<?php

use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GamePlayStatsService;
use App\Http\Controllers\SpeedReadingController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function cardPassage(array $overrides = []): ReadingPassage
{
    return ReadingPassage::query()->create(array_merge([
        'public_id' => (string) Str::uuid(),
        'title' => 'Kuzgi bog',
        'language' => 'uz',
        'body' => "Kuzda bog sarg'ayadi va daraxtlar barglarini to'kadi. Bolalar bog ichida yurib, barglarni yig'ishadi.",
        'word_count' => 15,
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ], $overrides));
}

function readingProbeRun(string $publicId): array
{
    return ['url' => '/uz/games/speed-reading/'.$publicId];
}

it('prints the author and the play count on a passage card', function (): void {
    $owner = User::factory()->create(['name' => 'Dilnoza Karimova']);
    cardPassage(['user_id' => $owner->getKey()]);

    $this->get('/uz/games/speed-reading')
        ->assertOk()
        ->assertSee(e(__('games.by_author', ['name' => 'Dilnoza Karimova'])), false)
        ->assertSee(e(\App\Support\PlayCount::label(0)), false);
});

it('names a passage whose owner row is gone as a deleted author', function (): void {
    cardPassage(['user_id' => null]);

    $this->get('/uz/games/speed-reading')
        ->assertOk()
        ->assertSee(e(__('games.by_author', ['name' => __('games.deleted_author')])), false);
});

it('shows the settings menu to the owner only', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $passage = cardPassage(['user_id' => $owner->getKey()]);

    $this->actingAs($owner)->get('/uz/games/speed-reading')
        ->assertOk()
        ->assertSee('speedReadingPassageCard', false)
        ->assertSee(e(__('speed_reading.actions.share')), false);

    $this->actingAs($stranger)->get('/uz/games/speed-reading')
        ->assertOk()
        ->assertDontSee('speedReadingPassageCard', false);

    $this->get('/uz/games/speed-reading')
        ->assertOk()
        ->assertDontSee('speedReadingPassageCard', false);

    expect($passage->fresh()->isEditableBy($stranger))->toBeFalse();
});

it('refuses a delete from a reader who does not own the passage', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $passage = cardPassage(['user_id' => $owner->getKey()]);

    $this->actingAs($stranger)
        ->delete('/uz/games/speed-reading/'.$passage->public_id)
        ->assertNotFound();

    expect(ReadingPassage::query()->whereKey($passage->getKey())->exists())->toBeTrue();
});

it('returns the owner to the tab, page and filters the delete came from', function (): void {
    $owner = User::factory()->create();
    $passage = cardPassage(['user_id' => $owner->getKey(), 'visibility' => ReadingPassage::VISIBILITY_PRIVATE]);

    $this->actingAs($owner)
        ->delete('/uz/games/speed-reading/'.$passage->public_id, [
            'tab' => 'me',
            'page' => '2',
            'q' => 'kuz',
            'language' => 'uz',
        ])
        ->assertRedirect(route('games.speed-reading.hub', [
            'locale' => 'uz',
            'tab' => 'me',
            'page' => '2',
            'q' => 'kuz',
            'language' => 'uz',
        ]));
});

it('counts a scored round for a guest and renders it on the card', function (): void {
    $passage = cardPassage();

    $start = $this->postJson($passage->public_id ? '/uz/games/speed-reading/'.$passage->public_id.'/start' : '')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $start,
        'marks' => [['index' => 0, 'state' => 'correct'], ['index' => 1, 'state' => 'correct']],
    ])->assertOk();

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(1);

    // demoPlayCounts() above has just cached this page's counts, and the hub reads the
    // same key, so without clearing it the render would prove the cache, not the write.
    Cache::flush();

    $this->get('/uz/games/speed-reading')
        ->assertOk()
        ->assertSee(e(\App\Support\PlayCount::label(1)), false);
});

it('counts no round for a crawler', function (): void {
    $passage = cardPassage();

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->withHeaders(['User-Agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)'])
        ->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
            'play_token' => $start,
            'marks' => [['index' => 0, 'state' => 'correct']],
        ])->assertOk();

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(0);
});

it('counts no round when the reader marked nothing', function (): void {
    $passage = cardPassage();

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $start,
        'marks' => [],
    ])->assertStatus(422);

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(0);
});

it('counts one round per reader within the cooldown', function (): void {
    $passage = cardPassage();

    foreach (range(1, 2) as $ignored) {
        $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
            ->assertOk()
            ->json('data.play_token');

        $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
            'play_token' => $start,
            'marks' => [['index' => 0, 'state' => 'correct']],
        ])->assertOk();
    }

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(1);
});

it('stops a rotating user agent at the address ceiling', function (): void {
    $passage = cardPassage();

    // The subject is the counted-play ceiling, not the route limiter the finding
    // measured as too wide to be one.
    $this->withoutMiddleware(ThrottleRequests::class);

    foreach (range(1, 61) as $attempt) {
        $this->withHeaders(trustedBrowserContextHeaders(['User-Agent' => 'Mozilla/5.0 (Rotator '.$attempt.')']));

        $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
            ->assertOk()
            ->json('data.play_token');

        $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
            'play_token' => $start,
            'marks' => [['index' => 0, 'state' => 'correct']],
        ])->assertOk();
    }

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(60);
});

it('counts every reader behind one shared address below the ceiling', function (): void {
    $passage = cardPassage();

    foreach (range(1, 3) as $reader) {
        $this->flushSession();
        $this->withHeaders(trustedBrowserContextHeaders(['User-Agent' => 'Mozilla/5.0 (Class reader '.$reader.')']));

        $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
            ->assertOk()
            ->json('data.play_token');

        $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
            'play_token' => $start,
            'marks' => [['index' => 0, 'state' => 'correct']],
        ])->assertOk();
    }

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(3);
});

it('gives the ownerless passages to the official account', function (): void {
    $official = User::factory()->create(['id' => (int) config('edugames.official_sets.owner_id')]);
    $teacher = User::factory()->create();

    $seeded = cardPassage(['user_id' => null, 'source' => ReadingPassage::SOURCE_AI]);
    $own = cardPassage(['user_id' => $teacher->getKey()]);

    $migration = require database_path('migrations/2026_12_20_110000_assign_ownerless_reading_passages_to_the_official_account.php');
    $migration->up();

    expect($seeded->fresh()->user_id)->toBe($official->getKey());
    expect($own->fresh()->user_id)->toBe($teacher->getKey());

    $migration->down();

    expect($seeded->fresh()->user_id)->toBeNull();
    expect($own->fresh()->user_id)->toBe($teacher->getKey());
});
