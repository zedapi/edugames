<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    keepBrowserSession($this);
    guestQuotaConfig();
});

function barabanGuestSet(): App\Models\ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_BARABAN, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    Auth::logout();

    return $set;
}

/**
 * The daily-game counter writes for baraban, which only `recordGamePlay` reaches.
 *
 * @return list<array<int, mixed>>
 */
function barabanDailyGameWrites(object $redis): array
{
    return array_values(array_filter(
        $redis->writes,
        fn (array $write): bool => $write[0] === 'hIncrBy'
            && str_starts_with((string) $write[1], 'analytics:daily-game:')
            && str_contains((string) $write[2], '|baraban|'),
    ));
}

it('boots baraban with the shared page-counted play record and enforces the guest quota', function (): void {
    $set = barabanGuestSet();

    $html = (string) $this->withHeader('User-Agent', 'Mozilla/5.0 Quota Test')
        ->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)
        ->toContain('data-game-play-record')
        ->and($html)->toContain('data-guest-gate-seal')
        ->and($html)->toContain('"game":"baraban"')
        // Baraban loads its own stylesheet and no Tailwind, so the dialog's sheet has to
        // reach this page the way it reaches the other ten gate surfaces.
        ->and($html)->toMatch('/<link[^>]+guest-gate[^>]+\.css/');

    foreach (range(1, 3) as $attempt) {
        $boot = guestQuotaPlayBoot($this, $set->uuid, 'baraban');

        $this->withHeaders(guestQuotaHeaders((string) session()->token()))
            ->postJson($boot['url'], [
                'game' => $boot['game'],
                'play_token' => $boot['token'],
            ])
            ->assertOk();
    }

    $boot = guestQuotaPlayBoot($this, $set->uuid, 'baraban');

    $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson($boot['url'], [
            'game' => $boot['game'],
            'play_token' => $boot['token'],
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'guest_round_quota');
});

it('records one signed-in baraban play even when questions load after the page', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_BARABAN, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    $redis = fakeAnalyticsRedis();
    $this->actingAs($owner);

    $boot = guestQuotaPlayBoot($this, $set->uuid, 'baraban');

    $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson($boot['url'], [
            'game' => $boot['game'],
            'play_token' => $boot['token'],
        ])
        ->assertOk();

    // A second board asks for the questions again; the retired seam counted each call,
    // so the case that pins the move has to drive more than one.
    $this->getJson('/uz/games/baraban/'.$set->uuid.'/questions')->assertOk();
    $this->getJson('/uz/games/baraban/'.$set->uuid.'/questions')->assertOk();

    expect(barabanDailyGameWrites($redis))->toHaveCount(1);
});

it('records one gameplay start for each signed-in baraban board, not for each question fetch', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_BARABAN, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    $redis = fakeAnalyticsRedis();
    $this->actingAs($owner);
    $starts = fn (): int => (int) collect($redis->writes)
        ->filter(fn (array $write): bool => $write[0] === 'hIncrBy'
            && str_ends_with((string) $write[2], '|gameplay_start|baraban'))
        ->sum(fn (array $write): int => (int) $write[3]);
    $questions = fn () => $this->getJson('/uz/games/baraban/'.$set->uuid.'/questions')->assertOk();
    $board = function () use ($set): array {
        $boot = guestQuotaPlayBoot($this, $set->uuid, 'baraban');

        return [$boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']]];
    };
    $play = fn (array $request) => $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson(...$request);

    $first = $board();
    $questions();

    expect($starts())->toBe(0);

    $play($first)->assertOk();
    $questions();
    $questions();
    $play($first)->assertForbidden();

    expect($starts())->toBe(1);

    $play($board())->assertOk();
    $questions();

    expect($starts())->toBe(2);
});

it('counts a guest\'s baraban play through the page rail', function (): void {
    $set = barabanGuestSet();
    $redis = fakeAnalyticsRedis();

    $boot = guestQuotaPlayBoot($this, $set->uuid, 'baraban');

    $this->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson($boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
        ->assertOk();

    $starts = array_values(array_filter(
        $redis->writes,
        fn (array $write): bool => $write[0] === 'hIncrBy' && str_ends_with((string) $write[2], '|gameplay_start|baraban'),
    ));

    expect(barabanDailyGameWrites($redis))->toHaveCount(1)
        ->and(array_column($starts, 2))->toBe(['guest|0|gameplay_start|baraban']);
});

it('ships no play record for a baraban set that projects no question', function (): void {
    $set = barabanGuestSet();

    $set->items()->delete();
    $set->refresh();

    $html = (string) $this->withHeader('User-Agent', 'Mozilla/5.0 Quota Test')
        ->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('data-game-play-record');

    $playable = barabanGuestSet();

    foreach (range(1, 3) as $attempt) {
        $boot = guestQuotaPlayBoot($this, $playable->uuid, 'baraban');

        $this->withHeaders(guestQuotaHeaders((string) session()->token()))
            ->postJson($boot['url'], ['game' => $boot['game'], 'play_token' => $boot['token']])
            ->assertOk();
    }
});
