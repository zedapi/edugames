<?php

use Illuminate\Support\Facades\Redis;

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

it('reports dependency health for the configured bearer token', function (): void {
    config(['edugames.internal_health.token' => 'monitor-secret']);

    Redis::shouldReceive('connection')->once()->andReturn(new class
    {
        public function ping(): string
        {
            return 'PONG';
        }
    });

    $response = $this->getJson('/internal/health', ['Authorization' => 'Bearer monitor-secret'])
        ->assertOk()
        ->assertExactJson(['db' => true, 'redis' => true]);

    expect($response->headers->getCookies())->toBeEmpty();
});

it('returns 503 with the failing component when redis is unreachable', function (): void {
    config(['edugames.internal_health.token' => 'monitor-secret']);

    Redis::shouldReceive('connection')->once()->andThrow(new RuntimeException('redis down'));

    $this->getJson('/internal/health', ['Authorization' => 'Bearer monitor-secret'])
        ->assertStatus(503)
        ->assertExactJson(['db' => true, 'redis' => false]);
});

it('returns 503 with the failing component when the database is unreachable', function (): void {
    config(['edugames.internal_health.token' => 'monitor-secret']);

    \Illuminate\Support\Facades\DB::partialMock()
        ->shouldReceive('select')
        ->once()
        ->andThrow(new RuntimeException('db down'));

    Redis::shouldReceive('connection')->once()->andReturn(new class
    {
        public function ping(): string
        {
            return 'PONG';
        }
    });

    $this->getJson('/internal/health', ['Authorization' => 'Bearer monitor-secret'])
        ->assertStatus(503)
        ->assertExactJson(['db' => false, 'redis' => true]);
});
