<?php

use App\Models\SearchDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('rebuilds the denormalized static search documents and reports the processed count', function (): void {
    // Static game documents are produced only by the rebuild, not by the
    // migration-seeded education-subject/plan documents.
    expect(SearchDocument::query()->where('searchable_type', 'static_game')->exists())->toBeFalse();

    $initialTotal = SearchDocument::query()->count();

    $this->artisan('search:rebuild')
        ->expectsOutputToContain('Search index rebuilt.')
        ->assertSuccessful();

    expect(SearchDocument::query()->where('searchable_type', 'static_game')->count())->toBeGreaterThan(0)
        ->and(SearchDocument::query()->where('document_key', 'static_game:uz:tug_of_war')->exists())->toBeTrue()
        ->and(SearchDocument::query()->count())->toBeGreaterThan($initialTotal);
});

it('is idempotent and never duplicates search documents across repeated rebuilds', function (): void {
    $this->artisan('search:rebuild')->assertSuccessful();

    $firstTotal = SearchDocument::query()->count();
    expect($firstTotal)->toBeGreaterThan(0);

    $this->artisan('search:rebuild')->assertSuccessful();

    $secondTotal = SearchDocument::query()->count();
    $distinctKeys = SearchDocument::query()->distinct()->count('document_key');

    expect($secondTotal)->toBe($firstTotal)
        ->and($distinctKeys)->toBe($secondTotal);
});

it('clamps an out-of-range chunk option and still rebuilds', function (): void {
    $this->artisan('search:rebuild', ['--chunk' => 1])->assertSuccessful();
    expect(SearchDocument::query()->count())->toBeGreaterThan(0);

    $this->artisan('search:rebuild', ['--chunk' => 999999])->assertSuccessful();
    expect(SearchDocument::query()->count())->toBeGreaterThan(0);
});

function seedWithdrawnSubjectDocuments(): void
{
    foreach (range(1, 6) as $number) {
        $subject = \App\Models\EducationSubject::query()->create(['name' => 'Fizika '.$number, 'slug' => 'fizika-prune-'.$number]);
        SearchDocument::query()->create([
            'document_key' => 'App.Models.EducationSubject:'.$subject->id,
            'searchable_type' => 'education_subject', 'searchable_id' => $subject->id,
            'category' => 'subjects', 'visibility' => 'public', 'status' => 'active',
            'title' => 'Fizika '.$number, 'url' => '/uz/games',
        ]);
    }
}

it('keeps subject refresh observation to delete old indexed rows on the incremental path', function (): void {
    expect(app(\App\Services\Search\SearchDocumentIndexer::class)->modelClasses())->toContain(\App\Models\EducationSubject::class);
    \Illuminate\Support\Facades\Queue::fake();
    $subject = \App\Models\EducationSubject::query()->create(['name' => 'Fizika', 'slug' => 'fizika-refresh-prune']);
    $document = SearchDocument::query()->create([
        'document_key' => 'App.Models.EducationSubject:'.$subject->id,
        'searchable_type' => 'education_subject', 'searchable_id' => $subject->id,
        'category' => 'subjects', 'visibility' => 'public', 'status' => 'active',
        'title' => 'Fizika', 'url' => '/uz/games',
    ]);
    $subject->update(['name' => 'Fizika yangilandi']);

    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RefreshSearchDocumentJob::class,
        fn (\App\Jobs\RefreshSearchDocumentJob $job): bool => $job->modelClass === $subject::class && $job->modelId === $subject->id && ! $job->delete);
    $job = \Illuminate\Support\Facades\Queue::pushed(\App\Jobs\RefreshSearchDocumentJob::class)->first();
    $job->handle(app(\App\Services\Search\SearchDocumentIndexer::class));
    expect(SearchDocument::query()->whereKey($document->id)->exists())->toBeFalse();
});

it('reports an expected subject prune and reports zero on the next rebuild', function (): void {
    seedWithdrawnSubjectDocuments();
    SearchDocument::query()->create([
        'document_key' => 'App.Models.EducationSubject:999999', 'searchable_type' => 'education_subject',
        'searchable_id' => 999999, 'category' => 'subjects', 'visibility' => 'public', 'status' => 'active',
        'title' => 'Orphan subject', 'url' => '/uz/games',
    ]);
    $this->artisan('search:rebuild', ['--expect-deleted' => 'education_subject'])
        ->expectsOutputToContain('education_subject: created=0 deleted=7')->assertSuccessful();
    expect(SearchDocument::query()->where('searchable_type', 'education_subject')->exists())->toBeFalse();
    $this->artisan('search:rebuild')->expectsOutputToContain('education_subject: created=0 deleted=0')->assertSuccessful();
});

it('refuses a rebuild that would prune retired subject documents without the expectation flag', function (): void {
    seedWithdrawnSubjectDocuments();
    $before = SearchDocument::query()->count();

    $this->artisan('search:rebuild')
        ->expectsOutputToContain('Run the approved prune once with --expect-deleted=education_subject.')
        ->assertFailed();

    expect(SearchDocument::query()->where('searchable_type', 'education_subject')->count())->toBe(6)
        ->and(SearchDocument::query()->count())->toBe($before)
        ->and(SearchDocument::query()->where('searchable_type', 'static_game')->exists())->toBeFalse();
});

it('fails a rebuild when unexpected drift exceeds the small class threshold', function (): void {
    \Illuminate\Support\Facades\Queue::fake();
    seedBlogPostsWithoutDocuments(6);

    $this->artisan('search:rebuild')->expectsOutputToContain('blog_post: drift 6 exceeds 5')->assertFailed();
});

function seedBlogPostsWithoutDocuments(int $count): void
{
    $author = \App\Models\User::factory()->create();

    foreach (range(1, $count) as $index) {
        \App\Models\BlogPost::query()->create([
            'public_id' => (string) \Illuminate\Support\Str::ulid(),
            'translation_key' => (string) \Illuminate\Support\Str::ulid(),
            'author_id' => $author->getKey(),
            'category_id' => null,
            'locale' => 'uz',
            'title' => 'Drift post '.$index,
            'slug' => 'drift-post-'.$index,
            'excerpt' => 'Drift excerpt',
            'content' => '<p>Drift content</p>',
            'views_count' => 0,
            'is_featured' => false,
            'is_published' => true,
            'published_at' => now()->subMinutes($index),
        ]);
    }

    expect(SearchDocument::query()->where('searchable_type', 'blog_post')->exists())->toBeFalse();
}

it('removes the static game documents of a game the catalog no longer offers', function (): void {
    SearchDocument::query()->create([
        'document_key' => 'static_game:uz:retired_game',
        'searchable_type' => 'static_game', 'searchable_id' => null,
        'category' => 'games', 'visibility' => 'public', 'status' => 'active',
        'title' => 'Retired game', 'url' => '/uz/games/retired-game',
    ]);

    $this->artisan('search:rebuild')->assertSuccessful();

    expect(SearchDocument::query()->where('document_key', 'static_game:uz:retired_game')->exists())->toBeFalse()
        ->and(SearchDocument::query()->where('document_key', 'static_game:uz:tug_of_war')->exists())->toBeTrue();
});
