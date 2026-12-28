<?php

use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Live\LiveBroadcastService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const LIVE_TEST_SECRET = 'live-test-live-test-live-test-live-test';
const LIVE_TEST_KEY = 'abcd-efgh-ijkl-mnop-wxyz';

function liveEnable(): void
{
    config()->set('live.enabled', true);
    config()->set('live.secret', LIVE_TEST_SECRET);
    config()->set('live.internal_allowlist', '');
    config()->set('live.control_url', 'http://127.0.0.1:3401');
}

function liveHeaders(string $secret = LIVE_TEST_SECRET): array
{
    return ['X-Live-Secret' => $secret];
}

function liveChannel(): LiveChannel
{
    return LiveChannel::query()->create([
        'label' => 'EduGames sinov kanali',
        'ingest_url' => 'rtmps://a.rtmps.youtube.com:443/live2',
        'stream_key' => LIVE_TEST_KEY,
    ]);
}

function liveAdmin(array $permissions = ['admin_access', 'live_manage']): User
{
    $user = User::factory()->create();
    $user->syncRoles([]);
    $user->syncPermissions(array_map(
        static fn (string $key): string => (string) config('admin.permissions.'.$key),
        $permissions,
    ));

    return $user->fresh();
}

function liveSession(): LiveSession
{
    LiveChannel::query()->exists() || liveChannel();

    return app(LiveBroadcastService::class)->start(liveAdmin(), 'uz', 30);
}

function liveSupervisorDown(): void
{
    Http::fake(['127.0.0.1:3401/*' => Http::failedConnection()]);
}

function liveSigned(array|string $body, int $status = 200, string $label = 'live-control:v2'): Closure
{
    return function (Request $request) use ($body, $status, $label): PromiseInterface {
        $body = is_array($body) ? json_encode([...$body, ...(isset($body['applied']) ? ['revision' => $body['revision'] ?? $request->data()['session']['revision']] : [])]) : $body;
        $key = hash_hmac('sha256', $label, LIVE_TEST_SECRET, true);

        return Http::response($body, $status, ['X-Live-Signature' => hash_hmac('sha256', implode("\n", [
            'res', $status, $request->header('X-Live-Nonce')[0] ?? '', hash('sha256', $body),
        ]), $key)]);
    };
}

function liveInTurn(Closure ...$answers): Closure
{
    return function (Request $request) use (&$answers) {
        return (count($answers) > 1 ? array_shift($answers) : $answers[0])($request);
    };
}

function liveSupervisorAcks(string $shown): void
{
    Http::fake(['127.0.0.1:3401/*' => liveSigned(['applied' => true, 'shown' => $shown, 'applied_at' => 1])]);
}

function liveReport(LiveSession $session, array $overrides = []): array
{
    return array_replace([
        'session_id' => $session->id,
        'revision' => $session->revision,
        'phase' => 'live',
        'reason' => null,
        'shown' => 'game',
        'first_frame_at' => now()->getTimestampMs(),
        'encoder' => ['fps' => 30, 'speed' => 1.0, 'dropped' => 0, 'kbps' => 8100],
        'restarts' => 0,
        'supervisor_started_at' => now()->subHour()->getTimestampMs(),
    ], $overrides);
}

function liveUnreadableKey(): void
{
    LiveChannel::query()->exists() || liveChannel();
    $foreign = new Encrypter(random_bytes(32), (string) config('app.cipher'));

    DB::table('live_channels')->update(['stream_key' => $foreign->encrypt(LIVE_TEST_KEY, false)]);
}

function liveRetryingTransactions(Closure $action): mixed
{
    $manager = DB::getFacadeRoot();
    DB::swap(new class($manager, $manager->connection()->transactionLevel())
    {
        public function __construct(private readonly object $manager, private readonly int $outermost) {}

        public function transaction(Closure $callback, int $attempts = 1): mixed
        {
            for ($attempt = 1; ; $attempt++) {
                $connection = $this->manager->connection();
                $connection->beginTransaction();

                try {
                    $result = $callback($connection);
                    $connection->commit();

                    return $result;
                } catch (Throwable $exception) {
                    $connection->rollBack($this->outermost);

                    if ($attempt >= $attempts || ! str_contains($exception->getMessage(), 'Deadlock found')) {
                        throw $exception;
                    }
                }
            }
        }

        public function __call(string $method, array $arguments): mixed
        {
            return $this->manager->{$method}(...$arguments);
        }
    });

    try {
        return $action();
    } finally {
        DB::swap($manager);
    }
}

const LIVE_TEST_ROOM = '11111111111111111111111111111111';
const LIVE_TEST_PEOPLE = '22222222222222222222222222222222';

function liveMatchData(array $overrides = []): array
{
    return array_replace([
        'room' => LIVE_TEST_ROOM,
        'people' => LIVE_TEST_PEOPLE,
        'status' => 'waiting',
        'mode' => 'subject',
        'created_at' => 1798396627140,
        'host' => ['name' => 'Oydinoy Sinovova', 'connected' => true, 'bot' => false],
        'guest' => ['name' => 'Temurbek Sinovov', 'connected' => true, 'bot' => false],
        'subject' => ['id' => 987654, 'name' => 'Poytaxtlar'],
        'question_count' => 1,
        'too_long' => [],
        'questions' => [[
            'number' => 1, 'text' => 'Yaponiya poytaxti qaysi?', 'options' => ['Tokio', 'Kioto'],
            'correct' => 'Tokio', 'image_url' => '', 'image_unavailable' => false,
        ]],
    ], $overrides);
}

function liveGame(array|false|null|Closure $room, array|null|Closure $rooms = [], ?Closure $control = null, ?Closure $state = null, ?Closure $health = null): void
{
    Http::swap(new Factory);
    Cache::forget('live:game:rest');
    liveCallsTo(null);
    $game = fn (array $body, int $status = 200): Closure => liveSigned($body, $status, 'live-game:v2');
    $silent = Http::failedConnection();
    $answers = [
        '/state' => $state ?? liveSigned(['version' => 2, 'sound' => true, 'game' => true, 'sound_switches' => true]),
        '/healthz' => $health ?? $silent,
        '/control' => $control ?? $silent,
        '/internal/live/v2/rooms' => $rooms instanceof Closure ? $rooms : ($rooms === null ? $silent : $game(['rooms' => $rooms])),
        '/internal/live/v2/room' => match (true) {
            $room === null => $silent,
            $room === false => $game(['error' => 'room_gone'], 404),
            $room instanceof Closure => $room,
            default => $game(['room' => $room]),
        },
    ];

    Http::fake(function (Request $request) use ($answers) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        liveCallsTo($path, true);

        return $answers[$path]($request);
    });
}

function liveCallsTo(?string $path, bool $add = false): int
{
    static $calls = [];

    if ($path === null) {
        $calls = [];

        return 0;
    }

    return $calls[$path] = ($calls[$path] ?? 0) + ($add ? 1 : 0);
}

function liveRoomSession(): LiveSession
{
    liveSession()->update(['source' => LiveSession::SOURCE_ROOM]);

    return LiveSession::query()->active()->sole();
}
