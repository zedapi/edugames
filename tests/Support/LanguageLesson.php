<?php

namespace Tests\Support;

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Services\Lessons\LessonCatalog;
use Closure;
use Illuminate\Support\Str;

final class LanguageLesson
{
    public const BASE = 'lesson-uz-g3-namuna';

    public const GAME = 'lesson-%s-g3-sample';

    public const WORDS = [
        'ru' => ['Пробный урок', 'Урок написан только для проверки', ['Начало', 'Работа', 'Итог'], 'Дети за столом', 'Сколько здесь точек?', 'Мы посчитали точки.', 'Считаем вместе'],
        'en' => ['Trial lesson', 'This lesson is written only for a trial', ['Start', 'Work', 'End'], 'Children at a table', 'How many dots are here?', 'We counted the dots.', 'We count together'],
        'de' => ['Probestunde', 'Diese Stunde ist nur eine Probe', ['Anfang', 'Arbeit', 'Ende'], 'Kinder am Tisch', 'Wie viele Punkte sind hier?', 'Wir haben die Punkte gezählt.', 'Wir zählen zusammen'],
        'es' => ['Lección de prueba', 'Esta lección es solo una prueba', ['Inicio', 'Trabajo', 'Final'], 'Niños en la mesa', '¿Cuántos puntos hay aquí?', 'Contamos los puntos.', 'Contamos juntos'],
    ];

    /**
     * @return array<string, mixed>
     */
    public static function document(string $language, ?Closure $break = null): array
    {
        [$title, $summary, $sections, $alt, $ask, $told, $name] = self::WORDS[$language];
        $product = fn (int $size, int $times): string => $language === 'ru' ? "{$size} · {$times}" : "{$times} · {$size}";
        $slide = fn (string $id, string $kind, int $section, array $content): array => ['id' => $id, 'kind' => $kind, 'section' => $section, 'title' => $name, 'art' => 'one', ...$content];
        $lesson = [
            'format' => 1,
            'source' => "lesson-{$language}-g3-sample",
            'slug' => "sample-{$language}",
            'language' => $language,
            'subject' => 'matematika',
            'grade' => 3,
            ...($language === 'ru' ? ['quarter' => 2] : []),
            'minutes' => 30,
            'title' => $title,
            'summary' => "{$summary}.",
            'counterpart' => self::BASE,
            'sections' => $sections,
            'art' => ['one' => ['file' => InventedLesson::PICTURES[0], 'alt' => $alt, 'free' => [5, 5, 50, 80]]],
            'slides' => [
                $slide('cover', 'cover', 0, ['text' => $summary]),
                $slide('pile', 'think', 0, ['text' => $ask.' `14 : 4 = ?`', 'answer' => '`14 : 4 = 3 (qold. 2)`', 'scene' => ['type' => 'pile', 'total' => 14, 'item' => 'apple'], 'alt' => $alt]),
                $slide('groups', 'explain', 0, ['title' => '14 : 4', 'lines' => ['`14 : 4 = 3 (qold. 2)`'], 'scene' => ['type' => 'groups', 'total' => 14, 'size' => 4, 'made' => 3, 'item' => 'flower'], 'alt' => $alt.': `14 : 4 = 3 (qold. 2)`']),
                $slide('rule', 'rule', 1, ['math' => $product(4, 3).' + 2 = 14', 'lines' => [$told]]),
                $slide('grid', 'explain', 1, ['lines' => ['`'.$product(5, 3).' = 15 '.($language === 'ru' ? 'см²' : 'cm²').'`'], 'scene' => ['type' => 'grid', 'w' => 5, 'h' => 3, 'show' => 'area', 'unit' => 'cm'], 'alt' => $alt]),
                $slide('jumps', 'steps', 1, ['steps' => [['text' => $told], ['text' => $told, 'math' => '14 − 12 = 2']], 'scene' => ['type' => 'jumps', 'to' => 14, 'step' => 4, 'max' => 16], 'alt' => $alt]),
                $slide('quiz', 'quiz', 1, ['text' => $ask.' `22 : 5 = ?`', 'options' => [['text' => '4 (qold. 2)', 'correct' => true, 'why' => $told], ['text' => '3 (qold. 7)', 'why' => $told]]]),
                $slide('mistake', 'mistake', 2, ['text' => $told, 'wrong' => '11 : 3 = 2 (qold. 5)', 'right' => '11 : 3 = 3 (qold. 2)', 'why' => $told]),
                $slide('practice', 'practice', 2, ['items' => [['text' => '`25 : 7 = ?`', 'answer' => '25 : 7 = 3 (qold. 4)'], ['text' => '`33 : 8 = ?`', 'answer' => '33 : 8 = 4 (qold. 1)']]]),
                $slide('game', 'game', 2, ['text' => $told, 'game' => ['source' => sprintf(self::GAME, $language), 'questions' => 10]]),
                $slide('finish', 'finish', 2, ['items' => [$told], 'homework' => ['`34 : 8 = ?`']]),
            ],
        ];

        if ($break !== null) {
            $break($lesson);
        }

        return $lesson;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function create(string $language, string $slug, array $values = []): Lesson
    {
        $document = self::document($language);
        $lesson = Lesson::query()->create([
            'source' => "lesson-{$language}-{$slug}",
            'slug' => $slug,
            'language' => $language,
            'subject_id' => EducationSubject::query()->updateOrCreate(['slug' => 'matematika'], ['code' => 'matematika', 'name' => 'Matematika'])->getKey(),
            'grade_id' => EducationGrade::query()->firstOrCreate(['number' => 3], ['code' => 'g3', 'name' => '3-sinf'])->getKey(),
            'quarter' => $document['quarter'] ?? null,
            'title' => $document['title'].' '.$slug,
            'summary' => $document['summary'],
            'minutes' => 30,
            'slides_count' => count($document['slides']),
            'status' => Lesson::STATUS_PUBLISHED,
            'published_at' => now(),
            'document' => $document,
            'content_hash' => hash('sha256', $language.$slug.Str::random(4)),
            ...$values,
        ]);
        app(LessonCatalog::class)->forgetPublishedCount($language);

        return $lesson;
    }
}
