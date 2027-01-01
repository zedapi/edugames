<?php

it('gives every test of this process its own redis key space', function (): void {
    $first = (string) config('database.redis.options.prefix');
    $second = (string) $this->createApplication()['config']->get('database.redis.options.prefix');

    expect($second)->not->toBe($first);
});

it('never takes the key space of a parallel worker from its ordinal', function (): void {
    $prefix = (string) config('database.redis.options.prefix');

    expect($prefix)->toMatch('/-'.getmypid().'-[0-9a-f]{8}-\d+-$/');
});
