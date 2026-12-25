<?php

use App\Jobs\RefreshSearchDocumentJob;
use App\Models\BlogPost;
use App\Models\SearchDocument;
use App\Models\User;
use App\Models\VideoLesson;
use App\Services\Search\SearchDocumentIndexer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function scheduledPost(array $attributes = []): BlogPost
{
    return BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => User::factory()->create()->getKey(),
        'locale' => 'uz',
        'title' => 'Rejalashtirilgan maqola',
        'slug' => 'maqola-'.Str::lower((string) Str::ulid()),
        'content' => '<p>Matn</p>',
        'is_published' => true,
        'published_at' => now()->addMinutes(3),
        ...$attributes,
    ]);
}

function scheduledVideo(): VideoLesson
{
    return VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => User::factory()->create()->getKey(),
        'locale' => 'uz',
        'title' => 'Rejalashtirilgan video',
        'slug' => 'video-'.Str::lower((string) Str::ulid()),
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => true,
        'published_at' => now()->addMinutes(3),
    ]);
}

function indexedTypes(): array
{
    return SearchDocument::query()
        ->whereIn('searchable_type', ['blog_post', 'video_lesson'])
        ->orderBy('searchable_type')
        ->pluck('searchable_type')
        ->all();
}

it('indexes a scheduled post and video once their publication time arrives', function (): void {
    Http::preventStrayRequests();
    scheduledPost();
    scheduledVideo();

    $this->artisan('search:refresh-published')->expectsOutput('0')->assertSuccessful();
    expect(indexedTypes())->toBe([]);

    $this->travel(4)->minutes();

    $this->artisan('search:refresh-published')->expectsOutput('2')->assertSuccessful();
    expect(indexedTypes())->toBe(['blog_post', 'video_lesson']);
});

it('queues nothing and reads twice when no publication is due', function (): void {
    scheduledPost(['published_at' => now()->subMinute()]);
    scheduledPost(['is_published' => false, 'published_at' => now()->subMinute()]);
    scheduledPost()->delete();
    $this->travel(4)->minutes();
    scheduledPost();
    Queue::fake();
    DB::enableQueryLog();

    $this->artisan('search:refresh-published')->expectsOutput('0')->assertSuccessful();

    expect(DB::getQueryLog())->toHaveCount(2);
    Queue::assertNotPushed(RefreshSearchDocumentJob::class);
});

it('indexes a due video that shares its number with an indexed post', function (): void {
    $post = scheduledPost(['published_at' => now()->subMinute()]);
    $video = scheduledVideo();
    expect($video->getKey())->toBe($post->getKey());
    $this->travel(4)->minutes();

    $this->artisan('search:refresh-published')->expectsOutput('1')->assertSuccessful();
    expect(indexedTypes())->toBe(['blog_post', 'video_lesson']);
});

it('leaves a publication older than a day to the nightly rebuild', function (): void {
    scheduledPost();
    $this->travel(2)->days();

    $this->artisan('search:refresh-published')->expectsOutput('0')->assertSuccessful();
});

it('indexes an edit saved while the previous refresh is running', function (): void {
    $post = scheduledPost(['published_at' => now()->subMinute()]);

    app()->instance(SearchDocumentIndexer::class, new class extends SearchDocumentIndexer
    {
        private bool $edited = false;

        public function indexModel(Model $model): void
        {
            parent::indexModel($model);

            if (! $this->edited) {
                $this->edited = true;
                BlogPost::query()->findOrFail($model->getKey())->update(['title' => 'Ikkinchi sarlavha']);
            }
        }
    });

    $post->update(['title' => 'Birinchi sarlavha']);

    expect(SearchDocument::query()->where('searchable_type', 'blog_post')->sole()->title)->toBe('Ikkinchi sarlavha');
});

it('still queues one refresh for several edits made before the first runs', function (): void {
    Queue::fake();
    $post = scheduledPost();
    $post->update(['title' => 'Birinchi sarlavha']);
    $post->update(['title' => 'Ikkinchi sarlavha']);

    Queue::assertPushed(RefreshSearchDocumentJob::class, 1);
    expect(Queue::pushed(RefreshSearchDocumentJob::class)->first()->uniqueFor)->toBe(300);
});
