<?php

namespace App\Support;

use App\Services\Games\GameContentService;
use RuntimeException;

final class LegacyFindPairSqlImporter extends LegacyGameSetSqlImporter
{
    private const SUBJECT_COLUMNS = [
        'id',
        'user_id',
        'name',
        'slug',
        'created_at',
        'updated_at',
    ];

    private const ELEMENT_COLUMNS = [
        'id',
        'subject_id',
        'element_a_type',
        'element_a_content',
        'element_b_type',
        'element_b_content',
        'created_at',
        'updated_at',
    ];

    private const LANGUAGE = 'uz';

    protected function gameKey(): string
    {
        return GameContentService::GAME_MATCH_PAIRS;
    }

    protected function publicIdPrefix(): string
    {
        return 'LFPS';
    }

    /**
     * @return array{report: array<string, mixed>, sets: list<array<string, mixed>>}
     */
    protected function analyse(): array
    {
        $this->reader->assertReadable('Legacy find-pair SQL dump');
        $targetUsers = $this->targetUsers();

        $setsById = [];

        foreach ($this->reader->rows('find_pair_subjects', self::SUBJECT_COLUMNS) as $row) {
            $id = $this->positiveInt($row['id'] ?? null, 'find-pair subject ID');
            $setsById[$id] = [
                'legacy_id' => $id,
                'owner_id' => $this->positiveInt($row['user_id'] ?? null, 'find-pair subject owner ID'),
                'title' => $this->requiredText($row['name'] ?? null, 'find-pair subject name'),
                'slug' => $this->slug($row['slug'] ?? null, $id),
                'language' => self::LANGUAGE,
                'description' => null,
                'config_extra' => [],
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
                'items' => [],
            ];
        }

        if ($setsById === []) {
            throw new RuntimeException('Legacy SQL dump does not contain find_pair_subjects data.');
        }

        $report = [
            'sets' => ['total' => count($setsById), 'importable' => 0, 'imported' => 0, 'missing_owner' => 0, 'empty' => 0],
            'pairs' => ['total' => 0, 'imported' => 0, 'dropped' => 0, 'image_pairs' => 0],
        ];

        foreach ($this->reader->rows('find_pair_elements', self::ELEMENT_COLUMNS) as $row) {
            $report['pairs']['total']++;
            $subjectId = $this->positiveInt($row['subject_id'] ?? null, 'find-pair element subject ID');

            if (! isset($setsById[$subjectId])) {
                $report['pairs']['dropped']++;

                continue;
            }

            $pair = $this->buildPair($row);

            if ($pair === null) {
                $report['pairs']['dropped']++;

                continue;
            }

            if ($pair['is_image']) {
                $report['pairs']['image_pairs']++;
            }

            $setsById[$subjectId]['items'][] = $pair['item'];
        }

        $sets = [];

        foreach ($setsById as $set) {
            if (! isset($targetUsers[$set['owner_id']])) {
                $report['sets']['missing_owner']++;

                continue;
            }

            if ($set['items'] === []) {
                $report['sets']['empty']++;

                continue;
            }

            $report['sets']['importable']++;
            $report['sets']['imported']++;
            $report['pairs']['imported'] += count($set['items']);
            $sets[] = $set;
        }

        return ['report' => $report, 'sets' => $sets];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{item: array<string, mixed>, is_image: bool}|null
     */
    private function buildPair(array $row): ?array
    {
        $left = $this->side($row['element_a_type'] ?? null, $row['element_a_content'] ?? null);
        $right = $this->side($row['element_b_type'] ?? null, $row['element_b_content'] ?? null);

        if ($left === null || $right === null) {
            return null;
        }

        $leftPayload = ['type' => $left['type']];
        if ($left['type'] === 'image') {
            $leftPayload['pending_media_path'] = $left['value'];
        }

        $rightPayload = ['type' => $right['type']];
        if ($right['type'] === 'image') {
            $rightPayload['pending_media_path'] = $right['value'];
        }

        return [
            'is_image' => $left['type'] === 'image' || $right['type'] === 'image',
            'item' => [
                'type' => GameContentService::ITEM_MATCH_PAIR,
                'prompt' => $left['type'] === 'text' ? $left['value'] : '',
                'answer_payload' => [
                    'kind' => 'match_pair',
                    'left' => $leftPayload,
                    'right' => $rightPayload,
                ],
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
                'options' => [[
                    'text' => $right['type'] === 'text' ? $right['value'] : '',
                    'is_correct' => true,
                ]],
            ],
        ];
    }

    /**
     * @return array{type: string, value: string}|null
     */
    private function side(mixed $type, mixed $content): ?array
    {
        $type = strtolower(trim((string) $type)) === 'image' ? 'image' : 'text';
        $value = $this->cleanText($content);

        if ($value === null) {
            return null;
        }

        return ['type' => $type, 'value' => $value];
    }
}
