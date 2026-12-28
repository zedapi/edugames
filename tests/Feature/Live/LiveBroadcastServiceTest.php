<?php

use App\Exceptions\LiveBroadcastRefused;
use App\Jobs\SendLiveBroadcastAlertJob;
use App\Models\AdminAuditLog;
use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Services\Live\LiveBroadcastService;
use App\Services\Live\LiveSupervisorClient;
use App\Services\Profile\AccountDeletionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

beforeEach(function (): void {
    liveEnable();
});

function liveRefusal(Closure $action): ?string
{
    try {
        $action();
    } catch (LiveBroadcastRefused $refusal) {
        return $refusal->reason;
    }

    return null;
}

function liveService(): LiveBroadcastService
{
    return app(LiveBroadcastService::class);
}

it('refuses to start while the feature is off, without a key, or with values outside the lists', function (): void {
    $admin = liveAdmin();

    expect(liveRefusal(fn () => liveService()->start($admin, 'uz', 30)))->toBe('no_key');

    liveChannel()->update(['stream_key' => null]);
    expect(liveRefusal(fn () => liveService()->start($admin, 'uz', 30)))->toBe('no_key');

    LiveChannel::query()->first()->update(['stream_key' => LIVE_TEST_KEY]);
    expect(liveRefusal(fn () => liveService()->start($admin, 'uz', 45)))->toBe('invalid_duration')
        ->and(liveRefusal(fn () => liveService()->start($admin, 'fr', 30)))->toBe('invalid_locale');

    config()->set('live.enabled', false);
    expect(liveRefusal(fn () => liveService()->start($admin, 'uz', 30)))->toBe('disabled')
        ->and(LiveSession::query()->count())->toBe(0);
});

it('leaves one session after two starts', function (): void {
    $first = liveSession();

    expect(liveRefusal(fn () => liveSession()))->toBe('already_active')
        ->and(LiveSession::query()->pluck('id')->all())->toBe([$first->id]);
});

it('turns a lost race on the slot into a refusal', function (): void {
    $channel = liveChannel();
    $raced = false;

    LiveSession::creating(function (LiveSession $session) use (&$raced): void {
        if (! $raced) {
            $raced = true;
            DB::table('live_sessions')->insert([...$session->getAttributes(), 'locale' => 'en']);
        }
    });

    try {
        expect(liveRefusal(fn () => liveService()->start(liveAdmin(), 'uz', 30)))->toBe('already_active')
            ->and($raced)->toBeTrue()
            ->and($channel->exists)->toBeTrue();
    } finally {
        LiveSession::flushEventListeners();
    }
});

it('raises the revision by one on each change and never on a repeat', function (): void {
    liveSupervisorDown();
    $admin = liveAdmin();
    $session = liveSession();

    liveService()->hide($admin);
    expect($session->fresh()->revision)->toBe(2);
    liveService()->hide($admin);
    expect($session->fresh()->revision)->toBe(2);
    liveService()->resume($admin);
    expect($session->fresh()->revision)->toBe(3)->and($session->fresh()->isHidden())->toBeFalse();
    liveService()->stop($admin);
    expect($session->fresh()->revision)->toBe(4)->and($session->fresh()->stopped_by)->toBe($admin->id);
    liveService()->stop(liveAdmin());
    expect($session->fresh()->revision)->toBe(4)->and($session->fresh()->stopped_by)->toBe($admin->id);
});

it('keeps off final for every later action', function (): void {
    liveSupervisorDown();
    $admin = liveAdmin();
    $session = liveSession();
    liveService()->hide($admin);
    liveService()->stop($admin);
    $stopped = DB::table('live_sessions')->find($session->id);

    expect(liveRefusal(fn () => liveService()->resume($admin)))->toBe('stopping')
        ->and(liveRefusal(fn () => liveService()->hide($admin)))->toBe('stopping')
        ->and(liveRefusal(fn () => liveService()->start($admin, 'uz', 30)))->toBe('already_active')
        ->and(DB::table('live_sessions')->find($session->id))->toEqual($stopped);

    liveService()->reconcile();
    expect($session->fresh()->desired)->toBe('off');
});

it('commits a hide before calling the supervisor and keeps it when the supervisor is unreachable', function (): void {
    $session = liveSession();
    $level = DB::transactionLevel();
    $seen = null;

    Http::fake(function (Request $request) use ($session, $level, &$seen) {
        $seen = [
            'level' => DB::transactionLevel() - $level,
            'stored' => DB::table('live_sessions')->where('id', $session->id)->value('hidden'),
            'url' => $request->url(),
            'body' => $request->data(),
        ];

        throw new Illuminate\Http\Client\ConnectionException('refused');
    });

    $result = liveService()->hide(liveAdmin());

    expect($seen)->toBe([
        'level' => 0,
        'stored' => 1,
        'url' => 'http://127.0.0.1:3401/control',
        'body' => ['session' => [
            'id' => $session->id,
            'revision' => 2,
            'desired' => 'on',
            'hidden' => true,
            'source' => 'demo',
            'locale' => 'uz',
            'ends_at' => $session->fresh()->ends_at->getTimestampMs(),
            'room' => null,
        ]],
    ])
        ->and($result->isHidden())->toBeTrue()
        ->and($result->isConfirmed())->toBeFalse();
});

it('confirms a hide only when the supervisor says the card is shown', function (array $answer, bool $confirmed, bool $signed = true): void {
    liveSession();
    Http::fake(['*' => $signed ? liveSigned($answer) : Http::response($answer)]);

    expect(liveService()->hide(liveAdmin())->isConfirmed())->toBe($confirmed);
})->with([
    'card' => [['applied' => true, 'shown' => 'card'], true],
    'game' => [['applied' => true, 'shown' => 'game'], false],
    'no picture named' => [['applied' => true], false],
    'not applied' => [['applied' => false, 'shown' => 'card'], false],
    'another revision' => [['applied' => true, 'shown' => 'card', 'revision' => 1], false],
    'not signed' => [['applied' => true, 'shown' => 'card', 'revision' => 2], false, false],
]);

it('asks for a new confirmation of each hide and each showing', function (): void {
    $session = liveSession();
    $report = function (string $shown) use ($session): bool {
        liveService()->report(liveReport($session->fresh(), ['shown' => $shown]));

        return $session->fresh()->isConfirmed();
    };
    liveSupervisorDown();
    $admin = liveAdmin();
    $report('game');

    foreach ([1, 2] as $round) {
        liveService()->hide($admin);
        expect($report('game'))->toBeFalse()->and($report('card'))->toBeTrue()->and($report('game'))->toBeFalse()->and($report('card'))->toBeTrue();

        liveService()->resume($admin);
        expect($report('card'))->toBeFalse()->and($report('game'))->toBeTrue()->and($report('card'))->toBeTrue();
    }
});

it('confirms showing the game again only when the supervisor says the game is shown', function (array $answer, int $status, bool $confirmed): void {
    $session = liveSession();
    liveService()->report(liveReport($session));
    Http::fake(['*' => liveInTurn(liveSigned(['applied' => true, 'shown' => 'card']), liveSigned($answer, $status))]);
    $admin = liveAdmin();
    liveService()->hide($admin);

    expect(liveService()->resume($admin)->isConfirmed())->toBe($confirmed)
        ->and($session->fresh()->isConfirmed())->toBe($confirmed)
        ->and(AdminAuditLog::query()->where('action', 'live.resumed')->sole()->context['result'])->toBe($confirmed ? 'confirmed' : 'not_confirmed');

    liveService()->report(liveReport($session->fresh(), ['shown' => 'card']));
    expect($session->fresh()->isConfirmed())->toBe($confirmed);
    liveService()->report(liveReport($session->fresh()));
    expect($session->fresh()->isConfirmed())->toBeTrue()->and($session->fresh()->viewersSee())->toBe('game');
    liveService()->report(liveReport($session->fresh(), ['shown' => 'card']));
    expect($session->fresh()->isConfirmed())->toBeTrue()->and($session->fresh()->viewersSee())->toBe('card');
})->with([
    'game' => [['applied' => true, 'shown' => 'game'], 200, true],
    'card' => [['applied' => true, 'shown' => 'card'], 200, false],
    'no game frame in time' => [['applied' => true, 'shown' => 'card'], 504, false],
    'no game frame in time but named' => [['applied' => true, 'shown' => 'game'], 504, false],
]);

it('hides and stops with the feature off and refuses to show the game again', function (): void {
    liveSupervisorAcks('card');
    $session = liveSession();
    config()->set('live.enabled', false);
    $admin = liveAdmin();

    expect(liveService()->hide($admin)->isHidden())->toBeTrue()
        ->and(liveRefusal(fn () => liveService()->resume($admin)))->toBe('disabled')
        ->and($session->fresh()->isHidden())->toBeTrue()
        ->and(liveService()->stop($admin)->desired)->toBe('off');
});

it('calls nothing but a loopback address', function (string $url): void {
    Http::fake();
    liveSession();
    config()->set('live.control_url', $url);

    expect(liveService()->hide(liveAdmin())->isConfirmed())->toBeFalse();
    Http::assertNothingSent();
})->with(['http://supervisor.example:3401', 'http://127.0.0.1.example', '']);

it('encrypts the key at rest and leaves it out of serialisation', function (): void {
    $channel = liveChannel();
    $stored = (string) DB::table('live_channels')->value('stream_key');

    expect($stored)->not->toContain(LIVE_TEST_KEY)
        ->and($channel->fresh()->stream_key)->toBe(LIVE_TEST_KEY)
        ->and($channel->fresh()->toJson())->not->toContain(LIVE_TEST_KEY)->not->toContain('stream_key');
});

it('refuses to change the channel while a session is active', function (): void {
    liveSession();

    expect(liveRefusal(fn () => liveService()->saveChannel(liveAdmin(), [
        'label' => 'Boshqa',
        'ingest_url' => 'rtmps://b.rtmps.youtube.com:443/live2',
        'watch_url' => null,
    ], 'another-key-1234')))->toBe('channel_in_use')
        ->and(LiveChannel::query()->sole()->label)->toBe('EduGames sinov kanali')
        ->and(LiveChannel::query()->sole()->stream_key)->toBe(LIVE_TEST_KEY);
});

it('audits every action with its actor, session and result and without the key', function (): void {
    liveSupervisorAcks('card');
    $admin = liveAdmin();
    liveService()->saveChannel($admin, [
        'label' => 'Kanal',
        'ingest_url' => 'rtmps://a.rtmps.youtube.com:443/live2',
        'watch_url' => null,
    ], LIVE_TEST_KEY);
    $session = liveService()->start($admin, 'uz', 15);
    liveService()->hide($admin);
    liveService()->resume($admin);
    liveService()->stop($admin);
    liveRefusal(fn () => liveService()->resume($admin));

    $rows = AdminAuditLog::query()->where('action', 'like', 'live.%')->orderBy('id')->get();

    expect($rows->map(fn (AdminAuditLog $row): array => [$row->action, $row->actor_user_id, $row->context['session_id'] ?? null, $row->context['result']])->all())
        ->toBe([
            ['live.channel_saved', $admin->id, null, 'saved'],
            ['live.started', $admin->id, $session->id, 'started'],
            ['live.hidden', $admin->id, $session->id, 'confirmed'],
            ['live.resumed', $admin->id, $session->id, 'confirmed'],
            ['live.stopped', $admin->id, $session->id, 'confirmed'],
            ['live.resumed', $admin->id, $session->id, 'refused'],
        ])
        ->and($rows->toJson())->not->toContain(LIVE_TEST_KEY)->not->toContain('rtmps')->not->toContain('-wxyz');

    foreach ($rows as $row) {
        foreach (['uz', 'en'] as $locale) {
            expect(__('admin.audit.actions', [], $locale))->toHaveKey($row->action)
                ->and($row->summary)->not->toContain('admin.audit');
        }
    }
});

it('tells in the audit summary what really happened', function (string $locale): void {
    app()->setLocale($locale);
    $admin = liveAdmin();
    $save = fn () => liveService()->saveChannel($admin, [
        'label' => 'Kanal', 'ingest_url' => 'rtmps://a.rtmps.youtube.com:443/live2', 'watch_url' => null,
    ], LIVE_TEST_KEY);
    $commands = ['hide', 'resume', 'stop'];
    $refused = fn (Closure $command) => expect(liveRefusal($command))->not->toBeNull();

    array_walk($commands, fn (string $command) => $refused(fn () => liveService()->{$command}($admin)));
    $save();
    liveService()->start($admin, 'uz', 30);
    $refused($save);
    $refused(fn () => liveService()->start($admin, 'uz', 30));
    liveSupervisorDown();
    array_walk($commands, fn (string $command) => liveService()->{$command}($admin));
    LiveSession::query()->sole()->update(['active_slot' => null]);
    liveService()->start($admin, 'uz', 30);
    Http::swap(new Illuminate\Http\Client\Factory);
    liveSupervisorAcks('card');
    array_walk($commands, fn (string $command) => liveService()->{$command}($admin));

    $keys = [
        'live_hidden_refused', 'live_resumed_refused', 'live_stopped_refused',
        'live_channel_saved', 'live_started', 'live_channel_saved_refused', 'live_started_refused',
        'live_hidden_not_confirmed', 'live_resumed_not_confirmed', 'live_stopped_not_confirmed',
        'live_started', 'live_hidden', 'live_resumed', 'live_stopped',
    ];
    $texts = array_map(fn (string $key): string => (string) trans('admin.audit.summaries.'.$key, [], $locale), $keys);

    foreach ($keys as $key) {
        expect(Lang::hasForLocale('admin.audit.summaries.'.$key, $locale))->toBeTrue($key);
    }

    expect(array_unique($texts))->toHaveCount(13)
        ->and(AdminAuditLog::query()->where('action', 'like', 'live.%')->orderBy('id')->pluck('summary')->all())->toBe($texts)
        ->and(AdminAuditLog::query()->where('action', 'like', 'live.%')->distinct()->pluck('action')->all())
        ->toEqualCanonicalizing(['live.channel_saved', 'live.started', 'live.hidden', 'live.resumed', 'live.stopped']);
})->with(['uz', 'en']);

it('names the changed channel fields and only the ending of a new key', function (): void {
    $admin = liveAdmin();
    $save = fn (string $label, ?string $watchUrl, ?string $key) => liveService()->saveChannel($admin, [
        'label' => $label, 'ingest_url' => 'rtmps://a.rtmps.youtube.com:443/live2', 'watch_url' => $watchUrl,
    ], $key);
    $watchUrl = 'https://www.youtube.com/@edugames';
    $save('Kanal', null, LIVE_TEST_KEY);
    $save('Kanal', $watchUrl, null);
    $save('Yangi', $watchUrl, 'new-key-12345678');
    $save('Yangi', $watchUrl, null);
    liveService()->start($admin, 'uz', 30);
    liveRefusal(fn () => $save('Boshqa', null, 'refused-key-90ab'));

    $rows = AdminAuditLog::query()->where('action', 'live.channel_saved')->orderBy('id')->get();

    expect($rows->map(fn (AdminAuditLog $row): array => [
        $row->context['result'], $row->context['changed'] ?? null, $row->context['key_ending'] ?? null,
    ])->all())->toBe([
        ['saved', ['label', 'ingest_url', 'stream_key'], 'wxyz'],
        ['saved', ['watch_url'], null],
        ['saved', ['label', 'stream_key'], '5678'],
        ['saved', null, null],
        ['refused', null, null],
    ])
        ->and($rows->toJson())->not->toContain('-wxyz')->not->toContain('45678')->not->toContain('90ab');
});

it('leaves an audit row when a command fails after it was saved', function (string $command, string $action): void {
    $admin = liveAdmin();
    $session = liveSession();
    $command === 'resume' && $session->update(['hidden' => true]);
    liveSupervisorAcks('card');
    LiveSession::updated(function (LiveSession $row): void {
        if ($row->wasChanged('confirmed_revision')) {
            throw new RuntimeException('confirmation lost');
        }
    });

    try {
        expect(fn () => liveService()->{$command}($admin))->toThrow(RuntimeException::class, 'confirmation lost');
    } finally {
        LiveSession::flushEventListeners();
    }

    $row = AdminAuditLog::query()->where('action', $action)->sole();
    expect($session->fresh()->revision)->toBe(2)
        ->and($row->context)->toBe(['session_id' => $session->id, 'result' => 'not_confirmed'])
        ->and($row->actor_user_id)->toBe($admin->id);
})->with([['hide', 'live.hidden'], ['resume', 'live.resumed'], ['stop', 'live.stopped']]);

it('leaves no audit row for a command that was never saved', function (): void {
    $admin = liveAdmin();
    $session = liveSession();
    LiveSession::updating(fn () => throw new RuntimeException('not saved'));

    try {
        expect(fn () => liveService()->hide($admin))->toThrow(RuntimeException::class, 'not saved');
    } finally {
        LiveSession::flushEventListeners();
    }

    expect($session->fresh()->isHidden())->toBeFalse()
        ->and(AdminAuditLog::query()->where('action', 'live.hidden')->exists())->toBeFalse();
});

it('signs every call to the control port anew and never sends the shared secret', function (): void {
    $sent = [];
    Http::fake(function (Request $request) use (&$sent) {
        $sent[] = [
            'line' => $request->method().' '.$request->url(),
            'nonce' => $request->header('X-Live-Nonce')[0],
            'signature' => $request->header('X-Live-Signature')[0],
            'expected' => hash_hmac('sha256', implode("\n", [
                'req', $request->method(), parse_url($request->url(), PHP_URL_PATH), $request->header('X-Live-Time')[0],
                $request->header('X-Live-Nonce')[0], hash('sha256', $request->body()),
            ]), hash_hmac('sha256', 'live-control:v2', LIVE_TEST_SECRET, true)),
            'secret' => $request->hasHeader('X-Live-Secret'),
            'whole' => rawurldecode($request->url()).json_encode($request->headers(), JSON_UNESCAPED_SLASHES).$request->body(),
        ];

        return liveSigned(['applied' => true, 'shown' => 'card'])($request);
    });
    $admin = liveAdmin();
    liveSession();

    liveService()->hide($admin);
    liveService()->resume($admin);
    liveService()->stop($admin);
    app(LiveSupervisorClient::class)->preview();

    expect(array_column($sent, 'line'))->toBe([
        ...array_fill(0, 3, 'POST http://127.0.0.1:3401/control'),
        'GET http://127.0.0.1:3401/preview.jpg',
    ]);

    foreach ($sent as $request) {
        expect($request['signature'])->toBe($request['expected'])
            ->and($request['nonce'])->toMatch('/\A[0-9a-f]{32}\z/')
            ->and($request['secret'])->toBeFalse()
            ->and($request['whole'])->not->toContain(LIVE_TEST_SECRET);
    }

    expect(array_unique(array_column($sent, 'nonce')))->toHaveCount(4);
});

it('switches a session off once its time is over', function (): void {
    $session = liveSession();
    $this->artisan('live:reconcile')->assertSuccessful();
    expect($session->fresh()->desired)->toBe('on');

    $this->travel(30)->minutes();
    $session->fresh()->update(['last_report_at' => now()]);
    $this->artisan('live:reconcile')->assertSuccessful();
    $this->artisan('live:reconcile')->assertSuccessful();

    expect($session->fresh()->desired)->toBe('off')
        ->and($session->fresh()->revision)->toBe(2)
        ->and($session->fresh()->isActive())->toBeTrue();
});

it('switches a running session off when the feature is switched off', function (): void {
    $session = liveSession();
    liveService()->report(liveReport($session));
    config()->set('live.enabled', false);

    $this->artisan('live:reconcile')->assertSuccessful();
    $this->artisan('live:reconcile')->assertSuccessful();

    $fresh = $session->fresh();
    expect($fresh->desired)->toBe('off')
        ->and($fresh->revision)->toBe(2)
        ->and($fresh->reason)->toBeNull()
        ->and($fresh->isActive())->toBeTrue();

    config()->set('live.enabled', true);
    $this->artisan('live:reconcile')->assertSuccessful();
    expect($session->fresh()->desired)->toBe('off');
});

it('refuses to start with a shared secret shorter than 32 characters', function (string $secret, ?string $refusal): void {
    liveChannel();
    config()->set('live.secret', $secret);

    expect(liveRefusal(fn () => liveService()->start(liveAdmin(), 'uz', 30)))->toBe($refusal)
        ->and(LiveSession::query()->count())->toBe($refusal === null ? 1 : 0);
})->with([
    'empty' => ['', 'weak_secret'],
    '31 characters padded with spaces' => [' '.str_repeat('s', 31).' ', 'weak_secret'],
    '32 characters' => [str_repeat('s', 32), null],
]);

it('raises one alert for one silence and another only after a new report', function (): void {
    $this->freezeSecond();
    Bus::fake();
    $session = liveSession();

    $this->travel(59)->seconds();
    $this->artisan('live:reconcile');
    Bus::assertNotDispatched(SendLiveBroadcastAlertJob::class);

    $this->travel(1)->seconds();
    foreach (range(1, 3) as $minute) {
        $this->artisan('live:reconcile');
        $this->travel(1)->minutes();
    }
    Bus::assertDispatchedTimes(SendLiveBroadcastAlertJob::class, 1);

    liveService()->report(liveReport($session));
    $this->travel(2)->minutes();
    $this->artisan('live:reconcile');
    Bus::assertDispatchedTimes(SendLiveBroadcastAlertJob::class, 2);
});

it('closes a stopped session the supervisor abandoned and only then', function (): void {
    Bus::fake();
    liveSupervisorDown();
    $session = liveSession();
    liveService()->report(liveReport($session));

    $this->travel(11)->minutes();
    $this->artisan('live:reconcile');
    expect($session->fresh()->isActive())->toBeTrue();

    liveService()->stop(liveAdmin());
    $session->fresh()->update(['last_report_at' => now()->subMinutes(9)]);
    $this->artisan('live:reconcile');
    expect($session->fresh()->isActive())->toBeTrue();

    $this->travel(1)->minutes();
    $this->artisan('live:reconcile');

    $fresh = $session->fresh();
    expect($fresh->isActive())->toBeFalse()
        ->and($fresh->phase)->toBe('failed')
        ->and($fresh->reason)->toBe('supervisor_lost')
        ->and($fresh->ended_at)->not->toBeNull()
        ->and($fresh->viewersSee())->toBe('unknown');
});

it('sends the alert to the admin chat with the session and the panel link only', function (): void {
    config()->set('edugames.contact.telegram_chat_id', '-100');
    config()->set('edugames.notifications.telegram.bot_token', 'token');
    Http::fake(['*' => Http::response(['ok' => true])]);

    SendLiveBroadcastAlertJob::dispatchSync(41);

    Http::assertSent(fn (Request $request): bool => str_contains((string) $request['text'], '#41')
        && str_contains((string) $request['text'], '/live-broadcast')
        && ! str_contains((string) $request['text'], 'admin.live_broadcast'));
});

it('keeps the session when the staff account that started it is closed', function (): void {
    $admin = liveAdmin();
    liveChannel();
    $session = liveService()->start($admin, 'uz', 30);

    $admin->syncPermissions([]);
    app(AccountDeletionService::class)->delete($admin->fresh());
    expect($session->fresh())->not->toBeNull();

    DB::table('users')->where('id', $admin->id)->delete();
    expect($session->fresh()->started_by)->toBeNull();
});

it('builds and drops its tables on sqlite and repairs a half-applied run', function (): void {
    $sessions = require database_path('migrations/2026_12_27_120100_create_live_sessions_table.php');
    $channels = require database_path('migrations/2026_12_27_120000_create_live_channels_table.php');
    $unique = fn (): int => collect(Schema::getIndexes('live_sessions'))
        ->filter(fn (array $index): bool => $index['unique'] && $index['columns'] === ['active_slot'])
        ->count();

    $sessions->down();
    $channels->down();
    expect(Schema::hasTable('live_sessions'))->toBeFalse()->and(Schema::hasTable('live_channels'))->toBeFalse();

    $channels->up();
    $sessions->up();
    expect($unique())->toBe(1)
        ->and(Schema::getForeignKeys('live_sessions'))->toHaveCount(3)
        ->and(Schema::getForeignKeys('live_channels'))->toHaveCount(1);

    Schema::table('live_sessions', fn ($table) => $table->dropUnique('live_sessions_active_slot_unique'));
    $sessions->up();
    $channels->up();
    expect($unique())->toBe(1)->and(Schema::getForeignKeys('live_sessions'))->toHaveCount(3);
});

it('keeps the highest restart count of a session', function (): void {
    $session = liveSession();

    foreach ([[3, 3], [0, 3], [null, 3], [4, 4]] as [$reported, $stored]) {
        liveService()->report(liveReport($session, ['restarts' => $reported]));
        expect($session->fresh()->restarts)->toBe($stored);
    }
});

it('finds the row it locks by the active slot on every path', function (): void {
    liveSupervisorAcks('card');
    $admin = liveAdmin();
    $session = liveSession();
    $reads = [];
    DB::connection()->setQueryGrammar(new class(DB::connection()) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value === true ? '/* for update */' : '';
        }
    });
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (DB::transactionLevel() > 1 && str_starts_with($query->sql, 'select * from "live_sessions"')) {
            $reads[] = $query->sql;
        }
    });

    liveService()->report(liveReport($session));
    liveService()->hide($admin);
    liveService()->reconcile();

    expect($reads)->toHaveCount(4)
        ->and(array_values(array_unique($reads)))->toBe(['select * from "live_sessions" where "active_slot" = ? limit 1 /* for update */']);
});

it('repeats a deadlocked write and counts it once', function (string $write): void {
    Bus::fake();
    liveSupervisorAcks('card');
    $admin = liveAdmin();
    in_array($write, ['saveChannel', 'start'], true) ? liveChannel() : liveSession();

    if ($write === 'reconcile') {
        $this->travel(31)->minutes();
        LiveSession::query()->sole()->update(['last_report_at' => now()->subMinutes(2)]);
    }

    $model = $write === 'saveChannel' ? LiveChannel::class : LiveSession::class;
    $thrown = 0;
    $model::saved(function (LiveChannel|LiveSession $row) use (&$thrown, $write): void {
        if ($thrown < 2 && ($write !== 'push' || $row->wasChanged('confirmed_revision'))) {
            $thrown++;

            throw new QueryException('sqlite', 'update', [], new PDOException('Deadlock found when trying to get lock'));
        }
    });

    try {
        $result = liveRetryingTransactions(fn () => match ($write) {
            'report' => liveService()->report(liveReport(LiveSession::query()->sole())),
            'transition' => liveService()->hide($admin)->revision,
            'push' => liveService()->hide($admin)->isConfirmed(),
            'reconcile' => liveService()->reconcile(),
            'start' => liveService()->start($admin, 'uz', 30)->is(LiveSession::query()->sole()),
            'saveChannel' => liveService()->saveChannel($admin, [
                'label' => 'Boshqa', 'ingest_url' => 'rtmps://b.rtmps.youtube.com:443/live2', 'watch_url' => null,
            ], null)->fresh()->label,
        });
    } finally {
        $model::flushEventListeners();
    }

    expect($thrown)->toBe(2)->and($result)->toBe(match ($write) {
        'report', 'push', 'start' => true,
        'transition' => 2,
        'reconcile' => ['disabled' => 0, 'expired' => 1, 'alerted' => 1, 'lost' => 0],
        'saveChannel' => 'Boshqa',
    });
    Bus::assertDispatchedTimes(SendLiveBroadcastAlertJob::class, $write === 'reconcile' ? 1 : 0);
})->with(['start', 'report', 'transition', 'push', 'reconcile', 'saveChannel']);

it('forgets a silence of an attempt that was rolled back', function (): void {
    Bus::fake();
    $session = liveSession();
    $this->travel(2)->minutes();
    $thrown = false;
    LiveSession::updated(function () use (&$thrown): void {
        if (! $thrown) {
            $thrown = true;

            throw new QueryException('sqlite', 'update', [], new PDOException('Deadlock found when trying to get lock'));
        }
    });
    DB::beforeExecuting(function (string $sql) use (&$thrown, $session): void {
        if ($thrown && str_starts_with($sql, 'select * from "live_sessions"')) {
            DB::connection()->getPdo()->exec('update live_sessions set active_slot = null where id = '.$session->id);
        }
    });

    try {
        expect(liveRetryingTransactions(fn () => liveService()->reconcile()))
            ->toBe(['disabled' => 0, 'expired' => 0, 'alerted' => 0, 'lost' => 0]);
    } finally {
        LiveSession::flushEventListeners();
    }

    Bus::assertNotDispatched(SendLiveBroadcastAlertJob::class);
});

it('raises the alert again in the next minute when it could not be queued', function (): void {
    $session = liveSession();
    $this->travel(1)->minutes();
    Queue::shouldReceive('connection')->once()->andThrow(new RuntimeException('queue down'));

    expect(fn () => liveService()->reconcile())->toThrow(RuntimeException::class, 'queue down')
        ->and($session->fresh()->silence_alerted_at)->toBeNull();

    Bus::fake();
    $this->travel(1)->minutes();
    liveService()->reconcile();
    Bus::assertDispatchedTimes(SendLiveBroadcastAlertJob::class, 1);
    expect($session->fresh()->silence_alerted_at)->not->toBeNull();
});

it('treats a key encrypted under another application key as no key', function (): void {
    liveSupervisorDown();
    $admin = liveAdmin();
    $session = liveSession();
    liveUnreadableKey();

    expect(liveService()->channel()->hasStreamKey())->toBeFalse()
        ->and(liveService()->channel()->streamKeyEnding())->toBeNull()
        ->and(liveService()->output($session->id))->toBeNull()
        ->and(liveService()->stop($admin)->desired)->toBe('off');

    $session->fresh()->update(['active_slot' => null]);
    expect(liveRefusal(fn () => liveService()->start($admin, 'uz', 30)))->toBe('no_key');

    $save = fn (?string $key) => liveService()->saveChannel($admin, [
        'label' => 'Kanal', 'ingest_url' => 'rtmps://a.rtmps.youtube.com:443/live2', 'watch_url' => null,
    ], $key);
    $save(null);
    expect(liveService()->channel()->hasStreamKey())->toBeFalse();
    $save('new-key-12345678');
    expect(liveService()->channel()->stream_key)->toBe('new-key-12345678')
        ->and(liveService()->start($admin, 'uz', 30)->isActive())->toBeTrue();
});

it('adds the live permission to the superadmin role only and takes it back', function (): void {
    $migration = require database_path('migrations/2026_12_27_120200_add_live_manage_permission.php');
    $holders = fn (): array => Role::query()->whereHas('permissions', fn ($query) => $query->where('name', 'live.manage'))->pluck('name')->all();
    $cached = fn (): bool => app(PermissionRegistrar::class)->getPermissions(['name' => 'live.manage'])->isNotEmpty();
    $others = fn (): array => DB::table('role_has_permissions')
        ->where('permission_id', '!=', (int) Permission::query()->where('name', 'live.manage')->value('id'))
        ->orderBy('role_id')->orderBy('permission_id')->get()->map(fn (object $row): array => (array) $row)->all();
    $this->seed(Database\Seeders\RolesAndPermissionsSeeder::class);
    $granted = $others();

    $migration->down();
    expect(Permission::query()->where('name', 'live.manage')->exists())->toBeFalse()->and($cached())->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Permission::query()->where('name', 'live.manage')->count())->toBe(1)
        ->and($holders())->toBe([config('admin.roles.superadmin')])
        ->and($cached())->toBeTrue()
        ->and($others())->toBe($granted);

    Role::findByName(config('admin.roles.operator'), 'web')->givePermissionTo('live.manage');
    $migration->down();
    expect($holders())->toHaveCount(2);
});
