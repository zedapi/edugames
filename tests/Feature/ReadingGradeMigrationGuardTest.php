<?php

use App\Models\EducationGrade;
use App\Models\ReadingPassage;
use Illuminate\Support\Str;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function gradeMigration(): object
{
    return require base_path('database/migrations/2026_12_20_100000_add_grade_id_to_reading_passages.php');
}

function gradeForeignKeys(): array
{
    return collect(Schema::getForeignKeys('reading_passages'))
        ->filter(fn (array $key): bool => in_array('grade_id', (array) ($key['columns'] ?? []), true))
        ->values()
        ->all();
}

function guardPassageRow(array $overrides = []): ReadingPassage
{
    return ReadingPassage::query()->create(array_merge([
        'public_id' => (string) Str::uuid(),
        'title' => 'Kuzgi bog',
        'language' => 'uz',
        'body' => "Kuzda bog sarg'ayadi va daraxtlar barglarini to'kadi.",
        'word_count' => 15,
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
        'grade_id' => null,
    ], $overrides));
}

it('re-runs over its own column and foreign key after the backfill fails', function (): void {
    expect(Schema::hasColumn('reading_passages', 'grade_id'))->toBeTrue()
        ->and(gradeForeignKeys())->toHaveCount(1);

    gradeMigration()->up();

    expect(Schema::hasColumn('reading_passages', 'grade_id'))->toBeTrue()
        ->and(gradeForeignKeys())->toHaveCount(1);

    gradeMigration()->up();

    expect(gradeForeignKeys())->toHaveCount(1);
});

it('resolves a grade label it can read and leaves the rest null', function (): void {
    $grade = EducationGrade::query()->where('number', 3)->firstOrFail();

    $resolvable = guardPassageRow(['grade_label' => '3-sinf']);
    $unresolvable = guardPassageRow(['grade_label' => 'no such grade']);

    $counts = gradeMigration()->backfill();

    expect($counts['resolved'])->toBeGreaterThanOrEqual(1)
        ->and($counts['unresolved'])->toBeGreaterThanOrEqual(1)
        ->and($resolvable->fresh()->grade_id)->toBe($grade->id)
        ->and($unresolvable->fresh()->grade_id)->toBeNull();
});
