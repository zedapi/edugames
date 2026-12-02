<?php

namespace App\Support;

use App\Services\Games\GameContentService;
use RuntimeException;

final class LegacyTrueFalseSqlImporter extends LegacyGameSetSqlImporter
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
        'content_type',
        'content',
        'image_caption',
        'is_correct',
        'created_at',
        'updated_at',
    ];

    private const LANGUAGE = 'uz';

    protected function gameKey(): string
    {
        // True/false is now a first-class game whose items are of type
        // "true_false" (see GamePlayController::playTrueFalse).
        return GameContentService::GAME_TRUE_FALSE;
    }

    protected function publicIdPrefix(): string
    {
        return 'LTFS';
    }

    /**
     * @return array{report: array<string, mixed>, sets: list<array<string, mixed>>}
     */
    protected function analyse(): array
    {
        $this->reader->assertReadable('Legacy true-false SQL dump');
        $targetUsers = $this->targetUsers();

        $setsById = [];

        foreach ($this->reader->rows('true_false_subjects', self::SUBJECT_COLUMNS) as $row) {
            $id = $this->positiveInt($row['id'] ?? null, 'true-false subject ID');
            $setsById[$id] = [
                'legacy_id' => $id,
                'owner_id' => $this->positiveInt($row['user_id'] ?? null, 'true-false subject owner ID'),
                'title' => $this->requiredText($row['name'] ?? null, 'true-false subject name'),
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
            throw new RuntimeException('Legacy SQL dump does not contain true_false_subjects data.');
        }

        $report = [
            'sets' => ['total' => count($setsById), 'importable' => 0, 'imported' => 0, 'missing_owner' => 0, 'empty' => 0],
            'questions' => ['total' => 0, 'imported' => 0, 'dropped' => 0, 'image' => 0, 'true' => 0, 'false' => 0],
        ];

        $trueLabel = (string) trans('games.true_label', [], self::LANGUAGE);
        $falseLabel = (string) trans('games.false_label', [], self::LANGUAGE);

        foreach ($this->reader->rows('true_false_questions', self::QUESTION_COLUMNS) as $row) {
            $report['questions']['total']++;
            $subjectId = $this->positiveInt($row['subject_id'] ?? null, 'true-false question subject ID');

            if (! isset($setsById[$subjectId])) {
                $report['questions']['dropped']++;

                continue;
            }

            $item = $this->buildQuestion($row, $trueLabel, $falseLabel, $report);

            if ($item === null) {
                $report['questions']['dropped']++;

                continue;
            }

            $setsById[$subjectId]['items'][] = $item;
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
            $report['questions']['imported'] += count($set['items']);
            $sets[] = $set;
        }

        return ['report' => $report, 'sets' => $sets];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>|null
     */
    private function buildQuestion(array $row, string $trueLabel, string $falseLabel, array &$report): ?array
    {
        $isImage = strtolower(trim((string) ($row['content_type'] ?? 'text'))) === 'image';
        $correct = (bool) filter_var($row['is_correct'] ?? 0, FILTER_VALIDATE_INT);

        $payload = [
            'kind' => 'boolean',
            'correct' => $correct,
        ];

        if ($isImage) {
            $path = $this->cleanText($row['content'] ?? null);
            $prompt = $this->collapseWhitespace($row['image_caption'] ?? null) ?? '[Rasm savoli]';

            if ($path !== null) {
                $payload['content_type'] = 'image';
                $payload['pending_media_path'] = $path;
            }

            $report['questions']['image']++;
        } else {
            $prompt = $this->normalizeMultiline($row['content'] ?? null);

            if ($prompt === null) {
                return null;
            }
        }

        $report['questions'][$correct ? 'true' : 'false']++;

        return [
            'type' => GameContentService::ITEM_TRUE_FALSE,
            'prompt' => $prompt,
            'answer_payload' => $payload,
            'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
            'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            'options' => [
                ['text' => $trueLabel, 'is_correct' => $correct],
                ['text' => $falseLabel, 'is_correct' => ! $correct],
            ],
        ];
    }
}
