<?php

use App\Services\Materials\AiMaterialAttemptState;
use App\Services\Materials\CrosswordGeneratorService;
use App\Services\Materials\OpenAiResponseService;

uses(Tests\TestCase::class);

it('places down words from top to bottom and numbers start cells', function (): void {
    /** @var CrosswordGeneratorService $service */
    $service = app(CrosswordGeneratorService::class);

    $crossword = $service->generate('Transport', 5, [
        ['word' => 'TRAIN', 'clue' => 'Rail transport'],
        ['word' => 'TIRE', 'clue' => 'Wheel part'],
        ['word' => 'ENGINE', 'clue' => 'Power unit'],
        ['word' => 'ROAD', 'clue' => 'Cars use it'],
        ['word' => 'DRIVER', 'clue' => 'Vehicle operator'],
    ]);

    foreach ($crossword['grid']['words'] as $word) {
        if ($word['direction'] !== 'down') {
            continue;
        }

        $letters = preg_split('//u', $word['word'], -1, PREG_SPLIT_NO_EMPTY);
        foreach ($letters as $index => $letter) {
            expect($crossword['grid']['cells'][$word['y'] + $index][$word['x']])->toBe($letter);
        }
    }

    foreach ($crossword['grid']['words'] as $word) {
        expect($word['number'])->not->toBeNull();
        $sameStart = collect($crossword['grid']['words'])->filter(fn ($candidate) => $candidate['x'] === $word['x'] && $candidate['y'] === $word['y']);
        $sameStart->each(fn ($candidate) => expect($candidate['number'])->toBe($word['number']));
    }

    if (count($crossword['grid']['words']) > 1) {
        foreach ($crossword['grid']['words'] as $word) {
            $letters = preg_split('//u', $word['word'], -1, PREG_SPLIT_NO_EMPTY);
            $cells = collect($letters)->map(fn ($letter, $index) => [
                'x' => $word['direction'] === 'down' ? $word['x'] : $word['x'] + $index,
                'y' => $word['direction'] === 'down' ? $word['y'] + $index : $word['y'],
                'letter' => $letter,
            ]);

            $intersects = collect($crossword['grid']['words'])
                ->reject(fn ($candidate) => $candidate === $word)
                ->contains(function ($candidate) use ($cells): bool {
                    $candidateLetters = preg_split('//u', $candidate['word'], -1, PREG_SPLIT_NO_EMPTY);

                    foreach ($candidateLetters as $index => $letter) {
                        $x = $candidate['direction'] === 'down' ? $candidate['x'] : $candidate['x'] + $index;
                        $y = $candidate['direction'] === 'down' ? $candidate['y'] + $index : $candidate['y'];

                        if ($cells->contains(fn ($cell) => $cell['x'] === $x && $cell['y'] === $y && $cell['letter'] === $letter)) {
                            return true;
                        }
                    }

                    return false;
                });

            expect($intersects)->toBeTrue();
        }
    }
});

it('keeps uzbek apostrophe letters in one crossword cell', function (): void {
    /** @var CrosswordGeneratorService $service */
    $service = app(CrosswordGeneratorService::class);

    $crossword = $service->generate("O'zbekiston shaharlari", 5, [
        ['word' => "FARG'ONA", 'clue' => "Farg'ona vodiysining markazi"],
        ['word' => "QO'QON", 'clue' => 'Tarixiy shahar'],
        ['word' => 'TOSHKENT', 'clue' => "O'zbekiston poytaxti"],
        ['word' => 'SAMARQAND', 'clue' => 'Tarixiy obidalar shahri'],
        ['word' => 'BUXORO', 'clue' => 'Eski savdo markazi'],
    ]);

    $word = collect($crossword['grid']['words'])->firstWhere('word', "FARG'ONA");
    expect($word)->not->toBeNull()
        ->and($word['length'])->toBe(7);

    $tokens = ['F', 'A', 'R', "G'", 'O', 'N', 'A'];
    foreach ($tokens as $index => $token) {
        $x = $word['direction'] === 'down' ? $word['x'] : $word['x'] + $index;
        $y = $word['direction'] === 'down' ? $word['y'] + $index : $word['y'];

        expect($crossword['grid']['cells'][$y][$x])->toBe($token);
    }
});

it('keeps uzbek ch and sh digraphs in one crossword cell', function (): void {
    /** @var CrosswordGeneratorService $service */
    $service = app(CrosswordGeneratorService::class);

    $crossword = $service->generate('Uzbek letters', 5, [
        ['word' => 'SHAHAR', 'clue' => 'Aholi yashaydigan joy'],
        ['word' => 'CHIROQ', 'clue' => 'Yorug‘lik manbai'],
        ['word' => 'QISH', 'clue' => 'Yil fasli'],
        ['word' => 'OSH', 'clue' => 'Milliy taom'],
        ['word' => 'SHAXMAT', 'clue' => 'Mantiqiy o‘yin'],
    ]);

    $word = collect($crossword['grid']['words'])->firstWhere('word', 'SHAHAR');
    expect($word)->not->toBeNull()
        ->and($word['length'])->toBe(5);

    $tokens = ['SH', 'A', 'H', 'A', 'R'];
    foreach ($tokens as $index => $token) {
        $x = $word['direction'] === 'down' ? $word['x'] : $word['x'] + $index;
        $y = $word['direction'] === 'down' ? $word['y'] + $index : $word['y'];

        expect($crossword['grid']['cells'][$y][$x])->toBe($token);
    }
});

it('falls back to the topic ai key when the crossword ai key is invalid', function (): void {
    $fakeOpenAi = new class(new AiMaterialAttemptState) extends OpenAiResponseService
    {
        public array $keys = [];

        public function structured(string $apiKey, array $payload, int $timeoutSeconds = 45): array
        {
            $this->keys[] = $apiKey;

            if ($apiKey === 'invalid-crossword-key') {
                throw new RuntimeException(__('materials.errors.ai_not_configured'), 401);
            }

            return [
                'data' => [
                    'topic' => 'Matematika',
                    'words' => [
                        ['word' => 'SON', 'clue' => 'Hisoblash birligi'],
                        ['word' => 'AMAL', 'clue' => 'Hisoblash harakati'],
                        ['word' => 'MISOL', 'clue' => 'Yechim talab qiladigan savol'],
                        ['word' => 'RAQAM', 'clue' => 'Yozuv belgisi'],
                        ['word' => 'SHAKL', 'clue' => "Geometrik ko'rinish"],
                    ],
                ],
            ];
        }
    };

    config([
        'edugames.openai.crossword_key' => 'invalid-crossword-key',
        'edugames.openai.topic_key' => 'working-topic-key',
    ]);

    app()->instance(OpenAiResponseService::class, $fakeOpenAi);

    $crossword = app(CrosswordGeneratorService::class)->generate('Matematika', 5);

    expect($crossword['metadata']['placedWordCount'])->toBeGreaterThan(0)
        ->and($fakeOpenAi->keys)->toBe(['invalid-crossword-key', 'working-topic-key']);
});
