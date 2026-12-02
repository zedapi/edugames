<?php

namespace App\Services\Materials;

use App\Exceptions\MaterialGenerationException;
use App\Models\AiMaterialAttempt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class CrosswordGeneratorService
{
    public function __construct(private readonly OpenAiResponseService $openAi) {}

    public function generate(string $topic, int $wordCount, array $customWords = []): array
    {
        $topic = trim($topic);
        $wordCount = max(5, min(15, $wordCount));
        $customWords = $this->parseCustomWords($customWords);

        if ($topic === '') {
            throw new MaterialGenerationException(__('materials.errors.topic_required'));
        }

        if (count($customWords) > $wordCount) {
            $wordCount = min(15, count($customWords));
        }

        $aiWords = [];
        $missingCount = $this->missingWordCount($wordCount, $customWords);

        if ($missingCount > 0) {
            $aiWords = $this->generateWordsFromAi($topic, $missingCount, array_column($customWords, 'word'));
        }

        $words = $this->mergeWordLists($customWords, $aiWords, $wordCount);

        if ($words === []) {
            throw new MaterialGenerationException(__('materials.errors.no_words_generated'));
        }

        if (count($words) < min(5, $wordCount)) {
            throw new MaterialGenerationException(__('materials.errors.ai_failed'));
        }

        $crossword = $this->buildCrossword($topic, $words, count($words));
        $crossword['metadata']['customWords'] = $customWords;
        $crossword['metadata']['customWordCount'] = count($customWords);

        return $crossword;
    }

    /**
     * How many words the provider must supply. Zero means the teacher's own words already
     * cover the grid, so the generation never calls out and never costs an allowance.
     */
    public function missingWordCount(int $wordCount, array $customWords): int
    {
        $customWords = $this->parseCustomWords($customWords);
        $wordCount = max(5, min(15, $wordCount));

        if (count($customWords) > $wordCount) {
            $wordCount = min(15, count($customWords));
        }

        return max(0, $wordCount - count($customWords));
    }

    private function parseCustomWords(array $items): array
    {
        return collect($items)
            ->map(function ($item): ?array {
                $word = trim((string) data_get($item, 'word', ''));
                $clue = trim((string) data_get($item, 'clue', ''));

                if ($word === '' || $clue === '') {
                    return null;
                }

                $word = $this->normalizeWord($word);
                $length = $this->tokenLength($word);

                if ($length < 2 || $length > 24) {
                    return null;
                }

                return ['word' => $word, 'clue' => $clue];
            })
            ->filter()
            ->unique(fn (array $item) => $item['word'])
            ->values()
            ->all();
    }

    private function generateWordsFromAi(string $topic, int $count, array $takenWords = []): array
    {
        $apiKeys = AiGenerationGate::crosswordKeys();

        if ($apiKeys === []) {
            if ($count > 0) {
                throw new MaterialGenerationException(__('materials.errors.ai_not_configured'));
            }

            return [];
        }

        $language = $this->topicLanguage($topic);
        $requested = $count + max(2, intdiv($count + 2, 3));
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['words'],
            'properties' => [
                'words' => [
                    'type' => 'array',
                    'minItems' => $count,
                    'maxItems' => $requested,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['word', 'clue'],
                        'properties' => [
                            'word' => ['type' => 'string'],
                            'clue' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];

        $payload = [
            'model' => (string) config('edugames.openai.model', 'gpt-4o-mini'),
            'max_output_tokens' => max(900, 300 + ($requested * 180)),
            'temperature' => 0.4,
            'top_p' => 0.9,
            'input' => [
                ['role' => 'system', 'content' => $this->buildSystemPrompt($language)],
                ['role' => 'user', 'content' => $this->buildUserPrompt($topic, $requested, $language, $takenWords)],
            ],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => 'crossword_words',
                    'schema' => $schema,
                    'strict' => true,
                ],
            ],
        ];

        $decoded = null;
        $lastException = null;

        foreach ($apiKeys as $index => $apiKey) {
            try {
                $decoded = $this->openAi->structured($apiKey, $payload, AiGenerationConfig::deadlineSeconds(AiMaterialAttempt::KIND_CROSSWORD));
                break;
            } catch (RuntimeException $exception) {
                $lastException = $exception;

                $hasFallback = array_key_exists($index + 1, $apiKeys);
                if ($hasFallback && in_array((int) $exception->getCode(), [401, 403], true)) {
                    continue;
                }

                throw $exception;
            }
        }

        if (! is_array($decoded)) {
            throw $lastException ?? new MaterialGenerationException(__('materials.errors.ai_failed'));
        }

        $words = data_get($decoded, 'words', data_get($decoded, 'data.words'));
        $words = is_array($words) ? $words : [];

        $taken = array_fill_keys(array_map(
            fn (string $word): string => $language === 'uz' ? $this->fixUzbekSpelling($word) : $word,
            $takenWords,
        ), true);
        $usable = [];
        $dropped = ['blank' => 0, 'length' => 0, 'duplicate' => 0];

        foreach ($words as $item) {
            $word = $this->normalizeWord((string) data_get($item, 'word', ''));
            $clue = trim((string) data_get($item, 'clue', ''));

            if ($language === 'uz') {
                $word = $this->fixUzbekSpelling($word);
            }

            $length = $this->tokenLength($word);

            if ($word === '' || $clue === '') {
                $dropped['blank']++;
            } elseif ($length < 2 || $length > 24) {
                $dropped['length']++;
            } elseif (isset($taken[$word])) {
                $dropped['duplicate']++;
            } else {
                $taken[$word] = true;
                $usable[] = ['word' => $word, 'clue' => $clue];
            }

            if (count($usable) === $count) {
                break;
            }
        }

        if (count($usable) < $count) {
            Log::warning('materials.crossword.ai_output_short', [
                'expected' => $count,
                'returned' => count($words),
                'usable' => count($usable),
                'dropped' => $dropped,
            ]);
        }

        return $usable;
    }

    private function mergeWordLists(array $customWords, array $aiWords, int $wordCount): array
    {
        $merged = [];
        $seen = [];

        foreach (array_merge($customWords, $aiWords) as $item) {
            $word = $this->normalizeWord((string) ($item['word'] ?? ''));
            $clue = trim((string) ($item['clue'] ?? ''));

            if ($word === '' || $clue === '' || isset($seen[$word])) {
                continue;
            }

            $seen[$word] = true;
            $merged[] = ['word' => $word, 'clue' => $clue];

            if (count($merged) >= $wordCount) {
                break;
            }
        }

        usort($merged, fn (array $a, array $b) => $this->tokenLength($b['word']) <=> $this->tokenLength($a['word']));

        return $merged;
    }

    private function buildCrossword(string $topic, array $words, int $wordCount): array
    {
        $maxWordLength = collect($words)
            ->map(fn (array $item) => $this->tokenLength((string) ($item['word'] ?? '')))
            ->max() ?: 0;
        $gridSize = max(20, min(30, (int) $maxWordLength + $wordCount + 2));
        $best = null;
        $bestPlacedCount = 0;
        $bestDensity = 0.0;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $grid = $this->createGrid($gridSize, $gridSize);
            $placed = [];
            $unplaced = [];
            $sorted = $words;

            if ($attempt === 0) {
                usort($sorted, fn (array $left, array $right) => $this->tokenLength($right['word']) <=> $this->tokenLength($left['word']));
            } else {
                $longest = null;
                $longestLength = 0;
                $rest = [];

                foreach ($sorted as $candidate) {
                    $length = $this->tokenLength($candidate['word']);

                    if ($length > $longestLength) {
                        if ($longest !== null) {
                            $rest[] = $longest;
                        }

                        $longest = $candidate;
                        $longestLength = $length;
                    } else {
                        $rest[] = $candidate;
                    }
                }

                shuffle($rest);
                $sorted = $longest ? array_merge([$longest], $rest) : $rest;
            }

            foreach ($sorted as $entry) {
                $position = $this->findBestPosition($grid, $entry['word'], $gridSize, $gridSize, $placed === []);

                if ($position === null) {
                    $unplaced[] = $entry;

                    continue;
                }

                $tokens = $this->splitWordTokens($entry['word']);
                $this->placeWord($grid, $tokens, $position['x'], $position['y'], $position['dir']);
                $placed[] = [
                    'word' => $entry['word'],
                    'clue' => $entry['clue'],
                    'x' => $position['x'],
                    'y' => $position['y'],
                    'direction' => $position['dir'],
                    'length' => count($tokens),
                ];
            }

            $placedCount = count($placed);
            $filled = collect($grid)->flatten()->filter(fn ($cell) => $cell !== null)->count();
            $density = $filled / max(1, ($gridSize * $gridSize));

            if ($placedCount > $bestPlacedCount || ($placedCount === $bestPlacedCount && $density > $bestDensity)) {
                $bestPlacedCount = $placedCount;
                $bestDensity = $density;
                $best = compact('grid', 'placed', 'unplaced');
            }

            if ($placedCount >= $wordCount) {
                break;
            }
        }

        if (! $best) {
            return [
                'grid' => ['width' => 1, 'height' => 1, 'cells' => [[null]], 'words' => [], 'unplacedWords' => $words],
                'clues' => ['across' => [], 'down' => []],
                'metadata' => ['topic' => $topic, 'wordCount' => $wordCount, 'placedWordCount' => 0, 'density' => 0, 'generatedAt' => now()->toIso8601String()],
            ];
        }

        $trimmed = $this->trimGrid($best['grid'], $gridSize, $gridSize);
        foreach ($best['placed'] as &$placedWord) {
            $placedWord['x'] -= $trimmed['offsetX'];
            $placedWord['y'] -= $trimmed['offsetY'];
        }
        unset($placedWord);

        $numberMap = $this->buildNumberMap($trimmed['grid'], $trimmed['width'], $trimmed['height']);
        $across = [];
        $down = [];

        foreach ($best['placed'] as &$placedWord) {
            $number = $numberMap[$placedWord['y']][$placedWord['x']] ?? null;
            $placedWord['number'] = $number;
            $entry = ['number' => $number, 'clue' => $placedWord['clue'], 'word' => $placedWord['word']];

            if ($placedWord['direction'] === 'across') {
                $across[] = $entry;
            } else {
                $down[] = $entry;
            }
        }
        unset($placedWord);

        usort($best['placed'], fn (array $left, array $right) => (int) ($left['number'] ?? 0) <=> (int) ($right['number'] ?? 0));
        usort($across, fn (array $left, array $right) => (int) ($left['number'] ?? 0) <=> (int) ($right['number'] ?? 0));
        usort($down, fn (array $left, array $right) => (int) ($left['number'] ?? 0) <=> (int) ($right['number'] ?? 0));

        $filled = collect($trimmed['grid'])->flatten()->filter(fn ($cell) => $cell !== null)->count();
        $density = round(($filled / max(1, ($trimmed['width'] * $trimmed['height']))) * 100, 1);

        return [
            'grid' => [
                'width' => $trimmed['width'],
                'height' => $trimmed['height'],
                'cells' => $trimmed['grid'],
                'words' => array_values($best['placed']),
                'unplacedWords' => array_values($best['unplaced']),
            ],
            'clues' => ['across' => array_values($across), 'down' => array_values($down)],
            'metadata' => [
                'topic' => $topic,
                'wordCount' => $wordCount,
                'placedWordCount' => count($best['placed']),
                'density' => $density,
                'generatedAt' => now()->toIso8601String(),
            ],
        ];
    }

    private function createGrid(int $width, int $height): array
    {
        return array_fill(0, $height, array_fill(0, $width, null));
    }

    private function splitWordTokens(string $word): array
    {
        $word = $this->normalizeWord($word);
        preg_match_all('/\X/u', $word, $matches);

        $tokens = [];
        $chunks = $matches[0] ?? [];

        for ($index = 0; $index < count($chunks); $index += 1) {
            $chunk = $chunks[$index];

            if ($chunk === "'") {
                $last = count($tokens) - 1;
                if ($last >= 0) {
                    $tokens[$last] .= "'";
                }

                continue;
            }

            if (in_array($chunk, ['C', 'S'], true) && (($chunks[$index + 1] ?? null) === 'H')) {
                $tokens[] = $chunk.'H';
                $index += 1;

                continue;
            }

            $tokens[] = $chunk;
        }

        return $tokens;
    }

    private function normalizeWord(string $word): string
    {
        $word = $this->normalizeUnicodeText($word);
        $word = Str::upper(trim($this->normalizeApostrophes($word)));
        $word = preg_replace('/\s+/u', '', $word) ?: '';
        $word = preg_replace('/[\-\x{2010}\x{2011}\x{2012}\x{2013}\x{2014}\x{2212}\x{00AD}]+/u', '', $word) ?: '';
        $word = preg_replace('/[^\p{L}\p{N}\p{M}\']+/u', '', $word) ?: '';

        return $word;
    }

    private function normalizeUnicodeText(string $text): string
    {
        if ($text === '' || ! class_exists(\Normalizer::class)) {
            return $text;
        }

        $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);

        return is_string($normalized) && $normalized !== '' ? $normalized : $text;
    }

    private function normalizeApostrophes(string $text): string
    {
        return str_replace([
            "\u{2018}",
            "\u{2019}",
            "\u{201B}",
            "\u{2032}",
            "\u{02BB}",
            "\u{02BC}",
            "\u{02B9}",
            "\u{FF07}",
            "\u{00B4}",
            '`',
            "\u{201C}",
            "\u{201D}",
        ], "'", $text);
    }

    private function tokenLength(string $word): int
    {
        return count($this->splitWordTokens($word));
    }

    private function topicLanguage(string $topic): string
    {
        $topic = $this->normalizeUnicodeText($topic);
        $lower = Str::lower($topic);

        if (preg_match('/[\x{3040}-\x{30FF}]/u', $topic)) {
            return 'ja';
        }

        if (preg_match('/\p{Han}/u', $topic)) {
            return 'zh';
        }

        if (preg_match('/\p{Hangul}/u', $topic)) {
            return 'ko';
        }

        if (preg_match('/\p{Cyrillic}/u', $topic)) {
            return 'ru';
        }

        if (preg_match('/\p{Arabic}/u', $topic)) {
            return 'arabic';
        }

        if (preg_match('/\p{Hebrew}/u', $topic)) {
            return 'hebrew';
        }

        if (preg_match('/\p{Devanagari}/u', $topic)) {
            return 'devanagari';
        }

        if (preg_match('/\p{Thai}/u', $topic)) {
            return 'thai';
        }

        foreach (["o'", "g'", 'mavzu', 'sinf', 'dars', "o'zbek", 'uzbek', "o'zbekiston", 'uzbekiston'] as $marker) {
            if (str_contains($lower, $marker)) {
                return 'uz';
            }
        }

        if (preg_match('/\b(the|is|are|and|for|with|about|class|grade|subject|topic|lesson)\b/u', $lower)) {
            return 'en';
        }

        return 'native';
    }

    private function languageLabel(string $language): string
    {
        return match ($language) {
            'uz' => 'Uzbek (Latin script)',
            'ru' => 'Russian (Cyrillic script)',
            'zh' => 'Chinese',
            'ja' => 'Japanese',
            'ko' => 'Korean',
            'arabic' => 'an Arabic-script language',
            'hebrew' => 'a Hebrew-script language',
            'devanagari' => 'a Devanagari-script language',
            'thai' => 'Thai',
            'en' => 'English',
            'de' => 'German',
            'es' => 'Spanish',
            default => 'the language the topic text is written in',
        };
    }

    private function siteLanguageLabel(): string
    {
        $locale = app()->getLocale();

        return in_array($locale, ['uz', 'ru', 'en', 'de', 'es'], true) ? $this->languageLabel($locale) : 'English';
    }

    private function buildSystemPrompt(string $language): string
    {
        $scriptRule = match ($language) {
            'uz' => 'Uzbek Latin script; write o\' and g\' with a plain apostrophe.',
            'ru' => 'Russian, Cyrillic script.',
            'zh' => 'Chinese characters.',
            'ja' => 'Japanese.',
            'ko' => 'Korean.',
            'en' => 'English.',
            'de' => 'German.',
            'es' => 'Spanish.',
            'arabic', 'hebrew', 'devanagari', 'thai' => 'the topic\'s language and script.',
            default => 'the language the topic itself is written in ("Animals" is English, "Fotosintez" is Uzbek, "Photosynthese" is German); only if the topic fits several languages equally, '.$this->siteLanguageLabel().'; never transliterate.',
        };

        return "You write classroom crossword answers and clues as JSON.\n"
            ."- Answer: one complete real word central to the topic, 3-16 letters; never shorten it, join two words, or use digits or abbreviations.\n"
            ."- All answers distinct; never repeat a word in another form or spelling.\n"
            ."- Clue: one short definition in the same language that never contains the answer or its root.\n"
            ."- Prefer common letters so answers can cross.\n"
            ."- Words and clues in {$scriptRule}";
    }

    private function buildUserPrompt(string $topic, int $count, string $language, array $takenWords = []): string
    {
        $prompt = "Topic: \"{$topic}\"\n"
            .'Language: '.$this->languageLabel($language)."\n"
            ."Give {$count} answer-clue pairs.";

        if ($takenWords !== []) {
            $prompt .= "\nAlready used, do not repeat: ".implode(', ', $takenWords).'.';
        }

        return $prompt;
    }

    private function fixUzbekSpelling(string $word): string
    {
        $map = [
            'BUKHARA' => 'BUXORO',
            'BUKARA' => 'BUXORO',
            'BUKORO' => 'BUXORO',
            'BUKHORO' => 'BUXORO',
            'BUHORO' => 'BUXORO',
            'SAMARKAND' => 'SAMARQAND',
            'TASHKENT' => 'TOSHKENT',
            'FERGANA' => "FARG'ONA",
            'FERGHANA' => "FARG'ONA",
            'FARGONA' => "FARG'ONA",
            'ANDIJAN' => 'ANDIJON',
            'KHOREZM' => 'XORAZM',
            'XOREZM' => 'XORAZM',
            'JIZZAKH' => 'JIZZAX',
            'UZBEKISTAN' => "O'ZBEKISTON",
            'OZBEKISTON' => "O'ZBEKISTON",
            'UZBEKISTON' => "O'ZBEKISTON",
            'KOKAND' => "QO'QON",
            'KOKOND' => "QO'QON",
            'KOQON' => "QO'QON",
            'MARGILAN' => "MARG'ILON",
            'MARGILON' => "MARG'ILON",
            'ULUGBEK' => "ULUG'BEK",
            'ULUGHBEK' => "ULUG'BEK",
        ];

        return $this->normalizeWord($map[$word] ?? $word);
    }

    private function canPlace(array $grid, array $letters, int $x, int $y, string $dir, int $width, int $height): array
    {
        $length = count($letters);
        $intersections = 0;

        if ($dir === 'across') {
            if ($x < 0 || $x + $length > $width || $y < 0 || $y >= $height) {
                return [false, 0];
            }
            if ($x > 0 && $grid[$y][$x - 1] !== null) {
                return [false, 0];
            }
            if ($x + $length < $width && $grid[$y][$x + $length] !== null) {
                return [false, 0];
            }
        } else {
            if ($y < 0 || $y + $length > $height || $x < 0 || $x >= $width) {
                return [false, 0];
            }
            if ($y > 0 && $grid[$y - 1][$x] !== null) {
                return [false, 0];
            }
            if ($y + $length < $height && $grid[$y + $length][$x] !== null) {
                return [false, 0];
            }
        }

        foreach ($letters as $index => $letter) {
            $cx = $dir === 'across' ? $x + $index : $x;
            $cy = $dir === 'down' ? $y + $index : $y;
            $cell = $grid[$cy][$cx];

            if ($cell !== null && $cell !== $letter) {
                return [false, 0];
            }

            if ($cell === null) {
                if ($dir === 'across') {
                    if (($cy > 0 && $grid[$cy - 1][$cx] !== null) || ($cy < $height - 1 && $grid[$cy + 1][$cx] !== null)) {
                        return [false, 0];
                    }
                } elseif (($cx > 0 && $grid[$cy][$cx - 1] !== null) || ($cx < $width - 1 && $grid[$cy][$cx + 1] !== null)) {
                    return [false, 0];
                }
            } else {
                $intersections++;
            }
        }

        return [true, $intersections];
    }

    private function placeWord(array &$grid, array $letters, int $x, int $y, string $dir): void
    {
        foreach ($letters as $index => $letter) {
            $cx = $dir === 'across' ? $x + $index : $x;
            $cy = $dir === 'down' ? $y + $index : $y;
            $grid[$cy][$cx] = $letter;
        }
    }

    private function scorePlacement(int $intersections, int $x, int $y, int $gridWidth, int $gridHeight, int $wordLength): float
    {
        $score = $intersections * 100.0;
        $centerX = $gridWidth / 2;
        $centerY = $gridHeight / 2;
        $distance = sqrt(($x - $centerX) ** 2 + ($y - $centerY) ** 2);
        $maxDistance = sqrt($centerX ** 2 + $centerY ** 2);

        return $score + ((1 - ($distance / max($maxDistance, 1))) * 30) + ($wordLength * 2);
    }

    private function findBestPosition(array $grid, string $word, int $width, int $height, bool $isFirst): ?array
    {
        $letters = $this->splitWordTokens($word);
        $length = count($letters);

        if ($isFirst) {
            $x = max(0, intdiv($width - $length, 2));
            $y = intdiv($height, 2);
            [$ok] = $this->canPlace($grid, $letters, $x, $y, 'across', $width, $height);

            return $ok ? ['x' => $x, 'y' => $y, 'dir' => 'across', 'score' => 0] : null;
        }

        $best = null;

        for ($gy = 0; $gy < $height; $gy++) {
            for ($gx = 0; $gx < $width; $gx++) {
                if ($grid[$gy][$gx] === null) {
                    continue;
                }

                foreach ($letters as $index => $letter) {
                    if ($letter !== $grid[$gy][$gx]) {
                        continue;
                    }

                    [$acrossOk, $acrossScore] = $this->canPlace($grid, $letters, $gx - $index, $gy, 'across', $width, $height);
                    if ($acrossOk && $acrossScore > 0) {
                        $score = $this->scorePlacement($acrossScore, $gx - $index, $gy, $width, $height, $length);
                        if ($best === null || $score > $best['score']) {
                            $best = ['x' => $gx - $index, 'y' => $gy, 'dir' => 'across', 'score' => $score];
                        }
                    }

                    [$downOk, $downScore] = $this->canPlace($grid, $letters, $gx, $gy - $index, 'down', $width, $height);
                    if ($downOk && $downScore > 0) {
                        $score = $this->scorePlacement($downScore, $gx, $gy - $index, $width, $height, $length);
                        if ($best === null || $score > $best['score']) {
                            $best = ['x' => $gx, 'y' => $gy - $index, 'dir' => 'down', 'score' => $score];
                        }
                    }
                }
            }
        }

        return $best;
    }

    private function buildNumberMap(array $grid, int $width, int $height): array
    {
        $numbers = array_fill(0, $height, array_fill(0, $width, null));
        $current = 1;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($grid[$y][$x] === null) {
                    continue;
                }

                $startsAcross = ($x === 0 || $grid[$y][$x - 1] === null) && ($x + 1 < $width && $grid[$y][$x + 1] !== null);
                $startsDown = ($y === 0 || $grid[$y - 1][$x] === null) && ($y + 1 < $height && $grid[$y + 1][$x] !== null);

                if ($startsAcross || $startsDown) {
                    $numbers[$y][$x] = $current++;
                }
            }
        }

        return $numbers;
    }

    private function trimGrid(array $grid, int $width, int $height): array
    {
        $minX = $width;
        $maxX = -1;
        $minY = $height;
        $maxY = -1;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($grid[$y][$x] === null) {
                    continue;
                }

                $minX = min($minX, $x);
                $maxX = max($maxX, $x);
                $minY = min($minY, $y);
                $maxY = max($maxY, $y);
            }
        }

        if ($maxX < 0 || $maxY < 0) {
            return ['grid' => [[null]], 'width' => 1, 'height' => 1, 'offsetX' => 0, 'offsetY' => 0];
        }

        $trimmed = [];
        for ($y = $minY; $y <= $maxY; $y++) {
            $trimmed[] = array_slice($grid[$y], $minX, $maxX - $minX + 1);
        }

        return [
            'grid' => $trimmed,
            'width' => $maxX - $minX + 1,
            'height' => $maxY - $minY + 1,
            'offsetX' => $minX,
            'offsetY' => $minY,
        ];
    }
}
