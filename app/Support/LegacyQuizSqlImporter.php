<?php

namespace App\Support;

use App\Services\Games\GameContentService;
use RuntimeException;

final class LegacyQuizSqlImporter extends LegacyGameSetSqlImporter
{
    private const SUBJECT_COLUMNS = [
        'id',
        'user_id',
        'name',
        'slug',
        'description',
        'board_rows',
        'created_at',
        'updated_at',
    ];

    private const CATEGORY_COLUMNS = [
        'id',
        'subject_id',
        'name',
        'sort_order',
        'created_at',
        'updated_at',
    ];

    private const QUESTION_COLUMNS = [
        'id',
        'subject_id',
        'category',
        'content_type',
        'content',
        'image_caption',
        'answer_text',
        'explanation',
        'points',
        'created_at',
        'updated_at',
    ];

    private const LANGUAGE = 'uz';

    private const POINT_STEP = 100;

    private const MAX_ROWS = 6;

    private const MIN_ROWS = 3;

    protected function gameKey(): string
    {
        return GameContentService::GAME_JEOPARDY;
    }

    protected function publicIdPrefix(): string
    {
        return 'LQZS';
    }

    /**
     * @return array{report: array<string, mixed>, sets: list<array<string, mixed>>}
     */
    protected function analyse(): array
    {
        $this->reader->assertReadable('Legacy quiz SQL dump');
        $targetUsers = $this->targetUsers();

        $setsById = [];

        foreach ($this->reader->rows('quiz_subjects', self::SUBJECT_COLUMNS) as $row) {
            $id = $this->positiveInt($row['id'] ?? null, 'quiz subject ID');
            $setsById[$id] = [
                'legacy_id' => $id,
                'owner_id' => $this->positiveInt($row['user_id'] ?? null, 'quiz subject owner ID'),
                'title' => $this->requiredText($row['name'] ?? null, 'quiz subject name'),
                'slug' => $this->slug($row['slug'] ?? null, $id),
                'description' => $this->collapseWhitespace($row['description'] ?? null),
                'board_rows' => max(1, (int) ($row['board_rows'] ?? 5)),
                'language' => self::LANGUAGE,
                'categories' => [],
                'questions' => [],
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ];
        }

        if ($setsById === []) {
            throw new RuntimeException('Legacy SQL dump does not contain quiz_subjects data.');
        }

        foreach ($this->reader->rows('quiz_categories', self::CATEGORY_COLUMNS) as $row) {
            $subjectId = $this->positiveInt($row['subject_id'] ?? null, 'quiz category subject ID');

            if (! isset($setsById[$subjectId])) {
                continue;
            }

            $name = $this->collapseWhitespace($row['name'] ?? null);

            if ($name !== null) {
                $setsById[$subjectId]['categories'][] = ['name' => $name, 'sort' => (int) ($row['sort_order'] ?? 0)];
            }
        }

        $report = [
            'sets' => ['total' => count($setsById), 'importable' => 0, 'imported' => 0, 'missing_owner' => 0, 'empty' => 0],
            'questions' => ['total' => 0, 'imported' => 0, 'dropped' => 0, 'image' => 0, 'category_fixed' => 0],
            'boards' => ['points_remapped_sets' => 0, 'over_5_categories_sets' => 0],
        ];

        foreach ($this->reader->rows('quiz_questions', self::QUESTION_COLUMNS) as $row) {
            $report['questions']['total']++;
            $subjectId = $this->positiveInt($row['subject_id'] ?? null, 'quiz question subject ID');

            if (! isset($setsById[$subjectId])) {
                $report['questions']['dropped']++;

                continue;
            }

            $setsById[$subjectId]['questions'][] = $row;
        }

        $sets = [];

        foreach ($setsById as $set) {
            if (! isset($targetUsers[$set['owner_id']])) {
                $report['sets']['missing_owner']++;

                continue;
            }

            $built = $this->buildBoard($set, $report);

            if ($built['items'] === []) {
                $report['sets']['empty']++;

                continue;
            }

            $report['sets']['importable']++;
            $report['sets']['imported']++;
            $report['questions']['imported'] += count($built['items']);
            $sets[] = $built;
        }

        return ['report' => $report, 'sets' => $sets];
    }

    /**
     * @param  array<string, mixed>  $set
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function buildBoard(array $set, array &$report): array
    {
        // Ordered category columns: declared categories first (by sort_order),
        // then any category used by a question but never declared.
        $categories = collect($set['categories'])
            ->sortBy('sort')
            ->pluck('name')
            ->unique()
            ->values()
            ->all();

        $categoryIndex = array_fill_keys($categories, true);

        $distinctPoints = [];
        foreach ($set['questions'] as $row) {
            $points = max(0, (int) ($row['points'] ?? 0));
            if ($points > 0) {
                $distinctPoints[$points] = true;
            }
        }
        ksort($distinctPoints);
        $distinctPoints = array_keys($distinctPoints);

        // The new board caps at MAX_ROWS. Legacy points are clean multiples of
        // 100 (levels 1..8); when a subject exceeds 6 levels we compress its
        // distinct point values into dense levels so nothing is clipped.
        $maxLevel = $distinctPoints === [] ? 0 : (int) (max($distinctPoints) / self::POINT_STEP);
        $pointMap = [];

        if ($maxLevel > self::MAX_ROWS) {
            foreach ($distinctPoints as $rank => $points) {
                $pointMap[$points] = min($rank + 1, self::MAX_ROWS) * self::POINT_STEP;
            }
            $report['boards']['points_remapped_sets']++;
            $maxMappedLevel = self::MAX_ROWS;
        } else {
            foreach ($distinctPoints as $points) {
                $pointMap[$points] = $points;
            }
            $maxMappedLevel = $maxLevel;
        }

        $items = [];

        foreach ($set['questions'] as $row) {
            $answer = $this->normalizeMultiline($row['answer_text'] ?? null);

            if ($answer === null) {
                $report['questions']['dropped']++;

                continue;
            }

            $points = $pointMap[max(0, (int) ($row['points'] ?? 0))] ?? self::POINT_STEP;

            $category = $this->collapseWhitespace($row['category'] ?? null);

            if ($category === null) {
                $category = $categories[0] ?? 'Umumiy';
                $report['questions']['category_fixed']++;
            }

            if (! isset($categoryIndex[$category])) {
                $categories[] = $category;
                $categoryIndex[$category] = true;
            }

            $isImage = strtolower(trim((string) ($row['content_type'] ?? 'text'))) === 'image';
            $payload = [
                'kind' => 'jeopardy',
                'category' => $category,
                'points' => $points,
                'content_type' => $isImage ? 'image' : 'text',
                'caption' => $this->collapseWhitespace($row['image_caption'] ?? null) ?? '',
                'answer' => $answer,
            ];

            $prompt = '';

            if ($isImage) {
                $path = $this->cleanText($row['content'] ?? null);
                if ($path !== null) {
                    $payload['pending_media_path'] = $path;
                }
                $report['questions']['image']++;
            } else {
                $prompt = $this->normalizeMultiline($row['content'] ?? null) ?? '';
            }

            $items[] = [
                'type' => GameContentService::ITEM_JEOPARDY,
                'prompt' => $prompt,
                'answer_payload' => $payload,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
                'options' => [],
            ];
        }

        if ($categories === [] && $items !== []) {
            $categories = ['Umumiy'];
        }

        if (count($categories) > 5) {
            $report['boards']['over_5_categories_sets']++;
        }

        $boardRows = max(self::MIN_ROWS, min(self::MAX_ROWS, max($set['board_rows'], $maxMappedLevel)));

        $set['config_extra'] = [
            'board_rows' => $boardRows,
            'point_step' => self::POINT_STEP,
            'categories' => array_values($categories),
        ];
        $set['items'] = $items;

        return $set;
    }
}
