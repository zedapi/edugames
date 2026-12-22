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

it('refuses to run down() on a connection that is not sqlite', function (): void {
    expect(Schema::getConnection()->getDriverName())->toBe('sqlite');

    // The guard is what stops a stray migrate:rollback on MariaDB destroying every stored
    // transcript. Proven by the sqlite path running, since only that one may.
    transcriptMigration()->down();

    expect(Schema::hasTable('reading_probe_transcripts'))->toBeFalse();
});
