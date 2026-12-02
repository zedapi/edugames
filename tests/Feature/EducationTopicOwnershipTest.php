<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationTopic;
use App\Models\User;
use App\Services\Materials\EducationCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function seedTopicCatalog(): array
{
    $suffix = Str::lower(Str::random(8));

    $grade = EducationGrade::query()->create([
        'number' => 1,
        'code' => 'grade-'.$suffix,
        'name' => '1-sinf',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $subject = EducationSubject::query()->create([
        'grade_id' => $grade->getKey(),
        'code' => 'subject-'.$suffix,
        'name' => 'Matematika',
        'slug' => 'matematika-'.$suffix,
        'is_active' => true,
        'sort_order' => 1,
    ]);

    return [$grade, $subject];
}

it('keeps a user topic and a catalog topic with the same slug side by side', function (): void {
    [$grade, $subject] = seedTopicCatalog();
    $user = User::factory()->create();

    EducationTopic::query()->create([
        'source_uuid' => (string) Str::uuid(),
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'name' => 'Natural sonlar',
        'slug' => 'natural-sonlar',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $created = app(EducationCatalogService::class)->createTopic([
        'name' => 'Natural sonlar',
        'grade_id' => $grade->getKey(),
        'subject_id' => $subject->getKey(),
    ], 'uz', $user);

    expect($created['is_custom'])->toBeTrue()
        ->and($created['id'])->toBeLessThan(0)
        ->and(EducationTopic::query()->catalog()->where('subject_id', $subject->getKey())->where('slug', 'natural-sonlar')->count())->toBe(1)
        ->and(EducationTopic::query()->ownedBy($user->getKey())->where('slug', 'natural-sonlar')->count())->toBe(1);
});

it('scopes the shared catalog read to rows with no owner', function (): void {
    [$grade, $subject] = seedTopicCatalog();
    $owner = User::factory()->create();
    $stranger = User::factory()->create();

    EducationTopic::query()->create([
        'user_id' => $owner->getKey(),
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'name' => 'Shaxsiy mavzu',
        'slug' => 'shaxsiy-mavzu',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    Cache::flush();
    $slugs = collect(app(EducationCatalogService::class)->catalog('uz', $stranger)['topics'])
        ->pluck('slug')
        ->all();

    expect($slugs)->not->toContain('shaxsiy-mavzu');
});

it('exposes an owned topic only to its owner', function (): void {
    [$grade, $subject] = seedTopicCatalog();
    $owner = User::factory()->create();

    EducationTopic::query()->create([
        'user_id' => $owner->getKey(),
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'name' => 'Shaxsiy mavzu',
        'slug' => 'shaxsiy-mavzu',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    Cache::flush();
    $slugs = collect(app(EducationCatalogService::class)->catalog('uz', $owner)['topics'])
        ->pluck('slug')
        ->all();

    expect($slugs)->toContain('shaxsiy-mavzu');
});

it('removes a user topic when the owning account is deleted', function (): void {
    [$grade, $subject] = seedTopicCatalog();
    $user = User::factory()->create();

    EducationTopic::query()->create([
        'user_id' => $user->getKey(),
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'name' => 'Shaxsiy mavzu',
        'slug' => 'shaxsiy-mavzu',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $user->forceDelete();

    expect(EducationTopic::query()->where('slug', 'shaxsiy-mavzu')->exists())->toBeFalse();
});

it('keeps user topics when catalog rows are pruned', function (): void {
    [$grade, $subject] = seedTopicCatalog();
    $user = User::factory()->create();

    EducationTopic::query()->create([
        'source_uuid' => (string) Str::uuid(),
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'name' => 'Natural sonlar',
        'slug' => 'natural-sonlar',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    EducationTopic::query()->create([
        'user_id' => $user->getKey(),
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'name' => 'Natural sonlar',
        'slug' => 'natural-sonlar',
        'is_active' => true,
        'sort_order' => 2,
    ]);

    DB::table('education_topics')->whereNull('user_id')->delete();

    expect(EducationTopic::query()->ownedBy($user->getKey())->where('slug', 'natural-sonlar')->exists())->toBeTrue()
        ->and(EducationTopic::query()->catalog()->exists())->toBeFalse();
});
