<?php

namespace App\Services\Materials;

use App\Exceptions\MaterialGenerationException;
use App\Models\AiMaterialAttempt;
use App\Support\Localization;
use App\Support\TopicLanguages;
use Illuminate\Support\Facades\Log;

class TopicGeneratorService
{
    private const MAX_TASK_COUNT = 100;

    private const MAX_WORKED_TASKS = 30;

    private const TASK_TYPE_MAX = [
        'single_choice' => 50,
        'short_answer' => 25,
        'fill_blank' => 25,
    ];

    private const ALLOWED_TASK_TYPES = ['single_choice', 'short_answer', 'fill_blank'];

    private const DIFFICULTY_LEVELS = ['easy', 'medium', 'hard'];

    public function __construct(private readonly OpenAiResponseService $openAi) {}

    public function generate(array $config): array
    {
        $topic = trim((string) ($config['topic_name'] ?? ''));
        if ($topic === '') {
            throw new MaterialGenerationException(__('materials.errors.topic_required'));
        }

        $language = $this->normalizeLanguage((string) ($config['language'] ?? ''));
        $taskTypeCounts = $this->normalizeTaskTypeCounts($config);
        $taskCount = array_sum($taskTypeCounts);

        if ($taskCount < 1) {
            $taskCount = max(1, min(self::MAX_TASK_COUNT, (int) ($config['task_count'] ?? 8)));
            $taskTypeCounts = ['single_choice' => $taskCount, 'short_answer' => 0, 'fill_blank' => 0];
        }

        $taskTypes = array_keys(array_filter($taskTypeCounts, fn (int $count): bool => $count > 0));
        $difficulty = $this->normalizeDifficulty((string) ($config['difficulty'] ?? 'mixed'));
        $difficultyPlan = $this->difficultyPlan($difficulty, $taskCount);
        $normalizedConfig = $this->normalizedConfig($config, $difficulty, $taskCount, $taskTypes, $taskTypeCounts);

        $apiKey = AiGenerationGate::topicKey();
        $data = $apiKey !== null
            ? $this->fromAi($apiKey, $normalizedConfig, $topic, $taskCount, $taskTypeCounts, $difficultyPlan, $language)
            : $this->fallback($normalizedConfig, $topic, $taskCount, $taskTypes, $language);

        $data['metadata'] = [
            'topic' => $topic,
            'subject' => $normalizedConfig['subject_name'] ?? null,
            'grade' => $normalizedConfig['grade_label'] ?? null,
            'language' => $language,
            'taskCount' => count($data['tasks'] ?? []),
            'generatedAt' => now()->toIso8601String(),
        ];

        return $data;
    }

    private function fromAi(
        string $apiKey,
        array $config,
        string $topic,
        int $taskCount,
        array $taskTypeCounts,
        array $difficultyPlan,
        string $language,
    ): array {
        $buckets = $this->taskBuckets($taskTypeCounts, $difficultyPlan['distribution']);
        $withSolution = $taskCount <= self::MAX_WORKED_TASKS;
        $bucketProperties = [];

        foreach ($buckets as $bucket) {
            $optionCount = $bucket['type'] === 'single_choice' ? 4 : 0;
            $bucketProperties[$bucket['key']] = [
                'type' => 'array',
                'minItems' => $bucket['count'],
                'maxItems' => $bucket['count'],
                'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => $withSolution ? ['prompt', 'solution', 'options', 'answer'] : ['prompt', 'options', 'answer'],
                    'properties' => array_filter([
                        'prompt' => ['type' => 'string'],
                        'solution' => $withSolution ? ['type' => 'string'] : null,
                        'options' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => $optionCount, 'maxItems' => $optionCount],
                        'answer' => ['type' => 'string'],
                    ]),
                ],
            ];
        }

        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['tasks'],
            'properties' => [
                'tasks' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => array_keys($bucketProperties),
                    'properties' => $bucketProperties,
                ],
            ],
        ];

        $decoded = $this->openAi->structured($apiKey, [
            'model' => (string) config('edugames.openai.model', 'gpt-4o-mini'),
            'max_output_tokens' => min(16000, 600 + ($taskCount * ($withSolution ? 180 : 140))),
            'temperature' => 0.35,
            'input' => [
                ['role' => 'system', 'content' => 'You are an expert teacher writing classroom-ready assessment tasks. Fill every task bucket with exactly its count: a bucket key names the task type and difficulty of every task in it. Difficulty sets how much thinking each task demands, not just a label: never emit trivial recall when a harder level is requested. Return JSON only.'],
                ['role' => 'user', 'content' => json_encode([
                    'topic' => $topic,
                    'grade' => $config['grade_label'] ?? null,
                    'subject' => $config['subject_name'] ?? null,
                    'output_language' => $this->languageLabel($language),
                    'task_type_counts' => $taskTypeCounts,
                    'difficulty_policy' => $difficultyPlan,
                    'task_buckets' => array_column($buckets, 'count', 'key'),
                    'task_rules' => [
                        'single_choice' => 'Exactly 4 unique options, 1 correct answer copied exactly from the options, plausible distractors.',
                        'short_answer' => 'Short phrase or sentence. options must be [].',
                        'fill_blank' => 'Prompt must contain a visible blank like ____ . options must be [].',
                    ],
                    'language_rule' => 'Write every prompt, option, and answer in the selected output language. Keep the meaning even if the topic label is in another language.',
                    'solution_rule' => $withSolution
                        ? 'Before the options and answer, work the task out in solution (at most two short lines, in the output language) and check every calculation; the answer must equal the solution\'s result.'
                        : 'Check every calculation before writing the options and answer.',
                    'safety_rule' => 'Keep tasks grade-appropriate, factual, and classroom-safe: use only numbers and concepts the grade has learned (no negative results before they are taught). Higher difficulty means deeper thinking, not confusing or ambiguous wording.',
                ], JSON_UNESCAPED_UNICODE)],
            ],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => 'topic_tasks',
                    'schema' => $schema,
                    'strict' => true,
                ],
            ],
        ], min(AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_TOPIC), 40 + $taskCount));

        $tasks = [];

        foreach ($buckets as $bucket) {
            foreach ((array) data_get($decoded, 'tasks.'.$bucket['key'], []) as $task) {
                if (is_array($task)) {
                    $tasks[] = array_merge($task, ['type' => $bucket['type'], 'difficulty' => $bucket['difficulty']]);
                }
            }
        }

        $this->assertGeneratedTasks($tasks, $taskCount, $taskTypeCounts, $difficultyPlan['distribution']);

        return [
            'config' => $config,
            'tasks' => $this->normalizeTasks($tasks),
        ];
    }

    /**
     * @param  array<string, int>  $taskTypeCounts
     * @param  array<string, int>  $distribution
     * @return list<array{key: string, type: string, difficulty: string, count: int}>
     */
    private function taskBuckets(array $taskTypeCounts, array $distribution): array
    {
        $levels = [];
        $remaining = $distribution;

        while (array_sum($remaining) > 0) {
            foreach (self::DIFFICULTY_LEVELS as $level) {
                if (($remaining[$level] ?? 0) > 0) {
                    $levels[] = $level;
                    $remaining[$level]--;
                }
            }
        }

        $counts = [];
        $position = 0;

        foreach (self::ALLOWED_TASK_TYPES as $type) {
            for ($i = 0; $i < ($taskTypeCounts[$type] ?? 0); $i++) {
                $level = $levels[$position++] ?? self::DIFFICULTY_LEVELS[0];
                $counts[$type][$level] = ($counts[$type][$level] ?? 0) + 1;
            }
        }

        $buckets = [];

        foreach (self::ALLOWED_TASK_TYPES as $type) {
            foreach (self::DIFFICULTY_LEVELS as $level) {
                $count = $counts[$type][$level] ?? 0;

                if ($count > 0) {
                    $buckets[] = ['key' => $type.'__'.$level, 'type' => $type, 'difficulty' => $level, 'count' => $count];
                }
            }
        }

        return $buckets;
    }

    private function fallback(array $config, string $topic, int $taskCount, array $taskTypes, string $language): array
    {
        $tasks = [];
        for ($i = 1; $i <= $taskCount; $i++) {
            $type = $taskTypes[($i - 1) % count($taskTypes)];
            $tasks[] = [
                'type' => $type,
                'prompt' => match ($type) {
                    'fill_blank' => trans('materials.topic_fallback_fill', ['topic' => $topic], $language),
                    'short_answer' => trans('materials.topic_fallback_short', ['topic' => $topic], $language),
                    default => trans('materials.topic_fallback_choice', ['topic' => $topic], $language),
                },
                'answer' => trans('materials.topic_fallback_answer', ['topic' => $topic], $language),
                'options' => $type === 'single_choice'
                    ? [
                        $topic,
                        trans('materials.option_not_related', [], $language),
                        trans('materials.option_partly_related', [], $language),
                        trans('materials.option_needs_review', [], $language),
                    ]
                    : [],
            ];
        }

        return [
            'config' => $config,
            'tasks' => $tasks,
        ];
    }

    private function normalizeTasks(array $tasks): array
    {
        return collect($tasks)
            ->map(function (array $task, int $index): array {
                $type = in_array($task['type'] ?? '', self::ALLOWED_TASK_TYPES, true) ? $task['type'] : 'short_answer';
                $answer = trim((string) ($task['answer'] ?? ''));
                $options = array_values(array_filter(array_map(fn ($item): string => trim((string) $item), (array) ($task['options'] ?? [])), fn (string $item): bool => $item !== ''));

                if ($type === 'single_choice' && $options !== [] && count(array_filter($options, fn (string $item): bool => $this->hasOptionLabel($item))) === count($options)) {
                    $options = array_map(fn (string $item): string => $this->withoutOptionLabel($item), $options);
                    $answer = $this->withoutOptionLabel($answer);
                }

                if ($type === 'single_choice' && $answer !== '') {
                    $normalizedOptions = array_map(fn (string $item): string => mb_strtolower($item), $options);
                    $answerIndex = array_search(mb_strtolower($answer), $normalizedOptions, true);

                    if ($answerIndex === false) {
                        array_unshift($options, $answer);
                        $options = array_values(array_unique($options));
                        $options = array_slice($options, 0, 4);
                    }

                    shuffle($options);
                }

                return [
                    'number' => $index + 1,
                    'type' => $type,
                    'prompt' => trim((string) ($task['prompt'] ?? '')),
                    'answer' => $answer,
                    'options' => $options,
                ];
            })
            ->filter(fn (array $task): bool => $task['prompt'] !== '' && $task['answer'] !== '')
            ->values()
            ->all();
    }

    private function hasOptionLabel(string $text): bool
    {
        return preg_match('/^[A-Da-d][\).:]\s+\S/u', $text) === 1;
    }

    private function withoutOptionLabel(string $text): string
    {
        return $this->hasOptionLabel($text) ? trim((string) preg_replace('/^[A-Da-d][\).:]\s+/u', '', $text)) : $text;
    }

    private function normalizeTaskTypeCounts(array $config): array
    {
        $counts = array_fill_keys(self::ALLOWED_TASK_TYPES, 0);
        $rawCounts = $config['task_type_counts'] ?? null;

        if (is_array($rawCounts)) {
            foreach (self::ALLOWED_TASK_TYPES as $type) {
                $counts[$type] = max(0, min(self::TASK_TYPE_MAX[$type], (int) ($rawCounts[$type] ?? 0)));
            }

            return $counts;
        }

        $taskTypes = array_values(array_filter(
            (array) ($config['task_types'] ?? ['single_choice']),
            fn ($type): bool => in_array($type, self::ALLOWED_TASK_TYPES, true),
        ));

        if ($taskTypes === []) {
            return $counts;
        }

        $taskCount = max(1, min(self::MAX_TASK_COUNT, (int) ($config['task_count'] ?? count($taskTypes))));

        for ($index = 0; $index < $taskCount; $index++) {
            $type = $taskTypes[$index % count($taskTypes)];
            $counts[$type]++;
        }

        return $counts;
    }

    private function normalizeDifficulty(string $difficulty): string
    {
        return in_array($difficulty, ['easy', 'medium', 'hard', 'mixed'], true)
            ? $difficulty
            : 'mixed';
    }

    private function difficultyPlan(string $difficulty, int $taskCount): array
    {
        $definitions = [
            'easy' => 'Single-step recall or recognition with familiar vocabulary.',
            'medium' => 'Application or explanation needing 1-2 reasoning steps, with plausible distractors.',
            'hard' => 'Multi-step reasoning for this grade level: comparison, classification, inference, cause-effect, or applying a rule to a new example. Never single-fact recall or "which of these is X" recognition.',
        ];
        $directives = [
            'easy' => 'Keep every task easy: a typical student answers it quickly in one step.',
            'medium' => 'Make every task moderate: each needs 1-2 reasoning steps, not plain recall.',
            'hard' => 'Make every task genuinely hard for this grade: each must require real reasoning as defined below. Reject trivial recall and simple recognition items.',
            'mixed' => 'Follow the distribution exactly. The hard share must demand genuine multi-step reasoning, not easy recall relabelled as hard.',
        ];
        $distribution = array_fill_keys(self::DIFFICULTY_LEVELS, 0);

        if ($difficulty === 'mixed') {
            foreach (self::DIFFICULTY_LEVELS as $level) {
                $distribution[$level] = intdiv($taskCount, count(self::DIFFICULTY_LEVELS));
            }

            $remainder = $taskCount % count(self::DIFFICULTY_LEVELS);
            foreach (['medium', 'easy', 'hard'] as $level) {
                if ($remainder < 1) {
                    break;
                }

                $distribution[$level]++;
                $remainder--;
            }
        } else {
            $distribution[$difficulty] = $taskCount;
        }

        // Ship only the definitions for levels actually in play, to keep the prompt lean.
        $usedDefinitions = array_intersect_key(
            $definitions,
            array_filter($distribution, static fn (int $count): bool => $count > 0),
        );

        return [
            'mode' => $difficulty,
            'directive' => $directives[$difficulty] ?? $directives['mixed'],
            'distribution' => $distribution,
            'definitions' => $usedDefinitions,
        ];
    }

    private function normalizedConfig(
        array $config,
        string $difficulty,
        int $taskCount,
        array $taskTypes,
        array $taskTypeCounts,
    ): array {
        $config['difficulty'] = $difficulty;
        $config['task_count'] = $taskCount;
        $config['task_types'] = $taskTypes;
        $config['task_type_counts'] = $taskTypeCounts;

        return $config;
    }

    private function assertGeneratedTasks(array $tasks, int $taskCount, array $expectedTypeCounts, array $expectedDifficultyCounts): void
    {
        if (count($tasks) !== $taskCount) {
            $this->rejectGeneratedTasks('task_count', $taskCount, count($tasks));
        }

        $actualTypeCounts = array_fill_keys(self::ALLOWED_TASK_TYPES, 0);
        $actualDifficultyCounts = array_fill_keys(self::DIFFICULTY_LEVELS, 0);

        foreach ($tasks as $task) {
            $type = (string) ($task['type'] ?? '');
            $difficulty = (string) ($task['difficulty'] ?? '');
            $prompt = trim((string) ($task['prompt'] ?? ''));
            $answer = trim((string) ($task['answer'] ?? ''));

            if (! isset($actualTypeCounts[$type]) || ! isset($actualDifficultyCounts[$difficulty]) || $prompt === '' || $answer === '') {
                $this->rejectGeneratedTasks('incomplete_task', $taskCount, count($tasks));
            }

            $actualTypeCounts[$type]++;
            $actualDifficultyCounts[$difficulty]++;
        }

        if ($actualTypeCounts !== $expectedTypeCounts || $actualDifficultyCounts !== $expectedDifficultyCounts) {
            $this->rejectGeneratedTasks('distribution', $expectedTypeCounts + $expectedDifficultyCounts, $actualTypeCounts + $actualDifficultyCounts);
        }
    }

    private function rejectGeneratedTasks(string $reason, mixed $expected, mixed $actual): never
    {
        Log::warning('materials.topic.ai_output_rejected', [
            'reason' => $reason,
            'expected' => $expected,
            'actual' => $actual,
        ]);

        throw new MaterialGenerationException(__('materials.errors.ai_failed'));
    }

    private function normalizeLanguage(string $language): string
    {
        $code = Localization::normalize($language);

        return $code !== null && TopicLanguages::isSupported($code)
            ? $code
            : app()->getLocale();
    }

    private function languageLabel(string $language): string
    {
        return TopicLanguages::englishName($language);
    }
}
