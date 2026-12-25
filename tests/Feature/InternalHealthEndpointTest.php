<?php

use App\Support\SchedulerHeartbeat;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * @param  array<string, array{0: int, 1: int|null}>  $backlogs  waiting jobs and creation time, by connection
 */
function healthBacklogs(array $backlogs): void
{
    config([
        'queue.default' => 'redis',
        'queue.connections.redis.queue' => 'default',
        'ai_generation.queue.connection' => 'ai-generation',
        'ai_generation.queue.name' => 'ai-generation',
    ]);

    Queue::shouldReceive('connection')->andReturnUsing(fn (string $name): object => new class($backlogs[$name])
    {
        public function __construct(private readonly array $backlog) {}

        public function pendingSize(string $queue): int
        {
            return $this->backlog[0];
        }

        public function creationTimeOfOldestPendingJob(string $queue): ?int
        {
            return $this->backlog[1];
        }
    });
}

function healthyRedis(): void
{
    Redis::shouldReceive('connection')->andReturn(new class
    {
        public function ping(): string
        {
            return 'PONG';
        }
    });
}

it('closes the internal health endpoint with 404 when no token is configured', function (): void {
    config(['edugames.internal_health.token' => null]);

    $this->getJson('/internal/health', ['Authorization' => 'Bearer anything'])
        ->assertNotFound();
});

it('rejects a wrong bearer token without reporting dependency state', function (): void {
    config(['edugames.internal_health.token' => 'monitor-secret']);

    $this->getJson('/internal/health', ['Authorization' => 'Bearer wrong'])
        ->assertUnauthorized();

    $this->getJson('/internal/health')
        ->assertUnauthorized();
});

it('reports dependency, queue and scheduler state for the configured bearer token', function (): void {
    $this->freezeSecond();
    config(['edugames.internal_health.token' => 'monitor-secret']);
    healthyRedis();
    healthBacklogs(['redis' => [3, now()->getTimestamp() - 125], 'ai-generation' => [0, null]]);
    event(new CommandFinished('schedule:run', new ArrayInput([]), new NullOutput, 0));
    $this->travel(40)->seconds();

    $response = $this->getJson('/internal/health', ['Authorization' => 'Bearer monitor-secret'])
        ->assertOk()
        ->assertExactJson([
            'db' => true,
            'redis' => true,
            'queues' => [
                'default' => ['waiting' => 3, 'oldest_age_seconds' => 165],
                'ai-generation' => ['waiting' => 0, 'oldest_age_seconds' => null],
            ],
            'scheduler' => ['last_run_age_seconds' => 40],
        ]);

    expect($response->headers->getCookies())->toBeEmpty();
});

it('keeps answering 200 for a long backlog and a scheduler that never ran', function (): void {
    $this->freezeSecond();
    config(['edugames.internal_health.token' => 'monitor-secret']);
    healthyRedis();
    healthBacklogs([
        'redis' => [5000, now()->subDays(2)->getTimestamp()],
        'ai-generation' => [1, now()->getTimestamp() + 5],
    ]);

    $this->getJson('/internal/health', ['Authorization' => 'Bearer monitor-secret'])
        ->assertOk()
        ->assertExactJson([
            'db' => true,
            'redis' => true,
            'queues' => [
                'default' => ['waiting' => 5000, 'oldest_age_seconds' => 172800],
                'ai-generation' => ['waiting' => 1, 'oldest_age_seconds' => 0],
            ],
            'scheduler' => ['last_run_age_seconds' => null],
        ]);
});

it('keeps the dependency answer when a queue or the heartbeat cannot be read', function (): void {
    config(['edugames.internal_health.token' => 'monitor-secret']);
    healthyRedis();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('queue-host.internal refused'));
    $this->mock(SchedulerHeartbeat::class)->shouldReceive('ageSeconds')->andThrow(new RuntimeException('cache-host.internal refused'));

    $this->getJson('/internal/health', ['Authorization' => 'Bearer monitor-secret'])
        ->assertOk()
        ->assertExactJson(['db' => true, 'redis' => true, 'queues' => null, 'scheduler' => null]);
});

it('takes only a finished schedule run as the heartbeat', function (string $command, int $exitCode, bool $counts): void {
    event(new CommandFinished($command, new ArrayInput([]), new NullOutput, $exitCode));

    expect(app(SchedulerHeartbeat::class)->ageSeconds() !== null)->toBe($counts);
})->with([
    'the scheduler' => ['schedule:run', 0, true],
    'a failed scheduler' => ['schedule:run', 1, false],
    'another command' => ['schedule:list', 0, false],
]);

it('returns 503 with the failing component when redis is unreachable', function (): void {
    config(['edugames.internal_health.token' => 'monitor-secret']);

    Redis::shouldReceive('connection')->once()->andThrow(new RuntimeException('redis down'));

    $this->getJson('/internal/health', ['Authorization' => 'Bearer monitor-secret'])
        ->assertStatus(503)
        ->assertExactJson(['db' => true, 'redis' => false, 'queues' => null, 'scheduler' => null]);
});

it('returns 503 with the failing component when the database is unreachable', function (): void {
    config(['edugames.internal_health.token' => 'monitor-secret']);

    \Illuminate\Support\Facades\DB::partialMock()
        ->shouldReceive('select')
        ->once()
        ->andThrow(new RuntimeException('db down'));

    healthyRedis();

    $this->getJson('/internal/health', ['Authorization' => 'Bearer monitor-secret'])
        ->assertStatus(503)
        ->assertExactJson(['db' => false, 'redis' => true, 'queues' => null, 'scheduler' => null]);
});
