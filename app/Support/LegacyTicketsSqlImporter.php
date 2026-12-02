<?php

namespace App\Support;

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class LegacyTicketsSqlImporter extends LegacyGameSetSqlImporter
{
    private const TOPIC_COLUMNS = [
        'id',
        'user_id',
        'name',
        'slug',
        'created_at',
        'updated_at',
    ];

    private const TICKET_COLUMNS = [
        'id',
        'user_id',
        'topic',
        'ticket_number',
        'created_at',
    ];

    private const QUESTION_COLUMNS = [
        'id',
        'ticket_id',
        'question_number',
        'question',
        'answer',
    ];

    public function __construct(
        string $sqlPath,
        ?CarbonImmutable $capturedAt = null,
    ) {
        parent::__construct($sqlPath, $capturedAt);
    }

    protected function gameKey(): string
    {
        return GameContentService::GAME_TICKETS;
    }

    protected function publicIdPrefix(): string
    {
        return 'LTCK';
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
                $prefix = ($set['id_source'] ?? 'topic') === 'ticket'
                    ? self::FALLBACK_PUBLIC_ID_PREFIX
                    : $this->publicIdPrefix();
                $publicId = $this->legacyPublicId($prefix, (int) $set['legacy_id']);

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
     * A group with no `ticket_topics` row falls back to its first `tickets.id`. The two
     * legacy tables number independently and their ranges overlap, so sharing the `LTCK`
     * namespace lets one owner's group resolve to another owner's `public_id` — and
     * `persistSet` would then overwrite that set and delete its items without an error.
     * The fallback therefore gets a namespace of its own.
     */
    private const FALLBACK_PUBLIC_ID_PREFIX = 'LTKG';

    /**
     * @return array{report: array<string, mixed>, sets: list<array<string, mixed>>}
     */
    protected function analyse(): array
    {
        $this->reader->assertReadable('Legacy tickets SQL dump');

        $targetUsers = DB::table('users')
            ->pluck('locale', 'id')
            ->mapWithKeys(fn (mixed $locale, mixed $id): array => [
                (int) $id => $this->normalizeLocale($locale),
            ])
            ->all();

        $topicsByOwnerSlug = [];

        foreach ($this->reader->rows('ticket_topics', self::TOPIC_COLUMNS) as $row) {
            $ownerId = $this->positiveInt($row['user_id'] ?? null, 'ticket topic owner ID');
            $slug = $this->collapseWhitespace($row['slug'] ?? null);

            if ($slug === null) {
                continue;
            }

            $topicsByOwnerSlug[$this->groupKey($ownerId, $slug)] = [
                'legacy_id' => $this->positiveInt($row['id'] ?? null, 'ticket topic ID'),
                'title' => $this->requiredText($row['name'] ?? null, 'ticket topic name'),
                'slug' => $slug,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ];
        }

        $report = [
            'topics' => [
                'definitions' => count($topicsByOwnerSlug),
                'sets' => 0,
                'importable' => 0,
                'imported' => 0,
                'missing_owner' => 0,
                'without_valid_questions' => 0,
            ],
            'tickets' => [
                'total' => 0,
                'grouped' => 0,
            ],
            'questions' => [
                'total' => 0,
                'importable' => 0,
                'orphaned' => 0,
                'invalid' => 0,
            ],
        ];

        $ticketRows = [];
        $groups = [];

        foreach ($this->reader->rows('tickets', self::TICKET_COLUMNS) as $row) {
            $report['tickets']['total']++;

            $ticketId = $this->positiveInt($row['id'] ?? null, 'ticket ID');
            $ownerId = $this->positiveInt($row['user_id'] ?? null, 'ticket owner ID');
            $topic = $this->requiredText($row['topic'] ?? null, 'ticket topic slug');
            $ticketNumber = $this->positiveInt($row['ticket_number'] ?? null, 'ticket number');
            $groupKey = $this->groupKey($ownerId, $topic);

            $ticketRows[$ticketId] = [
                'legacy_id' => $ticketId,
                'owner_id' => $ownerId,
                'topic' => $topic,
                'ticket_number' => $ticketNumber,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
            ];

            if (! isset($groups[$groupKey])) {
                $topicDefinition = $topicsByOwnerSlug[$groupKey] ?? null;

                $groups[$groupKey] = [
                    'legacy_id' => (int) ($topicDefinition['legacy_id'] ?? $ticketId),
                    'id_source' => is_array($topicDefinition) ? 'topic' : 'ticket',
                    'owner_id' => $ownerId,
                    'topic' => $topic,
                    'title' => is_array($topicDefinition) ? (string) $topicDefinition['title'] : $this->fallbackTitle($topic),
                    'slug_source' => is_array($topicDefinition) ? (string) $topicDefinition['slug'] : $topic,
                    'language' => $targetUsers[$ownerId] ?? null,
                    'created_at' => is_array($topicDefinition) ? (string) $topicDefinition['created_at'] : $this->dateTimeOrCaptured($row['created_at'] ?? null),
                    'updated_at' => is_array($topicDefinition) ? (string) $topicDefinition['updated_at'] : $this->dateTimeOrCaptured($row['created_at'] ?? null),
                    'tickets' => [],
                ];
            }

            $groups[$groupKey]['tickets'][$ticketId] = [
                'legacy_id' => $ticketId,
                'ticket_number' => $ticketNumber,
                'created_at' => $ticketRows[$ticketId]['created_at'],
                'questions' => [],
            ];
        }

        foreach ($this->reader->rows('ticket_questions', self::QUESTION_COLUMNS) as $row) {
            $report['questions']['total']++;

            $ticketId = $this->positiveInt($row['ticket_id'] ?? null, 'ticket question ticket ID');
            $questionNumber = $this->positiveInt($row['question_number'] ?? null, 'ticket question number');

            if (! isset($ticketRows[$ticketId])) {
                $report['questions']['orphaned']++;

                continue;
            }

            $question = $this->normalizeMultiline($row['question'] ?? null);
            $answer = $this->normalizeMultiline($row['answer'] ?? null);

            if ($question === null || $answer === null) {
                $report['questions']['invalid']++;

                continue;
            }

            $ticket = $ticketRows[$ticketId];
            $groupKey = $this->groupKey((int) $ticket['owner_id'], (string) $ticket['topic']);
            $groups[$groupKey]['tickets'][$ticketId]['questions'][] = [
                'question_number' => $questionNumber,
                'question' => $question,
                'answer' => $answer,
            ];
        }

        $sets = [];

        foreach ($groups as $group) {
            $report['topics']['sets']++;

            if (! is_string($group['language'])) {
                $report['topics']['missing_owner']++;

                continue;
            }

            $items = [];
            $tickets = array_values($group['tickets']);
            usort($tickets, fn (array $a, array $b): int => [
                (int) $a['ticket_number'],
                (int) $a['legacy_id'],
            ] <=> [
                (int) $b['ticket_number'],
                (int) $b['legacy_id'],
            ]);

            foreach ($tickets as $ticket) {
                $questions = $ticket['questions'];
                usort($questions, fn (array $a, array $b): int => [
                    (int) $a['question_number'],
                    (string) $a['question'],
                ] <=> [
                    (int) $b['question_number'],
                    (string) $b['question'],
                ]);

                foreach ($questions as $question) {
                    $items[] = [
                        'type' => GameContentService::ITEM_TICKETS,
                        'prompt' => $question['question'],
                        'answer_payload' => [
                            'kind' => GameContentService::ITEM_TICKETS,
                            'ticket' => (int) $ticket['ticket_number'],
                            'answer' => $question['answer'],
                        ],
                        'options' => [],
                        'created_at' => $ticket['created_at'],
                        'updated_at' => $group['updated_at'],
                    ];
                }
            }

            if ($items === []) {
                $report['topics']['without_valid_questions']++;

                continue;
            }

            $report['topics']['importable']++;
            $report['topics']['imported']++;
            $report['tickets']['grouped'] += count($tickets);
            $report['questions']['importable'] += count($items);

            $sets[] = [
                'legacy_id' => (int) $group['legacy_id'],
                'id_source' => (string) $group['id_source'],
                'owner_id' => (int) $group['owner_id'],
                'title' => (string) $group['title'],
                'slug' => $this->slug($group['slug_source'], (int) $group['legacy_id']),
                'description' => null,
                'language' => (string) $group['language'],
                'created_at' => (string) $group['created_at'],
                'updated_at' => (string) $group['updated_at'],
                'items' => $items,
            ];
        }

        if ($report['tickets']['total'] === 0) {
            throw new RuntimeException('Legacy SQL dump does not contain tickets data.');
        }

        return [
            'report' => $report,
            'sets' => $sets,
        ];
    }

    /**
     * @param  array<string, mixed>  $set
     */
    protected function persistSet(array $set): void
    {
        $prefix = ($set['id_source'] ?? 'topic') === 'ticket'
            ? self::FALLBACK_PUBLIC_ID_PREFIX
            : $this->publicIdPrefix();

        $record = ContentSet::withTrashed()->firstOrNew([
            'public_id' => $this->legacyPublicId($prefix, (int) $set['legacy_id']),
        ]);

        if (! $record->exists || ! $record->uuid) {
            $record->uuid = (string) Str::uuid();
        }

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
            'config' => [
                'question_min' => (int) config('games.questions.min', 1),
                'question_max' => (int) config('games.questions.max', 100),
                'game_key' => $this->gameKey(),
                'supported_games' => [$this->gameKey()],
                'subject_fallback' => 'other',
            ],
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
            $this->persistItem($record, $item, $index, (string) $set['language']);
        }
    }

    private function groupKey(int $ownerId, string $topic): string
    {
        return $ownerId.'|'.mb_strtolower(trim($topic));
    }

    private function fallbackTitle(string $topic): string
    {
        $title = str_replace(['-', '_'], ' ', trim($topic));

        return Str::of($title)->headline()->toString();
    }

    private function normalizeLocale(mixed $locale): string
    {
        $locale = trim((string) $locale);

        return in_array($locale, ['uz', 'ru', 'de', 'es', 'en'], true) ? $locale : 'uz';
    }
}
