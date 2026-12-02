<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('games.online_history.prune_enabled', true);
    config()->set('games.online_history.retention_days', 90);

    $this->insertRoom = function (string $roomCode, string $createdAt, ?string $lastActivityAt = null): int {
        return DB::table('online_game_rooms')->insertGetId([
            'room_code' => $roomCode,
            'subject_name' => 'Fixture subject',
            'host_name' => 'Host',
            'created_at' => $createdAt,
            'last_activity_at' => $lastActivityAt,
        ]);
    };

    $this->insertResult = function (string $roomCode, string $createdAt): int {
        return DB::table('online_game_results')->insertGetId([
            'room_code' => $roomCode,
            'subject_name' => 'Fixture subject',
            'host_name' => 'Host',
            'guest_name' => 'Guest',
            'winner' => 'host',
            'finish_reason' => 'rope',
            'ended_at' => $createdAt,
            'created_at' => $createdAt,
        ]);
    };

    $this->roomExists = fn (int $id): bool => DB::table('online_game_rooms')->where('id', $id)->exists();
    $this->resultExists = fn (int $id): bool => DB::table('online_game_results')->where('id', $id)->exists();
});

it('removes online game rooms and results past the retention window and keeps the rest', function (): void {
    $staleRoom = ($this->insertRoom)('STALE1', now()->subDays(91)->toDateTimeString());
    $freshRoom = ($this->insertRoom)('FRESH1', now()->subDays(89)->toDateTimeString());
    $staleResult = ($this->insertResult)('STALE1', now()->subDays(120)->toDateTimeString());
    $freshResult = ($this->insertResult)('FRESH1', now()->subDay()->toDateTimeString());

    $this->artisan('games:prune-online-history', ['--apply' => true])->assertSuccessful();

    expect(($this->roomExists)($staleRoom))->toBeFalse()
        ->and(($this->roomExists)($freshRoom))->toBeTrue()
        ->and(($this->resultExists)($staleResult))->toBeFalse()
        ->and(($this->resultExists)($freshResult))->toBeTrue();
});

it('keeps a row on the retention boundary itself', function (): void {
    $boundaryRoom = ($this->insertRoom)('EDGE1', now()->subDays(90)->addMinute()->toDateTimeString());

    $this->artisan('games:prune-online-history', ['--apply' => true])->assertSuccessful();

    expect(($this->roomExists)($boundaryRoom))->toBeTrue();
});

it('keeps a re-used room whose created_at is stale but whose activity is fresh', function (): void {
    $revivedRoom = ($this->insertRoom)(
        'REUSED1',
        now()->subDays(400)->toDateTimeString(),
        now()->subDay()->toDateTimeString(),
    );
    $abandonedRoom = ($this->insertRoom)(
        'ABANDONED1',
        now()->subDays(400)->toDateTimeString(),
        now()->subDays(200)->toDateTimeString(),
    );

    $this->artisan('games:prune-online-history', ['--apply' => true])->assertSuccessful();

    expect(($this->roomExists)($revivedRoom))->toBeTrue()
        ->and(($this->roomExists)($abandonedRoom))->toBeFalse();
});

it('falls back to the documented 90-day window when retention is absent or unparsable', function (mixed $configured): void {
    config()->set('games.online_history.retention_days', $configured);

    $keptRoom = ($this->insertRoom)('KEEP90', now()->subDays(89)->toDateTimeString());
    $droppedRoom = ($this->insertRoom)('DROP90', now()->subDays(91)->toDateTimeString());

    $this->artisan('games:prune-online-history', ['--apply' => true])->assertSuccessful();

    expect(($this->roomExists)($keptRoom))->toBeTrue()
        ->and(($this->roomExists)($droppedRoom))->toBeFalse();
})->with([
    'null' => [null],
    'zero' => [0],
    'negative' => [-5],
    'empty string' => [''],
    'unparsable' => ['ninety'],
]);

// The window is resolved twice on purpose — once in config/games.php from the env key, once in
// the command as a guard against a runtime-overridden config. Only the command half was covered;
// this evaluates the config file itself so the two halves cannot drift apart.
it('resolves the retention window from the env key inside config/games.php', function (?string $env, int $expected): void {
    $previous = getenv('ONLINE_GAME_HISTORY_RETENTION_DAYS');

    if ($env === null) {
        putenv('ONLINE_GAME_HISTORY_RETENTION_DAYS');
        unset($_ENV['ONLINE_GAME_HISTORY_RETENTION_DAYS'], $_SERVER['ONLINE_GAME_HISTORY_RETENTION_DAYS']);
    } else {
        putenv('ONLINE_GAME_HISTORY_RETENTION_DAYS='.$env);
        $_ENV['ONLINE_GAME_HISTORY_RETENTION_DAYS'] = $env;
        $_SERVER['ONLINE_GAME_HISTORY_RETENTION_DAYS'] = $env;
    }

    try {
        $config = require base_path('config/games.php');

        expect($config['online_history']['retention_days'])->toBe($expected)
            ->and($config['online_history']['prune_enabled'])->toBeFalse();
    } finally {
        putenv('ONLINE_GAME_HISTORY_RETENTION_DAYS');
        unset($_ENV['ONLINE_GAME_HISTORY_RETENTION_DAYS'], $_SERVER['ONLINE_GAME_HISTORY_RETENTION_DAYS']);

        if ($previous !== false) {
            putenv('ONLINE_GAME_HISTORY_RETENTION_DAYS='.$previous);
            $_ENV['ONLINE_GAME_HISTORY_RETENTION_DAYS'] = $previous;
            $_SERVER['ONLINE_GAME_HISTORY_RETENTION_DAYS'] = $previous;
        }
    }
})->with([
    'unset falls back to the documented default' => [null, 90],
    'unparsable falls back to the documented default' => ['ninety', 90],
    'zero falls back to the documented default' => ['0', 90],
    'negative falls back to the documented default' => ['-5', 90],
    'positive but too small is raised to the floor' => ['5', 30],
    'a sane window is kept as written' => ['365', 365],
]);

it('clamps a positive but too-small retention up to the 30-day floor', function (): void {
    config()->set('games.online_history.retention_days', 5);

    $keptRoom = ($this->insertRoom)('KEEP30', now()->subDays(29)->toDateTimeString());
    $droppedRoom = ($this->insertRoom)('DROP30', now()->subDays(31)->toDateTimeString());

    $this->artisan('games:prune-online-history', ['--apply' => true])->assertSuccessful();

    expect(($this->roomExists)($keptRoom))->toBeTrue()
        ->and(($this->roomExists)($droppedRoom))->toBeFalse();
});

it('only counts candidate rows when --apply is absent', function (): void {
    $staleRoom = ($this->insertRoom)('PREVIEW1', now()->subDays(400)->toDateTimeString());
    $staleResult = ($this->insertResult)('PREVIEW1', now()->subDays(400)->toDateTimeString());
    ($this->insertRoom)('PREVIEW2', now()->subDay()->toDateTimeString());

    $this->artisan('games:prune-online-history')
        ->expectsOutputToContain('games.online_history_prune_preview table=online_game_rooms retention_days=90 rows=1')
        ->expectsOutputToContain('games.online_history_prune_preview table=online_game_results retention_days=90 rows=1')
        ->assertSuccessful();

    expect(($this->roomExists)($staleRoom))->toBeTrue()
        ->and(($this->resultExists)($staleResult))->toBeTrue();
});

it('skips a row the writer revives between the probe and the delete', function (): void {
    $revivedRoom = ($this->insertRoom)('REVIVE1', now()->subDays(400)->toDateTimeString(), now()->subDays(300)->toDateTimeString());
    $doomedRoom = ($this->insertRoom)('DOOMED1', now()->subDays(400)->toDateTimeString(), now()->subDays(300)->toDateTimeString());

    $revived = false;
    DB::listen(function ($query) use (&$revived, $revivedRoom): void {
        // 'order by' pins this to the id probe: Schema::hasTable's own select fires first,
        // and reviving the row there would happen before the probe and prove nothing.
        if ($revived
            || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')
            || ! str_contains($query->sql, 'online_game_rooms')
            || ! str_contains($query->sql, 'order by')) {
            return;
        }

        $revived = true;
        DB::table('online_game_rooms')
            ->where('id', $revivedRoom)
            ->update(['last_activity_at' => now()->toDateTimeString()]);
    });

    $this->artisan('games:prune-online-history', ['--apply' => true])->assertSuccessful();

    expect($revived)->toBeTrue()
        ->and(($this->roomExists)($revivedRoom))->toBeTrue()
        ->and(($this->roomExists)($doomedRoom))->toBeFalse();
});

it('still previews and counts while the flag is false and no override is passed', function (): void {
    config()->set('games.online_history.prune_enabled', false);

    $staleRoom = ($this->insertRoom)('GATED1', now()->subDays(400)->toDateTimeString());
    $staleResult = ($this->insertResult)('GATED1', now()->subDays(400)->toDateTimeString());

    $this->artisan('games:prune-online-history')
        ->expectsOutputToContain('games.online_history_prune_preview table=online_game_rooms retention_days=90 rows=1')
        ->expectsOutputToContain('games.online_history_prune_preview table=online_game_results retention_days=90 rows=1')
        ->assertSuccessful();

    expect(($this->roomExists)($staleRoom))->toBeTrue()
        ->and(($this->resultExists)($staleResult))->toBeTrue();
});

it('deletes nothing for --apply alone while the flag is false and still reports the counts', function (): void {
    config()->set('games.online_history.prune_enabled', false);

    $staleRoom = ($this->insertRoom)('STALE2', now()->subDays(400)->toDateTimeString());
    $staleResult = ($this->insertResult)('STALE2', now()->subDays(400)->toDateTimeString());

    $this->artisan('games:prune-online-history', ['--apply' => true])
        ->expectsOutputToContain('games.online_history_prune_preview table=online_game_rooms retention_days=90 rows=1')
        ->assertSuccessful();

    expect(($this->roomExists)($staleRoom))->toBeTrue()
        ->and(($this->resultExists)($staleResult))->toBeTrue();
});

it('prunes while the flag is false only when --override-gate is passed', function (): void {
    config()->set('games.online_history.prune_enabled', false);

    $staleRoom = ($this->insertRoom)('STALE3', now()->subDays(400)->toDateTimeString());
    $staleResult = ($this->insertResult)('STALE3', now()->subDays(400)->toDateTimeString());

    $this->artisan('games:prune-online-history', ['--apply' => true, '--override-gate' => true])->assertSuccessful();

    expect(($this->roomExists)($staleRoom))->toBeFalse()
        ->and(($this->resultExists)($staleResult))->toBeFalse();
});

it('runs the delete loop once per chunk until every stale row is gone', function (): void {
    $staleRooms = [
        ($this->insertRoom)('CHUNK1', now()->subDays(400)->toDateTimeString()),
        ($this->insertRoom)('CHUNK2', now()->subDays(300)->toDateTimeString()),
        ($this->insertRoom)('CHUNK3', now()->subDays(200)->toDateTimeString()),
    ];
    $freshRoom = ($this->insertRoom)('CHUNK4', now()->subDay()->toDateTimeString());

    $deletes = 0;
    DB::listen(function ($query) use (&$deletes): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'delete')) {
            $deletes++;
        }
    });

    $this->artisan('games:prune-online-history', ['--chunk' => 1, '--apply' => true, '--override-gate' => true])->assertSuccessful();

    expect($deletes)->toBe(3)
        ->and(($this->roomExists)($freshRoom))->toBeTrue();

    foreach ($staleRooms as $id) {
        expect(($this->roomExists)($id))->toBeFalse();
    }
});

it('clamps an out-of-range chunk size and still prunes exactly the stale rows', function (int $chunk, int $expectedDeletes, int $expectedProbes): void {
    $staleRooms = [
        ($this->insertRoom)('CLAMP1', now()->subDays(400)->toDateTimeString()),
        ($this->insertRoom)('CLAMP2', now()->subDays(300)->toDateTimeString()),
        ($this->insertRoom)('CLAMP3', now()->subDays(200)->toDateTimeString()),
    ];
    $freshRoom = ($this->insertRoom)('CLAMP4', now()->subDay()->toDateTimeString());

    $deletes = 0;
    $probes = [];
    DB::listen(function ($query) use (&$deletes, &$probes): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'delete')) {
            $deletes++;
        }

        if (str_contains($query->sql, 'online_game_rooms') && str_contains($query->sql, 'order by')) {
            $probes[] = $query->sql;
        }
    });

    $this->artisan('games:prune-online-history', ['--chunk' => $chunk, '--apply' => true, '--override-gate' => true])->assertSuccessful();

    // The probe count is what the short-chunk break buys: one extra empty round-trip per
    // table without it, and the candidate set is exhausted once a pass comes back short.
    expect($deletes)->toBe($expectedDeletes)
        ->and($probes)->toHaveCount($expectedProbes)
        ->and(($this->roomExists)($freshRoom))->toBeTrue();

    foreach ($staleRooms as $id) {
        expect(($this->roomExists)($id))->toBeFalse();
    }
})->with([
    'above the ceiling is capped to one wide sweep' => [99999, 1, 1],
    'negative is raised to a single row per pass' => [-5, 3, 4],
    'zero falls back to the default chunk' => [0, 1, 1],
]);

it('caps the probe limit at 5000 however large the requested chunk is', function (): void {
    ($this->insertRoom)('CEILING1', now()->subDays(400)->toDateTimeString());

    $probes = [];
    DB::listen(function ($query) use (&$probes): void {
        if (str_contains($query->sql, 'online_game_rooms') && str_contains($query->sql, 'order by')) {
            $probes[] = $query->sql;
        }
    });

    $this->artisan('games:prune-online-history', ['--chunk' => 99999, '--apply' => true, '--override-gate' => true])->assertSuccessful();

    expect($probes)->toHaveCount(1)
        ->and($probes[0])->toContain('limit 5000')
        ->and($probes[0])->not->toContain('99999');
});

it('leaves the scheduled sweep filtered out while disabled', function (): void {
    config()->set('games.online_history.prune_enabled', false);

    $staleRoom = ($this->insertRoom)('STALE4', now()->subDays(400)->toDateTimeString());

    Artisan::call('inspire');

    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'games:prune-online-history'));

    expect($event)->not->toBeNull()
        ->and($event->filtersPass($this->app))->toBeFalse()
        // Without --apply the scheduled run would only ever count, never prune.
        ->and((string) $event->command)->toContain('--apply')
        ->and(($this->roomExists)($staleRoom))->toBeTrue();
});

it('lets the scheduled sweep run once the flag is enabled', function (): void {
    config()->set('games.online_history.prune_enabled', true);

    Artisan::call('inspire');

    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'games:prune-online-history'));

    expect($event)->not->toBeNull()
        ->and($event->filtersPass($this->app))->toBeTrue();
});
