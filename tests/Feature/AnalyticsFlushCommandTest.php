<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-07-12 10:00:00');
    config(['games.stats.store' => 'array']);
    // No Redis buckets -> the flush service reads empty hashes and writes nothing.
    Redis::shouldReceive('hGetAll')->andReturn([]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('flushes yesterday analytics by default', function (): void {
    $this->artisan('analytics:flush-daily')
        ->expectsOutputToContain('Flushed analytics for 2026-07-11. Game stats: 0. User activities: 0.')
        ->assertSuccessful();
});

it('flushes today analytics when requested', function (): void {
    $this->artisan('analytics:flush-daily', ['--date' => 'today'])
        ->expectsOutputToContain('Flushed analytics for 2026-07-12.')
        ->assertSuccessful();
});

it('flushes an explicit analytics date', function (): void {
    $this->artisan('analytics:flush-daily', ['--date' => '2026-01-15'])
        ->expectsOutputToContain('Flushed analytics for 2026-01-15.')
        ->assertSuccessful();
});

it('flushes aggregated game play stats for yesterday by default', function (): void {
    $this->artisan('games:flush-play-stats')
        ->expectsOutputToContain('Flushed aggregated game stats for 2026-07-11. Applied plays: 0.')
        ->assertSuccessful();
});
