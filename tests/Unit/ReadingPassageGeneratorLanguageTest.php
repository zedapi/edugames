<?php

use App\Services\Materials\OpenAiResponseService;
use App\Services\Reading\ReadingPassageGenerator;

uses(Tests\TestCase::class);

function fakeReadingAi(string $body): OpenAiResponseService
{
    return new class($body) extends OpenAiResponseService
    {
        public array $payloads = [];

        public function __construct(private readonly string $body) {}

        public function structured(string $apiKey, array $payload, int $timeoutSeconds = 45): array
        {
            $this->payloads[] = $payload;

            return ['title' => 'Priroda', 'body' => $this->body];
        }
    };
}

function generatedReadingPassage(OpenAiResponseService $ai, array $input): array
{
    config(['edugames.openai.topic_key' => 'topic-key']);
    app()->instance(OpenAiResponseService::class, $ai);

    return app(ReadingPassageGenerator::class)->generate($input);
}

function readingPrompt(OpenAiResponseService $ai): array
{
    return (array) json_decode((string) data_get($ai->payloads[0], 'input.1.content'), true);
}

it('names the language the passage must be written in, not only its code', function (): void {
    $ai = fakeReadingAi(str_repeat('слово ', 40));

    $generated = generatedReadingPassage($ai, ['topic' => 'English lesson', 'language' => 'ru', 'word_count' => 40]);
    $prompt = readingPrompt($ai);

    expect($generated['language'])->toBe('ru')
        ->and($prompt['output_language'])->toBe('Russian')
        ->and(implode(' ', (array) $prompt['rules']))
        ->toContain('Write the title and the passage in the output language');
});

it('tells the model a topic named in another language does not change the output language', function (): void {
    $ai = fakeReadingAi(str_repeat('soz ', 40));

    generatedReadingPassage($ai, ['topic' => 'English', 'language' => 'uz', 'word_count' => 40]);
    $prompt = readingPrompt($ai);

    expect($prompt['output_language'])->toBe('Uzbek')
        ->and(implode(' ', (array) $prompt['rules']))
        ->toContain('Keep the meaning even if the topic is named in another language');
});
