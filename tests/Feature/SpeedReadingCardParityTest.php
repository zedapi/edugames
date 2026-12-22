<?php

use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GamePlayStatsService;
use App\Services\Reading\ReadingPassageService;
use App\Support\GuestBinding;
use App\Http\Controllers\SpeedReadingController;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    // A JSON round carries no cookie without this, so the guest binding the counter
    // reads would never reach it.
    $this->withCredentials();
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

/**
 * The counter's cache faults are not reachable through the configured store, so the
 * default store becomes one that reproduces each of them on the ceiling key alone, or
 * on the cooldown key in the `throw-cooldown` mode, and behaves as the array store
 * everywhere else.
 */
function readingCeilingCacheFault(string $mode): object
{
    $store = new class($mode) extends ArrayStore
    {
        public function __construct(private readonly string $mode)
        {
            parent::__construct();
        }

        public function add($key, $value, $seconds)
        {
            if ($this->mode === 'throw-cooldown' && $this->isCooldownKey($key)) {
                throw new RuntimeException('cache unavailable');
            }

            if (! $this->isCeilingKey($key)) {
                return is_null($this->get($key)) ? $this->put($key, $value, $seconds) : false;
            }

            if ($this->mode === 'throw') {
                throw new RuntimeException('cache unavailable');
            }

            // The key the evicted run reports as written is never stored, so the
            // increment below lands on a missing key as it would after an eviction.
            return $this->mode === 'evicted'
                ? true
                : (is_null($this->get($key)) ? $this->put($key, $value, $seconds) : false);
        }

        public function increment($key, $value = 1)
        {
            if ($this->isCeilingKey($key) && $this->mode === 'refuse') {
                return false;
            }

            return parent::increment($key, $value);
        }

        public function ceilingExpiry(): float
        {
            foreach ($this->storage as $key => $record) {
                if ($this->isCeilingKey($key)) {
                    return (float) ($record['expiresAt'] ?? 0);
                }
            }

            return -1.0;
        }

        private function isCeilingKey(string $key): bool
        {
            return str_contains($key, 'reading:play:address:');
        }

        private function isCooldownKey(string $key): bool
        {
            return str_starts_with($key, 'reading:play:') && ! $this->isCeilingKey($key);
        }
    };

    Cache::extend('reading-ceiling-fault', fn (): Repository => new Repository($store));
    config([
        'cache.stores.reading-ceiling-fault' => ['driver' => 'reading-ceiling-fault'],
        'cache.default' => 'reading-ceiling-fault',
    ]);

    return $store;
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

it('keeps a bound reader to one slot when its agent rotates', function (): void {
    $passage = cardPassage();

    foreach (range(1, 5) as $attempt) {
        $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', 7));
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

    expect($counts[$passage->public_id] ?? 0)->toBe(1);
});

it('stops a rotating guest binding at the address ceiling', function (): void {
    $passage = cardPassage();

    // The subject is the counted-play ceiling, not the route limiter the finding
    // measured as too wide to be one.
    $this->withoutMiddleware(ThrottleRequests::class);
    Log::spy();

    foreach (range(1, 302) as $attempt) {
        $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', $attempt));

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

    expect($counts[$passage->public_id] ?? 0)->toBe(300);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (...$args): bool => ($args[0] ?? null) === 'reading.play_ceiling_reached'
            && ($args[1] ?? null) === [
                'passage' => (string) $passage->public_id,
                'hour' => now()->format('YmdH'),
                'ceiling' => 300,
            ]);

    Log::shouldNotHaveReceived('info');
});

it('gives an unbound guest one slot an address, whatever agent it sends', function (): void {
    $passage = cardPassage();

    $this->withoutMiddleware(ThrottleRequests::class);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40']);

    foreach (range(1, 2) as $attempt) {
        $this->flushSession();
        $this->withHeaders(trustedBrowserContextHeaders(['User-Agent' => 'Mozilla/5.0 (Rotator '.$attempt.')']));

        $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
            ->assertOk()
            ->json('data.play_token');

        $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
            'play_token' => $start,
            'marks' => [['index' => 0, 'state' => 'correct']],
        ])->assertOk();
    }

    $this->flushSession();
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.41']);

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $start,
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertOk();

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(2);
});

it('gives two signed-in readers a slot each behind one address', function (): void {
    $passage = cardPassage();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.60']);

    foreach ([User::factory()->create(), User::factory()->create()] as $reader) {
        $start = $this->actingAs($reader)
            ->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
            ->assertOk()
            ->json('data.play_token');

        $this->actingAs($reader)
            ->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
                'play_token' => $start,
                'marks' => [['index' => 0, 'state' => 'correct']],
            ])->assertOk();
    }

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(2);
});

it('keeps the ceiling to the address that spent it', function (): void {
    $passage = cardPassage();

    $this->withoutMiddleware(ThrottleRequests::class);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);

    foreach (range(1, 301) as $attempt) {
        $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', $attempt));

        $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
            ->assertOk()
            ->json('data.play_token');

        $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
            'play_token' => $start,
            'marks' => [['index' => 0, 'state' => 'correct']],
        ])->assertOk();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20']);
    $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', 999));

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $start,
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertOk();

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$passage->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$passage->public_id] ?? 0)->toBe(301);
});

it('keeps the ceiling to the passage that spent it', function (): void {
    $spent = cardPassage();
    $other = cardPassage();

    $this->withoutMiddleware(ThrottleRequests::class);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.30']);

    foreach (range(1, 301) as $attempt) {
        $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', $attempt));

        $start = $this->postJson('/uz/games/speed-reading/'.$spent->public_id.'/start')
            ->assertOk()
            ->json('data.play_token');

        $this->postJson('/uz/games/speed-reading/'.$spent->public_id.'/probes', [
            'play_token' => $start,
            'marks' => [['index' => 0, 'state' => 'correct']],
        ])->assertOk();
    }

    $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', 999));

    $start = $this->postJson('/uz/games/speed-reading/'.$other->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$other->public_id.'/probes', [
        'play_token' => $start,
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertOk();

    $counts = app(GamePlayStatsService::class)->demoPlayCounts(
        [$spent->public_id, $other->public_id],
        SpeedReadingController::GAME_KEY,
        DailyAnalyticsService::CONTEXT_READING_PASSAGE,
    );

    expect($counts[$spent->public_id] ?? 0)->toBe(300)
        ->and($counts[$other->public_id] ?? 0)->toBe(1);
});

it('counts every reader behind one shared address below the ceiling', function (): void {
    $passage = cardPassage();

    foreach (range(1, 3) as $reader) {
        $this->flushSession();
        $this->withCookie(GuestBinding::COOKIE, sprintf('%048x', $reader));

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

it('keeps the reader their score when the probe row cannot be written', function (): void {
    $passage = cardPassage();
    $reader = User::factory()->create(['email_verified_at' => now()]);

    $start = $this->actingAs($reader)
        ->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    Exceptions::fake();
    $this->partialMock(
        ReadingPassageService::class,
        fn ($mock) => $mock->shouldReceive('storeProbe')->andThrow(new RuntimeException('insert failed')),
    );

    $this->actingAs($reader)
        ->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
            'play_token' => $start,
            'marks' => [['index' => 0, 'state' => 'correct']],
            'reader_name' => 'Diyor',
        ])
        ->assertOk()
        ->assertJsonPath('code', 'reading_probe_not_stored')
        ->assertJsonPath('data.saved', false)
        ->assertJsonPath('data.probe_id', null)
        ->assertJsonPath('data.reader_name', 'Diyor')
        ->assertJsonPath('data.words_read', 1);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'reading.probe_store_failed: RuntimeException');
});

it('keeps the reader their score when the ceiling cache throws', function (): void {
    $passage = cardPassage();
    readingCeilingCacheFault('throw');

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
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

it('keeps the reader their score when the cooldown cache throws', function (): void {
    $passage = cardPassage();
    readingCeilingCacheFault('throw-cooldown');

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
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

it('counts no round when the ceiling increment answers with no number', function (): void {
    $passage = cardPassage();
    readingCeilingCacheFault('refuse');

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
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

it('gives the hour its expiry back when the increment recreates the key', function (): void {
    $passage = cardPassage();
    $store = readingCeilingCacheFault('evicted');

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $start,
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertOk();

    expect($store->ceilingExpiry())->toBeGreaterThan(0.0);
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
