<?php

use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Live\LiveBroadcastService;
use Illuminate\Encryption\Encrypter;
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

function liveSupervisorAcks(string $shown): void
{
    Http::fake(['127.0.0.1:3401/*' => Http::response(['applied' => true, 'shown' => $shown, 'applied_at' => 1])]);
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
