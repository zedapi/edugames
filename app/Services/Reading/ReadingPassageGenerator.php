<?php

namespace App\Services\Reading;

use App\Exceptions\MaterialGenerationException;
use App\Models\AiMaterialAttempt;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiGenerationGate;
use App\Services\Materials\OpenAiResponseService;
use App\Support\ContentLanguages;

class ReadingPassageGenerator
{
    public const MIN_WORDS = 30;

    public const MAX_WORDS = 300;

    public function __construct(private readonly OpenAiResponseService $openAi) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{title: string, body: string, language: string, grade_label: string|null, word_count: int}
     */
    public function generate(array $input): array
    {
        $topic = trim((string) ($input['topic'] ?? ''));

        if ($topic === '') {
            throw new MaterialGenerationException((string) __('speed_reading.errors.topic_required'));
        }

        $apiKey = AiGenerationGate::topicKey() ?? (AiGenerationGate::crosswordKeys()[0] ?? null);

        if ($apiKey === null) {
            throw new MaterialGenerationException((string) __('materials.errors.ai_not_configured'));
        }

        $language = $this->language($input['language'] ?? null);
        $gradeLabel = $this->gradeLabel($input['grade_label'] ?? null);
        $targetWords = $this->targetWords($input['word_count'] ?? null);

        $decoded = $this->openAi->structured($apiKey, [
            'model' => (string) config('edugames.openai.model', 'gpt-4o-mini'),
            'max_output_tokens' => min(4000, 400 + ($targetWords * 4)),
            'temperature' => 0.6,
            'input' => [
                ['role' => 'system', 'content' => 'You write short reading passages a child reads aloud while a teacher times the reading. Plain narrative or expository prose, no dialogue markup, no headings, no lists, no numbers written as digits where a word reads better. Return JSON only.'],
                ['role' => 'user', 'content' => json_encode([
                    'topic' => $topic,
                    'grade' => $gradeLabel,
                    'output_language' => ContentLanguages::englishName($language),
                    'target_word_count' => $targetWords,
                    'rules' => [
                        'Write the title and the passage in the output language, in that language\'s own alphabet. Keep the meaning even if the topic is named in another language.',
                        'Write between '.max(self::MIN_WORDS, $targetWords - 20).' and '.min(self::MAX_WORDS, $targetWords + 20).' words.',
                        'Use two or three short paragraphs separated by a blank line.',
                        'Use vocabulary and sentence length a child of the named grade reads comfortably.',
                        'Keep the content factual, kind and classroom-safe.',
                        'The title is at most six words and is not part of the passage body.',
                    ],
                ], JSON_UNESCAPED_UNICODE)],
            ],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => 'reading_passage',
                    'schema' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['title', 'body'],
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'body' => ['type' => 'string'],
                        ],
                    ],
                    'strict' => true,
                ],
            ],
        ], AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_READING));

        $title = trim((string) data_get($decoded, 'title', ''));
        $body = ReadingPassageText::normalize((string) data_get($decoded, 'body', ''));
        $wordCount = ReadingPassageText::wordCount($body);

        if ($title === '' || $wordCount < self::MIN_WORDS) {
            throw new MaterialGenerationException((string) __('materials.errors.ai_failed'));
        }

        return [
            'title' => mb_substr($title, 0, 120),
            'body' => $body,
            'language' => $language,
            'grade_label' => $gradeLabel,
            'word_count' => $wordCount,
        ];
    }

    private function language(mixed $value): string
    {
        $language = is_string($value) ? trim($value) : '';

        return array_key_exists($language, (array) config('content_languages', []))
            ? $language
            : (string) config('app.locale', 'uz');
    }

    private function gradeLabel(mixed $value): ?string
    {
        $label = is_string($value) ? trim($value) : '';

        return $label === '' ? null : mb_substr($label, 0, 32);
    }

    private function targetWords(mixed $value): int
    {
        $count = (int) $value;

        return $count > 0
            ? max(self::MIN_WORDS, min(self::MAX_WORDS, $count))
            : 120;
    }
}
