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

final class LegacySavedItemsSqlImporter
{
    private const COLUMNS = [
        'id',
        'user_id',
        'item_type',
        'title',
        'payload',
        'meta',
        'created_at',
        'updated_at',
    ];

    /**
     * Legacy item types that map 1:1 onto SavedMaterialService::TYPES.
     * Legacy "library_book" has no home in the new app (no library feature),
     * so those rows are counted and skipped rather than imported.
     */
    private const SUPPORTED_TYPES = ['crossword', 'worksheet'];

    private const UUID_SEED = 'edugames-legacy-saved-item-';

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
     * Single pass over the dump. Rows are decoded and, when an $onItem callback
     * is supplied, persisted immediately so the importer keeps only one decoded
     * item in memory at a time.
     *
     * @param  callable(array<string, mixed>): SavedItem|null  $onItem
     * @return array<string, mixed>
     */
    private function stream(?callable $onItem): array
    {
        $this->reader->assertReadable('Legacy saved items SQL dump');

        $targetUsers = DB::table('users')
            ->pluck('id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();

        $report = [
            'items' => [
                'total' => 0,
                'importable' => 0,
                'imported' => 0,
            ],
            'by_type' => [
                'crossword' => 0,
                'worksheet' => 0,
            ],
            'skipped' => [
                'unsupported_type' => 0,
                'missing_owner' => 0,
                'invalid_payload' => 0,
            ],
        ];

        foreach ($this->reader->rows('saved_items', self::COLUMNS) as $row) {
            $report['items']['total']++;

            $type = strtolower(trim((string) ($row['item_type'] ?? '')));

            if (! in_array($type, self::SUPPORTED_TYPES, true)) {
                $report['skipped']['unsupported_type']++;

                continue;
            }

            $legacyId = $this->positiveInt($row['id'] ?? null, 'saved item ID');
            $userId = $this->positiveInt($row['user_id'] ?? null, 'saved item user ID');

            if (! isset($targetUsers[$userId])) {
                $report['skipped']['missing_owner']++;

                continue;
            }

            $payload = $this->decodeJson($row['payload'] ?? null);

            if (! is_array($payload) || $payload === []) {
                $report['skipped']['invalid_payload']++;

                continue;
            }

            $report['items']['importable']++;
            $report['by_type'][$type]++;

            if ($onItem === null) {
                continue;
            }

            $metadata = $this->decodeJson($row['meta'] ?? null);
            $metadata = is_array($metadata) ? $metadata : [];

            $onItem([
                'uuid' => $this->deterministicUuid($legacyId),
                'user_id' => $userId,
                'item_type' => $type,
                'question_count' => $this->questionCount($type, $payload, $metadata ?? []),
                'title' => $this->title($row['title'] ?? null, $type),
                'payload' => $payload,
                'metadata' => $metadata,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ]);

            $report['items']['imported']++;
        }

        if ($report['items']['total'] === 0) {
            throw new RuntimeException('Legacy SQL dump does not contain saved_items data.');
        }

        return $report;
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
            'item_type' => (string) $item['item_type'],
            'visibility' => $this->visibilityForQuestionCount((int) ($item['question_count'] ?? 0)),
            'status' => SavedItem::STATUS_PUBLISHED,
            'folder' => null,
            'tags' => null,
            'title' => (string) $item['title'],
            'payload' => $item['payload'],
            'metadata' => $item['metadata'],
            'subject_name' => null,
            'grade_label' => null,
            'language' => null,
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

    private function assertSchemaReady(): void
    {
        $contracts = [
            'users' => ['id'],
            'saved_items' => [
                'uuid',
                'user_id',
                'item_type',
                'visibility',
                'status',
                'title',
                'payload',
                'metadata',
                'views_count',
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

    private function deterministicUuid(int $legacyId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::UUID_SEED.$legacyId)->toString();
    }

    private function title(mixed $value, string $type): string
    {
        $title = trim((string) $value);

        if ($title === '') {
            $title = $type === 'worksheet' ? 'Ish varaqasi' : 'Krossvord';
        }

        return mb_substr($title, 0, 255);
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

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     */
    private function questionCount(string $type, array $payload, array $metadata): int
    {
        $counts = [
            count((array) data_get($payload, 'data.problems', [])),
            count((array) data_get($payload, 'success.data.problems', [])),
            (int) data_get($payload, 'data.config.problemCount', 0),
            (int) data_get($payload, 'success.data.config.problemCount', 0),
            (int) data_get($payload, 'data.metadata.questionCount', 0),
            (int) data_get($payload, 'success.data.metadata.questionCount', 0),
            (int) data_get($metadata, 'questionCount', 0),
        ];

        if ($type === 'crossword') {
            $counts[] = (int) data_get($payload, 'data.metadata.placedWordCount', 0);
            $counts[] = (int) data_get($payload, 'data.metadata.wordCount', 0);
            $counts[] = (int) data_get($payload, 'success.data.metadata.placedWordCount', 0);
            $counts[] = (int) data_get($payload, 'success.data.metadata.wordCount', 0);
            $counts[] = (int) data_get($metadata, 'placedWordCount', 0);
            $counts[] = (int) data_get($metadata, 'wordCount', 0);
            $counts[] = count((array) data_get($payload, 'data.grid.words', []));
            $counts[] = count((array) data_get($payload, 'success.data.grid.words', []));
        }

        return max(0, ...$counts);
    }

    private function visibilityForQuestionCount(int $questionCount): string
    {
        return $questionCount < GameContentService::PUBLIC_MIN_ITEMS
            ? SavedItem::VISIBILITY_PRIVATE
            : SavedItem::VISIBILITY_PUBLIC;
    }
}
