<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function transcriptMigration(): object
{
    return require base_path('database/migrations/2026_12_22_210000_create_reading_probe_transcripts_table.php');
}

function transcriptForeignKeys(): array
{
    return collect(Schema::getForeignKeys('reading_probe_transcripts'))
        ->filter(fn (array $key): bool => in_array('reading_probe_id', (array) ($key['columns'] ?? []), true))
        ->values()
        ->all();
}

function transcriptIndexNames(): array
{
    return collect(Schema::getIndexes('reading_probe_transcripts'))
        ->pluck('name')
        ->map(fn (?string $name): string => (string) $name)
        ->all();
}

function transcriptUniqueKeysOnProbeId(): array
{
    return collect(Schema::getIndexes('reading_probe_transcripts'))
        ->filter(fn (array $index): bool => (bool) ($index['unique'] ?? false)
            && in_array('reading_probe_id', (array) ($index['columns'] ?? []), true))
        ->values()
        ->all();
}

function widenTranscriptTextMigration(): object
{
    return require base_path('database/migrations/2026_12_22_230000_widen_reading_probe_transcript_text.php');
}

it('re-runs over the table, the foreign key, the unique key and the index without doubling any', function (): void {
    // Schema::create compiles to four statements on MySQL, and the migration is recorded
    // only once up() returns: a failure after the table was created re-runs this. Under one
    // guard over the block the retry returns early and the unique key and cascade never
    // exist, with the migration marked Ran.
    expect(Schema::hasTable('reading_probe_transcripts'))->toBeTrue()
        ->and(transcriptForeignKeys())->toHaveCount(1)
        ->and(transcriptIndexNames())->toContain('reading_probe_transcripts_probe_id_unique')
        ->and(transcriptIndexNames())->toContain('reading_probe_transcripts_created_index');

    transcriptMigration()->up();
    transcriptMigration()->up();

    expect(transcriptForeignKeys())->toHaveCount(1)
        ->and(collect(transcriptIndexNames())->filter(fn (string $name): bool => $name === 'reading_probe_transcripts_probe_id_unique'))->toHaveCount(1)
        ->and(collect(transcriptIndexNames())->filter(fn (string $name): bool => $name === 'reading_probe_transcripts_created_index'))->toHaveCount(1);
});

it('rebuilds every object a partial failure left behind', function (): void {
    Schema::drop('reading_probe_transcripts');

    Schema::create('reading_probe_transcripts', function ($table): void {
        $table->id();
        $table->unsignedBigInteger('reading_probe_id');
        $table->mediumText('text');
        $table->timestamps();
    });

    // The state the first statement leaves when the second never runs.
    expect(transcriptForeignKeys())->toHaveCount(0)
        ->and(transcriptIndexNames())->not->toContain('reading_probe_transcripts_probe_id_unique');

    transcriptMigration()->up();

    expect(transcriptForeignKeys())->toHaveCount(1)
        ->and(transcriptIndexNames())->toContain('reading_probe_transcripts_probe_id_unique')
        ->and(transcriptIndexNames())->toContain('reading_probe_transcripts_created_index');
});

it('drops the table on the one driver down() allows', function (): void {
    expect(Schema::getConnection()->getDriverName())->toBe('sqlite');

    transcriptMigration()->down();

    expect(Schema::hasTable('reading_probe_transcripts'))->toBeFalse();
});

it('adds no second unique key on a host that spelled the first one differently', function (): void {
    Schema::drop('reading_probe_transcripts');

    Schema::create('reading_probe_transcripts', function ($table): void {
        $table->id();
        $table->unsignedBigInteger('reading_probe_id');
        $table->text('text');
        $table->timestamps();
        // The name staging carries, from the first spelling of the create migration.
        $table->unique('reading_probe_id', 'reading_probe_transcripts_reading_probe_id_unique');
    });

    transcriptMigration()->up();

    expect(transcriptUniqueKeysOnProbeId())->toHaveCount(1)
        ->and(transcriptIndexNames())->toContain('reading_probe_transcripts_reading_probe_id_unique')
        ->and(transcriptForeignKeys())->toHaveCount(1);
});

it('refuses down() on a driver that is not sqlite', function (): void {
    // An unreachable host: if the guard were gone, dropIfExists would fail to connect
    // rather than reach any database. No server answers on port 1.
    config([
        'database.connections.not_sqlite' => [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'absent_'.bin2hex(random_bytes(8)),
            'username' => 'nobody',
            'password' => '',
        ],
        'database.default' => 'not_sqlite',
    ]);

    expect(Schema::getConnection()->getDriverName())->toBe('mysql');

    expect(fn () => transcriptMigration()->down())
        ->toThrow(RuntimeException::class, 'sqlite/:memory: only');

    config(['database.default' => 'sqlite']);
});

it('leaves a wide transcript column and an absent table alone', function (): void {
    // text and mediumtext compile to the same sqlite type, so the widening itself cannot
    // be proved here; what is proved is that the step is idempotent and never throws.
    widenTranscriptTextMigration()->up();
    widenTranscriptTextMigration()->up();

    expect(Schema::hasTable('reading_probe_transcripts'))->toBeTrue();

    Schema::drop('reading_probe_transcripts');

    widenTranscriptTextMigration()->up();

    expect(Schema::hasTable('reading_probe_transcripts'))->toBeFalse();
});
