<?php

namespace Tests\Support;

use Closure;

final class InventedLesson
{
    public const SOURCE = 'lesson-uz-g3-sinov';

    public const ARTICLE = 'sinov-mavzu';

    public const GAME = 'sinov-toplam';

    public const PICTURES = ['sinov-bir-v1.webp', 'sinov-ikki-v1.webp'];

    public const UNCHECKED = 'sinov-boshqa';

    public const LANGUAGE_SOURCE = 'lesson-uz-g2-sinov-matni';

    public const PASSAGE = 'sinov-matn';

    /**
     * @return array<string, mixed>
     */
    public static function document(?Closure $break = null): array
    {
        $lesson = [
            'format' => 1,
            'source' => self::SOURCE,
            'slug' => 'sinov-darsi',
            'language' => 'uz',
            'subject' => 'matematika',
            'grade' => 3,
            'quarter' => 1,
            'minutes' => 30,
            'title' => 'Sinov darsi',
            'summary' => 'Bu dars faqat sinov uchun yozilgan.',
            'article' => self::ARTICLE,
            'position' => 7,
            'sections' => ['Birinchi', 'Ikkinchi', 'Uchinchi'],
            'art' => [
                'sinov-bir' => ['file' => self::PICTURES[0], 'alt' => 'Birinchi sinov rasmi', 'free' => [5, 5, 50, 80.5]],
                'sinov-ikki' => ['file' => self::PICTURES[1], 'alt' => 'Ikkinchi sinov rasmi', 'free' => [0, 0, 100, 100], 'on' => 'board'],
            ],
            'slides' => [
                self::slide('sinov-muqova', 'cover', 0, ['text' => 'Sinov matni']),
                self::slide('sinov-uyum', 'think', 0, [
                    'text' => '14 ta narsa bor. `14 : 4 = ?`',
                    'answer' => "To'rttadan 3 ta to'da, 2 ta ortadi.",
                    'scene' => ['type' => 'pile', 'total' => 14, 'item' => 'apple'],
                    'alt' => "Stolda o'n to'rtta narsa",
                ]),
                self::slide('sinov-guruh', 'explain', 0, [
                    'lines' => ['Yozuvi: `14 : 4 = 3 (qold. 2)`.'],
                    'scene' => ['type' => 'groups', 'total' => 14, 'size' => 4, 'made' => 3, 'item' => 'flower'],
                    'alt' => "Uchta to'da va ikkita ortiqcha narsa",
                ]),
                self::slide('sinov-yozuv', 'rule', 1, ['math' => '4 · 3 + 2 = 14', 'lines' => ['Tekshiruv shunday.'], 'notes' => 'Shoshilmang.'], 'sinov-ikki'),
                self::slide('sinov-qator', 'steps', 1, [
                    'title' => '14 : 4 ni sanaymiz',
                    'steps' => [['text' => 'Sanaymiz.'], ['text' => 'Ayiramiz.', 'math' => '14 − 12 = 2']],
                    'scene' => ['type' => 'jumps', 'to' => 14, 'step' => 4, 'max' => 16],
                    'alt' => 'Uch marta sakrash va ikki qadam',
                ]),
                self::slide('sinov-savol', 'quiz', 1, [
                    'text' => 'Toping: `22 : 5 = ?`',
                    'options' => [
                        ['text' => '4 (qold. 2)', 'correct' => true, 'why' => '`5 · 4 + 2 = 22`'],
                        ['text' => '3 (qold. 7)', 'why' => '`7 > 5`'],
                    ],
                ]),
                self::slide(self::UNCHECKED, 'quiz', 1, [
                    'text' => 'Qaysi biri juft son?',
                    'options' => [['text' => '9', 'why' => 'Toq son.'], ['text' => '8', 'correct' => true, 'why' => 'Juft son.']],
                ]),
                self::slide('sinov-xato', 'mistake', 2, [
                    'text' => 'Bu yerda xato bor.',
                    'wrong' => '11 : 3 = 2 (qold. 5)',
                    'right' => '11 : 3 = 3 (qold. 2)',
                    'why' => 'Yana bitta uchlik ajraladi.',
                    'scene' => ['type' => 'groups', 'total' => 11, 'size' => 3, 'made' => 2, 'hint' => true],
                    'alt' => "Ikkita to'da va yana bitta bo'lishi mumkin",
                ]),
                self::slide('sinov-mashq', 'practice', 2, [
                    'items' => [
                        ['text' => '`25 : 7 = ?`', 'answer' => '25 : 7 = 3 (qold. 4)'],
                        ['text' => "O'ttiz uchni sakkizga bo'ling.", 'answer' => '33 : 8 = 4 (qold. 1)'],
                        ['text' => 'Qisqa yozing: `6 + 6 = ?`', 'answer' => '6 + 6 = 6 · 2'],
                    ],
                ]),
                self::slide('sinov-ish', 'task', 2, ['text' => 'Birga ishlang.', 'minutes' => 2]),
                self::slide('sinov-oyin', 'game', 2, ['text' => "Endi o'ynaymiz.", 'game' => ['source' => self::GAME, 'questions' => 10]]),
                self::slide('sinov-yakun', 'finish', 2, ['items' => ['Tamom.'], 'homework' => ['`34 : 8 = ?`']]),
            ],
        ];

        if ($break !== null) {
            $break($lesson);
        }

        return $lesson;
    }

    public static function json(?Closure $break = null): string
    {
        return json_encode(self::document($break), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     */
    public static function languageLesson(?Closure $break = null): array
    {
        $lesson = [
            'format' => 1,
            'source' => self::LANGUAGE_SOURCE,
            'slug' => 'sinov-matni',
            'language' => 'uz',
            'subject' => 'oqish_savodxonligi',
            'grade' => 2,
            'quarter' => 2,
            'minutes' => 40,
            'title' => 'Sinov matni',
            'summary' => "Bu o'qish darsi faqat sinov uchun yozilgan.",
            'position' => 8,
            'sections' => ['Birinchi', 'Ikkinchi', 'Uchinchi'],
            'art' => [
                'sinov-bir' => ['file' => self::PICTURES[0], 'alt' => 'Birinchi sinov rasmi', 'free' => [5, 5, 50, 80.5]],
                'sinov-ikki' => ['file' => self::PICTURES[1], 'alt' => 'Ikkinchi sinov rasmi', 'free' => [0, 0, 100, 100], 'on' => 'board'],
            ],
            'slides' => [
                self::slide('sinov-muqova', 'cover', 0, ['text' => 'Sinov matni']),
                self::slide(self::PASSAGE, 'passage', 0, ['lines' => ["Stolda ko'k quti turibdi.", "Qutida to'rtta qalam bor.", 'Sinovchi «Qalamlar menga kerak!» dedi.']]),
                self::slide('sinov-izoh', 'explain', 0, ['lines' => ['Quti matnda aytilgan.']]),
                self::slide('sinov-qoida', 'rule', 1, ['example' => 'quti – qutilar', 'lines' => ["Ko'plik shunday yasaladi."]], 'sinov-ikki'),
                self::slide('sinov-qadam', 'steps', 1, ['steps' => [['text' => "So'zni o'qiymiz."], ['text' => "Qo'shimcha qo'shamiz.", 'example' => 'qalam – qalamlar']]]),
                self::slide('sinov-savol', 'quiz', 1, [
                    'text' => 'Matndagi stolda turgan qutining rangi qanday deb yozilgan ekan?',
                    'options' => [
                        ['text' => "osmon rangiga o'xshash ko'k", 'correct' => true, 'why' => 'Birinchi gapda aytilgan.'],
                        ['text' => 'yashil', 'why' => "Matnda bunday so'z yo'q."],
                    ],
                    'proof' => ['slide' => self::PASSAGE, 'line' => 1],
                ]),
                self::slide('sinov-xato', 'mistake', 1, [
                    'text' => 'Bu gapda xato bor.',
                    'wrong' => 'Qutida beshta qalam bor ekan.',
                    'right' => "Qutida to'rtta qalam bor ekan.",
                    'why' => 'Ikkinchi gapga qarang.',
                ]),
                self::slide('sinov-savat', 'sort', 1, [
                    'mode' => 'baskets',
                    'text' => "So'zlarni savatlarga ajrating.",
                    'baskets' => ['Narsa', 'Rang'],
                    'items' => [['text' => 'quti', 'to' => 0], ['text' => "ko'k", 'to' => 1], ['text' => 'qalam', 'to' => 0], ['text' => 'yashil', 'to' => 1]],
                    'why' => "Rang «qanday?» so'rog'iga javob beradi.",
                ]),
                self::slide('sinov-juft', 'sort', 2, [
                    'mode' => 'pairs',
                    'text' => 'Juftini toping.',
                    'items' => [['text' => 'quti', 'match' => 'qutilar'], ['text' => 'stol', 'match' => 'stollar'], ['text' => 'gap', 'match' => 'gaplar']],
                ]),
                self::slide('sinov-tartib', 'sort', 2, [
                    'mode' => 'order',
                    'text' => 'Tartib bilan qo\'ying.',
                    'items' => [['text' => 'stol'], ['text' => 'quti'], ['text' => 'qalam']],
                ]),
                self::slide('sinov-mashq', 'practice', 2, ['items' => [
                    ['text' => 'Qutida nima bor?', 'answer' => "Qutida to'rtta qalam bor."],
                    ['text' => 'Quti qayerda?', 'answer' => 'Stolda.'],
                ]]),
                self::slide('sinov-uyum', 'think', 2, ['text' => 'Qalamlar kimga kerak?', 'answer' => 'Sinovchiga.']),
                self::slide('sinov-yakun', 'finish', 2, ['items' => ['Tamom.'], 'homework' => ["Matnni uyda ovoz chiqarib o'qing."]]),
            ],
        ];

        if ($break !== null) {
            $break($lesson);
        }

        return $lesson;
    }

    public static function languageLessonJson(?Closure $break = null): string
    {
        return json_encode(self::languageLesson($break), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private static function slide(string $id, string $kind, int $section, array $content, string $art = 'sinov-bir'): array
    {
        return array_replace(['id' => $id, 'kind' => $kind, 'section' => $section, 'title' => 'Sinov', 'art' => $art], $content);
    }
}
