<?php

namespace App\Support;

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

final class LegacyTugContentSqlImporter
{
    private const SUBJECT_COLUMNS = [
        'id',
        'user_id',
        'name',
        'slug',
        'created_at',
        'updated_at',
    ];

    private const QUESTION_COLUMNS = [
        'id',
        'subject_id',
        'question_text',
        'option1',
        'option2',
        'option3',
        'option4',
        'created_at',
        'updated_at',
    ];

    private CarbonImmutable $capturedAt;

    private LegacySqlDumpReader $reader;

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
        return $this->analyse()['report'];
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();

        return DB::transaction(function () use ($analysis): array {
            $this->persistSubjects($analysis['subjects']);

            return $analysis['report'];
        }, 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyMissing(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();

        return DB::transaction(function () use ($analysis): array {
            $counts = $this->persistSubjects($analysis['subjects'], true);
            $report = $analysis['report'];
            $report['subjects']['existing'] = $counts['existing'];
            $report['subjects']['inserted'] = $counts['inserted'];

            return $report;
        }, 1);
    }

    /**
     * @return array{
     *     report: array<string, mixed>,
     *     subjects: list<array<string, mixed>>
     * }
     */
    private function analyse(): array
    {
        $this->reader->assertReadable('Legacy tug-of-war content SQL dump');

        $targetUsers = DB::table('users')
            ->pluck('locale', 'id')
            ->mapWithKeys(fn (mixed $locale, mixed $id): array => [
                (int) $id => $this->normalizeLocale($locale),
            ])
            ->all();

        $subjectsById = [];

        foreach ($this->reader->rows('subjects', self::SUBJECT_COLUMNS) as $row) {
            $subjectId = $this->positiveInt($row['id'] ?? null, 'subject ID');
            $ownerId = $this->positiveInt($row['user_id'] ?? null, 'subject owner ID');

            $subjectsById[$subjectId] = [
                'legacy_id' => $subjectId,
                'owner_id' => $ownerId,
                'title' => $this->requiredText($row['name'] ?? null, 'subject name'),
                'slug' => $this->subjectSlug($row['slug'] ?? null, $subjectId),
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
                'questions' => [],
            ];
        }

        if ($subjectsById === []) {
            throw new RuntimeException('Legacy SQL dump does not contain subjects data.');
        }

        $report = [
            'subjects' => [
                'total' => count($subjectsById),
                'importable' => 0,
                'imported' => 0,
                'missing_owner' => 0,
                'without_questions' => 0,
                'without_valid_questions' => 0,
            ],
            'questions' => [
                'total' => 0,
                'importable' => 0,
                'orphaned' => 0,
                'invalid' => 0,
            ],
        ];
        $rawQuestionCounts = [];

        foreach ($this->reader->rows('questions', self::QUESTION_COLUMNS) as $row) {
            $report['questions']['total']++;

            $subjectId = $this->positiveInt($row['subject_id'] ?? null, 'question subject ID');

            if (! isset($subjectsById[$subjectId])) {
                $report['questions']['orphaned']++;

                continue;
            }

            $rawQuestionCounts[$subjectId] = ($rawQuestionCounts[$subjectId] ?? 0) + 1;
            $question = $this->normalizeQuestion($row);

            if ($question === null) {
                $report['questions']['invalid']++;

                continue;
            }

            $subjectsById[$subjectId]['questions'][] = $question;
        }

        $importableSubjects = [];

        foreach ($subjectsById as $subject) {
            $ownerMissing = ! isset($targetUsers[$subject['owner_id']]);
            $questionCount = count($subject['questions']);
            $rawQuestionCount = $rawQuestionCounts[$subject['legacy_id']] ?? 0;

            if ($ownerMissing) {
                $report['subjects']['missing_owner']++;
            }

            if ($rawQuestionCount === 0) {
                $report['subjects']['without_questions']++;

                continue;
            }

            if ($questionCount === 0) {
                $report['subjects']['without_valid_questions']++;

                continue;
            }

            if ($ownerMissing) {
                continue;
            }

            $report['subjects']['importable']++;
            $report['subjects']['imported']++;
            $report['questions']['importable'] += $questionCount;

            $subject['language'] = $targetUsers[$subject['owner_id']];
            $importableSubjects[] = $subject;
        }

        return [
            'report' => $report,
            'subjects' => $importableSubjects,
        ];
    }

    private function assertSchemaReady(): void
    {
        $contracts = [
            'users' => ['id', 'locale'],
            'content_sets' => [
                'public_id',
                'uuid',
                'owner_id',
                'type',
                'title',
                'slug',
                'language',
                'visibility',
                'status',
                'config',
                'items_count',
                'plays_count',
            ],
            'content_items' => [
                'set_id',
                'type',
                'prompt',
                'language',
                'answer_payload',
                'sort_order',
            ],
            'content_item_options' => [
                'item_id',
                'text',
                'is_correct',
                'sort_order',
            ],
        ];

        foreach ($contracts as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new RuntimeException("Target table {$table} is missing its required import contract.");
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $subjects
     */
    private function persistSubjects(array $subjects, bool $onlyMissing = false): array
    {
        $counts = ['existing' => 0, 'inserted' => 0];

        foreach ($subjects as $subject) {
            $publicId = $this->legacyPublicId('LCST', (int) $subject['legacy_id']);

            if ($onlyMissing && ContentSet::withTrashed()->where('public_id', $publicId)->exists()) {
                $counts['existing']++;

                continue;
            }

            $set = ContentSet::withTrashed()->firstOrNew([
                'public_id' => $publicId,
            ]);
            $wasExisting = $set->exists;

            if (! $set->exists || ! $set->uuid) {
                $set->uuid = (string) Str::uuid();
            }

            $itemsCount = count($subject['questions']);
            $visibility = $itemsCount < GameContentService::PUBLIC_MIN_ITEMS
                ? GameContentService::VISIBILITY_PRIVATE
                : GameContentService::VISIBILITY_PUBLIC;

            $set->forceFill([
                'owner_id' => (int) $subject['owner_id'],
                'grade_id' => null,
                'subject_id' => null,
                'topic_id' => null,
                'type' => GameContentService::SET_TYPE,
                'title' => (string) $subject['title'],
                'slug' => (string) $subject['slug'],
                'description' => null,
                'cover_media_id' => null,
                'language' => (string) $subject['language'],
                'visibility' => $visibility,
                'status' => 'published',
                'config' => [
                    'question_min' => (int) config('games.questions.min', 1),
                    'question_max' => (int) config('games.questions.max', 100),
                    'game_key' => GameContentService::GAME_TUG_OF_WAR,
                    'supported_games' => [GameContentService::GAME_TUG_OF_WAR],
                    'subject_fallback' => 'other',
                ],
                'items_count' => $itemsCount,
                'plays_count' => 0,
                'created_at' => $subject['created_at'],
                'updated_at' => $subject['updated_at'],
                'deleted_at' => null,
            ])->save();

            $existingItemIds = $set->items()->pluck('id')->all();

            if ($existingItemIds !== []) {
                ContentItemOption::query()->whereIn('item_id', $existingItemIds)->delete();
                ContentItem::query()->whereIn('id', $existingItemIds)->delete();
            }

            foreach (array_values($subject['questions']) as $index => $question) {
                $item = ContentItem::query()->create([
                    'set_id' => $set->getKey(),
                    'media_id' => null,
                    'type' => GameContentService::ITEM_TEST,
                    'prompt' => $question['question_text'],
                    'language' => (string) $subject['language'],
                    'answer_payload' => [
                        'kind' => 'single_choice',
                        'correct_option' => 0,
                    ],
                    'sort_order' => $index,
                    'created_at' => $question['created_at'],
                    'updated_at' => $question['updated_at'],
                ]);

                foreach (array_values($question['options']) as $optionIndex => $optionText) {
                    ContentItemOption::query()->create([
                        'item_id' => $item->getKey(),
                        'media_id' => null,
                        'text' => $optionText,
                        'is_correct' => $optionIndex === 0,
                        'sort_order' => $optionIndex,
                        'created_at' => $question['created_at'],
                        'updated_at' => $question['updated_at'],
                    ]);
                }
            }

            if (! $wasExisting) {
                $counts['inserted']++;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalizeQuestion(array $row): ?array
    {
        $questionText = $this->cleanText($row['question_text'] ?? null);
        $options = array_values(array_filter([
            $this->cleanText($row['option1'] ?? null),
            $this->cleanText($row['option2'] ?? null),
            $this->cleanText($row['option3'] ?? null),
            $this->cleanText($row['option4'] ?? null),
        ], fn (?string $value): bool => $value !== null));

        if ($questionText === null || ($options[0] ?? null) === null || count(array_unique($options)) < 2) {
            return null;
        }

        return [
            'legacy_id' => $this->positiveInt($row['id'] ?? null, 'question ID'),
            'question_text' => $questionText,
            'options' => $options,
            'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
            'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
        ];
    }

    private function normalizeLocale(mixed $locale): string
    {
        $locale = strtolower(trim((string) $locale));

        return $locale !== '' ? $locale : (string) config('app.locale', 'uz');
    }

    private function subjectSlug(mixed $slug, int $legacyId): string
    {
        $base = Str::slug(trim((string) $slug));

        return ($base === '' ? 'subject' : $base).'-'.$legacyId;
    }

    private function cleanText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';

        return $text === '' ? null : $text;
    }

    private function requiredText(mixed $value, string $label): string
    {
        $text = $this->cleanText($value);

        if ($text === null) {
            throw new RuntimeException("Legacy {$label} is blank.");
        }

        return $text;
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
        $text = $this->cleanText($value);

        if ($text === null) {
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

    private function legacyPublicId(string $prefix, int $legacyId): string
    {
        return $prefix.str_pad((string) $legacyId, 22, '0', STR_PAD_LEFT);
    }
}
