<?php

use App\Models\LiveSession;
use App\Services\Live\LiveBroadcastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

beforeEach(function (): void {
    liveEnable();
    liveSupervisorDown();
});

it('refuses every internal call without the right secret', function (string $configured, array $headers): void {
    $session = liveSession();
    config()->set('live.secret', $configured);

    $this->getJson('/api/live/internal/desired', $headers)->assertForbidden();
    $this->postJson('/api/live/internal/sessions/'.$session->id.'/output', [], $headers)
        ->assertForbidden()
        ->assertDontSee(LIVE_TEST_KEY);
    $this->postJson('/api/live/internal/report', liveReport($session), $headers)->assertForbidden();

    expect($session->fresh()->last_report_at)->toBeNull();
})->with([
    'missing' => [LIVE_TEST_SECRET, []],
    'wrong' => [LIVE_TEST_SECRET, ['X-Live-Secret' => 'wrong']],
    'empty header' => [LIVE_TEST_SECRET, ['X-Live-Secret' => '']],
    'empty configuration' => ['', ['X-Live-Secret' => '']],
    'short configuration with its own value' => [str_repeat('s', 31), ['X-Live-Secret' => str_repeat('s', 31)]],
    'the value of the control port' => [LIVE_TEST_SECRET, ['X-Live-Secret' => hash_hmac('sha256', 'live-control:v1', LIVE_TEST_SECRET)]],
    'the header of the control port' => [LIVE_TEST_SECRET, ['X-Live-Control' => hash_hmac('sha256', 'live-control:v1', LIVE_TEST_SECRET)]],
    'the secret in the header of the control port' => [LIVE_TEST_SECRET, ['X-Live-Control' => LIVE_TEST_SECRET]],
    'empty configuration with a guess' => ['', ['X-Live-Secret' => LIVE_TEST_SECRET]],
]);

it('also refuses the right secret from an address outside the allowlist', function (): void {
    config()->set('live.internal_allowlist', '10.9.9.9');
    $this->getJson('/api/live/internal/desired', liveHeaders())->assertForbidden();

    config()->set('live.internal_allowlist', '10.9.9.9, 127.0.0.1');
    $this->getJson('/api/live/internal/desired', liveHeaders())->assertOk();
});

it('answers the desired state in the contract shape', function (): void {
    $this->freezeSecond();

    $this->getJson('/api/live/internal/desired', liveHeaders())
        ->assertOk()
        ->assertExactJson(['enabled' => true, 'now' => now()->getTimestampMs(), 'session' => null]);

    $session = liveSession();

    $this->getJson('/api/live/internal/desired', liveHeaders())
        ->assertOk()
        ->assertExactJson([
            'enabled' => true,
            'now' => now()->getTimestampMs(),
            'session' => [
                'id' => $session->id,
                'revision' => 1,
                'desired' => 'on',
                'hidden' => false,
                'source' => 'demo',
                'locale' => 'uz',
                'ends_at' => now()->addMinutes(30)->getTimestampMs(),
                'room' => null,
            ],
        ]);

    config()->set('live.enabled', false);
    $this->getJson('/api/live/internal/desired', liveHeaders())->assertOk()->assertJsonPath('enabled', false);
});

it('hands out the stream key only for the active, enabled, unexpired session that is on', function (): void {
    $session = liveSession();
    $url = '/api/live/internal/sessions/'.$session->id.'/output';

    $response = $this->postJson($url, [], liveHeaders())
        ->assertOk()
        ->assertExactJson(['url' => 'rtmps://a.rtmps.youtube.com:443/live2', 'key' => LIVE_TEST_KEY]);
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');

    $refused = fn () => $this->postJson($url, [], liveHeaders())->assertStatus(409)->assertDontSee(LIVE_TEST_KEY);

    $this->postJson('/api/live/internal/sessions/'.($session->id + 1).'/output', [], liveHeaders())->assertStatus(409);

    config()->set('live.enabled', false);
    $refused();
    config()->set('live.enabled', true);

    $this->travelTo($session->ends_at);
    $refused();
    $this->travelBack();

    app(LiveBroadcastService::class)->stop(liveAdmin());
    $refused();

    $session->fresh()->forceFill(['active_slot' => null, 'desired' => 'on'])->save();
    $refused();
});

it('stores a report and confirms the revision it carries', function (): void {
    $this->freezeSecond();
    $session = liveSession();

    $this->postJson('/api/live/internal/report', liveReport($session, ['restarts' => 2]), liveHeaders())->assertOk();

    $fresh = $session->fresh();
    expect($fresh->phase)->toBe('live')
        ->and($fresh->shown)->toBe('game')
        ->and($fresh->isConfirmed())->toBeTrue()
        ->and($fresh->state())->toBe('on_air')
        ->and($fresh->viewersSee())->toBe('game')
        ->and($fresh->encoder)->toBe(['fps' => 30, 'speed' => 1, 'dropped' => 0, 'kbps' => 8100])
        ->and($fresh->restarts)->toBe(2)
        ->and($fresh->first_frame_at->getTimestamp())->toBe(now()->getTimestamp())
        ->and($fresh->revision)->toBe(1);

    $this->travel(11)->seconds();
    expect($fresh->viewersSee())->toBe('unknown');
});

it('ignores a report for another session or from a revision ahead of the stored one', function (): void {
    $session = liveSession();
    $before = DB::table('live_sessions')->find($session->id);

    $this->postJson('/api/live/internal/report', liveReport($session, ['session_id' => $session->id + 1]), liveHeaders())->assertStatus(409);
    $this->postJson('/api/live/internal/report', liveReport($session, ['revision' => 2]), liveHeaders())->assertStatus(409);

    expect(DB::table('live_sessions')->find($session->id))->toEqual($before);
});

it('accepts an idle report and refuses a malformed one', function (): void {
    $session = liveSession();

    $this->postJson('/api/live/internal/report', [
        'session_id' => null, 'revision' => null, 'phase' => 'idle', 'reason' => null, 'shown' => null,
        'first_frame_at' => null, 'encoder' => null, 'restarts' => 0, 'supervisor_started_at' => 1798340000000,
    ], liveHeaders())->assertOk();

    foreach ([
        ['session_id' => null],
        ['phase' => 'paused'],
        ['phase' => 'idle'],
        ['reason' => 'Not a slug'],
        ['reason' => str_repeat('a', 65)],
        ['shown' => 'everything'],
        ['revision' => null],
    ] as $overrides) {
        $this->post('/api/live/internal/report', liveReport($session, $overrides), liveHeaders())->assertStatus(422);
    }

    expect($session->fresh()->last_report_at)->toBeNull();
});

it('drops a first frame time it cannot believe and keeps the rest of the report', function (mixed $value): void {
    $session = liveSession();

    $this->postJson('/api/live/internal/report', liveReport($session, ['first_frame_at' => $value]), liveHeaders())->assertOk();
    expect($session->fresh()->phase)->toBe('live')->and($session->fresh()->first_frame_at)->toBeNull();

    $this->postJson('/api/live/internal/report', liveReport($session, ['first_frame_at' => $value, 'phase' => 'ended']), liveHeaders())->assertOk();
    expect($session->fresh()->isActive())->toBeFalse();
})->with([
    'a clock ahead' => [fn () => now()->addMinutes(6)->getTimestampMs()],
    'seconds' => [fn () => now()->getTimestamp()],
    'zero' => [0],
    'text' => ['soon'],
]);

it('refuses the output when the stored key cannot be read', function (): void {
    $session = liveSession();
    liveUnreadableKey();

    $this->postJson('/api/live/internal/sessions/'.$session->id.'/output', [], liveHeaders())
        ->assertStatus(409)
        ->assertJsonPath('error', 'output_unavailable');
});

it('releases the slot when the supervisor reports the end', function (string $phase, string $state): void {
    $session = liveSession();

    $this->postJson('/api/live/internal/report', liveReport($session, ['phase' => $phase, 'reason' => 'control_lost']), liveHeaders())->assertOk();

    $fresh = $session->fresh();
    expect($fresh->active_slot)->toBeNull()
        ->and($fresh->ended_at)->not->toBeNull()
        ->and($fresh->state())->toBe($state)
        ->and($fresh->reason)->toBe('control_lost');

    $this->postJson('/api/live/internal/report', liveReport($session), liveHeaders())->assertStatus(409);
    expect($session->fresh()->phase)->toBe($phase)
        ->and(liveSession()->id)->toBeGreaterThan($session->id);
})->with([['ended', 'ended'], ['failed', 'failed']]);

it('does not let a late report undo a confirmed hide', function (): void {
    $session = liveSession();
    Http::swap(new Illuminate\Http\Client\Factory);
    liveSupervisorAcks('card');
    app(LiveBroadcastService::class)->hide(liveAdmin());

    $this->postJson('/api/live/internal/report', liveReport($session, ['revision' => 1, 'shown' => 'game']), liveHeaders())->assertOk();

    expect($session->fresh()->shown)->toBe('card')
        ->and($session->fresh()->isConfirmed())->toBeTrue();
});

it('never turns a stopped session on again through a report', function (): void {
    $session = liveSession();
    app(LiveBroadcastService::class)->stop(liveAdmin());

    foreach (['starting', 'live', 'stopping'] as $phase) {
        $this->postJson('/api/live/internal/report', liveReport($session, ['revision' => 2, 'phase' => $phase, 'desired' => 'on']), liveHeaders())->assertOk();
        expect($session->fresh()->desired)->toBe('off')
            ->and($session->fresh()->state())->toBe('stopping');
    }
});

it('keeps the stream key out of the log while it is handed out', function (): void {
    $session = liveSession();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = json_encode([$event->message, $event->context]);
    });

    $this->postJson('/api/live/internal/sessions/'.$session->id.'/output', [], liveHeaders())->assertOk();
    app(LiveBroadcastService::class)->stop(liveAdmin());
    $this->postJson('/api/live/internal/sessions/'.$session->id.'/output', [], liveHeaders())->assertStatus(409);

    expect(implode("\n", $logged))->not->toContain(LIVE_TEST_KEY);
});

it('keeps the internal routes stateless and on a limiter of their own', function (string $name): void {
    $route = Route::getRoutes()->getByName($name);
    $middleware = collect($route->gatherMiddleware())
        ->flatMap(fn (string $entry): array => Route::getMiddlewareGroups()[$entry] ?? [$entry]);

    expect($middleware)->toContain('throttle:live.internal')
        ->not->toContain('throttle:games.online.internal');
})->with(['live.internal.desired', 'live.internal.output', 'live.internal.report']);

it('leaves headroom above one poll a second', function (): void {
    foreach (range(1, 120) as $call) {
        $this->getJson('/api/live/internal/desired', liveHeaders())->assertOk();
    }
});

it('takes every report body the supervisor really sends', function (): void {
    $bodies = json_decode((string) file_get_contents(base_path('tests/Fixtures/live/reports.json')), true, flags: JSON_THROW_ON_ERROR);
    $this->travelTo(Carbon::createFromTimestampMs($bodies['live']['first_frame_at']));
    $post = fn (string $name, array $row = []) => $this->postJson('/api/live/internal/report', array_replace($bodies[$name], $row), liveHeaders())->assertOk();
    $stored = fn (LiveSession $session): array => $session->fresh()->only(['phase', 'reason', 'shown', 'restarts', 'active_slot', 'confirmed_revision']);
    $session = liveSession();
    $before = DB::table('live_sessions')->find($session->id);

    $post('idle');
    expect(DB::table('live_sessions')->find($session->id))->toEqual($before);

    $expected = [
        'starting' => ['state' => 'starting', 'viewers' => 'nothing', 'first_frame' => null, 'active' => true],
        'live' => ['state' => 'on_air', 'viewers' => 'game', 'first_frame' => $bodies['live']['first_frame_at'], 'active' => true],
        'starting_again' => ['state' => 'starting', 'viewers' => 'nothing', 'first_frame' => $bodies['live']['first_frame_at'], 'active' => true],
        'stopping' => ['state' => 'stopping', 'viewers' => $bodies['stopping']['shown'], 'first_frame' => $bodies['live']['first_frame_at'], 'active' => true],
        'ended' => ['state' => 'ended', 'viewers' => 'nothing', 'first_frame' => $bodies['live']['first_frame_at'], 'active' => false],
        'failed' => ['state' => 'failed', 'viewers' => 'nothing', 'first_frame' => null, 'active' => false],
    ];
    $rooms = ['on_air' => 'game', 'waiting' => 'waiting'];
    expect(array_keys($bodies))->toEqualCanonicalizing(['idle', ...array_keys($expected), ...array_keys($rooms)]);

    foreach ($expected as $name => $want) {
        $name === 'stopping' && app(LiveBroadcastService::class)->stop(liveAdmin());
        $session = $name === 'failed' ? liveSession() : $session->fresh();
        $post($name, ['session_id' => $session->id, 'revision' => $session->revision]);

        $fresh = $session->fresh();
        expect($stored($session))->toBe([
            'phase' => $bodies[$name]['phase'],
            'reason' => $bodies[$name]['reason'],
            'shown' => $bodies[$name]['shown'],
            'restarts' => $bodies[$name]['restarts'],
            'active_slot' => $want['active'] ? LiveSession::ACTIVE_SLOT : null,
            'confirmed_revision' => $session->revision,
        ], $name)
            ->and($fresh->encoder)->toEqual($bodies[$name]['encoder'])
            ->and($fresh->first_frame_at?->getTimestampMs())->toBe($want['first_frame'], $name)
            ->and($fresh->state())->toBe($want['state'], $name)
            ->and($fresh->viewersSee())->toBe($want['viewers'], $name)
            ->and($fresh->room_state)->toBeNull($name);
    }

    $session = liveRoomSession();
    $session->forceFill(['room_choice' => $bodies['on_air']['room']['choice']])->save();

    foreach ($rooms as $name => $viewers) {
        $post($name, ['session_id' => $session->id]);

        $fresh = $session->fresh();
        expect($fresh->room_state)->toBe($bodies[$name]['room']['state'], $name)
            ->and($fresh->shown)->toBe($bodies[$name]['shown'], $name)
            ->and($fresh->viewersSee())->toBe($viewers, $name)
            ->and($fresh->state())->toBe('on_air', $name)
            ->and($fresh->sound_on_air)->toBe($bodies[$name]['sound'], $name);
    }
});

it('keeps room for the supervisor when others on its address use up theirs', function (): void {
    $url = '/api/live/internal/desired';

    foreach (range(1, 300) as $call) {
        $this->getJson($url, liveHeaders('wrong-'.$call))->assertForbidden();
    }

    $this->getJson($url, liveHeaders('wrong'))->assertTooManyRequests();
    $this->getJson($url)->assertTooManyRequests();
    $this->getJson($url, liveHeaders())->assertOk();
});
