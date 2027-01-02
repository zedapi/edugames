<?php

namespace Tests\Support;

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Services\Lessons\LessonCatalog;

final class ListedLesson
{
    public const CLOSED = 'yopiqbelgi';

    public const CLOSED_NUMBER = 918273;

    public const OPEN = 'ochiqbelgi';

    public const COVERS = ['oak', 'pond', 'orchard', 'ship', 'courtyard', 'theatre', 'garden', 'square', 'winter', 'valley', 'crane', 'library'];

    /**
     * @param  array<string, mixed>  $values
     */
    public static function create(string $slug, array $values = [], int $grade = 3, string $subject = 'matematika', ?string $cover = 'orchard-cover-v1.webp'): Lesson
    {
        $names = ['matematika' => 'Matematika', 'ona_tili' => 'Ona tili', 'oqish_savodxonligi' => "O'qish savodxonligi"];
        $lesson = Lesson::query()->create([
            'source' => 'lesson-'.$slug,
            'slug' => $slug,
            'language' => 'uz',
            'subject_id' => EducationSubject::query()->updateOrCreate(['slug' => $subject], ['code' => $subject, 'name' => $names[$subject] ?? $subject])->getKey(),
            'grade_id' => EducationGrade::query()->firstOrCreate(['number' => $grade], ['code' => 'g'.$grade, 'name' => $grade.'-sinf'])->getKey(),
            'quarter' => 1,
            'title' => 'Sinov '.$slug,
            'summary' => 'Bu dars faqat sinov uchun yozilgan: '.$slug.'.',
            'minutes' => 40,
            'slides_count' => 9,
            'status' => Lesson::STATUS_PUBLISHED,
            'published_at' => now(),
            'document' => self::document($cover ?? 'yoq-rasm-v1.webp', $grade, $subject),
            'content_hash' => str_repeat('a', 64),
            ...$values,
        ]);
        app(LessonCatalog::class)->forgetPublishedCount($lesson->language);

        return $lesson;
    }

    /**
     * @return array<string, mixed>
     */
    public static function document(string $cover, int $grade, string $subject): array
    {
        $closed = self::CLOSED;
        $art = fn (string $name, string $file): array => ['file' => $file, 'alt' => $name.' rasm izohi', 'free' => [5, 5, 50, 80]];
        $slide = fn (int $number, string $kind, array $content): array => [
            'id' => $closed.'-id-'.$number,
            'kind' => $kind,
            'section' => 1,
            'title' => $closed.' sarlavha '.$number,
            'art' => $closed.'-rasm-'.$number,
            'notes' => $closed.' izoh '.$number,
            ...$content,
        ];
        $open = fn (int $number, string $kind, array $content): array => [
            'id' => self::OPEN.'-id-'.$number,
            'kind' => $kind,
            'section' => 0,
            'title' => self::OPEN.' '.$number,
            'art' => 'muqova',
            ...$content,
        ];
        $slides = [
            $open(1, 'cover', ['text' => 'Sinov matni']),
            $open(2, 'think', ['text' => 'Sinov savoli', 'answer' => 'Sinov javobi']),
            $open(3, 'goals', ['items' => ['Birinchi maqsad', 'Ikkinchi maqsad']]),
            $open(4, 'rule', ['math' => '4 + 2 = 6', 'lines' => ['Sinov qatori']]),
            $slide(5, 'explain', [
                'lines' => [$closed.' qator'],
                'scene' => ['type' => 'groups', 'total' => self::CLOSED_NUMBER, 'size' => self::CLOSED_NUMBER + 1, 'made' => self::CLOSED_NUMBER + 2],
                'alt' => $closed.' chizma',
            ]),
            $slide(6, 'quiz', [
                'text' => $closed.' savol',
                'options' => [['text' => $closed.' togri', 'correct' => true, 'why' => $closed.' sabab'], ['text' => $closed.' xato', 'why' => $closed.' sabab ikki']],
            ]),
            $slide(7, 'practice', ['items' => [['text' => $closed.' mashq', 'answer' => $closed.' javob']]]),
            $slide(8, 'game', ['text' => $closed." o'yin", 'game' => ['source' => $closed.'-toplam', 'questions' => 30]]),
            $slide(9, 'finish', ['items' => [$closed.' yakun'], 'homework' => [$closed.' uyga vazifa']]),
        ];

        return [
            'language' => 'uz',
            'grade' => $grade,
            'subject' => $subject,
            'sections' => ['Boshlash', 'Tushuntirish', 'Yakun'],
            'art' => [
                'muqova' => $art('muqova', $cover),
                ...array_combine(
                    array_map(fn (int $number): string => $closed.'-rasm-'.$number, range(5, 9)),
                    array_map(fn (int $number): array => $art($closed, $closed.'-fayl-'.$number.'-v1.webp'), range(5, 9)),
                ),
            ],
            'slides' => $slides,
        ];
    }

    /**
     * @return list<Lesson>
     */
    public static function twelve(): array
    {
        $places = [
            [1, 'matematika', 2, 11, "Sinov: yong'oqlarni sanaymiz"], [2, 'matematika', 3, 8, 'Sinov: teng sakrashlar'],
            [3, 'matematika', 2, 22, 'Sinov: savatlarga ulashamiz'], [4, 'matematika', 1, 2, 'Sinov: kema uchishga tayyor'],
            [1, 'ona_tili', 3, 7, 'Sinov: baland va past ovoz'], [2, 'ona_tili', 2, 16, 'Sinov: sahnada ikki rol'],
            [3, 'ona_tili', 1, 21, "Sinov: bog'dagi so'zlar oilasi"], [4, 'ona_tili', 1, 35, 'Sinov: maydondagi hangoma'],
            [1, 'oqish_savodxonligi', 3, 6, "Sinov: qorli o'rmonda sayr"], [2, 'oqish_savodxonligi', 3, 2, "Sinov: do'stlar yo'lda"],
            [3, 'oqish_savodxonligi', 1, 14, 'Sinov: osmondan qaraymiz'], [4, 'oqish_savodxonligi', 4, null, 'Sinov: kutubxonadagi sirli xat'],
        ];

        return array_map(fn (int $at): Lesson => self::create('sinov-'.($at + 1), [
            'title' => $places[$at][4],
            'quarter' => $places[$at][2],
            'position' => $places[$at][3],
            'summary' => 'Bu sinov darsi: bolalar rasmga qarab savolga javob beradi va birga tekshiradi.',
            'slides_count' => 9,
            'published_at' => now()->startOfDay()->subDays(abs($at - 1)),
        ], $places[$at][0], $places[$at][1], self::COVERS[$at].'-cover-v1.webp'), array_keys($places));
    }
}
