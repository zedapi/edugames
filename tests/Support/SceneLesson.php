<?php

namespace Tests\Support;

use Closure;

final class SceneLesson
{
    public const SLUG = 'jonli-sinov';

    public const TOOLS_SLUG = 'jonli-asboblar';

    public const SECOND_SLUG = 'jonli-qismlar';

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
            'source' => 'lesson-uz-g2-jonli-sinov',
            'slug' => self::SLUG,
            'language' => 'uz',
            'subject' => 'matematika',
            'grade' => 2,
            'quarter' => 2,
            'minutes' => 40,
            'title' => 'Jonli sinov',
            'summary' => 'Bu dars jonli chizmalarni sinash uchun yozilgan.',
            'sections' => ['Boshlash', 'Ishlaymiz', 'Yakun'],
            'art' => array_combine(
                array_map(fn (string $key): string => "jonli-{$key}", array_keys(self::ART)),
                array_map(fn (string $key, array $art): array => array_filter(['file' => "orchard-{$key}-v1.webp", 'alt' => $art[0], 'free' => $art[1], 'on' => $art[2] ?? null]), array_keys(self::ART), self::ART),
            ),
            'slides' => [
                self::slide('muqova', 'cover', 0, 'Jonli sinov', 'cover', ['text' => 'Sonlar bilan ishlaymiz']),
                self::slide('kartalar', 'cards', 0, "O'nta qilamiz", 'stream', [
                    'text' => "10 bo'lishi uchun nechta yetmaydi?",
                    'items' => [
                        ['text' => '`6 + ? = 10`', 'answer' => '4'], ['text' => '`9 + ? = 10`', 'answer' => '1'],
                        ['text' => '`3 + ? = 10`', 'answer' => '7'], ['text' => '`5 + ? = 10`', 'answer' => '5'],
                        ['text' => '`8 + ? = 10`', 'answer' => '2'], ['text' => '`2 + ? = 10`', 'answer' => '8'],
                    ],
                ]),
                self::slide('idish', 'build', 0, "Idishni to'ldiramiz", 'stream', [
                    'text' => '8 ta shar bor edi, yana 6 ta keldi. `8 + 6 = ?`',
                    'scene' => ['type' => 'frame', 'a' => 8, 'b' => 6, 'sign' => '+'],
                    'alt' => "O'nta joyli idishda 8 ta ko'k shar, yonida 6 ta sarig'i",
                    'why' => '`8 + 2 + 4 = 14`',
                ]),
                self::slide('oylang', 'think', 0, 'Qayerga boradi?', 'lens', [
                    'text' => 'Chumoli 36 da turibdi. U 20 qadam oldinga, 3 qadam orqaga yurdi.',
                    'answer' => '`36 + 20 − 3 = 53`',
                    'scene' => ['type' => 'line', 'min' => 0, 'max' => 100, 'tick' => 1, 'label' => 10, 'from' => 36, 'jumps' => [20, -3]],
                    'alt' => "Son o'qida chumoli 36 da turibdi",
                ]),
                self::slide('yigamiz', 'explain', 1, "O'nta birlik", 'lens', [
                    'lines' => ["10 ta birlik 1 ta o'nlik bo'ldi.", '`36 + 47 = 83`'],
                    'scene' => ['type' => 'blocks', 'a' => 36, 'b' => 47, 'sign' => '+'],
                    'alt' => "O'nlik va birlik ustunlarida 36 va 47",
                ]),
                self::slide('qadamlar', 'steps', 1, "O'qda ayiramiz", 'stream', [
                    'steps' => [
                        ['text' => 'Avval 10 ga yetib olamiz.', 'math' => '14 − 4 = 10', 'at' => 1],
                        ['text' => 'Keyin yana 3 ta olamiz.', 'math' => '10 − 3 = 7', 'at' => 2],
                        ['text' => 'Yozamiz.', 'math' => '14 − 7 = 7'],
                    ],
                    'scene' => ['type' => 'line', 'min' => 0, 'max' => 20, 'tick' => 1, 'label' => 5, 'from' => 14, 'jumps' => [-4, -3]],
                    'alt' => "Son o'qida 14 dan orqaga ikki sakrash",
                ]),
                self::slide('xato', 'mistake', 1, 'Xatoni toping', 'teacher', [
                    'text' => 'Kimdir shoshib ayirdi.',
                    'wrong' => '13 − 5 = 9',
                    'right' => '13 − 5 = 8',
                    'why' => 'Avval 3 ta, keyin yana 2 ta olamiz.',
                    'scene' => ['type' => 'frame', 'a' => 13, 'b' => 5, 'sign' => '−', 'way' => 'parts'],
                    'alt' => 'Ikki idishda 13 ta shar, 5 tasi olingan',
                ]),
                self::slide('ochamiz', 'build', 1, "O'nlikni ochamiz", 'stream', [
                    'text' => '`52 − 27 = ?`',
                    'scene' => ['type' => 'blocks', 'a' => 52, 'b' => 27, 'sign' => '−'],
                    'alt' => "5 ta o'nlik va 2 ta birlik",
                    'why' => "Bitta o'nlikni ochdik: `12 − 7 = 5`, `40 − 20 = 20`.",
                ]),
                self::slide('sakraymiz', 'build', 1, 'Sakrab boramiz', 'lens', [
                    'text' => '`47 + 29 = ?` Avval 30 qadam, keyin 1 qadam orqaga.',
                    'scene' => ['type' => 'line', 'min' => 0, 'max' => 100, 'tick' => 1, 'label' => 10, 'from' => 47, 'jumps' => [30, -1], 'unit' => 'sm'],
                    'alt' => "Son o'qida 47 dan boshlanadigan yo'l",
                    'why' => '`47 + 30 − 1 = 76`',
                ]),
                self::slide('tasma', 'build', 1, 'Tasma chizamiz', 'stream', [
                    'text' => 'Zuhrada 18 ta munchoq bor, Umidada 7 ta ortiq. Ikkalasida nechta?',
                    'scene' => ['type' => 'bar', 'model' => 'more', 'a' => 18, 'by' => 7, 'ask' => 'both', 'names' => ['Zuhra', 'Umida']],
                    'alt' => 'Ikkita tasma: 18 va undan 7 ta uzunroq',
                    'why' => '`18 + 25 = 43`',
                ]),
                self::slide('marta', 'build', 1, 'Necha marta?', 'lens', [
                    'text' => "Qizil tasma 6 sm, ko'ki undan 4 marta uzun.",
                    'scene' => ['type' => 'bar', 'model' => 'times', 'one' => 6, 'times' => 4, 'ask' => 'second', 'names' => ['Qizil', "Ko'k"]],
                    'alt' => "Ikkita tasma, ikkinchisi to'rt marta uzun",
                    'why' => '`6 · 4 = 24`',
                ]),
                self::slide('yasaymiz', 'build', 1, 'Sonni yasaymiz', 'stream', [
                    'text' => '204 sonini yasang.',
                    'scene' => ['type' => 'blocks', 'a' => 204],
                    'alt' => "Yuzlik, o'nlik va birlik ustunlari",
                    'why' => "O'nlik yo'q, shuning uchun 0 yozamiz.",
                ]),
                self::slide('sakrash', 'steps', 1, 'Uchtadan sakraymiz', 'stream', [
                    'steps' => [['text' => 'Har sakrash 3 qadam.'], ['text' => 'Ikki marta sakradik.'], ['text' => 'Hammasi.', 'math' => '3 · 5 = 15']],
                    'scene' => ['type' => 'jumps', 'to' => 15, 'step' => 3, 'max' => 18],
                    'alt' => "Son o'qida beshta teng sakrash",
                ]),
                self::slide('savol', 'quiz', 2, 'Toping', 'teacher', [
                    'text' => '`26 + 38 = ?`',
                    'options' => [['text' => '54', 'why' => "O'nlik unutildi."], ['text' => '64', 'correct' => true, 'why' => '`26 + 38 = 64`']],
                ]),
                self::slide('mashq', 'practice', 2, 'Daftarda', 'notebook', ['items' => [['text' => '`45 + 17 = ?`', 'answer' => '45 + 17 = 62']]]),
                self::slide('tekshiruv', 'cards', 2, 'Yana bir bor', 'lens', [
                    'text' => 'Javobini ayting, keyin kartani oching.',
                    'items' => array_map(fn (array $pair): array => ['text' => "`{$pair[0]} + {$pair[1]} = ?`", 'answer' => (string) array_sum($pair)], [[9, 4], [7, 8], [6, 5], [9, 9], [8, 3], [7, 6], [5, 8], [4, 7]]),
                ]),
                self::slide('yakun', 'finish', 2, 'Xulosa', 'finish', ['items' => ["10 ta birlik 1 ta o'nlik bo'ladi."], 'homework' => ['`38 + 25 = ?`']]),
            ],
        ];

        if ($break !== null) {
            $break($lesson);
        }

        return $lesson;
    }

    /**
     * @return array<string, mixed>
     */
    public static function tools(?Closure $break = null): array
    {
        $lesson = self::document();
        $lesson['source'] = 'lesson-uz-g2-jonli-asboblar';
        $lesson['slug'] = self::TOOLS_SLUG;
        $lesson['title'] = 'Jonli asboblar';
        array_splice($lesson['slides'], 2, 11, [
            self::slide('ulashish', 'build', 0, 'Teng ulashamiz', 'stream', [
                'text' => "36 ta yong'oqni 6 ta likopchaga teng ulashing. `36 : 6 = ?`",
                'scene' => ['type' => 'share', 'total' => 36, 'plates' => 6, 'item' => 'walnut'],
                'alt' => "36 ta yong'oq va 6 ta bo'sh likopcha",
                'why' => '`36 : 6 = 6`',
            ]),
            self::slide('guldonlar', 'steps', 1, 'Guldonlarga teng', 'stream', [
                'steps' => [
                    ['text' => 'Har guldonga bittadan.', 'math' => '8 − 2 = 6', 'at' => 2],
                    ['text' => 'Aylana-aylana tarqatamiz.', 'at' => 4],
                    ['text' => 'Har birida 4 tadan.', 'math' => '8 : 2 = 4', 'at' => 6],
                ],
                'scene' => ['type' => 'share', 'total' => 8, 'plates' => 2, 'item' => 'flower'],
                'alt' => '8 ta gul va 2 ta guldon',
            ]),
            self::slide('suramiz', 'build', 1, "Noldan o'lchash", 'lens', [
                'text' => "Qalam 2 dan 8 gacha yotibdi. Chizg'ichni to'g'rilab o'lchang.",
                'scene' => ['type' => 'ruler', 'from' => 2, 'to' => 8, 'max' => 9, 'way' => 'zero'],
                'alt' => "Chizg'ich ustida qalam 2 dan 8 gacha yotibdi",
                'why' => '`8 − 2 = 6`',
            ]),
            self::slide('oraliqlar', 'build', 1, 'Necha bo\'lak bor', 'stream', [
                'text' => 'Qalam 5 dan boshlangan. Oraliqlarini bosib sanang.',
                'scene' => ['type' => 'ruler', 'from' => 5, 'to' => 9, 'max' => 11, 'way' => 'count'],
                'alt' => "Chizg'ich ustida qalam 5 dan 9 gacha yotibdi",
                'why' => '`9 − 5 = 4`',
            ]),
            self::slide('tarozi', 'build', 1, 'Ikki palla baravar', 'lens', [
                'text' => "Chap pallaga kubik qo'shib, tarozini tenglang.",
                'scene' => ['type' => 'scale', 'left' => [6, 'x'], 'right' => [5, 4]],
                'alt' => 'Tarozi: chapda 6 ta kubik, o\'ngda 5 va 4 ta',
                'why' => '`6 + 3 = 5 + 4`',
            ]),
            self::slide('belgi', 'think', 1, 'Qaysi belgi?', 'lens', [
                'text' => 'Tarozi qaysi tomonga og\'di?',
                'answer' => '`7 + 2 > 8`',
                'scene' => ['type' => 'scale', 'left' => [7, 2], 'right' => [8]],
                'alt' => 'Tarozi: chapda 7 va 2 ta kubik, o\'ngda 8 ta',
            ]),
            self::slide('soat', 'build', 1, 'Milni buramiz', 'stream', [
                'text' => 'Kino 11:40 da boshlanib, 35 minut davom etadi. Milni oxirigacha buring.',
                'scene' => ['type' => 'clock', 'from' => '11:40', 'to' => '12:15'],
                'alt' => "Soat 11:40 ni ko'rsatyapti",
                'why' => '20 minutdan keyin 12:00, yana 15 minutdan keyin 12:15.',
            ]),
            self::slide('vaqt', 'think', 1, 'Soat necha?', 'lens', [
                'text' => 'Kichik mil 5 ga yaqin. Soat nechani ko\'rsatyapti?',
                'answer' => '4:50. 5 hali kelmagan.',
                'scene' => ['type' => 'clock', 'from' => '4:50'],
                'alt' => 'Soatda kichik mil 5 ga yaqin, katta mil 10 da',
            ]),
            self::slide('xonalar', 'build', 1, 'Metrga o\'tkazamiz', 'stream', [
                'text' => '6 km 70 m necha metr? Har xonaga raqam tanlang.',
                'scene' => ['type' => 'places', 'big' => 6, 'small' => 70, 'units' => 'km m'],
                'alt' => 'Ming, yuz, o\'n va bir xonali bo\'sh jadval',
                'why' => '`6000 + 70 = 6070`',
            ]),
        ]);

        if ($break !== null) {
            $break($lesson);
        }

        return $lesson;
    }

    /**
     * @return array<string, mixed>
     */
    public static function second(?Closure $break = null): array
    {
        $lesson = [
            'source' => 'lesson-uz-g4-jonli-qismlar',
            'slug' => self::SECOND_SLUG,
            'grade' => 4,
            'title' => 'Jonli qismlar',
            'slides' => [
                self::slide('muqova', 'cover', 0, 'Jonli qismlar', 'cover', ['text' => 'Qismlar va kataklar']),
                self::slide('ulush', 'build', 0, 'Olcha ulashamiz', 'stream', [
                    'text' => '15 ta olchani 3 ta teng qismga ulashing. Ikki qismini oling.',
                    'scene' => ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 3, 'k' => 2]], 'ask' => 'shade', 'of' => 15],
                    'alt' => '3 ta teng qismli tasma va 15 ta olcha',
                    'why' => '`15 : 3 · 2 = 10`',
                ]),
                self::slide('qoshish', 'build', 0, "Ikki rangda bo'yaymiz", 'lens', [
                    'text' => "8 ta qismdan avval 3 tasini, keyin 2 tasini bo'yang.",
                    'scene' => ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 8, 'k' => 3, 'more' => 2]], 'ask' => 'add'],
                    'alt' => "8 ta teng qismli bo'sh tasma",
                    'why' => '`3/8 + 2/8 = 5/8`',
                ]),
                self::slide('taqqoslash', 'build', 0, 'Ikkita doira', 'stream', [
                    'text' => "Doiralarni bo'yang va taqqoslang.",
                    'scene' => ['type' => 'parts', 'shape' => 'circle', 'rows' => [['n' => 3, 'k' => 2], ['n' => 7, 'k' => 2]], 'ask' => 'compare'],
                    'alt' => "Ikkita bir xil doira: biri 3 ga, biri 7 ga bo'lingan",
                    'why' => "`2/3 > 2/7`. Bo'lak kam bo'lsa, har biri katta.",
                ]),
                self::slide('ayirish', 'steps', 1, 'Qismlarni olamiz', 'lens', [
                    'steps' => [['text' => 'Beshta qismdan ikkitasini olamiz.', 'at' => 2], ['text' => "To'qqizdan uch qism qoldi.", 'math' => '5/9 − 2/9 = 3/9', 'at' => 3]],
                    'scene' => ['type' => 'parts', 'shape' => 'strip', 'rows' => [['n' => 9, 'k' => 5, 'less' => 2]], 'ask' => 'take'],
                    'alt' => "9 ta qismli tasma, 5 tasi bo'yalgan",
                ]),
                self::slide('kvadrat', 'build', 1, "Kvadratda ko'ramiz", 'stream', [
                    'text' => "0,6 va 0,45 ni bo'yang.",
                    'scene' => ['type' => 'hundred', 'a' => '0,6', 'b' => '0,45'],
                    'alt' => 'Ikkita kvadrat, har birida 100 ta katak',
                    'why' => '`0,6 > 0,45`',
                ]),
                self::slide('yuza', 'build', 1, 'Gilam yozamiz', 'lens', [
                    'text' => "Bo'yi 7 dm, eni 4 dm.",
                    'scene' => ['type' => 'grid', 'w' => 7, 'h' => 4, 'show' => 'area', 'unit' => 'dm'],
                    'alt' => "Bo'yi 7, eni 4 detsimetr to'rtburchak",
                    'why' => '`7 · 4 = 28`',
                ]),
                self::slide('atrof', 'explain', 1, 'Atrofidan yuramiz', 'lens', [
                    'lines' => ["To'rttala tomonni qo'shamiz.", '`(6 + 2) · 2 = 16`'],
                    'scene' => ['type' => 'grid', 'w' => 6, 'h' => 2, 'show' => 'around', 'unit' => 'cm'],
                    'alt' => "Bo'yi 6, eni 2 santimetr to'rtburchak",
                ]),
                self::slide('burchak', 'build', 1, "Burchak qilib bo'lamiz", 'stream', [
                    'text' => '`721 : 7 = ?`',
                    'scene' => ['type' => 'division', 'a' => 721, 'b' => 7],
                    'alt' => "721 ni 7 ga burchak qilib bo'lish",
                    'why' => '`721 : 7 = 103`',
                ]),
                self::slide('qoldiq', 'mistake', 1, 'Nol qayerda?', 'teacher', [
                    'text' => 'Bitta raqam tushib qolgan.',
                    'wrong' => '619 : 6 = 13 (qold. 1)',
                    'right' => '619 : 6 = 103 (qold. 1)',
                    'why' => "Bitta o'nlik 6 ga yetmaydi, nol kerak.",
                    'scene' => ['type' => 'division', 'a' => 619, 'b' => 6],
                    'alt' => "619 ni 6 ga burchak qilib bo'lish",
                ]),
                self::slide('yaxlitlash', 'build', 1, 'Qaysi yuzlik yaqin?', 'lens', [
                    'text' => '268 ni yuzliklargacha yaxlitlang.',
                    'scene' => ['type' => 'round', 'n' => 268, 'to' => 100],
                    'alt' => "200 dan 300 gacha son o'qi",
                    'why' => '`300 − 268 = 32`',
                ]),
                self::slide('orta', 'think', 1, "Aynan o'rtada", 'lens', [
                    'text' => '250 ni yuzliklargacha yaxlitlasak-chi?',
                    'answer' => "Kelishilgan: yuqoriga, ya'ni 300.",
                    'scene' => ['type' => 'round', 'n' => 250, 'to' => 100],
                    'alt' => "200 dan 300 gacha son o'qi, o'rtasi belgilangan",
                ]),
                self::slide('savol', 'quiz', 2, 'Toping', 'teacher', [
                    'text' => '`408 : 4 = ?`',
                    'options' => [['text' => '12', 'why' => "O'rtadagi nol unutildi."], ['text' => '102', 'correct' => true, 'why' => '`408 : 4 = 102`']],
                ]),
                self::slide('mashq', 'practice', 2, 'Daftarda', 'notebook', ['items' => [['text' => '`505 : 5 = ?`', 'answer' => '505 : 5 = 101']]]),
                self::slide('yakun', 'finish', 2, 'Xulosa', 'finish', ['items' => ["Nol o'z xonasini saqlaydi."], 'homework' => ['`309 : 3 = ?`']]),
            ],
        ] + self::document();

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
     * @return list<string>
     */
    public static function pictures(): array
    {
        return array_map(fn (string $key): string => "orchard-{$key}-v1.webp", array_keys(self::ART));
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private static function slide(string $id, string $kind, int $section, string $title, string $art, array $content): array
    {
        return ['id' => $id, 'kind' => $kind, 'section' => $section, 'title' => $title, 'art' => "jonli-{$art}", ...$content];
    }
}
