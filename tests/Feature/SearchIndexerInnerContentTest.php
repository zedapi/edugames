<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\SavedItem;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Search\SearchDocumentIndexer;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('indexes numeric and written material grades as the same padded facet', function (string $grade): void {
    config(['search.blob_reads_enabled' => true]);
    $item = SavedItem::query()->create([
        'user_id' => User::factory()->create()->id, 'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PUBLIC, 'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Mavzular toʻplami', 'language' => 'uz', 'grade_label' => $grade,
        'subject_name' => 'Fizika', 'payload' => [],
    ]);
    app(SearchDocumentIndexer::class)->indexModel($item);
    $document = SearchDocument::query()->where('searchable_type', 'saved_item')->where('searchable_id', $item->id)->firstOrFail();

    expect($document->search_blob)->toStartWith('sinf07 ');
    $this->getJson('/api/search?q=7-sinf&type=materials&locale=uz')->assertOk()->assertJsonPath('total', 1)
        ->assertJsonPath('results.0.title', 'Mavzular toʻplami');
    $this->getJson('/api/search?q=fizika&type=materials&locale=uz')->assertOk()->assertJsonPath('total', 1);
})->with(['7', '7-sinf', '7 класс', 'grade 7']);

it('does not confuse first-grade materials with tenth- or eleventh-grade materials', function (): void {
    config(['search.blob_reads_enabled' => true]);
    $user = User::factory()->create();
    $indexer = app(SearchDocumentIndexer::class);
    foreach ([1, 10, 11] as $grade) {
        $item = SavedItem::query()->create([
            'user_id' => $user->id, 'item_type' => 'crossword', 'visibility' => SavedItem::VISIBILITY_PUBLIC,
            'status' => SavedItem::STATUS_PUBLISHED, 'title' => 'Dars '.$grade, 'language' => 'uz',
            'grade_label' => (string) $grade, 'payload' => [],
        ]);
        $indexer->indexModel($item);
    }

    $this->getJson('/api/search?q=1-sinf&type=materials&locale=uz')->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('results.0.title', 'Dars 1');
});

it('indexes every grade selected for a game set as a facet', function (): void {
    config(['search.blob_reads_enabled' => true]);
    $first = \App\Models\EducationGrade::query()->create(['name' => '1-sinf', 'number' => 1, 'sort_order' => 1, 'is_active' => true]);
    $second = \App\Models\EducationGrade::query()->create(['name' => '7-sinf', 'number' => 7, 'sort_order' => 7, 'is_active' => true]);
    $subject = \App\Models\EducationSubject::query()->create(['name' => 'Fizika', 'slug' => 'fizika-multi-grade-search']);
    $set = ContentSet::query()->create([
        'public_id' => (string) \Illuminate\Support\Str::ulid(), 'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'owner_id' => User::factory()->create()->id, 'grade_id' => $first->id, 'subject_id' => $subject->id,
        'type' => GameContentService::SET_TYPE, 'title' => 'Mavzular toʻplami', 'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC, 'status' => 'published',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR, 'grade_ids' => [$first->id, $second->id]],
    ]);
    app(SearchDocumentIndexer::class)->indexModel($set->fresh());

    $document = SearchDocument::query()->where('searchable_type', 'content_set')->where('searchable_id', $set->id)->firstOrFail();
    expect($document->search_blob)->toStartWith('sinf01 sinf07 ');
    foreach (['1-sinf', '7-sinf', 'fizika'] as $term) {
        $this->getJson('/api/search?'.http_build_query(['q' => $term, 'type' => 'games', 'locale' => 'uz']))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('results.0.title', 'Mavzular toʻplami');
    }

    $other = $set->replicate(['public_id', 'uuid']);
    $other->forceFill(['public_id' => (string) \Illuminate\Support\Str::ulid(), 'uuid' => (string) \Illuminate\Support\Str::uuid()])->save();
    foreach ([$set, $other] as $entry) {
        $entry->setRelation('grade', $first)->setRelation('subject', $subject);
    }
    $indexer = app(SearchDocumentIndexer::class);
    \Illuminate\Support\Facades\DB::enableQueryLog();
    \Illuminate\Support\Facades\DB::flushQueryLog();
    try {
        $indexer->indexModel($set);
        $indexer->indexModel($other);
        $gradeQueries = array_filter(\Illuminate\Support\Facades\DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'education_grades'));
        expect($gradeQueries)->toHaveCount(1);
    } finally {
        \Illuminate\Support\Facades\DB::disableQueryLog();
    }
});

it('indexes inner game content (prompts, options, categories) but not correct answers', function () {
    $user = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => 'set-inner-1',
        'uuid' => 'uuid-inner-1',
        'owner_id' => $user->id,
        'type' => GameContentService::SET_TYPE,
        'title' => 'Biology quiz',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $item = ContentItem::query()->create([
        'set_id' => $set->getKey(),
        'type' => GameContentService::ITEM_TEST,
        'prompt' => 'Which pigment drives photosynthesis?',
        'answer_payload' => ['category' => 'Botany', 'answer' => 'ForbiddenAnswerToken'],
    ]);

    ContentItemOption::query()->create([
        'item_id' => $item->getKey(),
        'text' => 'Chlorophyll',
        'is_correct' => true,
        'sort_order' => 0,
    ]);

    app(SearchDocumentIndexer::class)->indexModel($set);

    $keywords = (string) SearchDocument::query()
        ->where('searchable_type', 'content_set')
        ->where('searchable_id', $set->getKey())
        ->value('keywords');

    // Prompt, option label, and descriptive category are searchable.
    expect($keywords)
        ->toContain('photosynthesis')
        ->toContain('Chlorophyll')
        ->toContain('Botany')
        // The bare correct answer must not be indexed.
        ->not->toContain('ForbiddenAnswerToken');
});

it('indexes crossword words and clues from the saved item payload', function () {
    $user = User::factory()->create();

    $item = SavedItem::query()->create([
        'uuid' => 'crossword-inner-1',
        'user_id' => $user->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Animals crossword',
        'language' => 'uz',
        'payload' => [
            'data' => [
                'grid' => [
                    'words' => [
                        ['word' => 'ELEPHANT', 'clue' => 'Largest land animal'],
                    ],
                ],
                'clues' => [
                    'across' => [
                        ['number' => 1, 'word' => 'TIGER', 'clue' => 'Striped big cat'],
                    ],
                    'down' => [],
                ],
            ],
        ],
        'metadata' => ['topic' => 'Animals'],
    ]);

    app(SearchDocumentIndexer::class)->indexModel($item);

    $document = SearchDocument::query()
        ->where('searchable_type', 'saved_item')
        ->where('searchable_id', $item->getKey())
        ->firstOrFail();

    expect((string) $document->keywords)
        ->toContain('ELEPHANT')
        ->toContain('Largest land animal')
        ->toContain('TIGER')
        ->toContain('Striped big cat');

    // A public material must link to the shared /materials/public route
    // (findForViewer), not the per-type owner route which 404s for non-owners.
    expect((string) $document->url)->toContain('/materials/public/crossword-inner-1');
});

it('preserves both title transliterations when long Cyrillic body text is truncated', function (): void {
    config(['search.blob_reads_enabled' => true]);
    $item = SavedItem::query()->create([
        'user_id' => User::factory()->create()->id, 'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PUBLIC, 'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Жураев', 'language' => 'uz', 'grade_label' => '7', 'payload' => [],
        'metadata' => ['topic' => str_repeat('ю', 9000)],
    ]);
    app(SearchDocumentIndexer::class)->indexModel($item);
    $document = SearchDocument::query()->where('searchable_type', 'saved_item')->where('searchable_id', $item->id)->firstOrFail();

    expect(mb_strlen($document->search_blob))->toBeLessThanOrEqual(16000)
        ->and(str_starts_with($document->search_blob, 'sinf07 '))->toBeTrue()
        ->and(str_contains($document->search_blob, 'juraev'))->toBeTrue()
        ->and(str_contains($document->search_blob, 'zhuraev'))->toBeTrue();
    foreach (['juraev', 'zhuraev'] as $term) {
        $this->getJson('/api/search?'.http_build_query(['q' => $term, 'type' => 'materials', 'locale' => 'uz']))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('results.0.title', 'Жураев');
    }
});

it('does not duplicate the alternate title token when both variants fit', function (): void {
    config(['search.blob_reads_enabled' => true]);
    $item = SavedItem::query()->create([
        'user_id' => User::factory()->create()->id, 'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PUBLIC, 'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Жураев', 'language' => 'uz', 'payload' => [],
    ]);
    app(SearchDocumentIndexer::class)->indexModel($item);
    $blob = SearchDocument::query()->where('searchable_type', 'saved_item')->where('searchable_id', $item->id)->value('search_blob');

    expect(substr_count($blob, 'juraev'))->toBe(1)
        ->and(substr_count($blob, 'zhuraev'))->toBe(1);
    $this->getJson('/api/search?'.http_build_query(['q' => 'zhuraev krossvord', 'type' => 'materials', 'locale' => 'uz']))
        ->assertOk()->assertJsonPath('total', 1);
});

it('links a private material to the owner per-type route', function () {
    $user = User::factory()->create();

    $item = SavedItem::query()->create([
        'uuid' => 'crossword-private-1',
        'user_id' => $user->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_PUBLISHED,
        'title' => 'Private crossword',
        'language' => 'uz',
        'payload' => ['data' => ['grid' => ['words' => []], 'clues' => ['across' => [], 'down' => []]]],
    ]);

    app(SearchDocumentIndexer::class)->indexModel($item);

    $url = (string) SearchDocument::query()
        ->where('searchable_type', 'saved_item')
        ->where('searchable_id', $item->getKey())
        ->value('url');

    expect($url)->toContain('/materials/crossword/crossword-private-1');
});

it('clears a stale locale-prefixed blog image when reindexing', function (): void {
    $author = User::factory()->create();
    $post = \App\Models\BlogPost::query()->create([
        'public_id' => (string) \Illuminate\Support\Str::ulid(), 'author_id' => $author->id,
        'locale' => 'uz', 'title' => 'Fizika yangiliklari', 'slug' => 'fizika-test',
        'content' => 'Fizika', 'is_published' => true, 'published_at' => now()->subMinute(),
    ]);
    $indexer = app(SearchDocumentIndexer::class);
    $indexer->indexModel($post);
    SearchDocument::query()->where('searchable_type', 'blog_post')->where('searchable_id', $post->id)
        ->update(['image_url' => '/uz/images/old-cover']);

    $indexer->indexModel($post->fresh());

    expect(SearchDocument::query()->where('searchable_type', 'blog_post')->where('searchable_id', $post->id)->value('image_url'))->toBeNull();
});

it('stores a stable video thumbnail and clears an invalid one', function (): void {
    $author = User::factory()->create();
    $lesson = \App\Models\VideoLesson::query()->create([
        'public_id' => (string) \Illuminate\Support\Str::ulid(), 'creator_id' => $author->id,
        'locale' => 'uz', 'title' => 'Fizika video', 'slug' => 'fizika-video-test',
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube_id' => 'dQw4w9WgXcQ',
        'oembed_thumbnail_url' => 'https://example.test/cover.webp', 'is_published' => true, 'published_at' => now()->subMinute(),
    ]);
    $indexer = app(SearchDocumentIndexer::class);
    $indexer->indexModel($lesson);
    $query = fn () => SearchDocument::query()->where('searchable_type', 'video_lesson')->where('searchable_id', $lesson->id);
    expect($query()->value('image_url'))->toBe('https://example.test/cover.webp');

    $lesson->forceFill(['oembed_thumbnail_url' => 'javascript:alert(1)'])->save();
    $indexer->indexModel($lesson->fresh());
    expect($query()->value('image_url'))->toBeNull();
});
