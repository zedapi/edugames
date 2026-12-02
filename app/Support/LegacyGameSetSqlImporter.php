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

/**
 * Shared plumbing for importing a legacy "game" (a subject + its questions)
 * into the new content_sets / content_items / content_item_options tables.
 *
 * Subclasses only parse the legacy tables into a normalized set structure;
 * this base owns the schema contract, the idempotent persistence, and the
 * legacy image-path preservation used by the later media migration.
 */
abstract class LegacyGameSetSqlImporter
{
    protected CarbonImmutable $capturedAt;

    protected LegacySqlDumpReader $reader;

    public function __construct(
        protected readonly string $sqlPath,
        ?CarbonImmutable $capturedAt = null,
    ) {
        $this->capturedAt = $capturedAt ?? CarbonImmutable::now((string) config('app.timezone'));
        $this->reader = new LegacySqlDumpReader($sqlPath);
    }

    public static function make(?string $sqlPath = null): static
    {
        return new static(LegacySqlDumpReader::resolvePath($sqlPath));
    }

    /**
     * Game key stored on content_sets.config (e.g. match_pairs, jeopardy, tug_of_war).
     */
    abstract protected function gameKey(): string;

    /**
     * 4-character public_id prefix; padded with the legacy id to 26 chars.
     */
    abstract protected function publicIdPrefix(): string;

    /**
     * @return array{report: array<string, mixed>, sets: list<array<string, mixed>>}
     */
    abstract protected function analyse(): array;

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $this->assertSchemaReady();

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
            foreach ($analysis['sets'] as $set) {
                $this->persistSet($set);
            }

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
            $counts = ['existing' => 0, 'inserted' => 0];

            foreach ($analysis['sets'] as $set) {
                $publicId = $this->legacyPublicId($this->publicIdPrefix(), (int) $set['legacy_id']);

                if (ContentSet::withTrashed()->where('public_id', $publicId)->exists()) {
                    $counts['existing']++;

                    continue;
                }

                $this->persistSet($set);
                $counts['inserted']++;
            }

            $report = $analysis['report'];
            $report['sets']['existing'] = $counts['existing'];
            $report['sets']['inserted'] = $counts['inserted'];

            return $report;
        }, 1);
    }

    /**
     * @return array<int, true>
     */
    protected function targetUsers(): array
    {
        return DB::table('users')
            ->pluck('id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $set
     */
    protected function persistSet(array $set): void
    {
        $record = ContentSet::withTrashed()->firstOrNew([
            'public_id' => $this->legacyPublicId($this->publicIdPrefix(), (int) $set['legacy_id']),
        ]);

        if (! $record->exists || ! $record->uuid) {
            $record->uuid = (string) Str::uuid();
        }

        $config = array_merge([
            'question_min' => (int) config('games.questions.min', 1),
            'question_max' => (int) config('games.questions.max', 100),
            'game_key' => $this->gameKey(),
            'supported_games' => [$this->gameKey()],
            'subject_fallback' => 'other',
        ], $set['config_extra'] ?? []);

        $record->forceFill([
            'owner_id' => (int) $set['owner_id'],
            'grade_id' => null,
            'subject_id' => null,
            'topic_id' => null,
            'type' => GameContentService::SET_TYPE,
            'title' => (string) $set['title'],
            'slug' => (string) $set['slug'],
            'description' => $set['description'] ?? null,
            'cover_media_id' => null,
            'language' => (string) $set['language'],
            'visibility' => $this->importVisibility(count($set['items'])),
            'status' => 'published',
            'config' => $config,
            'items_count' => count($set['items']),
            'plays_count' => 0,
            'created_at' => $set['created_at'],
            'updated_at' => $set['updated_at'],
            'deleted_at' => null,
        ])->save();

        $existingItemIds = $record->items()->pluck('id')->all();

        if ($existingItemIds !== []) {
            ContentItemOption::query()->whereIn('item_id', $existingItemIds)->delete();
            ContentItem::query()->whereIn('id', $existingItemIds)->delete();
        }

        foreach (array_values($set['items']) as $index => $item) {
            $record = $this->persistItem($record, $item, $index, (string) $set['language']);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    protected function persistItem(ContentSet $set, array $item, int $index, string $language): ContentSet
    {
        $created = $item['created_at'] ?? $set->created_at;
        $updated = $item['updated_at'] ?? $set->updated_at;

        $record = ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'media_id' => null,
            'type' => (string) $item['type'],
            'prompt' => (string) $item['prompt'],
            'language' => $language,
            'answer_payload' => $item['answer_payload'],
            'sort_order' => $index,
            'created_at' => $created,
            'updated_at' => $updated,
        ]);

        foreach (array_values($item['options'] ?? []) as $optionIndex => $option) {
            ContentItemOption::query()->create([
                'item_id' => $record->getKey(),
                'media_id' => null,
                'text' => $option['text'],
                'is_correct' => (bool) $option['is_correct'],
                'sort_order' => $optionIndex,
                'created_at' => $created,
                'updated_at' => $updated,
            ]);
        }

        return $set;
    }

    protected function assertSchemaReady(): void
    {
        $contracts = [
            'users' => ['id'],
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
                'media_id',
                'type',
                'prompt',
                'language',
                'answer_payload',
                'sort_order',
            ],
            'content_item_options' => [
                'item_id',
                'media_id',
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

    protected function slug(mixed $slug, int $legacyId): string
    {
        $base = Str::slug(trim((string) $slug));

        if ($base === '') {
            return $this->gameKey().'-'.$legacyId;
        }

        return $this->gameKey().'-'.$base.'-'.$legacyId;
    }

    protected function cleanText(mixed $value): ?string
    {
        if (is_array($value) || is_object($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    protected function collapseWhitespace(mixed $value): ?string
    {
        if (is_array($value) || is_object($value)) {
            return null;
        }

        $text = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';

        return $text === '' ? null : $text;
    }

    /**
     * Collapse horizontal whitespace but PRESERVE line breaks, so multi-line
     * questions/answers (e.g. "... a) ...\nb) ...") survive the import and
     * render as separate lines. Used for user-facing text fields.
     */
    protected function normalizeMultiline(mixed $value): ?string
    {
        if (is_array($value) || is_object($value)) {
            return null;
        }

        $text = str_replace(["\r\n", "\r"], "\n", (string) $value);
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    protected function requiredText(mixed $value, string $label): string
    {
        $text = $this->cleanText($value);

        if ($text === null) {
            throw new RuntimeException("Legacy {$label} is blank.");
        }

        return $text;
    }

    protected function positiveInt(mixed $value, string $label): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if ($integer === false || $integer < 1) {
            throw new RuntimeException("Legacy {$label} is invalid.");
        }

        return $integer;
    }

    protected function nullableDateTime(mixed $value): ?string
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

    protected function dateTimeOrCaptured(mixed $value): string
    {
        return $this->nullableDateTime($value) ?? $this->capturedAt->toDateTimeString();
    }

    protected function deterministicUuid(string $seed): string
    {
        return \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, $seed)->toString();
    }

    protected function legacyPublicId(string $prefix, int $legacyId): string
    {
        return $prefix.str_pad((string) $legacyId, 22, '0', STR_PAD_LEFT);
    }

    protected function importVisibility(int $itemsCount): string
    {
        return $itemsCount < GameContentService::PUBLIC_MIN_ITEMS
            ? GameContentService::VISIBILITY_PRIVATE
            : GameContentService::VISIBILITY_PUBLIC;
    }
}
