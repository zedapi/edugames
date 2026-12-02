<?php

namespace App\Support;

use App\Models\SavedItem;
use App\Services\Games\GameContentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class LegacyTopicTasksSqlImporter
{
    private const COLUMNS = [
        'id',
        'user_id',
        'payload',
        'created_at',
        'updated_at',
    ];

    private const ITEM_TYPE = 'topic';

    private const UUID_SEED = 'edugames-legacy-topic-task-';

    private const DEFAULT_LANGUAGE = 'uz';

    /** Legacy task type -> new lowercase enum (single_choice|short_answer|fill_blank). */
    private const TASK_TYPE_MAP = [
        'single_choice' => 'single_choice',
        'short_answer' => 'short_answer',
        'fill_blanks' => 'fill_blank',
        'fill_blank' => 'fill_blank',
        'long_answer' => 'short_answer',
    ];

    private const TASK_TYPES = ['single_choice', 'short_answer', 'fill_blank'];

    private CarbonImmutable $capturedAt;

    private LegacySqlDumpReader $reader;

    /** @var array<int, array{id: int, label: string}> */
    private array $gradesByNumber = [];

    /** @var array<string, array{id: int, name: string}> */
    private array $subjectsByUuid = [];

    public function __construct(
        private readonly string $sqlPath,
        ?CarbonImmutable $capturedAt = null,
    ) {
        $this->capturedAt = $capturedAt ?? CarbonImmutable::now((string) config('app.timezone'));
        $this->reader = new LegacySqlDumpReader($sqlPath);
    }

    public static function make(?string $sqlPath = null): self
    {
        return new self(LegacySqlDumpReader::resolvePath($sqlPath));
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $this->assertSchemaReady();

        return $this->stream(null);
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $this->assertSchemaReady();

        return $this->stream(
            fn (array $item): SavedItem => $this->persist($item),
        );
    }

    /**
     * @param  callable(array<string, mixed>): SavedItem|null  $onItem
     * @return array<string, mixed>
     */
    private function stream(?callable $onItem): array
    {
        $this->reader->assertReadable('Legacy topic tasks SQL dump');
        $this->loadCatalog();

        $targetUsers = DB::table('users')
            ->pluck('id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();

        $report = [
            'topics' => [
                'total' => 0,
                'importable' => 0,
                'imported' => 0,
            ],
            'tasks' => [
                'kept' => 0,
                'dropped' => 0,
            ],
            'resolved' => [
                'grade_id' => 0,
                'subject_id' => 0,
            ],
            'skipped' => [
                'missing_owner' => 0,
                'invalid_payload' => 0,
                'no_valid_tasks' => 0,
            ],
        ];

        foreach ($this->reader->rows('topic_tasks', self::COLUMNS) as $row) {
            $report['topics']['total']++;

            $legacyId = $this->requiredString($row['id'] ?? null, 'topic task ID');
            $userId = $this->positiveInt($row['user_id'] ?? null, 'topic task user ID');

            if (! isset($targetUsers[$userId])) {
                $report['skipped']['missing_owner']++;

                continue;
            }

            $legacy = $this->decodeJson($row['payload'] ?? null);

            if (! is_array($legacy)) {
                $report['skipped']['invalid_payload']++;

                continue;
            }

            $tasks = $this->buildTasks($legacy['tasks'] ?? null, $report);

            if ($tasks === []) {
                $report['skipped']['no_valid_tasks']++;

                continue;
            }

            $config = $this->buildConfig($legacy, $tasks, $report);
            $metadata = $this->buildMetadata($legacy, $config, count($tasks), $row);

            $report['topics']['importable']++;
            $report['tasks']['kept'] += count($tasks);

            if ($onItem === null) {
                continue;
            }

            $onItem([
                'uuid' => $this->deterministicUuid($legacyId),
                'user_id' => $userId,
                'title' => $this->title($config['topic_name']),
                'payload' => [
                    'version' => 1,
                    'data' => [
                        'config' => $config,
                        'tasks' => $tasks,
                        'metadata' => $metadata,
                    ],
                ],
                'metadata' => $metadata,
                'subject_name' => $config['subject_name'],
                'grade_label' => $config['grade_label'],
                'language' => $config['language'],
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ]);

            $report['topics']['imported']++;
        }

        if ($report['topics']['total'] === 0) {
            throw new RuntimeException('Legacy SQL dump does not contain topic_tasks data.');
        }

        return $report;
    }

    /**
     * Flatten legacy tasks ({content: {questionText, correctAnswer, options}})
     * into the new flat shape ({number, type, prompt, answer, options}). Tasks
     * without a prompt AND answer are dropped (the frontend hides them anyway).
     *
     * @param  array<string, mixed>  $report
     * @return list<array<string, mixed>>
     */
    private function buildTasks(mixed $rawTasks, array &$report): array
    {
        if (! is_array($rawTasks)) {
            return [];
        }

        $tasks = [];

        foreach ($rawTasks as $rawTask) {
            if (! is_array($rawTask)) {
                $report['tasks']['dropped']++;

                continue;
            }

            $content = is_array($rawTask['content'] ?? null) ? $rawTask['content'] : [];

            $type = $this->mapTaskType(
                (string) ($rawTask['type'] ?? $content['task_type'] ?? ''),
            );
            $prompt = $this->cleanText($content['questionText'] ?? $rawTask['prompt'] ?? $rawTask['title'] ?? null);
            $answer = $this->cleanText($content['correctAnswer'] ?? $rawTask['correctAnswer'] ?? $rawTask['answer'] ?? null);

            if ($prompt === null || $answer === null) {
                $report['tasks']['dropped']++;

                continue;
            }

            $options = $this->buildOptions(
                $content['options'] ?? $rawTask['options'] ?? [],
                $type,
                $answer,
            );

            $tasks[] = [
                'number' => count($tasks) + 1,
                'type' => $type,
                'prompt' => $prompt,
                'answer' => $answer,
                'options' => $options,
            ];
        }

        return $tasks;
    }

    /**
     * @return list<string>
     */
    private function buildOptions(mixed $rawOptions, string $type, string $answer): array
    {
        if ($type !== 'single_choice') {
            return [];
        }

        $options = [];

        foreach (is_array($rawOptions) ? $rawOptions : [] as $option) {
            $text = $this->cleanText($option);

            if ($text !== null && ! in_array($text, $options, true)) {
                $options[] = $text;
            }
        }

        // A single-choice question shows at most four options; keep the first
        // four but guarantee the correct answer is always among them.
        $options = array_slice($options, 0, 4);

        if (! in_array($answer, $options, true)) {
            if (count($options) >= 4) {
                array_pop($options);
            }

            $options[] = $answer;
        }

        return array_values($options);
    }

    /**
     * @param  array<string, mixed>  $legacy
     * @param  list<array<string, mixed>>  $tasks
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function buildConfig(array $legacy, array $tasks, array &$report): array
    {
        $legacyConfig = is_array($legacy['config'] ?? null) ? $legacy['config'] : [];

        $gradeNumber = filter_var($legacy['grade'] ?? null, FILTER_VALIDATE_INT);
        $grade = $gradeNumber !== false ? ($this->gradesByNumber[$gradeNumber] ?? null) : null;
        $gradeLabel = $grade['label'] ?? ($gradeNumber !== false ? $gradeNumber.'-sinf' : null);
        $gradeId = $grade['id'] ?? null;

        $subjectUuid = $this->nullableString($legacyConfig['subjectId'] ?? null);
        $subject = $subjectUuid !== null ? ($this->subjectsByUuid[$subjectUuid] ?? null) : null;
        $subjectName = $subject['name'] ?? $this->nullableString($legacy['subject'] ?? null);
        $subjectId = $subject['id'] ?? null;

        if ($gradeId !== null) {
            $report['resolved']['grade_id']++;
        }

        if ($subjectId !== null) {
            $report['resolved']['subject_id']++;
        }

        $typeCounts = ['single_choice' => 0, 'short_answer' => 0, 'fill_blank' => 0];

        foreach ($tasks as $task) {
            $typeCounts[$task['type']]++;
        }

        $usedTypes = array_values(array_filter(
            self::TASK_TYPES,
            fn (string $type): bool => $typeCounts[$type] > 0,
        ));

        return [
            'grade_id' => $gradeId,
            'grade_label' => $gradeLabel,
            'subject_id' => $subjectId,
            'subject_name' => $subjectName,
            'topic_id' => null,
            'topic_name' => $this->nullableString($legacy['topicUz'] ?? null) ?? 'Mavzu',
            'language' => self::DEFAULT_LANGUAGE,
            'difficulty' => $this->mapDifficulty($legacyConfig['difficulty'] ?? null),
            'task_count' => count($tasks),
            'task_types' => $usedTypes,
            'task_type_counts' => $typeCounts,
        ];
    }

    /**
     * @param  array<string, mixed>  $legacy
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function buildMetadata(array $legacy, array $config, int $taskCount, array $row): array
    {
        return [
            'topic' => $config['topic_name'],
            'subject' => $config['subject_name'],
            'grade' => $config['grade_label'],
            'language' => $config['language'],
            'taskCount' => $taskCount,
            'generatedAt' => $this->generatedAt($legacy, $row),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function persist(array $item): SavedItem
    {
        $record = SavedItem::withTrashed()->firstOrNew([
            'uuid' => (string) $item['uuid'],
        ]);

        if ($record->exists) {
            return $record;
        }

        $record->forceFill([
            'user_id' => (int) $item['user_id'],
            'item_type' => self::ITEM_TYPE,
            'visibility' => $this->visibilityForTaskCount((int) data_get($item, 'metadata.taskCount', 0)),
            'status' => SavedItem::STATUS_PUBLISHED,
            'folder' => null,
            'tags' => null,
            'title' => (string) $item['title'],
            'payload' => $item['payload'],
            'metadata' => $item['metadata'],
            'subject_name' => $item['subject_name'],
            'grade_label' => $item['grade_label'],
            'language' => $item['language'],
            'views_count' => (int) ($record->views_count ?? 0),
            'last_opened_at' => null,
            'published_at' => $item['created_at'],
            'archived_at' => null,
            'deleted_at' => null,
            'created_at' => $item['created_at'],
            'updated_at' => $item['updated_at'],
        ])->save();

        return $record;
    }

    private function loadCatalog(): void
    {
        $this->gradesByNumber = DB::table('education_grades')
            ->whereNotNull('number')
            ->get(['id', 'number', 'name'])
            ->mapWithKeys(fn (object $grade): array => [
                (int) $grade->number => ['id' => (int) $grade->id, 'label' => (string) $grade->name],
            ])
            ->all();

        $this->subjectsByUuid = DB::table('education_subjects')
            ->whereNotNull('source_uuid')
            ->get(['id', 'source_uuid', 'name'])
            ->mapWithKeys(fn (object $subject): array => [
                (string) $subject->source_uuid => ['id' => (int) $subject->id, 'name' => (string) $subject->name],
            ])
            ->all();
    }

    private function assertSchemaReady(): void
    {
        $contracts = [
            'users' => ['id'],
            'education_grades' => ['id', 'number', 'name'],
            'education_subjects' => ['id', 'source_uuid', 'name'],
            'saved_items' => [
                'uuid',
                'user_id',
                'item_type',
                'visibility',
                'status',
                'title',
                'payload',
                'metadata',
                'subject_name',
                'grade_label',
                'language',
                'published_at',
                'created_at',
                'updated_at',
            ],
        ];

        foreach ($contracts as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new RuntimeException("Target table {$table} is missing its required import contract.");
            }
        }
    }

    private function mapTaskType(string $type): string
    {
        $key = strtolower(trim($type));

        return self::TASK_TYPE_MAP[$key] ?? 'short_answer';
    }

    private function mapDifficulty(mixed $value): string
    {
        return match (strtolower(trim((string) $value))) {
            'easy' => 'easy',
            'medium' => 'medium',
            'hard' => 'hard',
            'mixed', 'aralash' => 'mixed',
            default => 'mixed',
        };
    }

    /**
     * @param  array<string, mixed>  $legacy
     * @param  array<string, mixed>  $row
     */
    private function generatedAt(array $legacy, array $row): string
    {
        $candidate = $this->nullableString($legacy['generatedAt'] ?? null);

        if ($candidate !== null) {
            try {
                return CarbonImmutable::parse($candidate)->toIso8601String();
            } catch (\Throwable) {
                // fall through to the row timestamp
            }
        }

        return CarbonImmutable::parse($this->dateTimeOrCaptured($row['created_at'] ?? null))->toIso8601String();
    }

    private function title(?string $topicName): string
    {
        $title = trim((string) $topicName);

        if ($title === '') {
            $title = 'Mavzu topshiriqlari';
        }

        return mb_substr($title, 0, 255);
    }

    private function cleanText(mixed $value): ?string
    {
        if (is_array($value) || is_object($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function decodeJson(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        try {
            return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    private function deterministicUuid(string $legacyId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::UUID_SEED.$legacyId)->toString();
    }

    private function requiredString(mixed $value, string $label): string
    {
        $text = $this->nullableString($value);

        if ($text === null) {
            throw new RuntimeException("Legacy {$label} is blank.");
        }

        return $text;
    }

    private function nullableString(mixed $value): ?string
    {
        if (is_array($value) || is_object($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function positiveInt(mixed $value, string $label): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if ($integer === false || $integer < 1) {
            throw new RuntimeException("Legacy {$label} is invalid.");
        }

        return $integer;
    }

    private function nullableDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($text, (string) config('app.timezone'))->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function dateTimeOrCaptured(mixed $value): string
    {
        return $this->nullableDateTime($value) ?? $this->capturedAt->toDateTimeString();
    }

    private function visibilityForTaskCount(int $taskCount): string
    {
        return $taskCount < GameContentService::PUBLIC_MIN_ITEMS
            ? SavedItem::VISIBILITY_PRIVATE
            : SavedItem::VISIBILITY_PUBLIC;
    }
}
