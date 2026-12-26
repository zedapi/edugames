<?php

use App\Services\Materials\OpenAiResponseService;
use App\Services\Materials\TopicGeneratorService;

uses(Tests\TestCase::class);

function fakeTopicAi(bool $labelled = false, ?array $fixed = null): OpenAiResponseService
{
    return new class($labelled, $fixed) extends OpenAiResponseService
    {
        public array $payloads = [];

        public function __construct(private readonly bool $labelled, private readonly ?array $fixed) {}

        public function structured(string $apiKey, array $payload, int $timeoutSeconds = 45): array
        {
            $this->payloads[] = $payload;
            $tasks = [];

            foreach (data_get($payload, 'text.format.schema.properties.tasks.properties') as $key => $bucket) {
                for ($i = 0; $i < $bucket['minItems']; $i++) {
                    $l = $this->labelled ? ['A) ', 'B) ', 'C) ', 'D) '] : ['', '', '', ''];
                    $tasks[$key][] = $this->fixed ?? [
                        'prompt' => "Savol {$key} {$i}",
                        'solution' => 'Yechim',
                        'options' => ["{$l[0]}To'g'ri {$i}", "{$l[1]}Xato bir {$i}", "{$l[2]}Xato ikki {$i}", "{$l[3]}Xato uch {$i}"],
                        'answer' => "{$l[0]}To'g'ri {$i}",
                    ];
                }
            }

            return ['tasks' => $tasks];
        }
    };
}

function topicWithAi(OpenAiResponseService $ai, int $count = 3): array
{
    config(['edugames.openai.topic_key' => 'topic-key']);
    app()->instance(OpenAiResponseService::class, $ai);

    return app(TopicGeneratorService::class)->generate([
        'topic_name' => "Kasrlarni qo'shish",
        'language' => 'uz',
        'difficulty' => 'mixed',
        'task_type_counts' => ['single_choice' => $count, 'short_answer' => 0, 'fill_blank' => 0],
    ]);
}

it('asks for the worked solution and the options before the answer, so the model computes before it commits', function (): void {
    $ai = fakeTopicAi();

    topicWithAi($ai, 3);

    $item = data_get($ai->payloads[0], 'text.format.schema.properties.tasks.properties');
    $properties = array_keys(reset($item)['items']['properties']);

    expect($properties)->toBe(['prompt', 'solution', 'options', 'answer']);
    expect(data_get($ai->payloads[0], 'max_output_tokens'))->toBe(1140);
});

it('does not leave the correct option where the model wrote it, so the answer is not always A', function (): void {
    $positions = [];

    foreach (range(1, 3) as $round) {
        foreach (topicWithAi(fakeTopicAi(), 10)['tasks'] as $task) {
            expect($task['options'])->toContain($task['answer'])->toHaveCount(4);
            $positions[] = array_search($task['answer'], $task['options'], true);
        }
    }

    expect(array_unique($positions))->not->toBe([0]);
});

it('drops the worked solution for a long request so it stays inside the request timeout', function (int $count, bool $withSolution): void {
    $ai = fakeTopicAi();

    topicWithAi($ai, $count);

    $item = data_get($ai->payloads[0], 'text.format.schema.properties.tasks.properties');

    expect(array_key_exists('solution', reset($item)['items']['properties']))->toBe($withSolution);
    expect(data_get($ai->payloads[0], 'max_output_tokens'))->toBe($withSolution ? 6000 : 4940);
})->with([[30, true], [31, false]]);

it('strips the letter labels the model writes into options, so a shuffled option never shows the wrong letter', function (): void {
    foreach (topicWithAi(fakeTopicAi(true), 6)['tasks'] as $task) {
        expect($task['options'])->each->not->toMatch('/^[A-D]\) /')
            ->and($task['options'])->toContain($task['answer']);
    }
});

it('leaves an option that only looks like a letter label alone when the others carry none', function (): void {
    $fixed = ['prompt' => "O'tkan kunlar muallifi kim?", 'solution' => 'Abdulla Qodiriy', 'options' => ['A. Qodiriy', "Cho'lpon", 'Oybek', 'Navoiy'], 'answer' => 'A. Qodiriy'];

    foreach (topicWithAi(fakeTopicAi(false, $fixed), 3)['tasks'] as $task) {
        expect($task['answer'])->toBe('A. Qodiriy')
            ->and($task['options'])->toContain('A. Qodiriy')->toHaveCount(4);
    }
});

it('keeps a zero option', function (): void {
    $fixed = ['prompt' => '5 - 0 = ?', 'solution' => '5', 'options' => ['5', '0', '7', '8'], 'answer' => '5'];

    foreach (topicWithAi(fakeTopicAi(false, $fixed), 3)['tasks'] as $task) {
        expect($task['options'])->toContain('0')->toHaveCount(4);
    }
});
