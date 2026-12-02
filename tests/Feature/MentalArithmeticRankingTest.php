<?php

use App\Models\FreeGameRanking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // The leaderboard accelerator lives in a Redis database every test writes
    // to, so drop this game's board and let it rebuild from the seeded rows.
    rescue(fn () => Redis::del('free-games:mental-arithmetic:leaders'), null, false);
    keepBrowserSession($this);
});

function mentalArithmeticHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'X-Requested-With' => 'XMLHttpRequest',
    ];
}

/**
 * Settings that resolve to pointsPerHit = 12 and tier (level) = 2.
 */
function mentalArithmeticSettings(): array
{
    return [
        'operation' => 'addsub',
        'law' => 'simple',
        'digits' => 1,
        'numbers' => 2,
        'examples' => 10,
        'pause_ms' => 1000,
    ];
}

/**
 * Settings that resolve to pointsPerHit = 62 and tier (level) = 10.
 */
function mentalArithmeticFastSettings(): array
{
    return [
        'operation' => 'addsub',
        'law' => 'mix',
        'digits' => 3,
        'numbers' => 2,
        'examples' => 10,
        'pause_ms' => 500,
    ];
}

/**
 * Settings that resolve to pointsPerHit = 11, tier (level) = 2 and a 15 second
 * floor under a single answer.
 */
function mentalArithmeticSlowSettings(): array
{
    return [
        'operation' => 'addsub',
        'law' => 'simple',
        'digits' => 1,
        'numbers' => 10,
        'examples' => 10,
        'pause_ms' => 3000,
    ];
}

/**
 * Open the play page so the session carries a fresh play token, then start the
 * round whose settings become the scoring basis the server keeps.
 */
function startMentalArithmeticRound(
    $test,
    ?array $settings = null,
    int $level = 2,
    string $username = 'Mental Kid',
): array {
    $page = $test->withHeaders(mentalArithmeticHeaders())
        ->get('/uz/games/mental-arithmetic')
        ->assertOk();

    $round = $test
        ->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rounds', [
            'username' => $username,
            'level' => $level,
            'settings' => $settings ?? mentalArithmeticSettings(),
            'play_token' => (string) $page->viewData('playToken'),
        ])
        ->assertOk();

    return [
        'play_token' => (string) $round->json('play_token'),
        'round_token' => (string) $round->json('round_token'),
        'level' => $round->json('level'),
    ];
}

/**
 * Mirror the browser's progress pings so the submitted score is one the server
 * already watched being earned.
 */
function reportMentalArithmeticProgress($test, array $tokens, int $score): void
{
    $test->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/progress', [
            'round_token' => $tokens['round_token'],
            'score' => $score,
        ])
        ->assertOk();
}

it('accepts a valid mental-arithmetic submission and upserts the ranking', function () {
    $tokens = startMentalArithmeticRound($this);

    reportMentalArithmeticProgress($this, $tokens, 24);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 2,
            'score' => 24, // 2 * 12
            'correct_count' => 2,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => mentalArithmeticSettings(),
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);

    $row = FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->first();

    expect(FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->count())->toBe(1)
        ->and((int) $row->score)->toBe(24)
        ->and((int) $row->level)->toBe(2);
});

it('accepts a valid add-only mental-arithmetic submission', function () {
    $settings = mentalArithmeticSettings();
    $settings['operation'] = 'add';

    $tokens = startMentalArithmeticRound($this, $settings);

    reportMentalArithmeticProgress($this, $tokens, 24);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 2,
            'score' => 24, // 2 * 12
            'correct_count' => 2,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => $settings,
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);

    $row = FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->first();

    expect(FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->count())->toBe(1)
        ->and((int) $row->score)->toBe(24)
        ->and((int) $row->level)->toBe(2);
});

it('accepts a valid sub-only mental-arithmetic submission', function () {
    $settings = mentalArithmeticSettings();
    $settings['operation'] = 'sub';

    $tokens = startMentalArithmeticRound($this, $settings);

    reportMentalArithmeticProgress($this, $tokens, 24);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 2,
            'score' => 24, // 2 * 12
            'correct_count' => 2,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => $settings,
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);

    $row = FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->first();

    expect(FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->count())->toBe(1)
        ->and((int) $row->score)->toBe(24)
        ->and((int) $row->level)->toBe(2);
});

it('rejects a tampered mental-arithmetic score', function () {
    $tokens = startMentalArithmeticRound($this);

    reportMentalArithmeticProgress($this, $tokens, 26);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 2,
            'score' => 26, // 2 * 12 + 2
            'correct_count' => 2,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => mentalArithmeticSettings(),
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Invalid score');

    expect(FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->count())->toBe(0);
});

it('rejects when correct_count exceeds the examples count', function () {
    $tokens = startMentalArithmeticRound($this);

    reportMentalArithmeticProgress($this, $tokens, 24);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 2,
            'score' => 24,
            'correct_count' => 11, // examples is 10
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => mentalArithmeticSettings(),
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Invalid correct count');
});

it('rejects an impossibly fast duration', function () {
    $tokens = startMentalArithmeticRound($this, mentalArithmeticSlowSettings());

    reportMentalArithmeticProgress($this, $tokens, 11);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 2,
            'score' => 11,
            'correct_count' => 1,
            'duration' => 1,
            'duration_seconds' => 1, // below floor(1 * 30 * 0.5) = 15
            'settings' => mentalArithmeticSlowSettings(),
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Invalid duration');
});

it('rejects a mismatched duration pair that would store an impossibly fast time', function () {
    $tokens = startMentalArithmeticRound($this);

    reportMentalArithmeticProgress($this, $tokens, 24);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 2,
            'score' => 24,
            'correct_count' => 2,
            'duration' => 1, // forged tie-break time
            'duration_seconds' => 40, // would pass the sanity window on its own
            'settings' => mentalArithmeticSettings(),
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Invalid duration');

    expect(FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->count())->toBe(0);
});

it('refuses to start a round on a settings block the game never offers', function () {
    $page = $this->withHeaders(mentalArithmeticHeaders())
        ->get('/uz/games/mental-arithmetic')
        ->assertOk();

    $playToken = (string) $page->viewData('playToken');

    $forged = [
        ['law' => 'cheat'],
        ['pause_ms' => 100], // below the slowest chip the UI offers
        ['numbers' => 13], // not one of the offered chain lengths
    ];

    foreach ($forged as $overrides) {
        $this->withHeaders(mentalArithmeticHeaders())
            ->postJson('/uz/api/free-games/mental-arithmetic/rounds', [
                'username' => 'Mental Kid',
                'level' => 2,
                'settings' => [...mentalArithmeticSettings(), ...$overrides],
                'play_token' => $playToken,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'Invalid settings');
    }
});

it('refuses to start a round that carries no settings at all', function () {
    $page = $this->withHeaders(mentalArithmeticHeaders())
        ->get('/uz/games/mental-arithmetic')
        ->assertOk();

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rounds', [
            'username' => 'Mental Kid',
            'level' => 2,
            'play_token' => (string) $page->viewData('playToken'),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Invalid settings');
});

it('scores the submission from the round settings and ignores a richer settings block', function () {
    $tokens = startMentalArithmeticRound($this, mentalArithmeticFastSettings(), 10);

    // The forged block claims 20 chained numbers, worth 117 points an answer
    // against the 62 the round the server issued is worth.
    $forged = [...mentalArithmeticFastSettings(), 'numbers' => 20];

    reportMentalArithmeticProgress($this, $tokens, 351);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 10,
            'score' => 351, // 3 * 117
            'correct_count' => 3,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => $forged,
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Invalid score');

    expect(FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->count())->toBe(0)
        ->and(FreeGameRanking::query()->where('score', 351)->exists())->toBeFalse();
});

it('saves an honest round under the level the round settings derive', function () {
    $honest = [
        'operation' => 'addsub',
        'law' => 'simple',
        'digits' => 1,
        'numbers' => 5,
        'examples' => 10,
        'pause_ms' => 1000,
    ];

    $tokens = startMentalArithmeticRound($this, $honest, 3);

    expect($tokens['level'])->toBe(3);

    reportMentalArithmeticProgress($this, $tokens, 14);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 3,
            'score' => 14, // 1 * 14
            'correct_count' => 1,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => $honest,
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);

    $row = FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->first();

    expect((int) $row->score)->toBe(14)
        ->and((int) $row->level)->toBe(3);
});

it('publishes an authenticated player under the account handle, not the submitted one', function () {
    $user = User::factory()->create(['name' => 'Real Account Name', 'username' => 'real_handle']);

    $this->actingAs($user);

    $tokens = startMentalArithmeticRound($this, mentalArithmeticFastSettings(), 10, 'Someone Else');

    reportMentalArithmeticProgress($this, $tokens, 186);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Someone Else',
            'level' => 10,
            'score' => 186, // 3 * 62
            'correct_count' => 3,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => mentalArithmeticFastSettings(),
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);

    $row = FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->firstOrFail();

    // Guest-visible board, so the public handle is published and the account's `name` —
    // often a real full name — never is (owner decision O-71).
    expect($row->username)->toBe('real_handle')
        ->and($row->username)->not->toBe('Real Account Name')
        ->and($row->identity_key)->toBe('u:'.$user->getKey());
});

it('keeps two guest sessions playing under the same name apart', function () {
    $tokens = startMentalArithmeticRound($this, mentalArithmeticFastSettings(), 10, 'Guest Twin');

    reportMentalArithmeticProgress($this, $tokens, 310);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Guest Twin',
            'level' => 10,
            'score' => 310, // 5 * 62
            'correct_count' => 5,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => mentalArithmeticFastSettings(),
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);

    $this->flushSession();
    keepBrowserSession($this);

    $second = startMentalArithmeticRound($this, mentalArithmeticFastSettings(), 10, 'Guest Twin');

    reportMentalArithmeticProgress($this, $second, 124);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Guest Twin',
            'level' => 10,
            'score' => 124, // 2 * 62
            'correct_count' => 2,
            'duration' => 40,
            'duration_seconds' => 40,
            'settings' => mentalArithmeticFastSettings(),
            'play_token' => $second['play_token'],
            'round_token' => $second['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);

    $rows = FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('identity_key')->unique())->toHaveCount(2)
        ->and($rows->firstWhere('score', 310))->not->toBeNull()
        ->and($rows->firstWhere('score', 124))->not->toBeNull();
});

it('requires a play token before counting an analytics play', function () {
    $page = $this->withHeaders(mentalArithmeticHeaders())
        ->get('/uz/games/mental-arithmetic')
        ->assertOk();

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/analytics', [])
        ->assertStatus(403)
        ->assertJsonPath('error', 'Invalid play token');

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/analytics', [
            'play_token' => (string) $page->viewData('playToken'),
        ])
        ->assertOk()
        ->assertJsonPath('ok', true);
});

it('returns the leaderboard snapshot shape', function () {
    $binding = bin2hex(random_bytes(24));

    FreeGameRanking::query()->create([
        'game_slug' => 'mental-arithmetic',
        'identity_key' => 'g:'.sha1('mental kid|'.sha1($binding)),
        'username' => 'Mental Kid',
        'level' => 2,
        'score' => 96,
        'duration_seconds' => 40,
    ]);

    $this->withSession(['free_games.session_binding' => $binding])
        ->getJson('/uz/api/free-games/mental-arithmetic/rankings?username=Mental%20Kid')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonStructure(['ok', 'cached', 'rankings', 'personal_best'])
        ->assertJsonPath('personal_best.score', 96)
        ->assertJsonPath('rankings.0.username', 'Mental Kid');
});

it('refuses a play token that was minted before the round window closed', function () {
    $page = $this->withHeaders(mentalArithmeticHeaders())
        ->get('/uz/games/mental-arithmetic')
        ->assertOk();

    $playToken = (string) $page->viewData('playToken');

    // The mint timestamp was written and never read, so a tab left open
    // overnight kept starting rounds on a token nobody could revoke.
    $this->travel(7201)->seconds();

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rounds', [
            'username' => 'Mental Kid',
            'level' => 2,
            'settings' => mentalArithmeticSettings(),
            'play_token' => $playToken,
        ])
        ->assertStatus(403)
        ->assertJsonPath('error', 'Play token expired');
});

it('caps progress by the speed the round settings allow, not by a flat rate', function () {
    // Ten terms flashed for three seconds each is a thirty second example, so a
    // second answer cannot exist in the first moments of the round. The flat
    // 120 points per second ceiling this replaces granted 360 points up front.
    $tokens = startMentalArithmeticRound($this, mentalArithmeticSlowSettings(), 2);

    reportMentalArithmeticProgress($this, $tokens, 11);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/progress', [
            'round_token' => $tokens['round_token'],
            'score' => 110,
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Progress is faster than the game allows');
});

it('refuses a submitted level the round settings do not derive', function () {
    $tokens = startMentalArithmeticRound($this);

    reportMentalArithmeticProgress($this, $tokens, 24);

    // The tier is derived from the bound settings, so claiming a higher one is a
    // claim about a round the server never issued.
    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 9,
            'score' => 24,
            'correct_count' => 2,
            'duration' => 40,
            'duration_seconds' => 40,
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(422);

    expect(FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->count())->toBe(0);
});

it('caps correct answers by the example count the round bound, not by the payload', function () {
    // The submit payload carries no examples field at all any more, so the only
    // place this ceiling can come from is the round the server issued.
    $settings = [
        'operation' => 'addsub',
        'law' => 'simple',
        'digits' => 1,
        'numbers' => 2,
        'examples' => 5,
        'pause_ms' => 500,
    ];

    $tokens = startMentalArithmeticRound($this, $settings, 3);

    expect($tokens['level'])->toBe(3);

    reportMentalArithmeticProgress($this, $tokens, 84);

    $this->withHeaders(mentalArithmeticHeaders())
        ->postJson('/uz/api/free-games/mental-arithmetic/rankings', [
            'username' => 'Mental Kid',
            'level' => 3,
            'score' => 84, // 6 * 14
            'correct_count' => 6, // one more than the round's five examples
            'duration' => 20,
            'duration_seconds' => 20,
            'play_token' => $tokens['play_token'],
            'round_token' => $tokens['round_token'],
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Invalid correct count');

    expect(FreeGameRanking::query()->where('game_slug', 'mental-arithmetic')->count())->toBe(0);
});
