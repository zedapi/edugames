<?php

namespace App\Http\Controllers;

use App\Services\Materials\AiGenerationConfig;
use App\Support\SchedulerHeartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

class InternalHealthController extends Controller
{
    public function __construct(private readonly SchedulerHeartbeat $heartbeat) {}

    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('edugames.internal_health.token', '');

        if ($token === '') {
            return response()->json(['message' => 'Not Found'], 404);
        }

        $provided = (string) $request->bearerToken();

        if ($provided === '' || ! hash_equals($token, $provided)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $db = $this->databaseHealthy();
        $redis = $this->redisHealthy();

        $healthy = $db && $redis;

        // Backlog and heartbeat never change the status: a deploy or a load balancer may read it.
        return response()->json(
            [
                'db' => $db,
                'redis' => $redis,
                'queues' => $healthy ? $this->queues() : null,
                'scheduler' => $healthy ? $this->scheduler() : null,
            ],
            $healthy ? 200 : 503,
        );
    }

    /**
     * @return array<string, array{waiting: int, oldest_age_seconds: int|null}>|null
     */
    private function queues(): ?array
    {
        $default = (string) config('queue.default');
        $connections = [
            (string) config("queue.connections.{$default}.queue", 'default') => $default,
            AiGenerationConfig::queueName() => AiGenerationConfig::queueConnection(),
        ];

        try {
            $queues = [];

            foreach ($connections as $name => $connection) {
                $queue = Queue::connection($connection);
                $createdAt = $queue->creationTimeOfOldestPendingJob($name);

                $queues[$name] = [
                    'waiting' => $queue->pendingSize($name),
                    'oldest_age_seconds' => $createdAt === null ? null : max(0, now()->getTimestamp() - (int) $createdAt),
                ];
            }

            return $queues;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{last_run_age_seconds: int|null}|null
     */
    private function scheduler(): ?array
    {
        try {
            return ['last_run_age_seconds' => $this->heartbeat->ageSeconds()];
        } catch (\Throwable) {
            return null;
        }
    }

    private function databaseHealthy(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function redisHealthy(): bool
    {
        try {
            return in_array((string) Redis::connection()->ping(), ['1', 'PONG'], true);
        } catch (\Throwable) {
            return false;
        }
    }
}
