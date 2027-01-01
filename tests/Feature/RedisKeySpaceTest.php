<?php

use Illuminate\Support\Str;
use Tests\TestCase;

it('gives every test of this process its own redis key space', function (): void {
    $first = (string) config('database.redis.options.prefix');
    $second = (string) $this->createApplication()['config']->get('database.redis.options.prefix');

    expect($second)->not->toBe($first);
});

it('never takes the key space of a parallel worker from its ordinal', function (): void {
    $prefix = (string) config('database.redis.options.prefix');

    expect($prefix)->toMatch('/-'.getmypid().'-[0-9a-f]{8}-\d+-$/');
});

it('draws the key space anew for every run, whatever its process number', function (): void {
    $process = new ReflectionProperty(TestCase::class, 'process');
    $kept = $process->getValue();
    $nonce = fn (string $prefix): string => Str::match('/-'.getmypid().'-([0-9a-f]{8})-\d+-$/', $prefix);

    try {
        $process->setValue(null, '');
        $next = (string) $this->createApplication()['config']->get('database.redis.options.prefix');
    } finally {
        $process->setValue(null, $kept);
    }

    $drawn = [$nonce('-'.$kept.'-1-'), $nonce($next)];

    expect($drawn)->not->toContain('')
        ->and($drawn[1])->not->toBe($drawn[0]);
});
