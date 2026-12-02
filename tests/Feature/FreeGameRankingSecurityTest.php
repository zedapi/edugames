<?php

use App\Models\FreeGameRanking;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    keepBrowserSession($this);
});

function freeGameHeaders(string $csrf): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'X-Requested-With' => 'XMLHttpRequest',
        'X-CSRF-TOKEN' => $csrf,
    ];
}

it('rejects non-browser ranking submissions even with a valid session', function () {
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $playToken = (string) $page->viewData('playToken');
    $csrf = (string) session()->token();

    $this->withHeader('User-Agent', 'Pest Test Browser')
        ->postJson('/uz/api/free-games/flags/rankings', [
            'username' => 'Geo Player',
            'level' => 20,
            'score' => 9,
            'duration' => 12,
            'play_token' => $playToken,
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(403)
        ->assertJsonPath('error', 'Browser required');
});

it('requires a round token before storing a flags ranking', function () {
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $playToken = (string) $page->viewData('playToken');
    $csrf = (string) session()->token();

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rankings', [
            'username' => 'Geo Player',
            'level' => 20,
            'score' => 9,
            'duration' => 12,
            'play_token' => $playToken,
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(403)
        ->assertJsonPath('error', 'Invalid round token');
});

it('issues and consumes a secure round token for flags rankings', function () {
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $playToken = (string) $page->viewData('playToken');
    $csrf = (string) session()->token();

    $round = $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => $playToken,
        ])
        ->assertOk();

    $roundToken = (string) $round->json('round_token');

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/progress', [
            'round_token' => $roundToken,
            'score' => 4,
        ])
        ->assertOk()
        ->assertJsonPath('progress', 4);

    $ranking = $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rankings', [
            'username' => 'Geo Player',
            'level' => 20,
            'score' => 4,
            'duration' => 12,
            'play_token' => (string) $round->json('play_token'),
            'round_token' => $roundToken,
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);

    expect(FreeGameRanking::query()->where('game_slug', 'flags')->count())->toBe(1);

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rankings', [
            'username' => 'Geo Player',
            'level' => 20,
            'score' => 4,
            'duration' => 12,
            'play_token' => (string) $ranking->json('play_token'),
            'round_token' => $roundToken,
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(403)
        ->assertJsonPath('error', 'Invalid round token');
});

it('refuses a fabricated maximum score that the server never watched being earned', function () {
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $playToken = (string) $page->viewData('playToken');
    $csrf = (string) session()->token();

    $round = $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Cheat Player',
            'level' => 200,
            'play_token' => $playToken,
        ])
        ->assertOk();

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rankings', [
            'username' => 'Cheat Player',
            'level' => 200,
            'score' => 200,
            'duration' => 600,
            'play_token' => (string) $round->json('play_token'),
            'round_token' => (string) $round->json('round_token'),
            'result_token' => bin2hex(random_bytes(16)),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Score exceeds verified progress');

    expect(FreeGameRanking::query()->where('game_slug', 'flags')->count())->toBe(0);
});

it('refuses progress that outruns the fastest the game can be played', function () {
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $playToken = (string) $page->viewData('playToken');
    $csrf = (string) session()->token();

    $round = $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Cheat Player',
            'level' => 200,
            'play_token' => $playToken,
        ])
        ->assertOk();

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/progress', [
            'round_token' => (string) $round->json('round_token'),
            'score' => 200,
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Progress is faster than the game allows');
});

it('refuses progress that walks backwards', function () {
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $playToken = (string) $page->viewData('playToken');
    $csrf = (string) session()->token();

    $round = $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => $playToken,
        ])
        ->assertOk();

    $roundToken = (string) $round->json('round_token');

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => 4])
        ->assertOk();

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => 2])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Progress cannot decrease');
});

it('mints a fresh play token for a page whose own token has aged out', function () {
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $stale = (string) $page->viewData('playToken');
    $csrf = (string) session()->token();

    // A page left open past the freshness window holds a token every endpoint refuses,
    // and nothing on the client could mint another one, so only a reload recovered.
    $this->travel(7300)->seconds();

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => $stale,
        ])
        ->assertStatus(403)
        ->assertJsonPath('error', 'Play token expired');

    $minted = (string) $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/play-token')
        ->assertOk()
        ->json('play_token');

    expect($minted)->not->toBe($stale)->and($minted)->not->toBe('');

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => $minted,
        ])
        ->assertOk();
});

it('refuses to mint a play token for a caller that is not a browser', function () {
    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $this->withHeader('User-Agent', 'Pest Test Browser')
        ->postJson('/uz/api/free-games/flags/play-token')
        ->assertStatus(403)
        ->assertJsonPath('error', 'Browser required');
});

it('keeps a per-IP free-game ceiling that dropping a cookie cannot renew', function () {
    // Keying guests on the session alone fixed the classroom-shares-one-bucket
    // problem but removed every ceiling with it: a client that clears its cookie
    // mints a fresh allowance, and nothing then bounds new guest ranking rows. The
    // player bucket rides the durable binding, which a renewed session id does not
    // change; without one there is no player bucket at all, only the address.
    $resolve = function (bool $bound, string $sessionId): array {
        $request = Illuminate\Http\Request::create('/uz/api/free-games/mental-arithmetic/rounds', 'POST');
        $session = app('session')->driver();
        $session->setId($sessionId);
        $session->start();
        $session->flush();
        $request->setLaravelSession($session);
        app()->instance('request', $request);

        if ($bound) {
            App\Support\GuestBinding::hash($session);
        }

        return (array) (Illuminate\Support\Facades\RateLimiter::limiter('free-games.rounds'))($request);
    };

    $first = $resolve(true, str_repeat('a', 40));
    $second = $resolve(true, str_repeat('b', 40));
    $unbound = $resolve(false, str_repeat('c', 40));

    expect($first)->toHaveCount(2)
        ->and($second)->toHaveCount(2)
        ->and($first[1]->key)->not->toBe($second[1]->key)
        ->and($first[0]->key)->toBe($second[0]->key)
        ->and($unbound)->toHaveCount(1)
        ->and($unbound[0]->key)->toBe($first[0]->key);
});

/**
 * ARCH-08 (`reports/full-audit/2026-09-28-audit.md`): one round's ledger is read, checked and
 * written under one lock, so an update overlapping another cannot lower the score the first one
 * recorded. A lock already held stands in for the overlapping request: the update waits, is
 * refused, and writes nothing.
 */
it('holds a progress update while another update of the same round owns the ledger', function () {
    $page = $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $playToken = (string) $page->viewData('playToken');
    $csrf = (string) session()->token();

    $roundToken = (string) $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/rounds', [
            'username' => 'Geo Player',
            'level' => 20,
            'play_token' => $playToken,
        ])
        ->assertOk()
        ->json('round_token');

    $held = cache()->lock('free-games:flags:round:'.$roundToken.':progress', 30);
    expect($held->get())->toBeTrue();

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => 4])
        ->assertStatus(429);

    $held->release();

    expect((int) (cache()->get('free-games:flags:round:'.$roundToken)['progress_score'] ?? -1))->toBe(0);

    $this->withHeaders(freeGameHeaders($csrf))
        ->postJson('/uz/api/free-games/flags/progress', ['round_token' => $roundToken, 'score' => 4])
        ->assertOk()
        ->assertJsonPath('progress', 4);
});
