<?php

use App\Exceptions\LessonRefused;
use App\Models\AdminAuditLog;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonPublisher;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\Support\InventedLesson;
use Tests\Support\StoredLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->root = StoredLesson::files();
    $this->editor = User::factory()->create();
    $this->editor->givePermissionTo(config('admin.permissions.content_manage'));
    $this->publisher = app(LessonPublisher::class);
    $this->catalog = app(LessonCatalog::class);
});

afterEach(fn () => File::deleteDirectory($this->root));

function lessonRefusal(Closure $change): LessonRefused
{
    try {
        $change();
    } catch (LessonRefused $refusal) {
        return $refusal;
    }

    throw new RuntimeException('The change was not refused.');
}

function expectUntouched(Lesson $lesson): void
{
    $before = $lesson->getRawOriginal();
    $after = $lesson->fresh()->getRawOriginal();

    expect(array_intersect_key($after, $before))->toEqual(array_intersect_key($before, $after))
        ->and(AdminAuditLog::query()->count())->toBe(0);
}

it('publishes a draft and writes who did it', function (): void {
    StoredLesson::game();
    $lesson = StoredLesson::create();
    $this->freezeSecond();

    $this->publisher->publish($lesson, $this->editor, $lesson->content_hash);

    $row = $lesson->fresh();
    $log = AdminAuditLog::query()->sole();

    expect($row->status)->toBe(Lesson::STATUS_PUBLISHED)
        ->and($row->published_at->equalTo(now()))->toBeTrue()
        ->and($log->action)->toBe('content.lesson_published')
        ->and($log->actor_user_id)->toBe($this->editor->getKey())
        ->and($log->target_user_id)->toBeNull()
        ->and($log->before)->toBe(['status' => 'draft', 'content_hash' => $lesson->content_hash])
        ->and($log->after)->toBe(['status' => 'published', 'content_hash' => $lesson->content_hash])
        ->and($log->context)->toBe(['lesson_id' => $lesson->getKey(), 'source' => $lesson->source]);
});

it('withdraws a lesson and keeps its first date when it is published again', function (): void {
    StoredLesson::game();
    $lesson = StoredLesson::create();
    $this->publisher->publish($lesson, $this->editor, $lesson->content_hash);
    $first = $lesson->fresh()->published_at;

    $this->travel(3)->days();
    $this->publisher->withdraw($lesson, $this->editor);
    $withdrawn = $lesson->fresh();
    $this->travel(3)->days();
    $this->publisher->publish($lesson, $this->editor, $lesson->content_hash);

    expect($withdrawn->status)->toBe(Lesson::STATUS_WITHDRAWN)
        ->and($withdrawn->published_at->equalTo($first))->toBeTrue()
        ->and($lesson->fresh()->status)->toBe(Lesson::STATUS_PUBLISHED)
        ->and($lesson->fresh()->published_at->equalTo($first))->toBeTrue()
        ->and(AdminAuditLog::query()->orderBy('id')->pluck('action')->all())
        ->toBe(['content.lesson_published', 'content.lesson_withdrawn', 'content.lesson_published']);
});

it('refuses a person without the content permission', function (string $method, string $status): void {
    StoredLesson::game();
    $lesson = StoredLesson::create(values: ['status' => $status, 'published_at' => $status === 'published' ? now() : null]);
    $operator = User::factory()->create();
    $operator->givePermissionTo([config('admin.permissions.admin_access'), config('admin.permissions.payments_view')]);

    expect(fn () => $this->publisher->{$method}($lesson, $operator, $lesson->content_hash))->toThrow(AuthorizationException::class);
    expectUntouched($lesson);
})->with([['publish', 'draft'], ['withdraw', 'published']]);

it('refuses to publish content the administrator did not see', function (): void {
    StoredLesson::game();
    $lesson = StoredLesson::create();
    $seen = $lesson->content_hash;
    Lesson::query()->whereKey($lesson->getKey())->update(['content_hash' => hash('sha256', 'yangi')]);

    foreach ([$seen, '', substr($seen, 0, 12)] as $hash) {
        expect(lessonRefusal(fn () => $this->publisher->publish($lesson, $this->editor, $hash))->reason)->toBe(LessonRefused::CHANGED);
    }

    expectUntouched($lesson->fresh());
});

it('refuses to publish while the game set does not fit', function (?array $set, string $problem): void {
    if ($set !== null) {
        StoredLesson::game($set);
    }

    $lesson = StoredLesson::create();
    $refusal = lessonRefusal(fn () => $this->publisher->publish($lesson, $this->editor, $lesson->content_hash));

    expect($refusal->reason)->toBe(LessonRefused::NOT_READY)
        ->and($refusal->problems)->toHaveCount(1)
        ->and($refusal->problems[0])->toContain(InventedLesson::GAME)->toContain($problem);
    expectUntouched($lesson);
})->with([
    'absent' => [null, 'is not on this host'],
    'closed' => [['visibility' => 'private'], 'is not open to visitors'],
    'another size' => [['items_count' => 9], 'has another number of questions'],
]);

it('refuses to publish a lesson whose picture is not on this host', function (): void {
    StoredLesson::game();
    $lesson = StoredLesson::create();
    File::delete(public_path('images/lessons/'.InventedLesson::PICTURES[0]));

    expect(lessonRefusal(fn () => $this->publisher->publish($lesson, $this->editor, $lesson->content_hash))->reason)->toBe(LessonRefused::NOT_READY);
    expectUntouched($lesson);
});

it('refuses to publish an open lesson and to withdraw a closed one', function (string $method, string $status, string $reason): void {
    StoredLesson::game();
    $lesson = StoredLesson::create(values: ['status' => $status, 'published_at' => now()]);

    expect(lessonRefusal(fn () => $this->publisher->{$method}($lesson, $this->editor, $lesson->content_hash))->reason)->toBe($reason);
    expectUntouched($lesson);
})->with([
    ['publish', 'published', LessonRefused::ALREADY_PUBLISHED],
    ['withdraw', 'draft', LessonRefused::NOT_PUBLISHED],
    ['withdraw', 'withdrawn', LessonRefused::NOT_PUBLISHED],
]);

it('opens the section with the third published lesson and closes it when one is withdrawn', function (): void {
    config()->set('edugames.lessons.enabled', true);
    StoredLesson::game();
    StoredLesson::published('bir');
    StoredLesson::published('ikki');
    $third = StoredLesson::create('uch');

    expect($this->catalog->opensSection('uz'))->toBeFalse();

    $this->publisher->publish($third, $this->editor, $third->content_hash);
    expect($this->catalog->opensSection('uz'))->toBeTrue()->and($this->catalog->publishedCount('uz'))->toBe(3);

    $this->publisher->withdraw($third, $this->editor);
    expect($this->catalog->opensSection('uz'))->toBeFalse()->and($this->catalog->publishedCount('uz'))->toBe(2);
});

it('forgets the number of lessons only after the change is stored', function (): void {
    StoredLesson::game();
    $lesson = StoredLesson::create();
    expect($this->catalog->publishedCount('uz'))->toBe(0);

    DB::beginTransaction();
    $this->publisher->publish($lesson, $this->editor, $lesson->content_hash);
    $before = $this->catalog->publishedCount('uz');
    DB::commit();

    expect($before)->toBe(0)->and($this->catalog->publishedCount('uz'))->toBe(1);
});

it('keeps the section closed while the switch is off', function (): void {
    config()->set('edugames.lessons.enabled', false);
    array_map(StoredLesson::published(...), ['bir', 'ikki', 'uch']);

    expect($this->catalog->publishedCount('uz'))->toBe(3)->and($this->catalog->opensSection('uz'))->toBeFalse();
});

it('counts published lessons of the section language only', function (): void {
    StoredLesson::published('bir');
    StoredLesson::create('ikki');
    StoredLesson::create('uch', ['status' => Lesson::STATUS_WITHDRAWN, 'published_at' => now()]);
    StoredLesson::create('tort', ['status' => Lesson::STATUS_PUBLISHED, 'published_at' => now(), 'language' => 'en']);

    expect($this->catalog->publishedCount('uz'))->toBe(1);
});

it('remembers the number of published lessons for a minute', function (): void {
    StoredLesson::published('bir');
    expect($this->catalog->publishedCount('uz'))->toBe(1);
    StoredLesson::published('ikki');

    DB::enableQueryLog();
    $this->travel(59)->seconds();
    expect($this->catalog->publishedCount('uz'))->toBe(1)->and(DB::getQueryLog())->toBe([]);

    $this->travel(2)->seconds();
    expect($this->catalog->publishedCount('uz'))->toBe(2);
});

it('asks the database when the cache fails and still publishes', function (): void {
    StoredLesson::game();
    StoredLesson::published('bir');
    $lesson = StoredLesson::create('ikki');
    Cache::shouldReceive('remember')->andThrow(new RuntimeException('cache down'));
    Cache::shouldReceive('forget')->andThrow(new RuntimeException('cache down'));
    Log::spy();

    expect($this->catalog->publishedCount('uz'))->toBe(1);
    $this->publisher->publish($lesson, $this->editor, $lesson->content_hash);
    expect($this->catalog->publishedCount('uz'))->toBe(2);

    Log::shouldHaveReceived('warning')->with('lessons.published_count.cache_failed', ['exception' => RuntimeException::class])->times(3);
});
