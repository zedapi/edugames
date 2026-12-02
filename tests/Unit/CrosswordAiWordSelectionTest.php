<?php

use App\Exceptions\MaterialGenerationException;
use App\Services\Materials\CrosswordGeneratorService;
use App\Services\Materials\OpenAiResponseService;

uses(Tests\TestCase::class);

function fakeCrosswordAi(array $words): OpenAiResponseService
{
    return new class($words) extends OpenAiResponseService
    {
        public array $payloads = [];

        public function __construct(private readonly array $words) {}

        public function structured(string $apiKey, array $payload, int $timeoutSeconds = 45): array
        {
            $this->payloads[] = $payload;

            return ['words' => $this->words];
        }
    };
}

function crosswordWithAi(OpenAiResponseService $ai, string $topic, int $count, array $custom = []): array
{
    config(['edugames.openai.crossword_key' => 'crossword-key', 'edugames.openai.topic_key' => '']);
    app()->instance(OpenAiResponseService::class, $ai);

    return app(CrosswordGeneratorService::class)->generate($topic, $count, $custom);
}

function placedWords(array $crossword): array
{
    return collect(array_merge($crossword['grid']['words'], $crossword['grid']['unplacedWords']))->pluck('word')->all();
}

it('asks the model for spare words so one unusable answer cannot sink the request', function (): void {
    $ai = fakeCrosswordAi([
        ['word' => 'SON', 'clue' => 'Hisoblash birligi'],
        ['word' => 'AMAL', 'clue' => 'Hisoblash harakati'],
        ['word' => 'MISOL', 'clue' => 'Yechim talab qiladigan savol'],
        ['word' => 'RAQAM', 'clue' => 'Yozuv belgisi'],
        ['word' => 'SHAKL', 'clue' => "Geometrik ko'rinish"],
    ]);

    crosswordWithAi($ai, 'Matematika', 5);

    $schema = data_get($ai->payloads[0], 'text.format.schema.properties.words');

    expect($schema['minItems'])->toBe(5)
        ->and($schema['maxItems'])->toBeGreaterThan(5)
        ->and(data_get($ai->payloads[0], 'max_output_tokens'))->toBe(300 + ($schema['maxItems'] * 180))
        ->and(data_get($ai->payloads[0], 'input.1.content'))->toContain((string) $schema['maxItems']);
});

it('builds the requested count from the usable answers when some are duplicates, blank or too long', function (): void {
    $ai = fakeCrosswordAi([
        ['word' => 'SON', 'clue' => 'Hisoblash birligi'],
        ['word' => 'son', 'clue' => 'Takror'],
        ['word' => 'AMAL', 'clue' => 'Hisoblash harakati'],
        ['word' => 'MISOL', 'clue' => ''],
        ['word' => str_repeat('A', 30), 'clue' => 'Juda uzun'],
        ['word' => 'RAQAM', 'clue' => 'Yozuv belgisi'],
        ['word' => 'SHAKL', 'clue' => "Geometrik ko'rinish"],
        ['word' => 'KASR', 'clue' => "Butunning bo'lagi"],
        ['word' => 'TENGLAMA', 'clue' => 'Noma\'lumli ifoda'],
    ]);

    $crossword = crosswordWithAi($ai, 'Matematika', 5);

    expect($crossword['metadata']['wordCount'])->toBe(5)
        ->and(placedWords($crossword))->not->toContain('MISOL');
});

it('returns a smaller crossword instead of failing when the model leaves it short', function (): void {
    $ai = fakeCrosswordAi([
        ['word' => 'SON', 'clue' => 'Hisoblash birligi'],
        ['word' => 'AMAL', 'clue' => 'Hisoblash harakati'],
        ['word' => 'RAQAM', 'clue' => 'Yozuv belgisi'],
        ['word' => 'SHAKL', 'clue' => "Geometrik ko'rinish"],
        ['word' => 'KASR', 'clue' => "Butunning bo'lagi"],
        ['word' => 'TENGLAMA', 'clue' => "Noma'lumli ifoda"],
        ['word' => 'SON', 'clue' => 'Takror'],
        ['word' => 'X', 'clue' => 'Juda qisqa'],
    ]);

    $crossword = crosswordWithAi($ai, 'Matematika', 8);

    expect($crossword['metadata']['wordCount'])->toBe(6);
});

it('refuses a crossword below the five-word minimum instead of returning and charging for it', function (int $usable): void {
    $words = array_slice([
        ['word' => 'SON', 'clue' => 'Hisoblash birligi'],
        ['word' => 'AMAL', 'clue' => 'Hisoblash harakati'],
        ['word' => 'RAQAM', 'clue' => 'Yozuv belgisi'],
        ['word' => 'KASR', 'clue' => "Butunning bo'lagi"],
    ], 0, $usable);

    crosswordWithAi(fakeCrosswordAi([...$words, ['word' => 'SON', 'clue' => 'Takror'], ['word' => 'X', 'clue' => 'Juda qisqa']]), 'Matematika', 8);
})->with([3, 4])->throws(MaterialGenerationException::class);

it('accepts a short crossword that still reaches the five-word minimum', function (): void {
    $crossword = crosswordWithAi(fakeCrosswordAi([
        ['word' => 'SON', 'clue' => 'Hisoblash birligi'],
        ['word' => 'AMAL', 'clue' => 'Hisoblash harakati'],
        ['word' => 'RAQAM', 'clue' => 'Yozuv belgisi'],
        ['word' => 'KASR', 'clue' => "Butunning bo'lagi"],
        ['word' => 'SHAKL', 'clue' => "Geometrik ko'rinish"],
    ]), 'Matematika', 8);

    expect($crossword['metadata']['wordCount'])->toBe(5);
});

it('treats a custom word and the model spelling the same place another way as one answer', function (): void {
    $ai = fakeCrosswordAi([
        ['word' => 'TOSHKENT', 'clue' => 'Poytaxt'],
        ['word' => 'SAMARQAND', 'clue' => 'Qadimiy shahar'],
        ['word' => 'BUXORO', 'clue' => 'Muqaddas shahar'],
        ['word' => 'XIVA', 'clue' => 'Ichan qal\'a'],
        ['word' => 'TERMIZ', 'clue' => 'Janubiy shahar'],
    ]);

    $crossword = crosswordWithAi($ai, "O'zbekiston shaharlari", 5, [
        ['word' => 'Tashkent', 'clue' => 'Mamlakat poytaxti'],
    ]);

    $placed = array_count_values(placedWords($crossword));

    expect(($placed['TOSHKENT'] ?? 0) + ($placed['TASHKENT'] ?? 0))->toBe(1)
        ->and($crossword['metadata']['wordCount'])->toBe(5);
});

it('still refuses when the model gives nothing usable', function (): void {
    $ai = fakeCrosswordAi([
        ['word' => 'X', 'clue' => 'Juda qisqa'],
        ['word' => '', 'clue' => 'Bo\'sh'],
    ]);

    crosswordWithAi($ai, 'Matematika', 5);
})->throws(MaterialGenerationException::class);

it('tells the model which custom words are taken and fills the rest without repeating them', function (): void {
    $ai = fakeCrosswordAi([
        ['word' => 'SON', 'clue' => 'Takror'],
        ['word' => 'AMAL', 'clue' => 'Hisoblash harakati'],
        ['word' => 'RAQAM', 'clue' => 'Yozuv belgisi'],
        ['word' => 'SHAKL', 'clue' => "Geometrik ko'rinish"],
        ['word' => 'KASR', 'clue' => "Butunning bo'lagi"],
    ]);

    $crossword = crosswordWithAi($ai, 'Matematika', 5, [
        ['word' => 'son', 'clue' => 'Hisoblash birligi'],
        ['word' => 'misol', 'clue' => 'Yechim talab qiladigan savol'],
    ]);

    expect(data_get($ai->payloads[0], 'input.1.content'))->toContain('SON')->toContain('MISOL')
        ->and($crossword['metadata']['wordCount'])->toBe(5)
        ->and(collect(array_merge($crossword['grid']['words'], $crossword['grid']['unplacedWords']))->firstWhere('word', 'SON')['clue'] ?? null)->toBe('Hisoblash birligi');
});

it('lets an unmarked latin topic keep its own language and breaks the tie with the site language', function (string $locale, string $label): void {
    app()->setLocale($locale);
    $ai = fakeCrosswordAi([
        ['word' => 'SUV', 'clue' => 'Hayot manbai'],
        ['word' => 'QUYOSH', 'clue' => "Yorug'lik manbai"],
        ['word' => 'BARG', 'clue' => "O'simlik qismi"],
        ['word' => 'XLOROFILL', 'clue' => 'Yashil pigment'],
        ['word' => 'KISLOROD', 'clue' => 'Ajralib chiqadigan gaz'],
    ]);

    crosswordWithAi($ai, 'Fotosintez', 5);

    expect(data_get($ai->payloads[0], 'input.1.content'))->toContain('Language: the language the topic text is written in')
        ->and(data_get($ai->payloads[0], 'input.0.content'))->toContain('only if the topic fits several languages equally, '.$label);
})->with([
    ['uz', 'Uzbek (Latin script)'],
    ['ru', 'Russian (Cyrillic script)'],
    ['en', 'English'],
    ['de', 'German'],
    ['es', 'Spanish'],
]);
