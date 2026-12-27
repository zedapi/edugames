<?php

namespace App\Services\Lessons;

use App\Exceptions\LessonRefused;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class LessonPublisher
{
    public function __construct(
        private readonly LessonValidator $validator,
        private readonly LessonCatalog $catalog,
        private readonly AdminAuditLogService $audit,
    ) {}

    public function publish(Lesson $lesson, User $actor, string $seenHash): Lesson
    {
        Gate::forUser($actor)->authorize('manage-lessons');

        return DB::transaction(function () use ($lesson, $actor, $seenHash): Lesson {
            $row = $this->locked($lesson);

            if ($row->status === Lesson::STATUS_PUBLISHED) {
                throw new LessonRefused(LessonRefused::ALREADY_PUBLISHED);
            }

            if (! hash_equals($row->content_hash, $seenHash)) {
                throw new LessonRefused(LessonRefused::CHANGED);
            }

            $check = $this->validator->validate($row->document);
            $problems = [...$check['problems'], ...$check['warnings']];

            if ($problems !== []) {
                throw new LessonRefused(LessonRefused::NOT_READY, $problems);
            }

            $row->published_at ??= now();

            return $this->move($row, $actor, Lesson::STATUS_PUBLISHED, 'lesson_published');
        }, attempts: 3);
    }

    public function withdraw(Lesson $lesson, User $actor): Lesson
    {
        Gate::forUser($actor)->authorize('manage-lessons');

        return DB::transaction(function () use ($lesson, $actor): Lesson {
            $row = $this->locked($lesson);

            if ($row->status !== Lesson::STATUS_PUBLISHED) {
                throw new LessonRefused(LessonRefused::NOT_PUBLISHED);
            }

            return $this->move($row, $actor, Lesson::STATUS_WITHDRAWN, 'lesson_withdrawn');
        }, attempts: 3);
    }

    private function locked(Lesson $lesson): Lesson
    {
        return Lesson::query()->lockForUpdate()->findOrFail($lesson->getKey());
    }

    private function move(Lesson $row, User $actor, string $status, string $event): Lesson
    {
        $before = ['status' => $row->status, 'content_hash' => $row->content_hash];
        $row->update(['status' => $status]);

        $this->audit->record($actor, null, 'content.'.$event, __('admin.audit.summaries.'.$event), $before, [
            'status' => $row->status,
            'content_hash' => $row->content_hash,
        ], [
            'lesson_id' => $row->getKey(),
            'source' => $row->source,
        ]);

        DB::afterCommit(fn () => $this->catalog->forgetPublishedCount());

        return $row;
    }
}
