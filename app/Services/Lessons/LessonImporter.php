<?php

namespace App\Services\Lessons;

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Services\Admin\AdminAuditLogService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

class LessonImporter
{
    public const ACTION_CREATE = 'create';

    public const ACTION_UPDATE = 'update';

    public const ACTION_UNCHANGED = 'unchanged';

    public const ACTION_INVALID = 'invalid';

    public function __construct(
        private readonly LessonValidator $validator,
        private readonly AdminAuditLogService $audit,
    ) {}

    /**
     * @return array{file_hash: string, action: string, source: string, slides_count: int, problems: list<string>, warnings: list<string>, unchecked: list<string>, digest: string|null, document: array<string, mixed>|null}
     */
    public function plan(string $contents): array
    {
        $plan = [
            'file_hash' => hash('sha256', $contents),
            'action' => self::ACTION_INVALID,
            'source' => '',
            'slides_count' => 0,
            'problems' => [],
            'warnings' => [],
            'unchecked' => [],
            'digest' => null,
            'document' => null,
        ];

        try {
            $document = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $plan['problems'][] = 'Invalid JSON: '.$exception->getMessage();

            return $plan;
        }

        if (! is_array($document) || array_is_list($document)) {
            $plan['problems'][] = 'The file must contain a JSON object.';

            return $plan;
        }

        $plan['source'] = is_string($document['source'] ?? null) ? $document['source'] : '';
        $plan['slides_count'] = is_array($document['slides'] ?? null) ? count($document['slides']) : 0;
        $plan = [...$plan, ...$this->validator->validate($document)];

        if ($plan['problems'] !== []) {
            return $plan;
        }

        $row = Lesson::query()->where('source', $document['source'])->first();
        $plan['problems'] = $this->rowProblems($document, $row, $plan['warnings']);

        if ($plan['problems'] !== []) {
            return $plan;
        }

        $plan['action'] = $this->action($plan['file_hash'], $row);
        $plan['digest'] = $this->digest($plan['file_hash'], $row);
        $plan['document'] = $document;

        return $plan;
    }

    /**
     * @param  array{file_hash: string, action: string, digest: string|null, document: array<string, mixed>|null}  $plan
     */
    public function apply(array $plan): ?Lesson
    {
        if (! in_array($plan['action'], [self::ACTION_CREATE, self::ACTION_UPDATE], true) || $plan['document'] === null) {
            return null;
        }

        try {
            return DB::transaction(fn (): Lesson => $this->write($plan['document'], $plan['file_hash'], (string) $plan['digest']), attempts: 3);
        } catch (QueryException $exception) {
            throw new RuntimeException("The database refused the lesson (SQLSTATE {$exception->getCode()}, error ".($exception->errorInfo[1] ?? 'unknown').').');
        }
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $warnings
     * @return list<string>
     */
    private function rowProblems(array $document, ?Lesson $row, array $warnings): array
    {
        $problems = [];

        if ($row?->published_at !== null && ($row->slug !== $document['slug'] || $row->language !== $document['language'])) {
            $problems[] = "slug: the stored lesson keeps its address {$row->language}/{$row->slug}";
        }

        $taken = Lesson::query()
            ->forLanguage($document['language'])
            ->where('slug', $document['slug'])
            ->where('source', '!=', $document['source'])
            ->exists();

        if ($taken) {
            $problems[] = "slug: {$document['slug']} belongs to another lesson";
        }

        $counterpart = $document['counterpart'] ?? null;
        $carried = $counterpart === null ? null : Lesson::query()
            ->forLanguage($document['language'])
            ->where('counterpart', $counterpart)
            ->where('source', '!=', $document['source'])
            ->value('source');

        if ($carried !== null) {
            $problems[] = "counterpart: {$counterpart} is taken by {$carried}";
        }

        if ($counterpart !== null && Lesson::query()->forLanguage(LessonNotation::BASE)->where('source', $counterpart)->doesntExist()) {
            $problems[] = "counterpart: {$counterpart} is not a stored lesson";
        }

        if ($row?->status === Lesson::STATUS_PUBLISHED) {
            $problems = [...$problems, ...$warnings];
        }

        return $problems;
    }

    private function action(string $fileHash, ?Lesson $row): string
    {
        return match (true) {
            $row === null => self::ACTION_CREATE,
            $row->content_hash === $fileHash => self::ACTION_UNCHANGED,
            default => self::ACTION_UPDATE,
        };
    }

    private function digest(string $fileHash, ?Lesson $row): string
    {
        return hash('sha256', json_encode(
            [$fileHash, $this->action($fileHash, $row), $row?->content_hash, $row?->status],
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function write(array $document, string $fileHash, string $digest): Lesson
    {
        $row = Lesson::query()->where('source', $document['source'])->lockForUpdate()->first();

        if (! hash_equals($this->digest($fileHash, $row), $digest)) {
            throw new RuntimeException('The stored lesson changed after the plan was made.');
        }

        $values = [
            ...($row?->published_at === null ? ['slug' => $document['slug'], 'language' => $document['language']] : []),
            'subject_id' => EducationSubject::query()->where('code', $document['subject'])->sole()->getKey(),
            'grade_id' => EducationGrade::query()->where('number', $document['grade'])->sole()->getKey(),
            'quarter' => $document['quarter'] ?? null,
            'title' => $document['title'],
            'summary' => $document['summary'],
            'minutes' => $document['minutes'],
            'slides_count' => count($document['slides']),
            'article' => $document['article'] ?? null,
            'counterpart' => $document['counterpart'] ?? null,
            'position' => $document['position'] ?? null,
            'document' => $document,
            'content_hash' => $fileHash,
        ];

        if ($row === null) {
            return Lesson::query()->create([
                ...$values,
                'source' => $document['source'],
                'status' => Lesson::STATUS_DRAFT,
            ]);
        }

        $before = ['content_hash' => $row->content_hash, 'slides_count' => $row->slides_count];
        $row->update($values);

        if ($row->status === Lesson::STATUS_PUBLISHED) {
            $this->audit->record(null, null, 'content.lesson_updated', 'Published lesson updated', $before, [
                'content_hash' => $row->content_hash,
                'slides_count' => $row->slides_count,
            ], ['lesson_id' => $row->getKey(), 'source' => $row->source]);
        }

        return $row;
    }
}
