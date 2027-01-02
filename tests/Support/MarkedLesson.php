<?php

namespace Tests\Support;

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use RecursiveArrayIterator;
use RecursiveIteratorIterator;

final class MarkedLesson
{
    public const NUMBERS = [37, 39, 29, 23];

    private const CODES = ['kind', 'mode', 'type', 'item', 'on', 'source'];

    /** @var array<string, array{string, list<int|float>, 2?: string}> */
    private const PICTURES = [
        'cover' => ['Ikki bola daraxt tagida turibdi', [3, 8, 40, 78]],
        'table' => ["Tipratikan yog'och stol yonida", [3, 4, 64, 50]],
        'path' => ["Bolalar so'qmoqdan kelyapti", [44, 5, 53, 84]],
        'basket' => ["Bolalar savatlarni ko'tarib turibdi", [3, 5, 49, 84]],
        'board' => ["Qiz bo'sh doskani ko'rsatyapti", [10, 13.5, 47, 53], 'board'],
        'stream' => ['Tipratikan soydan sakrayapti', [38, 4, 59.5, 87]],
        'teacher' => ["O'qituvchi bola bilan gaplashyapti", [41.5, 4, 55.5, 87]],
        'ask' => ["Bolalar qo'l ko'taryapti", [50, 4, 47.5, 87]],
        'lens' => ['Tipratikan lupa bilan qarayapti', [38, 3, 59.5, 89]],
        'notebook' => ["Stolda bo'sh daftar varag'i", [16, 8, 67, 82], 'paper'],
        'pair' => ['Ikki bola bitta daftarga yozyapti', [3, 5, 45, 84]],
        'think' => ["Tipratikan to'nkada o'ylayapti", [41.5, 4, 55.5, 87]],
        'boat' => ["Qayiqlar ko'prik yonida turibdi", [3, 5, 50, 84]],
        'tug' => ['Ikki guruh arqon tortyapti', [20, 3, 60, 42]],
        'finish' => ['Bolalar xayrlashyapti', [3, 4, 44.5, 87]],
    ];

    /**
     * @return array<string, mixed>
     */
    public static function sums(): array
    {
        return self::document('matematika', 3, 'belgili-sonlar', 'Belgili sonlar', [
            self::slide('cover', 0, 'Belgili sonlar', 'cover', ['text' => 'Sonlar bilan sinov']),
            self::slide('think', 0, 'Sinab ko\'ring', 'table', [
                'text' => 'Stolda 14 ta narsa bor. 4 tadan ajratsak, nechta chiqadi?',
                'answer' => '3 ta guruh, 2 ta ortadi.',
                'scene' => ['type' => 'pile', 'total' => 14, 'item' => 'apple'],
                'alt' => "Stolda o'n to'rtta narsa sochilib yotibdi",
            ]),
            self::slide('goals', 0, 'Rejamiz', 'path', ['items' => ['Ajratamiz.', 'Sanaymiz.', 'Yana qaraymiz.']]),
            self::slide('explain', 0, "To'rttadan ajratamiz", 'table', [
                'lines' => ["Uchta to'la guruh chiqdi.", 'Ikkitasi ortib qoldi.'],
                'scene' => ['type' => 'groups', 'total' => 14, 'size' => 4, 'made' => 3, 'item' => 'apple'],
                'alt' => "Uchta guruhda to'rttadan narsa, yonida ikkita",
            ]),
            self::slide('rule', 1, 'Yozuvi', 'board', ['math' => '53 : 6 = 8 (qold. 5)', 'lines' => ['Birinchi qoida.', 'Ikkinchi qoida.']]),
            self::slide('steps', 1, "Chiziqda ko'ramiz", 'stream', [
                'steps' => [
                    ['text' => 'To\'qqiztadan sakraymiz.', 'at' => 1],
                    ['text' => "Yo'lni sanaymiz.", 'math' => '9 · 4 = 36', 'at' => 4],
                    ['text' => "Farqni ko'ramiz.", 'math' => '37 − 36 = 1'],
                ],
                'scene' => ['type' => 'jumps', 'to' => 37, 'step' => 9, 'max' => 39],
                'alt' => "Son o'qida to'rtta teng sakrash",
            ]),
            self::slide('explain', 1, 'Kartada chizamiz', 'teacher', [
                'lines' => ['Yettitadan sakraymiz.'],
                'scene' => ['type' => 'jumps', 'to' => 23, 'step' => 7, 'max' => 28],
                'alt' => "Son o'qida uchta teng sakrash",
            ]),
            self::slide('sort', 1, 'Tartiblang', 'basket', [
                'mode' => 'order',
                'text' => 'Kichigidan boshlab bosing.',
                'why' => 'Endi sonlar tartibda turibdi.',
                'items' => [['text' => '`51 − 9`'], ['text' => '`51 − 6`'], ['text' => '`51 − 2`'], ['text' => '`51 + 7`']],
            ]),
            self::slide('quiz', 1, 'Toping', 'ask', [
                'text' => '`58 : 7 = ?`',
                'options' => [
                    ['text' => '7 (qold. 9)', 'why' => 'Bunda ortgani katta.'],
                    ['text' => '8 (qold. 2)', 'correct' => true, 'why' => '`7 · 8 + 2 = 58`'],
                    ['text' => '8 (qold. 4)', 'why' => 'Bunda ortgani boshqa.'],
                    ['text' => '9 (qold. 5)', 'why' => 'Bunda guruh ortiqcha.'],
                ],
            ]),
            self::slide('mistake', 1, 'Xato qayerda?', 'lens', [
                'text' => "Kimdir shoshib bo'libdi.",
                'wrong' => '29 : 8 = 2 (qold. 13)',
                'right' => '29 : 8 = 3 (qold. 5)',
                'why' => 'Yana bitta guruh ajraladi.',
                'scene' => ['type' => 'groups', 'total' => 29, 'size' => 8, 'made' => 2, 'hint' => true],
                'alt' => 'Ikkita guruh va yana bitta punktir guruh',
            ]),
            self::slide('practice', 2, 'Mustaqil ish', 'notebook', ['items' => [
                ['text' => '`46 : 5 = ?`', 'answer' => '46 : 5 = 9 (qold. 1)'],
                ['text' => '`67 : 8 = ?`', 'answer' => '67 : 8 = 8 (qold. 3)'],
                ['text' => "Yetmish beshni to'qqizga bo'ling.", 'answer' => '75 : 9 = 8 (qold. 3)'],
            ]]),
            self::slide('task', 2, 'Birga ishlaymiz', 'pair', ['text' => 'Bir-biringizga misol bering va tekshiring.', 'minutes' => 2]),
            self::slide('quiz', 2, 'Qaysi biri?', 'think', [
                'text' => 'Qaysi son juft?',
                'options' => [
                    ['text' => '6107', 'why' => 'Bu toq son.'],
                    ['text' => '6408', 'correct' => true, 'why' => 'Bu juft son.'],
                    ['text' => '6713', 'why' => 'Bu ham toq son.'],
                ],
            ]),
            self::slide('think', 2, 'Hayotdan', 'boat', ['text' => 'Qirq besh kishi uchun yettita joyli nechta qayiq kerak?', 'answer' => 'Yettita qayiq kerak.']),
            self::slide('game', 2, "O'yin", 'tug', ['text' => "Endi ikki guruh bo'lib o'ynaymiz.", 'game' => ['source' => 'belgili-toplam', 'questions' => 11]]),
            self::slide('finish', 2, 'Xulosa', 'finish', ['items' => ['Ajratdik.', 'Sanadik.'], 'homework' => ['`69 : 7 = ?`', '`83 : 9 = ?`']]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function words(): array
    {
        return self::document('oqish_savodxonligi', 2, 'belgili-sozlar', "Belgili so'zlar", [
            self::slide('cover', 0, "Belgili so'zlar", 'cover', ['text' => 'Matn bilan sinov']),
            self::slide('think', 0, 'Bir taxmin qiling', 'think', ['text' => 'Yomg\'irda kim quvonadi?', 'answer' => 'Buni matndan bilamiz.']),
            self::slide('goals', 0, 'Rejamiz', 'path', ['items' => ["O'qiymiz.", 'Topamiz.']]),
            self::slide('explain', 0, 'Tinglang', 'basket', ['lines' => ["Matnni shoshmay o'qing."]]),
            self::slide('passage', 1, 'Hovlida', 'teacher', ['lines' => [
                'Hovliga iliq shamol keldi.',
                "Kulrang o'rdak ko'lmak yonida to'xtadi.",
                'Jajji kuchukcha ayvonga yugurdi.',
            ]]),
            self::slide('rule', 1, 'Qarang', 'board', ['example' => 'iliq shamol, jajji kuchukcha', 'lines' => ["Bu so'zlar belgini bildiradi."]]),
            self::slide('steps', 1, 'Belgini topamiz', 'stream', ['steps' => [
                ['text' => 'Nomni aytamiz.', 'example' => "o'rdak"],
                ['text' => 'Savol beramiz.', 'example' => "qanday o'rdak?"],
            ]]),
            self::slide('sort', 1, 'Joylang', 'ask', [
                'mode' => 'baskets',
                'text' => "So'zni bosing, keyin savatni.",
                'baskets' => ['Kim yoki nima', 'Qanday'],
                'items' => [
                    ['text' => 'kuchukcha', 'to' => 0], ['text' => 'iliq', 'to' => 1], ['text' => 'shamol', 'to' => 0],
                    ['text' => 'kulrang', 'to' => 1], ['text' => 'jajji', 'to' => 1],
                ],
            ]),
            self::slide('sort', 1, 'Juftini toping', 'pair', [
                'mode' => 'pairs',
                'text' => 'Chapdagisini bosing, keyin juftini.',
                'why' => 'Juftlar matndagidek.',
                'items' => [
                    ['text' => 'bulut', 'match' => 'osmonda'],
                    ['text' => 'baliq', 'match' => 'suvda'],
                    ['text' => 'ildiz', 'match' => 'yerda'],
                ],
            ]),
            self::slide('sort', 1, 'Avval nima?', 'boat', [
                'mode' => 'order',
                'text' => 'Voqealarni tartib bilan bosing.',
                'why' => 'Xuddi shunday.',
                'items' => [['text' => 'Shabada esdi.'], ['text' => "Parranda to'xtadi."], ['text' => 'It chopdi.']],
            ]),
            self::slide('quiz', 2, 'Qatorni izlang', 'lens', [
                'text' => "Ko'lmak yonida kim to'xtadi?",
                'options' => [
                    ['text' => 'Mushuk', 'why' => "Mushuk haqida gap yo'q."],
                    ['text' => "O'rdakcha", 'correct' => true, 'why' => 'Uni gapdan bilamiz.'],
                    ['text' => 'Qo\'zichoq', 'why' => "Bunday qahramon yo'q."],
                ],
                'proof' => ['slide' => 'zq-passage-5', 'line' => 2],
            ]),
            self::slide('mistake', 2, 'Yozuvni tuzating', 'table', ['text' => 'Yozuvda xato bor.', 'wrong' => 'Ilik havo', 'right' => 'Iliq havo', 'why' => 'Oxirida boshqa harf turadi.']),
            self::slide('practice', 2, 'Daftarda', 'notebook', ['items' => [
                ['text' => 'Shamol qanday edi?', 'answer' => 'U iliq edi, deb yozamiz.'],
                ['text' => 'Kuchukcha qayerga chopdi?', 'answer' => 'Ayvon tomonga.'],
            ]]),
            self::slide('task', 2, 'Navbat bilan', 'cover', ['text' => "Birga o'qing.", 'minutes' => 3]),
            self::slide('finish', 2, 'Xulosa', 'finish', ['items' => ["Matnni o'qidik."], 'homework' => ["Uydagilarga so'zlab bering."]]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function crowded(): array
    {
        $document = self::sums();
        $document['slides'][4]['lines'] = array_fill(0, 3, str_repeat('uzun qator ', 11));

        return $document;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    public static function closed(array $document, int $open): array
    {
        $shown = array_column(array_slice($document['slides'], 0, $open), 'art');
        $texts = [];

        foreach (array_diff_key($document['art'], array_flip($shown)) as $key => $picture) {
            $texts = [...$texts, (string) $key, $picture['alt'], $picture['file']];
        }

        $leaves = new RecursiveIteratorIterator(new RecursiveArrayIterator(array_slice($document['slides'], $open)));

        foreach ($leaves as $key => $leaf) {
            if (is_string($leaf) && ! in_array($key, [...self::CODES, 'art'], true)) {
                $texts[] = $leaf;
            }
        }

        return $texts;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $values
     */
    public static function store(array $document, array $values = []): Lesson
    {
        $subject = EducationSubject::query()->firstOrCreate(
            ['slug' => $document['subject']],
            ['code' => $document['subject'], 'name' => $document['subject']],
        );

        return Lesson::query()->create([
            ...array_intersect_key($document, array_flip(['source', 'slug', 'language', 'quarter', 'title', 'summary', 'minutes'])),
            'subject_id' => $subject->getKey(),
            'grade_id' => EducationGrade::query()->where('number', $document['grade'])->sole()->getKey(),
            'slides_count' => count($document['slides']),
            'document' => $document,
            'content_hash' => hash('sha256', (string) json_encode($document)),
            'status' => Lesson::STATUS_PUBLISHED,
            'published_at' => now(),
            ...$values,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $slides
     * @return array<string, mixed>
     */
    private static function document(string $subject, int $grade, string $slug, string $title, array $slides): array
    {
        $count = 0;
        $art = [];

        foreach ($slides as $index => &$slide) {
            $slide['id'] = 'zq-'.$slide['kind'].'-'.($index + 1);
            $picture = $slide['art'];
            $slide['art'] = "zq-{$picture}";
            $art["zq-{$picture}"] = array_filter([
                'file' => "orchard-{$picture}-v1.webp",
                'alt' => self::PICTURES[$picture][0].' zq'.(++$count),
                'free' => self::PICTURES[$picture][1],
                'on' => self::PICTURES[$picture][2] ?? null,
            ]);
            self::mark($slide, $count);
        }

        return [
            'format' => 1,
            'source' => "lesson-uz-g{$grade}-{$slug}",
            'slug' => $slug,
            'language' => 'uz',
            'subject' => $subject,
            'grade' => $grade,
            'quarter' => 1,
            'minutes' => 40,
            'title' => $title,
            'summary' => 'Bu dars faqat sinov uchun yozilgan.',
            'sections' => ['Boshlanish', 'Mavzu', 'Yakun'],
            'art' => $art,
            'slides' => $slides,
        ];
    }

    /**
     * @param  array<string, mixed>  $slide
     */
    private static function mark(array &$slide, int &$count): void
    {
        array_walk_recursive($slide, function (mixed &$text, string|int $key) use (&$count): void {
            $plain = is_string($text) && ! in_array($key, [...self::CODES, 'id', 'art', 'slide'], true);

            if ($plain && preg_match('/\d/', $text) !== 1) {
                $text .= ' zq'.(++$count);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private static function slide(string $kind, int $section, string $title, string $art, array $content): array
    {
        return ['id' => '', 'kind' => $kind, 'section' => $section, 'title' => $title, 'art' => $art, 'notes' => 'Eslatma', ...$content];
    }
}
