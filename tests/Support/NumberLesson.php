<?php

namespace Tests\Support;

use Closure;

final class NumberLesson
{
    public const SLUG = 'sonlar-sinovi';

    private const ART = [
        'cover' => ['Ikki bola daraxt tagida turibdi', [3, 8, 40, 78]],
        'stream' => ['Tipratikan soydan sakrayapti', [38, 4, 59.5, 87]],
        'lens' => ['Tipratikan lupa bilan qarayapti', [38, 3, 59.5, 89]],
        'teacher' => ["O'qituvchi bola bilan gaplashyapti", [41.5, 4, 55.5, 87]],
        'notebook' => ["Stolda bo'sh daftar varag'i", [16, 8, 67, 82], 'paper'],
        'finish' => ['Bolalar xayrlashyapti', [3, 4, 44.5, 87]],
    ];

    /**
     * @return array<string, mixed>
     */
    public static function document(?Closure $break = null): array
    {
        $lesson = [
            'format' => 1,
            'source' => 'lesson-uz-g4-sonlar-sinovi',
            'slug' => self::SLUG,
            'language' => 'uz',
            'subject' => 'matematika',
            'grade' => 4,
            'quarter' => 3,
            'minutes' => 40,
            'title' => 'Sonlar sinovi: 48000',
            'summary' => 'Bu dars 48000 kabi sonlarni sinash uchun yozilgan.',
            'sections' => ['Boshlash', '48000 gacha', 'Yakun'],
            'art' => array_combine(
                array_map(fn (string $key): string => "sonlar-{$key}", array_keys(self::ART)),
                array_map(fn (string $key, array $art): array => array_filter(['file' => "orchard-{$key}-v1.webp", 'alt' => $art[0], 'free' => $art[1], 'on' => $art[2] ?? null]), array_keys(self::ART), self::ART),
            ),
            'slides' => [
                self::slide('muqova', 'cover', 0, '48000 ta mix', 'cover', ['text' => 'Omborda `7/12` qismi qoldi']),
                self::slide('oylang', 'think', 0, '`5/11` nima degani?', 'lens', [
                    'text' => "Arqonning `5/11` qismi qizil, `4/11` qismi oq. Qolgani ko'k. Ko'k qismi qancha?",
                    'answer' => '`11/11 − 9/11 = 2/11`. Butun arqon — `11/11`.',
                ]),
                self::slide('maqsad', 'goals', 0, 'Maqsad', 'finish', ['items' => ['`1/7` ni `1/2` bilan solishtiramiz.', "48000 ni o'qiymiz."]]),
                self::slide('izoh', 'explain', 1, 'Tushuntirish', 'stream', ['lines' => ["Yashik og'ir: `6 kg 45 g = 6045 g`.", '`48000 : 2 = 24000`', "Yarim soat — `1/2` soat, soat `30 min` ko'rsatdi."]]),
                self::slide('qoida', 'rule', 1, 'Qoida', 'teacher', ['math' => '2/13 + 5/13 = 7/13', 'lines' => ["Pastdagi son o'zgarmaydi.", 'Masalan, `2/13` va `5/13`: ikkalasida ham 13.']]),
                self::slide('olchov', 'rule', 1, "O'lchov", 'lens', ['math' => '1 soat = 60 min', 'lines' => ['Soat 8:30 da boshladik.', '682 ≈ 700']]),
                self::slide('qadamlar', 'steps', 1, 'Qadamlar', 'stream', ['steps' => [
                    ['text' => 'Avval `9/14` ni yozamiz.', 'math' => '9 − 6 = 3'],
                    ['text' => "Keyin ayiramiz, pastki son o'zi qoladi.", 'math' => '9/14 − 6/14 = 3/14'],
                    ['text' => 'Katta sonda ham shunday.', 'math' => '90000 − 1 = 89999'],
                ]]),
                self::slide('xato', 'mistake', 1, 'Xatoni toping', 'teacher', ['text' => "Kimdir pastini ham qo'shdi.", 'wrong' => '3/11 + 4/11 = 7/22', 'right' => '3/11 + 4/11 = 7/11', 'why' => "Bo'lak kattaligi `1/11` edi, shunday qoladi."]),
                self::slide('kasr-savol', 'quiz', 2, 'Kasrni tanlang', 'teacher', [
                    'text' => '`3/11 + 5/11 = ?`',
                    'options' => [
                        ['text' => '8/22', 'why' => "`11/11` bitta butun, `22/22` ham: pasti qo'shilmaydi."],
                        ['text' => '8/11', 'correct' => true, 'why' => '`3 + 5 = 8`'],
                        ['text' => '2', 'why' => 'Bu butundan ham katta.'],
                    ],
                ]),
                self::slide('gramm-savol', 'quiz', 2, 'Nechta gramm?', 'lens', [
                    'text' => '`6045 g = 6 kg ? g`',
                    'options' => [['text' => '45', 'correct' => true, 'why' => '`6000 + 45 = 6045`'], ['text' => '450', 'why' => "Nol o'rnini yo'qotdi."], ['text' => '4', 'why' => 'Kam.'], ['text' => '5', 'why' => 'Kam.']],
                ]),
                self::slide('kartalar', 'cards', 2, 'Kartalar', 'stream', ['text' => 'Javobini ayting', 'items' => [
                    ['text' => '`2/15 + 9/15 = ?`', 'answer' => '11/15'], ['text' => '28 ning `1/7` qismi', 'answer' => '4'],
                    ['text' => '`6 kg = ? g`', 'answer' => '6000'], ['text' => '`1/6` va `1/3`', 'answer' => '<'],
                    ['text' => 'Dars qachon?', 'answer' => '8:30'], ['text' => '`60000 : 2 = ?`', 'answer' => '30000'],
                ]]),
                self::slide('savat', 'sort', 2, 'Savatlar', 'stream', [
                    'mode' => 'baskets', 'text' => 'Yarimdan katta yoki kichik?', 'baskets' => ['Katta', 'Kichik'],
                    'items' => [['text' => '`8/9`', 'to' => 0], ['text' => '`1/8`', 'to' => 1], ['text' => '`6/7`', 'to' => 0], ['text' => '`2/11`', 'to' => 1]],
                ]),
                self::slide('mashq', 'practice', 2, 'Daftarda', 'notebook', ['items' => [
                    ['text' => '`10/17 − 3/17 = ?`', 'answer' => '10/17 − 3/17 = 7/17'],
                    ['text' => '`6045 g = 6 kg ? g`', 'answer' => '6045 g = 6 kg 45 g'],
                    ['text' => "Maydon bo'yi 8 m, eni 3 m. Yuzi-chi?", 'answer' => '8 · 3 = 24 m²'],
                ]]),
                self::slide('yakun', 'finish', 2, 'Xulosa', 'finish', ['items' => ['`1/2` bu yarim.'], 'homework' => ['8/13 − 2/13', '`3 t = ? kg`']]),
            ],
        ];

        if ($break !== null) {
            $break($lesson);
        }

        return $lesson;
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private static function slide(string $id, string $kind, int $section, string $title, string $art, array $content): array
    {
        return ['id' => $id, 'kind' => $kind, 'section' => $section, 'title' => $title, 'art' => "sonlar-{$art}", ...$content];
    }
}
