<?php

use App\Exceptions\LiveBroadcastRefused;
use App\Filament\Pages\LiveBroadcast;
use App\Models\AdminAuditLog;
use App\Models\ContentSet;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Games\GameContentService;
use App\Services\Live\LiveBroadcastService;
use App\Services\Live\LiveGameClient;
use App\Services\Live\LiveMatch;
use App\Services\Live\LiveSignedCall;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

beforeEach(function (): void {
    liveEnable();
    $this->admin = liveAdmin();
    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel('admin');
    $this->live = app(LiveBroadcastService::class);
});

function liveRefusedWith(Closure $action): ?string
{
    try {
        $action();
    } catch (LiveBroadcastRefused $refusal) {
        return $refusal->reason;
    }

    return null;
}

function livePutOnAir(string $room = LIVE_TEST_ROOM, ?string $people = LIVE_TEST_PEOPLE): LiveSession
{
    return app(LiveBroadcastService::class)->putOnAir(test()->admin, $room, $people);
}

function liveRoomReport(LiveSession $session, string $shown, string $state, array $overrides = []): void
{
    $session = $session->fresh();
    $report = liveReport($session, ['version' => 2, 'shown' => $shown, 'room' => ['choice' => $session->room_choice, 'state' => $state], ...$overrides]);

    test()->postJson('/api/live/internal/report', $report, liveHeaders())->assertOk();
}

it('signs a request and checks a reply as the contract says', function (): void {
    config()->set('live.secret', str_repeat('0123456789abcdef', 2));
    $call = LiveSignedCall::make(LiveSignedCall::GAME_LABEL, 'POST', '/internal/live/v2/rooms', ['user_id' => 7]);
    $known = (new ReflectionClass(LiveSignedCall::class))->newInstanceWithoutConstructor();
    $parts = [
        'key' => hash_hmac('sha256', 'live-game:v2', str_repeat('0123456789abcdef', 2), true),
        'method' => 'POST', 'path' => '/internal/live/v2/rooms', 'body' => '{"user_id":7}',
        'time' => '1798400000000', 'nonce' => '00112233445566778899aabbccddeeff',
    ];
    foreach ($parts as $name => $value) {
        (new ReflectionProperty(LiveSignedCall::class, $name))->setValue($known, $value);
    }

    expect((new ReflectionProperty(LiveSignedCall::class, 'key'))->getValue($call))->toBe($parts['key'])
        ->and((new ReflectionProperty(LiveSignedCall::class, 'body'))->getValue($call))->toBe($parts['body']);

    $signature = '19d44254fcda90290b00fd7ec17f53d5a393d00ad2ece000ceab54f4a22be8e9';
    Http::fake(['*' => Http::sequence()
        ->push('{"rooms":[]}', 200, ['X-Live-Signature' => $signature])
        ->push('{"rooms":[]}', 200, ['X-Live-Signature' => strrev($signature)])
        ->push('{"rooms":[]}', 201, ['X-Live-Signature' => $signature])
        ->push('{"rooms":[1]}', 200, ['X-Live-Signature' => $signature])
        ->push('{"rooms":[]}')]);
    $accepted = array_map(fn (): bool => $known->accept($known->send(Http::createPendingRequest(), 'http://127.0.0.1:3100', 1)) !== null, range(1, 5));

    expect($accepted)->toBe([true, false, false, false, false]);
    Http::assertSent(fn (Request $request): bool => $request->header('X-Live-Signature') === ['2829ab456acc53ed517ac5c1f048bf53f14b41b5c546be75c14fce286f39d47a']
        && $request->body() === '{"user_id":7}');
});

it('starts a real match only with a ready service', function (?Closure $state, ?string $refusal, ?Closure $health = null): void {
    liveChannel();
    liveGame(null, state: $state, health: $health);

    expect(liveRefusedWith(fn () => $this->live->start($this->admin, 'uz', 30, 'room')))->toBe($refusal)
        ->and(LiveSession::query()->count())->toBe($refusal === null ? 1 : 0);

    if ($refusal === null) {
        expect($this->live->desired()['session'])->toMatchArray([
            'source' => 'room', 'revision' => 1, 'room' => ['choice' => 0, 'mark' => null, 'people' => null, 'caption' => null],
        ]);
    }
})->with([
    'ready' => [null, null],
    'no sound' => [fn (Request $request) => liveSigned(['version' => 2, 'sound' => false, 'game' => true])($request), 'sound_missing'],
    'no game server' => [fn (Request $request) => liveSigned(['version' => 2, 'sound' => true, 'game' => false])($request), 'game_unreachable'],
    'another version' => [fn (Request $request) => liveSigned(['version' => 1, 'sound' => true, 'game' => true])($request), 'service_old'],
    'not signed' => [fn () => Http::response(['version' => 2, 'sound' => true, 'game' => true]), 'service_unreachable'],
    'an old service' => [fn () => Http::response('', 403), 'service_old', fn () => Http::response(['ok' => true])],
    'a new service that refuses' => [fn () => Http::response('', 403), 'service_unreachable', fn () => Http::response(['ok' => true, 'version' => 2])],
]);

it('puts exactly the shown match on air in one step', function (): void {
    $session = liveRoomSession();
    $order = null;
    liveGame(liveMatchData(), control: function (Request $request) use (&$order) {
        $order = $request->data()['session'];

        return liveSigned(['applied' => true, 'shown' => 'game'])($request);
    });

    $result = livePutOnAir();

    expect($order)->toMatchArray(['id' => $session->id, 'revision' => 2, 'source' => 'room', 'room' => [
        'choice' => 1, 'mark' => LIVE_TEST_ROOM, 'people' => LIVE_TEST_PEOPLE, 'caption' => null,
    ]])
        ->and($result->isConfirmed())->toBeTrue()
        ->and($result->picture_revision)->toBe(2)
        ->and($this->live->desired()['session'])->toEqual($order);

    $off = $this->live->takeOffAir($this->admin);
    expect($off->only(['revision', 'picture_revision', 'room_choice', 'room_mark', 'room_people']))
        ->toBe(['revision' => 3, 'picture_revision' => 3, 'room_choice' => 2, 'room_mark' => null, 'room_people' => null])
        ->and($this->live->takeOffAir($this->admin)->revision)->toBe(3);
});

it('refuses a match that is not the one on the screen', function (array|false|null $room, string $refusal): void {
    $session = liveRoomSession();
    liveGame($room);
    $before = $session->fresh()->getAttributes();

    expect(liveRefusedWith(fn () => livePutOnAir()))->toBe($refusal)
        ->and($session->fresh()->getAttributes())->toBe($before)
        ->and(liveCallsTo('/control'))->toBe(0);
})->with([
    'other people' => [fn () => liveMatchData(['people' => str_repeat('3', 32)]), 'people_changed'],
    'the guest left' => [fn () => liveMatchData(['people' => null, 'guest' => null]), 'people_changed'],
    'a question too long' => [fn () => liveMatchData(['too_long' => [3]]), 'too_long'],
    'another room' => [fn () => liveMatchData(['room' => str_repeat('4', 32)]), 'room_gone'],
    'closed' => [false, 'room_gone'],
    'no answer' => [null, 'game_unreachable'],
]);

it('refuses a match nobody could see on the screen', function (): void {
    liveRoomSession();
    liveGame(liveMatchData(['people' => null, 'guest' => null]));

    expect(liveRefusedWith(fn () => livePutOnAir(people: null)))->toBe('no_guest')
        ->and(liveRefusedWith(fn () => livePutOnAir('')))->toBe('room_gone');
});

it('takes an answer of the game server only with its signature', function (Closure $answer): void {
    liveRoomSession();
    liveGame($answer);

    expect(liveRefusedWith(fn () => livePutOnAir()))->toBe('game_unreachable');
})->with([
    'none' => [fn () => fn () => Http::response(['room' => liveMatchData()])],
    'of the other port' => [fn () => liveSigned(['room' => liveMatchData()])],
    'a 404 without one' => [fn () => fn () => Http::response(['error' => 'room_gone'], 404)],
]);

it('does not put a match on air while a stop is under way', function (string $moment): void {
    $session = liveRoomSession();
    liveGame(function (Request $request) use ($moment) {
        $moment === 'between' && LiveSession::query()->active()->sole()->update(['desired' => 'off', 'revision' => 2]);

        return liveSigned(['room' => liveMatchData()], label: 'live-game:v2')($request);
    });
    $moment === 'before' && $this->live->stop($this->admin);

    expect(liveRefusedWith(fn () => livePutOnAir()))->toBe('stopping')
        ->and($session->fresh()->only(['desired', 'revision', 'room_mark', 'room_choice']))
        ->toBe(['desired' => 'off', 'revision' => 2, 'room_mark' => null, 'room_choice' => 0]);
})->with(['before', 'between']);

it('refuses a match after the switch, the clock and in a bot show', function (Closure $change, string $refusal): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    $change($session);

    foreach ([fn () => livePutOnAir(), fn () => $this->live->takeOffAir($this->admin), fn () => $this->live->saveCaption($this->admin, 'Final')] as $action) {
        expect(liveRefusedWith($action))->toBe($refusal);
    }
    expect($session->fresh()->revision)->toBe(1);
})->with([
    'switched off' => [fn () => config()->set('live.enabled', false), 'disabled'],
    'time over' => [fn (LiveSession $session) => $session->update(['ends_at' => now()->subSecond()]), 'stopping'],
    'bot show' => [fn (LiveSession $session) => $session->update(['source' => 'demo']), 'not_room'],
    'no broadcast' => [fn (LiveSession $session) => $session->update(['active_slot' => null]), 'not_active'],
]);

it('keeps the last of two choices made by two administrators at once', function (): void {
    $session = liveRoomSession();
    $other = ['room' => str_repeat('5', 32), 'people' => str_repeat('6', 32)];
    $second = liveAdmin();
    $asked = 0;
    $rooms = [];
    liveGame(function (Request $request) use (&$asked, $other, $second) {
        if (++$asked === 1) {
            app(LiveBroadcastService::class)->putOnAir($second, $other['room'], $other['people']);
        }

        return liveSigned(['room' => liveMatchData($request->data()['room'] === LIVE_TEST_ROOM ? [] : $other)], label: 'live-game:v2')($request);
    }, control: function (Request $request) use (&$rooms) {
        $order = $request->data()['session'];
        $rooms[] = [$order['revision'], $order['room']['choice'], $order['room']['mark']];

        return liveSigned(['applied' => true, 'shown' => 'game'])($request);
    });

    livePutOnAir();

    expect($rooms)->toBe([[2, 1, $other['room']], [3, 2, LIVE_TEST_ROOM]])
        ->and($session->fresh()->only(['room_mark', 'room_people', 'room_choice', 'revision', 'confirmed_revision']))
        ->toBe(['room_mark' => LIVE_TEST_ROOM, 'room_people' => LIVE_TEST_PEOPLE, 'room_choice' => 2, 'revision' => 3, 'confirmed_revision' => 3]);
});

it('keeps the confirmation of the poll when the answer of the fast command is late', function (): void {
    $session = liveRoomSession();
    liveGame(liveMatchData(), control: function (Request $request) use ($session) {
        liveRoomReport($session, 'game', 'on_air');
        LiveSession::query()->whereKey($session->id)->update(['revision' => 3, 'hidden' => true, 'picture_revision' => 3]);
        liveRoomReport($session, 'card', 'on_air');

        return liveSigned(['applied' => true, 'shown' => 'game'])($request);
    });

    livePutOnAir();

    expect($session->fresh()->only(['confirmed_revision', 'shown', 'room_state']))
        ->toBe(['confirmed_revision' => 3, 'shown' => 'card', 'room_state' => 'on_air'])
        ->and($session->fresh()->isConfirmed())->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'live.on_air')->sole()->context['result'])->toBe('not_confirmed');
});

it('does not take a report about an older choice for the new match', function (): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    livePutOnAir();
    liveRoomReport($session, 'game', 'on_air');
    expect($session->fresh()->isConfirmed())->toBeTrue()->and($session->fresh()->room_state)->toBe('on_air');

    livePutOnAir();
    expect($session->fresh()->room_state)->toBeNull()->and($session->fresh()->isConfirmed())->toBeFalse();
    liveRoomReport($session, 'game', 'on_air', ['revision' => 2, 'room' => ['choice' => 1, 'state' => 'on_air']]);
    expect($session->fresh()->room_state)->toBeNull()->and($session->fresh()->isConfirmed())->toBeFalse();
    liveRoomReport($session, 'waiting', 'opening');
    liveRoomReport($session, 'game', 'gone', ['revision' => 2, 'room' => ['choice' => 2, 'state' => 'gone']]);
    expect($session->fresh()->only(['room_state', 'shown', 'confirmed_revision']))
        ->toBe(['room_state' => 'opening', 'shown' => 'waiting', 'confirmed_revision' => 3]);
});

it('confirms a caption with the match and asks for a new proof after hide and show', function (): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    $confirmed = fn (): bool => $session->fresh()->isConfirmed();
    liveRoomReport($session, 'waiting', 'empty');
    expect($confirmed())->toBeTrue();

    livePutOnAir();
    liveRoomReport($session, 'waiting', 'opening');
    expect($confirmed())->toBeFalse();
    liveRoomReport($session, 'game', 'on_air');
    expect($confirmed())->toBeTrue();

    $this->live->saveCaption($this->admin, 'Yarim final');
    expect($session->fresh()->only(['revision', 'picture_revision', 'caption', 'room_choice']))
        ->toBe(['revision' => 3, 'picture_revision' => 2, 'caption' => 'Yarim final', 'room_choice' => 1])
        ->and($confirmed())->toBeTrue();

    $this->live->hide($this->admin);
    expect($confirmed())->toBeFalse();
    $this->live->saveCaption($this->admin, 'Final');
    expect($confirmed())->toBeFalse()->and($session->fresh()->picture_revision)->toBe(4);
    liveRoomReport($session, 'card', 'on_air');
    expect($confirmed())->toBeTrue();

    $this->live->resume($this->admin);
    expect($confirmed())->toBeFalse()->and($session->fresh()->picture_revision)->toBe(6);
    liveRoomReport($session, 'card', 'on_air');
    expect($confirmed())->toBeFalse();
    liveRoomReport($session, 'game', 'on_air');
    expect($confirmed())->toBeTrue();
});

it('asks for the game in the present picture', function (array $stored, bool $confirmed): void {
    $session = liveRoomSession();
    $session->update(['room_mark' => LIVE_TEST_ROOM, 'room_people' => LIVE_TEST_PEOPLE, 'revision' => 5, 'picture_revision' => 4, ...$stored]);

    expect($session->fresh()->isConfirmed())->toBe($confirmed);
})->with([
    'shown' => [['confirmed_revision' => 4, 'game_revision' => 4, 'shown' => 'game'], true],
    'shown before' => [['confirmed_revision' => 5, 'game_revision' => 4, 'shown' => 'waiting'], false],
    'proof of an earlier picture' => [['confirmed_revision' => 5, 'game_revision' => 3, 'shown' => 'game'], false],
    'not acknowledged' => [['confirmed_revision' => 3, 'game_revision' => 3, 'shown' => 'game'], false],
]);

it('gives the end by the clock, the switch and the button a new picture revision', function (Closure $end): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    $this->live->saveCaption($this->admin, 'Final');
    $end($this->live, $this->admin, $session);

    expect($session->fresh()->only(['desired', 'revision', 'picture_revision']))->toBe(['desired' => 'off', 'revision' => 3, 'picture_revision' => 3]);
})->with([
    'clock' => [function (LiveBroadcastService $live, User $admin, LiveSession $session): void {
        $session->update(['ends_at' => now()->subSecond()]);
        $live->reconcile();
    }],
    'switch' => [function (LiveBroadcastService $live): void {
        config()->set('live.enabled', false);
        $live->reconcile();
    }],
    'button' => [fn (LiveBroadcastService $live, User $admin) => $live->stop($admin)],
]);

it('stores a waiting picture of the bot show as unknown', function (): void {
    $session = liveSession();
    $this->postJson('/api/live/internal/report', liveReport($session, ['version' => 2, 'shown' => 'waiting', 'room' => null]), liveHeaders())->assertOk();

    expect($session->fresh()->shown)->toBeNull()->and($session->fresh()->viewersSee())->toBe('unknown')
        ->and($session->fresh()->phase)->toBe('live');

    foreach ([['shown' => 'stage'], ['room' => ['choice' => -1]], ['room' => ['choice' => 1, 'state' => 'ON AIR']], ['room' => 'x']] as $wrong) {
        $this->postJson('/api/live/internal/report', liveReport($session, $wrong), liveHeaders())->assertUnprocessable();
    }
});

it('walks from the list to the air and shows the new names after a change', function (): void {
    $session = liveRoomSession();
    liveRoomReport($session, 'waiting', 'empty');
    liveGame(liveMatchData(), [liveMatchData(['questions' => []])], liveSigned(['applied' => true, 'shown' => 'game']));

    $page = Livewire::test(LiveBroadcast::class)
        ->assertSee(__('admin.live_broadcast.match.situations.empty.title'))
        ->assertSee('Oydinoy Sinovova')
        ->assertDontSee('Yaponiya poytaxti qaysi?')
        ->call('chooseRoom', LIVE_TEST_ROOM)
        ->assertSee('Yaponiya poytaxti qaysi?')
        ->assertSee(__('admin.live_broadcast.match.private_help'))
        ->mountAction('putOnAir')
        ->assertMountedActionModalSee(['Oydinoy Sinovova', 'Temurbek Sinovov', 'Poytaxtlar', __('admin.live_broadcast.confirm.put_on_air_children'), __('admin.live_broadcast.confirm.put_on_air_body')])
        ->assertMountedActionModalSeeHtml('data-live-lock="2000"');

    $people = str_repeat('7', 32);
    $guest = ['name' => 'Sherzod Boshqayev', 'connected' => true, 'bot' => false];
    liveGame(liveMatchData(['people' => $people, 'guest' => $guest]), [], liveSigned(['applied' => true, 'shown' => 'game']));
    $page->call('$refresh')
        ->assertSee('Temurbek Sinovov')
        ->assertSee('Sherzod Boshqayev')
        ->callMountedAction()
        ->assertNotified(__('admin.live_broadcast.refusals.people_changed'))
        ->assertSee(__('admin.live_broadcast.match.notices.people_changed'))
        ->assertSee('Sherzod Boshqayev')
        ->assertDontSee('Temurbek Sinovov');
    expect($session->fresh()->room_mark)->toBeNull();

    $page->callAction('putOnAir')
        ->assertNotified(__('admin.live_broadcast.done.put_on_air'))
        ->assertSee(__('admin.live_broadcast.match.chosen'))
        ->assertDontSee(__('admin.live_broadcast.match.notices.people_changed'));
    expect($session->fresh()->room_people)->toBe($people);

    $page->callAction('takeOffAir')->assertSee(__('admin.live_broadcast.match.situations.empty.title'));
    expect($session->fresh()->room_mark)->toBeNull();
});

it('names the state of the match and the next step', function (string $state): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    livePutOnAir();
    liveRoomReport($session, $state === 'on_air' ? 'game' : 'waiting', $state);
    $shown = $state === 'empty' ? 'opening' : ($state === 'something_new' ? 'unknown' : $state);

    Livewire::test(LiveBroadcast::class)
        ->assertSee(__('admin.live_broadcast.match.situations.'.$shown.'.title'))
        ->assertSee(__('admin.live_broadcast.match.situations.'.$shown.'.help'))
        ->assertSee(__('admin.live_broadcast.viewers.'.($state === 'on_air' ? 'game' : 'waiting')))
        ->assertDontSee(__('admin.live_broadcast.notices.not_confirmed_body'));
})->with([...LiveSession::ROOM_STATES, 'something_new']);

it('says what viewers see of a hidden match', function (string $state, string $title): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    livePutOnAir();
    $this->live->hide($this->admin);
    liveRoomReport($session, 'game', $state);

    $page = Livewire::test(LiveBroadcast::class)
        ->assertSee(__('admin.live_broadcast.match.situations.'.$title.'.title'))
        ->assertDontSee(__('admin.live_broadcast.match.sees.card'))
        ->assertSee(__('admin.live_broadcast.notices.not_confirmed_body'));

    liveRoomReport($session, 'card', $state);
    $page->call('$refresh')
        ->assertSee(__('admin.live_broadcast.match.sees.card'))
        ->assertDontSee(__('admin.live_broadcast.match.sees.waiting'))
        ->assertDontSee(__('admin.live_broadcast.match.situations.on_air.title'))
        ->assertDontSee(__('admin.live_broadcast.notices.not_confirmed_body'));
})->with([['on_air', 'hidden'], ['opening', 'hidden'], ['people_changed', 'people_changed'], ['gone', 'gone']]);

it('takes only a room the page offered', function (mixed $room): void {
    liveRoomSession();
    liveGame(liveMatchData());

    Livewire::test(LiveBroadcast::class)->call('chooseRoom', $room)->assertSet('match', null);
    expect(liveCallsTo('/internal/live/v2/room'))->toBe(0);
})->with([LIVE_TEST_ROOM, '', null, [['x']]]);

it('searches by PIN at most ten times a minute for one administrator', function (): void {
    liveRoomSession();
    liveGame(false);
    $page = Livewire::test(LiveBroadcast::class);

    foreach (['12345', '1234567', 'abcdef', '', null, ['1']] as $wrong) {
        $page->call('findMatch', $wrong)->assertSet('matchNotice', 'pin_invalid');
    }
    expect(liveCallsTo('/internal/live/v2/room'))->toBe(0);

    foreach (range(1, 10) as $ignored) {
        $page->call('findMatch', '481516')->assertSet('matchNotice', 'pin_unknown');
    }
    $page->call('findMatch', '481516')->assertSet('matchNotice', 'too_many_searches');
    expect(liveCallsTo('/internal/live/v2/room'))->toBe(10)
        ->and(RateLimiter::tooManyAttempts('live-match-search:'.liveAdmin()->getKey(), 10))->toBeFalse();

    $this->travel(61)->seconds();
    liveGame(liveMatchData());
    $page->call('findMatch', '481516')->assertSet('matchNotice', null)->assertSee('Temurbek Sinovov');
});

it('keeps the PIN, the names and the marks out of logs, audit, notices and exceptions', function (): void {
    $written = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$written): void {
        $written[] = $event->message.json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    $session = liveRoomSession();
    $changed = liveMatchData(['people' => str_repeat('7', 32)]);
    liveGame(liveMatchData(), [liveMatchData()], liveSigned(['applied' => true, 'shown' => 'game']));
    $page = Livewire::test(LiveBroadcast::class)->call('findMatch', '481516')->callAction('putOnAir');
    expect($session->fresh()->room_mark)->toBe(LIVE_TEST_ROOM);
    $page->set('caption', 'Oydinoy finali')->call('saveCaption');
    $page->mountAction('putOnAir');
    liveGame($changed, null);
    $page->callMountedAction();
    liveGame(null, null);
    $page->call('findMatch', '481516')->callAction('takeOffAir');
    app(NotificationMailbox::class)->flush();
    $written[] = json_encode(app(NotificationMailbox::class)->pull());
    $written[] = AdminAuditLog::query()->get()->toJson();
    $written[] = json_encode(session()->all(), JSON_PARTIAL_OUTPUT_ON_ERROR);

    foreach (['481516', LIVE_TEST_ROOM, LIVE_TEST_PEOPLE, str_repeat('7', 32), 'Oydinoy', 'Temurbek', 'Poytaxtlar', 'Yaponiya', 'Tokio'] as $private) {
        expect(implode("\n", $written))->not->toContain($private);
    }
    expect($page->html())->not->toContain('481516')
        ->and(json_encode($page->snapshot))->not->toContain('481516')
        ->and(AdminAuditLog::query()->whereIn('action', ['live.on_air', 'live.caption_saved', 'live.off_air'])->count())->toBe(4)
        ->and(AdminAuditLog::query()->where('action', 'live.match_looked_up')->count())->toBe(2);
});

it('does not name the match in the error of a failed write', function (): void {
    liveRoomSession();
    liveGame(liveMatchData());
    LiveSession::saving(fn (LiveSession $session) => throw new QueryException('mysql', 'update live_sessions set room_mark = ?', [$session->room_mark], tap(new PDOException('gone away'), fn (PDOException $error) => $error->errorInfo = ['HY000', 1205, LIVE_TEST_ROOM])));

    try {
        livePutOnAir();
        $error = null;
    } catch (Throwable $exception) {
        $error = $exception;
    } finally {
        LiveSession::flushEventListeners();
    }

    expect($error)->toBeInstanceOf(RuntimeException::class)
        ->and((string) $error)->not->toContain(LIVE_TEST_ROOM)->toContain('live_sessions was not saved')->toContain('driver code 1205');
});

it('asks the game server only while a real match broadcast runs', function (Closure $change, int $calls): void {
    $session = liveRoomSession();
    $change($session);
    liveGame(liveMatchData());

    Livewire::test(LiveBroadcast::class)->call('$refresh');
    expect(liveCallsTo('/internal/live/v2/rooms'))->toBe($calls);
})->with([
    'running' => [fn () => null, 2],
    'bot show' => [fn (LiveSession $session) => $session->update(['source' => 'demo']), 0],
    'stopping' => [fn (LiveSession $session) => $session->update(['desired' => 'off']), 0],
    'over' => [fn (LiveSession $session) => $session->update(['active_slot' => null]), 0],
    'switched off' => [fn () => config()->set('live.enabled', false), 0],
]);

it('leaves a silent game server alone for ten seconds and keeps the last names', function (): void {
    liveRoomSession();
    liveGame(liveMatchData(), [liveMatchData()]);
    $page = Livewire::test(LiveBroadcast::class)->call('chooseRoom', LIVE_TEST_ROOM);

    liveGame(null, null);
    foreach (range(1, 4) as $ignored) {
        $page->call('$refresh');
    }
    $page->assertSee(__('admin.live_broadcast.match.silent'))->assertSee('Temurbek Sinovov');
    expect(liveCallsTo('/internal/live/v2/rooms'))->toBe(1);

    $page->call('findMatch', '481516')->assertSet('matchNotice', 'game_unreachable');
    expect(liveCallsTo('/internal/live/v2/room'))->toBe(2)->and(liveCallsTo('/internal/live/v2/rooms'))->toBe(1);

    $this->travel(11)->seconds();
    $page->call('$refresh');
    expect(liveCallsTo('/internal/live/v2/rooms'))->toBe(2);
});

it('asks the game server once for each request of the page', function (): void {
    liveRoomSession();
    liveGame(liveMatchData(), [liveMatchData()], liveSigned(['applied' => true, 'shown' => 'game']));
    $page = Livewire::test(LiveBroadcast::class);

    foreach ([fn () => $page->call('findMatch', '481516'), fn () => $page->call('chooseRoom', LIVE_TEST_ROOM)] as $press) {
        liveCallsTo(null);
        $press();
        expect([liveCallsTo('/internal/live/v2/room'), liveCallsTo('/internal/live/v2/rooms')])->toBe([1, 0]);
    }

    $page->mountAction('putOnAir');
    liveCallsTo(null);
    $page->callMountedAction();
    expect([liveCallsTo('/internal/live/v2/room'), liveCallsTo('/internal/live/v2/rooms')])->toBe([1, 0]);
});

it('gives a slow game server a rest even when it answers', function (): void {
    liveRoomSession();
    liveGame(null, function (Request $request) {
        usleep(550000);

        return liveSigned(['rooms' => []], label: 'live-game:v2')($request);
    });

    expect(app(LiveGameClient::class)->look(1, []))->toBe(['rooms' => [], 'matches' => []])
        ->and(app(LiveGameClient::class)->look(1, []))->toBeNull()
        ->and(Cache::has('live:game:rest'))->toBeTrue();
});

it('reads the privacy of a set from its own table and warns about pictures', function (?array $set, string $image, bool $private, bool $onAir): void {
    config()->set('app.url', 'https://site.example');
    $id = $set === null ? 987654 : ContentSet::query()->forceCreate([
        'public_id' => (string) Str::ulid(), 'title' => 'Poytaxtlar', 'slug' => 'poytaxtlar', 'type' => GameContentService::SET_TYPE, 'status' => 'published',
        'owner_id' => $this->admin->id, 'language' => 'uz', ...$set,
    ])->getKey();
    $match = LiveMatch::fromReply(liveMatchData(['subject' => ['id' => $id, 'name' => 'Poytaxtlar'], 'questions' => [[
        'number' => 1, 'text' => 'T', 'options' => ['A', 'B'], 'correct' => 'B', 'image_url' => $image, 'image_unavailable' => false,
    ]]]));

    expect($match->summary()['private'])->toBe($private)
        ->and($match->questions()[0]['on_air'])->toBe($onAir)
        ->and($match->questions()[0]['options'])->toBe([['text' => 'A', 'correct' => false], ['text' => 'B', 'correct' => true]]);
})->with([
    'public' => [['visibility' => 'public'], '/game-media/1.jpg', false, true],
    'private, own host' => [['visibility' => 'private'], '/game-media/1.jpg', true, false],
    'public, own address' => [['visibility' => 'public'], 'https://site.example/1.jpg', false, true],
    'public, other host' => [['visibility' => 'public'], 'https://pictures.example/1.jpg', false, false],
    'public, a name that only begins alike' => [['visibility' => 'public'], 'https://cdn.edugames.uz.example/1.jpg', false, false],
    'private, own address' => [['visibility' => 'private'], 'https://site.example/1.jpg', true, false],
    'private, other host' => [['visibility' => 'private'], 'https://pictures.example/1.jpg', true, false],
    'private, page host' => [['visibility' => 'private'], 'https://CDN.edugames.uz/1.jpg', true, true],
    'unknown set, page host' => [null, 'https://cdn.edugames.uz/1.jpg', true, true],
    'unlisted word' => [['visibility' => 'link'], '/game-media/1.jpg', true, false],
    'unknown set' => [null, '/game-media/1.jpg', true, false],
]);

it('refuses every match action without the permission and while acting for another user', function (string $call): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    $run = function () use ($call): void {
        $page = new LiveBroadcast;
        $page->match = [];
        match ($call) {
            'put_on_air' => (new ReflectionMethod($page, 'putAskedOnAir'))->invoke($page),
            'take_off_air' => $page->getAction('takeOffAir')->call(),
            'save_caption' => $page->saveCaption(),
            'set_sound' => $page->setSound('music', false),
            'find_match' => $page->findMatch('481516'),
            'choose_room' => $page->chooseRoom(LIVE_TEST_ROOM),
        };
    };

    $this->actingAs(liveAdmin(['admin_access']), 'admin');
    expect($run)->toThrow(HttpException::class);

    $this->actingAs($this->admin, 'admin');
    $this->mock(AdminImpersonationService::class, function ($mock): void {
        $mock->shouldReceive('isActive')->andReturn(true);
        $mock->shouldReceive('impersonator')->andReturn($this->admin);
    });
    request()->setLaravelSession(session()->driver());
    expect($run)->toThrow(HttpException::class);

    expect($session->fresh()->revision)->toBe(1)->and(liveCallsTo('/internal/live/v2/room'))->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_critical_action_blocked')->sole()->context['action'])->toBe('live.'.$call);
})->with(['put_on_air', 'take_off_air', 'save_caption', 'set_sound', 'find_match', 'choose_room']);

it('cleans and limits the caption', function (string $given, ?string $stored, ?string $error): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());

    Livewire::test(LiveBroadcast::class)->set('caption', $given)->call('saveCaption')->assertSet('captionError', $error);
    expect($session->fresh()->caption)->toBe($stored);
})->with([
    'plain' => ['  Yarim   final ', 'Yarim final', null],
    'control characters' => ["Fi\u{202E}nal\n\x07", 'Fi nal', null],
    'empty' => [' ', null, null],
    'sixty' => [str_repeat('a', 60), str_repeat('a', 60), null],
    'sixty-one' => [str_repeat('a', 61), null, 'caption_long'],
    'thirty-one pairs' => [str_repeat("\u{1F600}", 31), null, 'caption_long'],
]);

it('offers a real match first and refuses a missing kind', function (): void {
    liveChannel();
    liveGame(null);

    Livewire::test(LiveBroadcast::class)
        ->mountAction('start')
        ->assertActionDataSet(['source' => 'room'])
        ->setActionData(['source' => null])
        ->callMountedAction()
        ->assertHasActionErrors(['source']);
    expect(liveRefusedWith(fn () => $this->live->start($this->admin, 'uz', 30, '')))->toBe('invalid_source')
        ->and(LiveSession::query()->count())->toBe(0);

    Livewire::test(LiveBroadcast::class)->callAction('start');
    expect(LiveSession::query()->sole()->source)->toBe('room');
});

it('takes the hosts of a broadcast page from the settings', function (string $hosts, array $visible): void {
    config()->set('live.page_hosts', $hosts);
    $seen = fn (string $image): bool => LiveMatch::fromReply(liveMatchData(['questions' => [['number' => 1, 'image_url' => $image]]]))->questions()[0]['on_air'];

    expect(array_map($seen, ['https://cdn.edugames.uz/1.jpg', 'https://media.example/1.jpg', '/1.jpg']))->toBe($visible);
})->with([
    'two' => ['cdn.edugames.uz, Media.example', [true, true, false]],
    'none' => ['', [false, false, false]],
]);

it('has every new text in both languages of the panel', function (string $locale): void {
    $keys = [
        ...array_map(fn (string $state): string => 'match.situations.'.$state.'.title', [...LiveSession::ROOM_STATES, 'unknown', 'hidden', 'not_reaching']),
        ...array_map(fn (string $state): string => 'match.situations.'.$state.'.help', [...LiveSession::ROOM_STATES, 'unknown', 'hidden', 'not_reaching']),
        ...array_map(fn (string $shown): string => 'match.sees.'.$shown, ['waiting', 'card', 'nothing', 'unknown']),
        ...array_map(fn (string $text): string => 'match.'.$text, ['names_unknown', 'not_on_air', 'viewed', 'choose_other', 'rooms_unknown', 'take_off_help', 'take_off_help_hidden']),
        'match.situations.not_reaching.help_wait', 'match.situations.people_changed.help_elsewhere', 'match.situations.page_lost.help_elsewhere',
        'match.notices.room_gone', 'match.notices.room_closed',
        ...array_map(fn (string $text): string => 'confirm.'.$text, [
            'put_on_air_replaces', 'put_on_air_replaces_named', 'put_on_air_caption', 'put_on_air_caption_unsaved',
            'resume_match', 'resume_unnamed', 'resume_waiting',
        ]),
        'connection.match_unknown', 'overtaken', 'actions.put_on_air_again',
        ...array_map(fn (string $reason): string => 'refusals.'.$reason, [
            'invalid_source', 'service_unreachable', 'service_old', 'sound_missing', 'game_unreachable', 'not_room',
            'room_gone', 'no_guest', 'people_changed', 'too_long', 'not_active', 'stopping', 'disabled',
            'sound_old', 'sound_silent', 'invalid_sound',
        ]),
        ...array_map(fn (string $text): string => 'sound.'.$text, ['title', 'music', 'effects', 'help', 'saved', 'on_air', 'quiet', 'late']),
        'viewers.waiting', 'done.put_on_air_hidden', 'pending.put_on_air_hidden', 'pending.take_off_air',
    ];
    foreach ($keys as $key) {
        expect(Lang::hasForLocale('admin.live_broadcast.'.$key, $locale))->toBeTrue($key);
    }
    expect(Lang::hasForLocale('admin.audit.summaries.live_match_looked_up', $locale))->toBeTrue()
        ->and(trans('admin.audit.actions', [], $locale))->toHaveKey('live.match_looked_up');
    foreach (['on_air', 'off_air', 'caption_saved', 'sound_saved'] as $action) {
        expect(trans('admin.audit.actions', [], $locale))->toHaveKey('live.'.$action);
        foreach (['', '_refused', '_not_confirmed'] as $outcome) {
            expect(Lang::hasForLocale('admin.audit.summaries.live_'.$action.$outcome, $locale))->toBeTrue($action.$outcome);
        }
    }
})->with(['uz', 'en']);

it('runs its migration again on a half changed table', function (): void {
    $migration = require database_path('migrations/2026_12_28_090000_add_room_choice_to_live_sessions_table.php');
    $columns = ['room_choice', 'room_mark', 'room_people', 'caption', 'room_state', 'picture_revision'];
    $migration->up();
    DB::statement('alter table live_sessions drop column caption');
    DB::statement('alter table live_sessions drop column picture_revision');
    $migration->up();

    expect(Schema::hasColumns('live_sessions', $columns))->toBeTrue()
        ->and(liveSession()->fresh()->only(['room_choice', 'picture_revision', 'caption']))->toBe(['room_choice' => 0, 'picture_revision' => 1, 'caption' => null]);
    $migration->down();
    expect(array_intersect($columns, Schema::getColumnListing('live_sessions')))->toBe([]);
});

function liveOtherMatch(array $overrides = []): array
{
    return liveMatchData([
        'room' => str_repeat('5', 32), 'people' => str_repeat('6', 32),
        'host' => ['name' => 'Madina Boshqayeva', 'connected' => true, 'bot' => false],
        'guest' => ['name' => 'Jasur Boshqayev', 'connected' => true, 'bot' => false],
        ...$overrides,
    ]);
}

function liveRooms(array ...$matches): Closure
{
    return function (Request $request) use ($matches) {
        $match = array_column($matches, null, 'room')[$request->data()['room'] ?? $matches[0]['room']] ?? null;

        return liveSigned($match === null ? ['error' => 'room_gone'] : ['room' => $match], $match === null ? 404 : 200, 'live-game:v2')($request);
    };
}

function liveOnAir(string $shown = 'game', string $state = 'on_air', array $overrides = []): LiveSession
{
    $session = liveRoomSession();
    liveGame(liveMatchData());
    livePutOnAir();
    liveRoomReport($session, $shown, $state, $overrides);

    return $session->fresh();
}

function liveText(string $key, array $replace = []): string
{
    return __('admin.live_broadcast.'.$key, $replace);
}

function liveSituation(Testable $page): string
{
    preg_match('/<div wire:key="live-situation".*?<p[^>]*id="live-take-off-help"/s', $page->html(), $found);

    return html_entity_decode($found[0] ?? '', ENT_QUOTES);
}

function liveFound(Testable $page): string
{
    preg_match('/<div class="admin-live-found".*?(?=<div class="admin-live-choose"|<form wire:key="live-caption-form")/s', $page->html(), $found);

    return html_entity_decode($found[0] ?? '', ENT_QUOTES);
}

it('writes its own choice and result when another command arrives before the answer', function (string $command, string $action): void {
    $session = liveOnAir();
    $second = liveAdmin();
    if ($command === 'resume') {
        $this->live->hide($this->admin);
        liveRoomReport($session, 'card', 'on_air');
    }
    $asked = 0;
    liveGame(liveRooms(liveMatchData(), liveOtherMatch()), control: function (Request $request) use (&$asked, $second, $command) {
        if (++$asked === 1) {
            $command === 'putOnAir' || $command === 'takeOffAir'
                ? app(LiveBroadcastService::class)->putOnAir($second, liveOtherMatch()['room'], liveOtherMatch()['people'])
                : app(LiveBroadcastService::class)->{$command === 'hide' ? 'resume' : 'hide'}($second);
        }

        return liveSigned(['applied' => true, 'shown' => $request->data()['session']['hidden'] ? 'card' : 'game'])($request);
    });
    AdminAuditLog::query()->delete();
    $choice = $session->fresh()->room_choice + (in_array($command, ['putOnAir', 'takeOffAir'], true) ? 1 : 0);

    $page = Livewire::test(LiveBroadcast::class)->callAction($command)
        ->assertNotified(liveText('overtaken'))
        ->assertSet('pendingNotice', null);

    $mine = AdminAuditLog::query()->where('actor_user_id', $this->admin->id)->where('action', 'live.'.$action)->sole()->context;
    $other = AdminAuditLog::query()->where('actor_user_id', $second->id)->sole()->context;

    expect([$mine['choice'], $mine['result']])->toBe([$choice, 'not_confirmed'])
        ->and($other['result'])->toBe('confirmed')
        ->and($session->fresh()->isConfirmed())->toBeTrue();
    $command === 'putOnAir' && $page->assertSet('matchNotice', 'replaced')->assertSee(liveText('match.names_unknown'))
        ->call('$refresh')->assertSee('Madina Boshqayeva va Jasur Boshqayev');
})->with([
    'put on air' => ['putOnAir', 'on_air'],
    'take off air' => ['takeOffAir', 'off_air'],
    'hide' => ['hide', 'hidden'],
    'show' => ['resume', 'resumed'],
]);

it('writes the choice of a command whose answer could not be stored', function (): void {
    liveRoomSession();
    liveGame(liveMatchData(), control: function (Request $request) {
        LiveSession::saving(fn () => throw new RuntimeException('not stored'));

        return liveSigned(['applied' => true, 'shown' => 'game'])($request);
    });

    try {
        expect(fn () => livePutOnAir())->toThrow(RuntimeException::class);
    } finally {
        LiveSession::flushEventListeners();
    }

    expect(AdminAuditLog::query()->where('action', 'live.on_air')->sole()->context)->toMatchArray(['choice' => 1, 'result' => 'not_confirmed']);
});

it('does not put a match on air in a broadcast that began during the check', function (): void {
    $session = liveRoomSession();
    liveGame(function (Request $request) use ($session) {
        $session->update(['active_slot' => null]);
        liveRoomSession();

        return liveSigned(['room' => liveMatchData()], label: 'live-game:v2')($request);
    });

    expect(liveRefusedWith(fn () => livePutOnAir()))->toBe('stopping')
        ->and(LiveSession::query()->whereNotNull('room_mark')->count())->toBe(0);
});

it('empties the marks when the broadcast ends and not when its end is ordered', function (Closure $end): void {
    $session = liveOnAir();
    $session->update(['caption' => 'Final']);
    $this->live->stop($this->admin);
    expect($session->fresh()->only(['room_mark', 'room_people']))->toBe(['room_mark' => LIVE_TEST_ROOM, 'room_people' => LIVE_TEST_PEOPLE]);

    $end($this->live, $session->fresh());

    expect($session->fresh()->only(['active_slot', 'room_mark', 'room_people', 'caption']))
        ->toBe(['active_slot' => null, 'room_mark' => null, 'room_people' => null, 'caption' => 'Final'])
        ->and($session->fresh()->ended_at)->not->toBeNull();
})->with([
    'reported' => [fn (LiveBroadcastService $live, LiveSession $session) => liveRoomReport($session, 'game', 'empty', ['phase' => 'ended'])],
    'lost' => [function (LiveBroadcastService $live): void {
        test()->travel(LiveSession::LOST_AFTER_MINUTES + 1)->minutes();
        $live->reconcile();
    }],
]);

it('gives rows of the previous release the starting values of the new columns', function (): void {
    $migration = require database_path('migrations/2026_12_28_090000_add_room_choice_to_live_sessions_table.php');
    $old = collect(liveSession()->fresh()->getAttributes())
        ->except(['id', 'active_slot', 'room_choice', 'room_mark', 'room_people', 'caption', 'room_state', 'picture_revision'])->all();
    $migration->down();
    $ids = [DB::table('live_sessions')->insertGetId($old)];
    $migration->up();
    $ids[] = DB::table('live_sessions')->insertGetId($old);

    foreach ($ids as $id) {
        expect(LiveSession::query()->findOrFail($id)->only(['room_choice', 'picture_revision', 'room_mark', 'room_people', 'caption', 'room_state']))
            ->toBe(['room_choice' => 0, 'picture_revision' => 1, 'room_mark' => null, 'room_people' => null, 'caption' => null, 'room_state' => null]);
    }
});

it('names the match on air also while another one is looked at', function (): void {
    liveOnAir();
    liveGame(liveRooms(liveOtherMatch(), liveMatchData()), [liveMatchData(), liveOtherMatch()]);
    $page = Livewire::test(LiveBroadcast::class);
    expect(liveSituation($page))->toContain('Oydinoy Sinovova va Temurbek Sinovov')
        ->and(liveFound($page))->toContain('Oydinoy Sinovova', liveText('match.chosen'))->not->toContain(liveText('match.not_on_air'))
        ->and(substr_count($page->html(), liveText('match.chosen')))->toBe(2);

    $page->call('findMatch', '481516')->assertDispatched('live-focus', ids: ['live-found-heading']);
    foreach (['at once', 'after a poll'] as $moment) {
        $moment === 'at once' || $page->call('$refresh');
        expect(liveSituation($page))->toContain('Oydinoy Sinovova va Temurbek Sinovov', liveText('match.see_chosen'))->not->toContain('Madina')
            ->and(liveFound($page))->toContain('Madina Boshqayeva', 'Jasur Boshqayev', liveText('match.not_on_air'))->not->toContain('Oydinoy', liveText('match.chosen'))
            ->and(substr_count($page->html(), liveText('match.chosen')))->toBe(1);
    }
    liveCallsTo(null);
    $page->call('$refresh');
    expect([liveCallsTo('/internal/live/v2/room'), liveCallsTo('/internal/live/v2/rooms')])->toBe([2, 1]);

    $page->mountAction('putOnAir')
        ->assertMountedActionModalSee([liveText('confirm.put_on_air_replaces_named', ['names' => 'Oydinoy Sinovova va Temurbek Sinovov'])]);
});

it('says that the names on air are not known instead of showing others', function (Closure $game): void {
    liveOnAir();
    $game();

    $page = Livewire::test(LiveBroadcast::class);
    expect(liveSituation($page))->toContain(liveText('match.situations.on_air.title'), liveText('match.names_unknown'))
        ->not->toContain('Oydinoy')->not->toContain('Sherzod');
})->with([
    'no answer' => [fn () => liveGame(null, null)],
    'closed' => [fn () => liveGame(false)],
    'other people' => [fn () => liveGame(liveMatchData(['people' => str_repeat('7', 32), 'guest' => ['name' => 'Sherzod', 'connected' => true, 'bot' => false]]))],
]);

it('shows the new names when the service says that the people have changed', function (): void {
    liveOnAir('waiting', 'people_changed');
    liveGame(liveMatchData(['people' => null, 'guest' => null]));

    expect(liveSituation(Livewire::test(LiveBroadcast::class)))->toContain('Oydinoy Sinovova, '.liveText('match.no_guest_yet'));
});

it('calls a match seen only while the picture is the game', function (string $phase, ?string $shown, string $sees): void {
    liveOnAir('game', 'on_air', ['shown' => $shown, 'phase' => $phase, 'reason' => $phase === 'starting' ? 'output_unreachable' : null]);

    $page = Livewire::test(LiveBroadcast::class);
    expect(liveSituation($page))->toContain(
        'admin-live-situation--warning', liveText('match.situations.not_reaching.title'),
        liveText('match.situations.not_reaching.'.($phase === 'starting' ? 'help' : 'help_wait')), liveText('match.sees.'.$sees),
    )->not->toContain(liveText('match.situations.on_air.help'));
})->with([
    'the encoder is down' => ['starting', 'game', 'nothing'],
    'the waiting picture' => ['live', 'waiting', 'waiting'],
    'nothing is known' => ['live', null, 'unknown'],
]);

it('offers the match on air again only when it is not on its way', function (string $state, bool $isOffered): void {
    $session = liveOnAir($state === 'on_air' ? 'game' : 'waiting', $state);

    $page = Livewire::test(LiveBroadcast::class);
    expect(str_contains(liveFound($page), 'admin-live-found__action'))->toBe($isOffered)
        ->and(str_contains(liveFound($page), liveText('actions.put_on_air_again')))->toBe($isOffered);

    $this->live->takeOffAir($this->admin);
    $page->call('$refresh');
    expect($page->html())->toContain(liveText('actions.put_on_air'))->not->toContain(liveText('actions.put_on_air_again'));
    expect($session->fresh()->room_mark)->toBeNull();
})->with([['opening', false], ['on_air', false], ['page_lost', true], ['finished', true], ['people_changed', true]]);

it('names who comes on air when the game is shown', function (string $state, bool $isAnswering, string $text): void {
    liveOnAir('waiting', $state);
    $this->live->hide($this->admin);
    LiveSession::query()->sole()->update(['confirmed_revision' => 3, 'shown' => 'card']);
    $isAnswering || liveGame(null, null);

    Livewire::test(LiveBroadcast::class)->mountAction('resume')
        ->assertMountedActionModalSee(liveText('confirm.'.$text, ['names' => 'Oydinoy Sinovova va Temurbek Sinovov']));
})->with([
    ['on_air', true, 'resume_match'], ['on_air', false, 'resume_unnamed'],
    ['people_changed', true, 'resume_waiting'], ['finished', true, 'resume_waiting'],
]);

it('shows the stored caption before a match goes on air and says what is not saved', function (): void {
    liveRoomSession();
    liveGame(liveMatchData());
    $stored = liveText('confirm.put_on_air_caption', ['caption' => 'Yarim final']);
    $unsaved = liveText('confirm.put_on_air_caption_unsaved');
    $page = Livewire::test(LiveBroadcast::class)->call('findMatch', '481516')
        ->mountAction('putOnAir')->assertMountedActionModalDontSee([liveText('confirm.put_on_air_caption', ['caption' => '']), $unsaved])->unmountAction();

    $page->set('caption', ' Yarim  final')->call('saveCaption')
        ->mountAction('putOnAir')->assertMountedActionModalSee($stored)->assertMountedActionModalDontSee($unsaved)->unmountAction()
        ->set('caption', 'Final')
        ->mountAction('putOnAir')->assertMountedActionModalSee([$stored, $unsaved])
        ->callMountedAction();
    expect(LiveSession::query()->sole()->caption)->toBe('Yarim final');
});

it('follows a caption of another administrator unless something is typed', function (): void {
    liveRoomSession();
    liveGame(liveMatchData());
    $this->live->saveCaption($this->admin, 'Chorak final');
    $page = Livewire::test(LiveBroadcast::class)->assertSet('caption', 'Chorak final');

    $this->live->saveCaption(liveAdmin(), 'Yarim final');
    $page->call('$refresh')->assertSet('caption', 'Yarim final');

    $page->set('caption', 'Final');
    $this->live->saveCaption(liveAdmin(), null);
    $page->call('$refresh')->assertSet('caption', 'Final')->call('saveCaption');
    expect(LiveSession::query()->sole()->caption)->toBe('Final');

    $this->live->saveCaption(liveAdmin(), null);
    $page->call('$refresh')->assertSet('caption', null);
});

it('does not take an unknown list of rooms for an empty one', function (): void {
    liveRoomSession();
    liveGame(null, null);
    $page = Livewire::test(LiveBroadcast::class)->assertSee(liveText('match.rooms_unknown'))->assertDontSee(liveText('match.no_rooms'));

    liveGame(liveMatchData());
    $page->call('$refresh')->assertSee(liveText('match.no_rooms'))->assertDontSee(liveText('match.rooms_unknown'));
});

it('puts a notice about the match above its names and not at the PIN field', function (): void {
    liveRoomSession();
    liveGame(liveMatchData());
    $page = Livewire::test(LiveBroadcast::class)->call('findMatch', '481516');
    $notice = fn (string $id): string => preg_match('/<p[^>]*'.$id.'[^>]*>(.*?)<\/p>/s', $page->html(), $found) === 1 ? html_entity_decode($found[1], ENT_QUOTES) : 'absent';

    liveGame(false);
    $page->call('$refresh');
    expect([$notice('wire:key="live-match-notice"'), $notice('id="live-search-notice"')])->toBe([liveText('match.notices.room_gone'), '']);

    $page->call('findMatch', '481516');
    expect([$notice('wire:key="live-match-notice"'), $notice('id="live-search-notice"')])->toBe(['', liveText('match.notices.pin_unknown')]);
});

it('says how to repair a set that is too long', function (array $numbers, string $text): void {
    liveRoomSession();
    liveGame(liveMatchData(['too_long' => $numbers]));

    Livewire::test(LiveBroadcast::class)->call('findMatch', '481516')->assertSee($text);
})->with([
    [[3], '3-savol ekranga'],
    [[3, 7], '3, 7-savollar ekranga'],
    [[3, 7], 'yangi xona oching'],
]);

it('keeps the names of the match it has just put on air when another one is searched at once', function (): void {
    liveRoomSession();
    liveGame(liveRooms(liveMatchData(), liveOtherMatch()), [liveMatchData()], liveSigned(['applied' => true, 'shown' => 'game']));
    $page = Livewire::test(LiveBroadcast::class)->call('chooseRoom', LIVE_TEST_ROOM)->callAction('putOnAir');

    liveGame(liveRooms(liveOtherMatch(), liveMatchData()), [liveMatchData()]);
    $page->call('findMatch', '481516');
    expect(liveSituation($page))->toContain('Oydinoy Sinovova va Temurbek Sinovov')
        ->and(liveFound($page))->toContain('Madina Boshqayeva');
});

it('puts the match before the choice of another one, and the choice first while nothing is chosen', function (): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    $page = Livewire::test(LiveBroadcast::class)->call('findMatch', '481516');
    $order = function () use ($page): array {
        preg_match_all('/class="admin-live-(situation|found|choose|key admin-live-caption)[ "]/', $page->html(), $found);

        return $found[1];
    };
    expect($order())->toBe(['situation', 'choose', 'found', 'key admin-live-caption']);

    livePutOnAir();
    liveRoomReport($session, 'game', 'on_air');
    $page->call('$refresh')->assertSee('Yaponiya poytaxti qaysi?');
    expect($order())->toBe(['situation', 'found', 'choose', 'key admin-live-caption']);
});

it('says once, inside the match card, that a command is not confirmed', function (): void {
    $session = liveOnAir();
    $this->live->hide($this->admin);
    $page = Livewire::test(LiveBroadcast::class);
    $text = liveText('notices.not_confirmed_body');

    expect(substr_count(html_entity_decode($page->html(), ENT_QUOTES), $text))->toBe(1)
        ->and(liveSituation($page))->toContain($text);

    liveRoomReport($session, 'card', 'on_air');
    $page->call('$refresh')->assertDontSee($text);
});

it('writes one audit row for each look at a match and none for a poll', function (string $by, array|false|null $answer, array $expected): void {
    $session = $by === 'chosen_match' ? liveOnAir() : liveRoomSession();
    liveGame(liveMatchData(), $by === 'own_room' ? [liveMatchData()] : []);
    $page = Livewire::test(LiveBroadcast::class)->call('$refresh');
    $rows = fn () => AdminAuditLog::query()->where('action', 'live.match_looked_up');
    expect($rows()->count())->toBe(0);

    liveGame($answer);
    $by === 'pin' ? $page->call('findMatch', '481516') : $page->call('chooseRoom', LIVE_TEST_ROOM);
    $page->call('$refresh');

    $row = $rows()->sole();
    expect($row->actor_user_id)->toBe($this->admin->id)
        ->and($row->context)->toEqual(['by' => $by, 'session_id' => $session->id, ...$expected]);

    $page->call('findMatch', '12')->call('chooseRoom', str_repeat('9', 32));
    expect($rows()->count())->toBe(1);
})->with([
    'by PIN, a private set' => ['pin', fn () => liveMatchData(), ['result' => 'found', 'private' => true]],
    'by PIN, mathematics' => ['pin', fn () => liveMatchData(['mode' => 'math']), ['result' => 'found', 'private' => false]],
    'by PIN, not found' => ['pin', false, ['result' => 'not_found']],
    'by PIN, no answer' => ['pin', null, ['result' => 'no_answer']],
    'own room' => ['own_room', fn () => liveMatchData(), ['result' => 'found', 'private' => true]],
    'own room, closed' => ['own_room', false, ['result' => 'not_found']],
    'the match on air of another room' => ['chosen_match', fn () => liveMatchData(), ['result' => 'found', 'private' => true]],
]);

function liveMatchNotice(Testable $page): string
{
    return preg_match('/<p[^>]*id="live-match-notice"[^>]*>(.*?)<\/p>/s', $page->html(), $found) === 1 ? html_entity_decode($found[1], ENT_QUOTES) : 'absent';
}

it('says which room was closed and does not say it twice', function (): void {
    $session = liveOnAir();
    liveGame(liveRooms(liveOtherMatch(), liveMatchData()), [liveMatchData(), liveOtherMatch()]);
    $page = Livewire::test(LiveBroadcast::class)->call('findMatch', '481516');

    liveGame(liveRooms(liveMatchData()), [liveMatchData(), liveOtherMatch()]);
    $page->call('$refresh');
    expect(liveMatchNotice($page))->toBe(liveText('match.notices.room_gone'))
        ->and(liveSituation($page))->toContain(liveText('match.situations.on_air.title'));

    $page->call('chooseRoom', LIVE_TEST_ROOM);
    expect(liveMatchNotice($page))->toBe('');
    $page->call('chooseRoom', liveOtherMatch()['room'])->assertDispatched('live-focus', ids: ['live-match-notice']);
    expect(liveMatchNotice($page))->toBe(liveText('match.notices.room_closed'))->and(liveFound($page))->toContain('Oydinoy');

    $page->call('chooseRoom', LIVE_TEST_ROOM);
    liveGame(false);
    liveRoomReport($session, 'waiting', 'gone');
    $page->call('$refresh')->assertSet('match', null);
    expect(liveMatchNotice($page))->toBe('')->and(liveSituation($page))->toContain(liveText('match.situations.gone.title'));
});

it('sends the reader to the chosen match first while another one is looked at', function (string $state): void {
    liveOnAir('waiting', $state);
    liveGame(liveRooms(liveOtherMatch(), liveMatchData()));
    $page = Livewire::test(LiveBroadcast::class);
    $texts = [liveText('match.situations.'.$state.'.help'), liveText('match.situations.'.$state.'.help_elsewhere')];
    expect(liveSituation($page))->toContain($texts[0])->not->toContain($texts[1]);

    $page->call('findMatch', '481516');
    expect(liveSituation($page))->toContain($texts[1], liveText('match.see_chosen'))->not->toContain($texts[0]);
})->with(['people_changed', 'page_lost']);

it('says what viewers go on seeing when a match is taken off air', function (): void {
    $session = liveOnAir();
    $text = fn (Testable $page): array => array_map(
        fn (string $key): bool => str_contains(html_entity_decode($page->html(), ENT_QUOTES), liveText('match.'.$key)),
        ['take_off_help', 'take_off_help_hidden'],
    );
    $page = Livewire::test(LiveBroadcast::class);
    expect($text($page))->toBe([true, false]);

    $this->live->hide($this->admin);
    liveRoomReport($session, 'card', 'on_air');
    expect($text($page->call('$refresh')))->toBe([false, true]);
});

it('leaves out the large names of the match on air only', function (string $state, bool $isShort): void {
    liveOnAir($state === 'on_air' ? 'game' : 'waiting', $state);
    $guest = ['name' => 'Temurbek Sinovov', 'connected' => false, 'bot' => false];
    liveGame(liveRooms(liveOtherMatch(), liveMatchData(['guest' => $guest])));

    $page = Livewire::test(LiveBroadcast::class);
    expect(str_contains(liveFound($page), 'admin-live-person__name'))->toBe(! $isShort)
        ->and(liveFound($page))->toContain('Oydinoy Sinovova', 'Temurbek Sinovov', liveText('match.online'), liveText('match.offline'), 'Poytaxtlar', 'Yaponiya poytaxti');

    $page->call('findMatch', '481516');
    expect(liveFound($page))->toContain('admin-live-person__name');
})->with([['on_air', true], ['opening', true], ['page_lost', false], ['people_changed', false]]);

it('sends the focus to the reason when a match is refused', function (): void {
    liveRoomSession();
    liveGame(liveMatchData());
    $page = Livewire::test(LiveBroadcast::class)->call('findMatch', '481516')->mountAction('putOnAir');

    liveGame(liveMatchData(['people' => str_repeat('7', 32)]));
    $page->callMountedAction()->assertDispatched('live-focus', ids: ['live-match-notice', 'live-found-heading', 'live-match-state']);
    expect(liveMatchNotice($page))->toBe(liveText('match.notices.people_changed'))
        ->and(substr_count($page->html(), 'id="live-match-notice"'))->toBe(1)
        ->and($page->html())->toMatch('/id="live-search-notice".*id="live-match-notice"[^>]*>[^<]+<\/p>\s*(<!--.*?-->\s*)*<div class="admin-live-found"/s');
    $page->set('caption', str_repeat('a', 61))->call('saveCaption')->assertDispatched('live-focus', ids: ['live-caption']);
});

function liveSoundStatus(Testable $page): string
{
    preg_match('/id="live-sound-status"[^>]*>(.*?)<\/p>/s', $page->html(), $found);

    return html_entity_decode(trim(strip_tags($found[1] ?? '')), ENT_QUOTES);
}

it('sends both sound switches with every order of a real match and starts with both on', function (): void {
    $session = liveRoomSession();
    $orders = [];
    liveGame(liveMatchData(), control: function (Request $request) use (&$orders) {
        $orders[] = $request->data()['session'];

        return liveSigned(['applied' => true, 'shown' => 'game', 'sound' => null])($request);
    });
    expect($this->live->desired()['session']['sound'])->toBe(['music' => true, 'effects' => true]);

    $picture = $session->picture_revision;
    $page = Livewire::test(LiveBroadcast::class)
        ->assertSeeHtml('role="switch"')
        ->call('setSound', 'music', false)
        ->assertDispatched('live-command-done', command: 'set_sound')
        ->assertNotNotified()
        ->call('setSound', 'effects', false)
        ->call('setSound', 'volume', false)
        ->call('setSound', 'music', 'off');

    expect(array_column($orders, 'sound'))->toBe([['music' => false, 'effects' => true], ['music' => false, 'effects' => false]])
        ->and(array_column($orders, 'revision'))->toBe([2, 3])
        ->and($session->fresh()->picture_revision)->toBe($picture)
        ->and($this->live->desired()['session'])->toEqual($orders[1])
        ->and(substr_count($page->html(), 'aria-checked="false"'))->toBe(2);
    $logs = AdminAuditLog::query()->where('action', 'live.sound_saved')->orderBy('id')->get();
    expect($logs)->toHaveCount(2)->and(json_encode($logs->last()->context))->toContain('"music":false')->toContain('"effects":false');

    $session->fresh()->update(['active_slot' => null]);
    expect(liveRoomSession()->only(['music_on', 'effects_on', 'sound_on_air']))->toBe(['music_on' => true, 'effects_on' => true, 'sound_on_air' => null]);
});

it('gives the bot show no sound in its order and no switches', function (): void {
    liveSession();
    liveGame(null);

    expect($this->live->desired()['session'])->not->toHaveKey('sound')
        ->and(liveRefusedWith(fn () => $this->live->setSound($this->admin, 'music', false)))->toBe('not_room');
    Livewire::test(LiveBroadcast::class)->assertDontSeeHtml('role="switch"');
});

it('locks the switches with a reason unless the service names them', function (?Closure $state, ?string $refusal): void {
    $session = liveRoomSession();
    liveGame(null, control: liveSigned(['applied' => true, 'shown' => 'waiting']), state: $state);
    $page = Livewire::test(LiveBroadcast::class);

    preg_match_all('/<button[^>]*role="switch"[^>]*>/s', $page->html(), $buttons);
    $having = fn (string $attribute): int => count(array_filter($buttons[0], fn (string $button): bool => str_contains($button, $attribute)));

    expect([$having('aria-disabled="true"'), $having('wire:click='), $having(' disabled')])->toBe($refusal === null ? [0, 2, 0] : [2, 0, 0])
        ->and(liveSoundStatus($page))->toBe(liveText($refusal === null ? 'sound.quiet' : 'refusals.'.$refusal))
        ->and(liveRefusedWith(fn () => $this->live->setSound($this->admin, 'music', false)))->toBe($refusal)
        ->and($session->fresh()->music_on)->toBe($refusal !== null);
})->with([
    'ready' => [null, null],
    'an old service' => [fn (Request $request) => liveSigned(['version' => 2, 'sound' => true, 'game' => true])($request), 'sound_old'],
    'a silent service' => [fn (Request $request) => Http::failedConnection()($request), 'sound_silent'],
]);

it('says on air only for the sound that the last frame of this very command carried', function (): void {
    $session = liveRoomSession();
    $both = ['music' => true, 'effects' => true];
    liveGame(liveMatchData(), control: liveSigned(['applied' => true, 'shown' => 'game', 'sound' => null]));
    $page = Livewire::test(LiveBroadcast::class);
    $status = fn (): string => liveSoundStatus($page->call('$refresh'));
    $report = fn (?array $sound, array $more = []) => liveRoomReport($session, 'game', 'on_air', ['sound' => $sound, ...$more]);

    expect($status())->toBe(liveText('sound.quiet'));
    $report(null);
    expect($status())->toBe(liveText('sound.saved'));
    $report($both);
    expect($status())->toBe(liveText('sound.on_air'));

    $page->call('setSound', 'music', false);
    expect($session->fresh()->only(['confirmed_revision', 'sound_on_air']))->toBe(['confirmed_revision' => 2, 'sound_on_air' => null])
        ->and($status())->toBe(liveText('sound.saved'));
    $report($both, ['revision' => 1]);
    expect($session->fresh()->sound_on_air)->toBeNull();
    $report($both);
    expect($status())->toBe(liveText('sound.saved'));

    $this->travel(10)->seconds();
    $report(null);
    expect($status())->toBe(liveText('sound.late'))
        ->and($page->html())->toMatch('/<span class="admin-live-sound__warning" x-show="missed === null"/');
    $report(['music' => false, 'effects' => true]);
    expect($status())->toBe(liveText('sound.on_air'));

    $this->travel(LiveSession::FRESH_REPORT_SECONDS + 1)->seconds();
    expect($status())->toBe(liveText('sound.saved'));
});

it('forgets the sound on air with every command, also one that got no answer', function (): void {
    $session = liveRoomSession();
    liveGame(liveMatchData());
    liveRoomReport($session, 'waiting', 'empty', ['sound' => ['music' => true, 'effects' => true]]);
    $page = Livewire::test(LiveBroadcast::class);
    expect(liveSoundStatus($page))->toBe(liveText('sound.on_air'));

    $page->call('setSound', 'music', false)->call('setSound', 'music', true);
    expect($session->fresh()->only(['revision', 'music_on', 'sound_on_air']))->toBe(['revision' => 3, 'music_on' => true, 'sound_on_air' => null])
        ->and(liveSoundStatus($page))->toBe(liveText('sound.saved'));
});

it('forgets the sound on air when the broadcast is switched off from outside', function (Closure $end): void {
    $session = liveRoomSession();
    liveRoomReport($session, 'waiting', 'empty', ['sound' => ['music' => true, 'effects' => true]]);
    expect($session->fresh()->isSoundOnAir())->toBeTrue();

    $end();
    $session->fresh()->update(['last_report_at' => now()]);
    $this->live->reconcile();
    expect($session->fresh()->only(['desired', 'revision', 'sound_on_air']))->toBe(['desired' => 'off', 'revision' => 2, 'sound_on_air' => null])
        ->and($session->fresh()->isSoundOnAir())->toBeFalse();
})->with([
    'feature off' => [fn () => config()->set('live.enabled', false)],
    'time over' => [fn () => test()->travel(31)->minutes()],
]);

it('counts the time of an unheard sound anew for the next broadcast', function (): void {
    $session = liveRoomSession();
    liveRoomReport($session, 'waiting', 'empty');
    liveGame(null);
    $page = Livewire::test(LiveBroadcast::class);
    $this->travel(10)->seconds();
    expect(liveSoundStatus($page->call('$refresh')))->toBe(liveText('sound.late'));

    $session->fresh()->update(['active_slot' => null]);
    $page->call('$refresh');
    liveGame(null);
    liveRoomReport(liveRoomSession(), 'waiting', 'empty');
    expect(liveSoundStatus($page->call('$refresh')))->toBe(liveText('sound.saved'));
});

it('promises the sound for later only while the site knows that there is none', function (array $stored, string $shown, ?string $state, string $status, ?array $sound = null): void {
    $session = liveRoomSession();
    $session->update($stored);
    liveGame(liveMatchData());
    $report = fn () => $state === null || liveRoomReport($session, $shown, $state, ['sound' => $sound]);
    $report();
    $page = Livewire::test(LiveBroadcast::class);
    $this->travel(11)->seconds();
    $report();

    expect(liveSoundStatus($page->call('$refresh')))->toBe(liveText('sound.'.$status));
})->with([
    'before the first picture' => [[], 'waiting', null, 'quiet'],
    'hidden' => [['hidden' => true], 'card', 'on_air', 'quiet'],
    'hidden, but the match may still be seen' => [['hidden' => true], 'game', 'on_air', 'late'],
    ...array_map(fn (string $state): array => [['room_mark' => str_repeat('a', 32)], 'waiting', $state, 'quiet'], [
        'opening' => 'opening',
        'people changed' => 'people_changed',
        'too long' => 'too_long',
        'page lost' => 'page_lost',
        'sound lost' => 'sound_lost',
        'game unreachable' => 'game_unreachable',
    ]),
    'opening, but the sound is in force' => [['room_mark' => str_repeat('a', 32)], 'waiting', 'opening', 'on_air', ['music' => true, 'effects' => true]],
    'match on air' => [['room_mark' => str_repeat('a', 32)], 'game', 'on_air', 'late'],
    'match over' => [['room_mark' => str_repeat('a', 32)], 'waiting', 'finished', 'late'],
    'room closed' => [['room_mark' => str_repeat('a', 32)], 'waiting', 'gone', 'late'],
    'no match' => [[], 'waiting', 'empty', 'late'],
]);

it('counts the time of an unheard sound from the moment when it can be heard', function (): void {
    $session = liveRoomSession();
    $session->update(['room_mark' => str_repeat('a', 32)]);
    liveGame(liveMatchData());
    liveRoomReport($session, 'waiting', 'opening');
    $page = Livewire::test(LiveBroadcast::class);
    $status = function (string $shown, string $state, int $seconds) use ($session, $page): string {
        $this->travel($seconds)->seconds();
        liveRoomReport($session, $shown, $state);

        return liveSoundStatus($page->call('$refresh'));
    };

    expect($status('waiting', 'opening', 20))->toBe(liveText('sound.quiet'))
        ->and($status('game', 'on_air', 1))->toBe(liveText('sound.saved'))
        ->and($status('game', 'on_air', 10))->toBe(liveText('sound.late'));
});

it('leaves the notice of a doubtful order in place when only the sound is changed', function (): void {
    liveRoomReport(liveRoomSession(), 'waiting', 'empty');
    liveGame(null, control: liveSigned(['applied' => true, 'shown' => 'waiting']));

    $page = Livewire::test(LiveBroadcast::class)->callAction('hide')->assertNotified(liveText('pending.hide'));
    expect($page->get('pendingNotice'))->not->toBeNull();
    $page->call('setSound', 'music', false)->assertNotDispatched('close-notification');
});

it('takes the sound of a reply at once, and an old service without one proves nothing', function (array $reply, ?array $stored): void {
    $session = liveRoomSession();
    liveGame(null, control: liveSigned(['applied' => true, 'shown' => 'waiting', ...$reply]));
    $this->live->setSound($this->admin, 'music', false);

    expect($session->fresh()->sound_on_air)->toBe($stored);
})->with([
    'in force' => [['sound' => ['music' => false, 'effects' => true]], ['music' => false, 'effects' => true]],
    'no sound named' => [[], null],
    'broken' => [['sound' => ['music' => false]], null],
]);

it('refuses a report with a broken sound', function (mixed $sound): void {
    $session = liveRoomSession();

    $this->postJson('/api/live/internal/report', liveReport($session, ['sound' => $sound]), liveHeaders())->assertUnprocessable();
})->with(['text' => ['on'], 'half' => [['music' => true]], 'not a switch' => [['music' => 'loud', 'effects' => true]]]);

it('adds the sound columns to a half changed table and gives old rows both switches on', function (): void {
    $migration = require database_path('migrations/2026_12_28_160000_add_sound_to_live_sessions_table.php');
    $old = collect(liveSession()->fresh()->getAttributes())->except(['id', 'active_slot', 'music_on', 'effects_on', 'sound_on_air'])->all();
    $migration->down();
    $ids = [DB::table('live_sessions')->insertGetId($old)];
    $migration->up();
    DB::statement('alter table live_sessions drop column effects_on');
    $migration->up();
    $ids[] = DB::table('live_sessions')->insertGetId($old);

    foreach ($ids as $id) {
        expect((array) DB::table('live_sessions')->where('id', $id)->first(['music_on', 'effects_on', 'sound_on_air']))
            ->toBe(['music_on' => 1, 'effects_on' => 1, 'sound_on_air' => null]);
    }
});
