<?php

use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StoredLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.lessons.enabled', true);
    config()->set('edugames.lessons.rating_enabled', false);
    $this->lesson = StoredLesson::published('ochiq');
});

function lessonCounts(): array
{
    return DB::table('lesson_daily_stats')->orderBy('stat_date')->orderBy('metric')->get()
        ->map(fn (object $row): array => [$row->stat_date, (int) $row->lesson_id, $row->metric, (int) $row->total])->all();
}

it('adds one to the day, the lesson and the metric while the rating is off', function (): void {
    $this->travelTo('2026-12-27 23:59:00');
    $id = $this->lesson->getKey();

    foreach (['present', 'present', 'lock'] as $metric) {
        $this->postJson('/uz/lessons/ochiq/event', ['metric' => $metric])->assertNoContent();
    }

    $this->travelTo('2026-12-28 00:01:00');
    $this->actingAs(User::factory()->create())->postJson('/uz/lessons/ochiq/event', ['metric' => 'present'])->assertNoContent();

    expect(lessonCounts())->toBe([
        ['2026-12-27', $id, 'lock', 1],
        ['2026-12-27', $id, 'present', 2],
        ['2026-12-28', $id, 'present', 1],
    ]);
});

it('counts the six metrics and refuses another one', function (): void {
    foreach (LessonStats::METRICS as $metric) {
        $this->postJson('/uz/lessons/ochiq/event', ['metric' => $metric])->assertNoContent();
    }

    foreach ([['metric' => 'open'], ['metric' => ['present']], []] as $body) {
        $this->postJson('/uz/lessons/ochiq/event', $body)->assertUnprocessable();
    }

    expect(array_column(lessonCounts(), 2))->toBe(['finish', 'game', 'lock', 'present', 'print', 'unlock'])
        ->and(LessonStats::METRICS)->toBe(['present', 'lock', 'unlock', 'finish', 'game', 'print']);
});

it('counts nothing for a lesson that is not open', function (): void {
    StoredLesson::create('qoralama');
    StoredLesson::create('olingan', ['status' => Lesson::STATUS_WITHDRAWN, 'published_at' => now()]);

    foreach (['/uz/lessons/qoralama/event', '/uz/lessons/olingan/event', '/uz/lessons/yoq/event', '/en/lessons/ochiq/event'] as $path) {
        $this->postJson($path, ['metric' => 'present'])->assertNotFound();
    }

    config()->set('edugames.lessons.enabled', false);
    $this->postJson('/uz/lessons/ochiq/event', ['metric' => 'present'])->assertNotFound();

    expect(lessonCounts())->toBe([]);
});

it('stores no person, address or cookie', function (): void {
    expect(Schema::getColumnListing('lesson_daily_stats'))->toBe(['id', 'stat_date', 'lesson_id', 'metric', 'total']);
});

it('stops one account or address after sixty events a minute', function (): void {
    $event = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/uz/lessons/ochiq/event', ['metric' => 'game']);

    foreach (range(1, 60) as $attempt) {
        $event('203.0.113.7')->assertNoContent();
    }

    $event('203.0.113.7')->assertTooManyRequests();
    $event('203.0.113.8')->assertNoContent();
    $this->actingAs(User::factory()->create());
    $event('203.0.113.7')->assertNoContent();
});
