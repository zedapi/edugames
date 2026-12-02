<?php

namespace App\Support;

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use RuntimeException;

final class LegacyGroupingSqlImporter extends LegacyGameSetSqlImporter
{
    private const TASK_COLUMNS = [
        'id',
        'user_id',
        'task_slug',
        'task_name',
        'task_description',
        'created_at',
        'updated_at',
    ];

    private const GROUP_COLUMNS = [
        'id',
        'task_id',
        'group_name',
        'group_order',
        'background_image',
    ];

    private const ELEMENT_COLUMNS = [
        'id',
        'task_id',
        'group_id',
        'element_type',
        'element_content',
        'element_order',
    ];

    private const LANGUAGE = 'uz';

    private const GROUP_COLORS = [
        'emerald',
        'amber',
        'sky',
        'violet',
        'rose',
        'indigo',
        'teal',
        'orange',
    ];

    protected function gameKey(): string
    {
        return GameContentService::GAME_GROUPING;
    }

    protected function publicIdPrefix(): string
    {
        return 'LGRP';
    }

    /**
     * @return array<string, mixed>
     */
    public function applyMissing(): array
    {
        $report = parent::applyMissing();
        $report['tasks']['existing'] = (int) data_get($report, 'sets.existing', 0);
        $report['tasks']['inserted'] = (int) data_get($report, 'sets.inserted', 0);
        unset($report['sets']);

        return $report;
    }

    /**
     * @return array{report: array<string, mixed>, sets: list<array<string, mixed>>}
     */
    protected function analyse(): array
    {
        $this->reader->assertReadable('Legacy grouping SQL dump');
        $targetUsers = $this->targetUsers();

        $setsById = [];

        foreach ($this->reader->rows('grouping_tasks', self::TASK_COLUMNS) as $row) {
            $id = $this->positiveInt($row['id'] ?? null, 'grouping task ID');
            $setsById[$id] = [
                'legacy_id' => $id,
                'owner_id' => $this->positiveInt($row['user_id'] ?? null, 'grouping task owner ID'),
                'title' => $this->requiredText($row['task_name'] ?? null, 'grouping task name'),
                'slug' => $this->slug($row['task_slug'] ?? null, $id),
                'language' => self::LANGUAGE,
                'description' => $this->normalizeMultiline($row['task_description'] ?? null),
                'config_extra' => [],
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
                'groups' => [],
                'elements' => [],
            ];
        }

        if ($setsById === []) {
            throw new RuntimeException('Legacy SQL dump does not contain grouping_tasks data.');
        }

        $report = [
            'tasks' => ['total' => count($setsById), 'importable' => 0, 'imported' => 0, 'missing_owner' => 0, 'without_groups' => 0, 'without_elements' => 0],
            'groups' => ['total' => 0, 'imported' => 0, 'orphaned' => 0, 'with_background' => 0],
            'elements' => ['total' => 0, 'imported' => 0, 'dropped' => 0, 'orphaned' => 0, 'image' => 0, 'text' => 0],
        ];

        $groupKeysByLegacyId = [];

        foreach ($this->reader->rows('grouping_groups', self::GROUP_COLUMNS) as $row) {
            $report['groups']['total']++;
            $taskId = $this->positiveInt($row['task_id'] ?? null, 'grouping group task ID');

            if (! isset($setsById[$taskId])) {
                $report['groups']['orphaned']++;

                continue;
            }

            $groupId = $this->positiveInt($row['id'] ?? null, 'grouping group ID');
            $groupName = $this->cleanText($row['group_name'] ?? null);

            if ($groupName === null) {
                $report['groups']['orphaned']++;

                continue;
            }

            $background = $this->cleanText($row['background_image'] ?? null);
            if ($background !== null) {
                $report['groups']['with_background']++;
            }

            $key = 'group-'.$groupId;
            $groupKeysByLegacyId[$groupId] = $key;

            $setsById[$taskId]['groups'][] = [
                'legacy_id' => $groupId,
                'key' => $key,
                'name' => $groupName,
                'color' => self::GROUP_COLORS[count($setsById[$taskId]['groups']) % count(self::GROUP_COLORS)],
                'pending_background_path' => $background,
                'sort_order' => max(0, (int) ($row['group_order'] ?? 0)),
            ];
        }

        foreach ($this->reader->rows('grouping_elements', self::ELEMENT_COLUMNS) as $row) {
            $report['elements']['total']++;
            $taskId = $this->positiveInt($row['task_id'] ?? null, 'grouping element task ID');

            if (! isset($setsById[$taskId])) {
                $report['elements']['orphaned']++;

                continue;
            }

            $groupId = $this->positiveInt($row['group_id'] ?? null, 'grouping element group ID');
            $groupKey = $groupKeysByLegacyId[$groupId] ?? null;
            if ($groupKey === null) {
                $report['elements']['dropped']++;

                continue;
            }

            $type = strtolower(trim((string) ($row['element_type'] ?? 'text'))) === 'image' ? 'image' : 'text';
            $content = $type === 'image'
                ? $this->cleanText($row['element_content'] ?? null)
                : $this->normalizeMultiline($row['element_content'] ?? null);

            if ($content === null) {
                $report['elements']['dropped']++;

                continue;
            }

            $report['elements'][$type]++;

            $payload = [
                'group_key' => $groupKey,
                'content_type' => $type,
                'caption' => '',
            ];

            if ($type === 'image') {
                $payload['pending_media_path'] = $content;
            }

            $setsById[$taskId]['elements'][] = [
                'legacy_id' => $this->positiveInt($row['id'] ?? null, 'grouping element ID'),
                'type' => GameContentService::ITEM_GROUPING_ELEMENT,
                'prompt' => $type === 'text' ? $content : '',
                'answer_payload' => $payload,
                'sort_order' => max(0, (int) ($row['element_order'] ?? 0)),
            ];
        }

        $sets = [];

        foreach ($setsById as $set) {
            if (! isset($targetUsers[$set['owner_id']])) {
                $report['tasks']['missing_owner']++;

                continue;
            }

            $groups = collect($set['groups'])
                ->sortBy(fn (array $group): array => [$group['sort_order'], $group['legacy_id']])
                ->values()
                ->all();
            $elements = collect($set['elements'])
                ->sortBy(fn (array $element): array => [$element['sort_order'], $element['legacy_id']])
                ->values()
                ->all();

            if (count($groups) < 2) {
                $report['tasks']['without_groups']++;

                continue;
            }

            if (count($elements) < 2) {
                $report['tasks']['without_elements']++;

                continue;
            }

            $set['groups'] = $groups;
            $set['elements'] = $elements;

            $report['tasks']['importable']++;
            $report['tasks']['imported']++;
            $report['groups']['imported'] += count($groups);
            $report['elements']['imported'] += count($elements);
            $sets[] = $set;
        }

        return ['report' => $report, 'sets' => $sets];
    }

    /**
     * @param  array<string, mixed>  $set
     */
    protected function persistSet(array $set): void
    {
        $elementsCount = count($set['elements']);
        $visibility = $elementsCount < GameContentService::PUBLIC_MIN_ITEMS
            ? GameContentService::VISIBILITY_PRIVATE
            : GameContentService::VISIBILITY_PUBLIC;

        $record = ContentSet::withTrashed()->firstOrNew([
            'public_id' => $this->legacyPublicId($this->publicIdPrefix(), (int) $set['legacy_id']),
        ]);

        if (! $record->exists || ! $record->uuid) {
            $record->uuid = $this->deterministicUuid($this->gameKey().':'.$set['legacy_id']);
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
            'visibility' => $visibility,
            'status' => 'published',
            'config' => $config,
            'items_count' => $elementsCount,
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

        $index = 0;
        foreach (array_values($set['groups']) as $group) {
            $payload = [
                'key' => (string) $group['key'],
                'color' => (string) $group['color'],
            ];

            if (is_string($group['pending_background_path'] ?? null) && trim((string) $group['pending_background_path']) !== '') {
                $payload['pending_background_path'] = trim((string) $group['pending_background_path']);
            }

            ContentItem::query()->create([
                'set_id' => $record->getKey(),
                'media_id' => null,
                'type' => GameContentService::ITEM_GROUPING_GROUP,
                'prompt' => (string) $group['name'],
                'language' => (string) $set['language'],
                'answer_payload' => $payload,
                'sort_order' => $index++,
                'created_at' => $set['created_at'],
                'updated_at' => $set['updated_at'],
            ]);
        }

        foreach (array_values($set['elements']) as $element) {
            ContentItem::query()->create([
                'set_id' => $record->getKey(),
                'media_id' => null,
                'type' => GameContentService::ITEM_GROUPING_ELEMENT,
                'prompt' => (string) $element['prompt'],
                'language' => (string) $set['language'],
                'answer_payload' => $element['answer_payload'],
                'sort_order' => $index++,
                'created_at' => $set['created_at'],
                'updated_at' => $set['updated_at'],
            ]);
        }
    }
}
