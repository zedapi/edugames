<?php

namespace Database\Seeders;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BlogDemoSeeder extends Seeder
{
    private const CATEGORY_KEY = 'demo-education-ai-news';

    private const AUTHOR_EMAIL = 'blog-demo-author@edugames.uz';

    public function run(): void
    {
        $author = $this->author();
        $categories = $this->categories($author);

        foreach ($this->posts() as $index => $post) {
            foreach ($post['translations'] as $locale => $translation) {
                $content = $translation['content'];
                $cover = ($index % 2 === 0)
                    ? $this->cover($author, $locale, $post['key'], $index)
                    : null;

                $record = BlogPost::query()->firstOrNew([
                    'translation_key' => $post['key'],
                    'locale' => $locale,
                ]);

                if (! $record->exists) {
                    $record->public_id = (string) Str::ulid();
                }

                $record->forceFill([
                    'author_id' => $author->getKey(),
                    'category_id' => $categories[$locale]?->getKey(),
                    'title' => $translation['title'],
                    'slug' => $translation['slug'],
                    'excerpt' => $translation['excerpt'],
                    'content' => $content,
                    'cover_image_media_id' => $cover?->getKey(),
                    'views_count' => 0,
                    'is_featured' => $index === 0,
                    'is_published' => true,
                    'published_at' => now()->subDays(4 - $index),
                    'meta_title' => $translation['title'],
                    'meta_description' => $translation['excerpt'],
                    'reading_time_minutes' => $this->readingTime($content),
                ])->save();
            }
        }
    }

    private function author(): User
    {
        $author = User::query()->firstOrCreate([
            'email' => self::AUTHOR_EMAIL,
        ], [
            'name' => 'EduGames Demo Editor',
            'username' => 'edugames-demo-editor',
            'locale' => 'uz',
            'registered_via' => 'email',
            'password' => Str::password(32),
        ]);

        $author->forceFill([
            'is_ban' => false,
            'is_verified' => true,
            'email_verified_at' => $author->email_verified_at ?: now(),
        ])->save();

        return $author;
    }

    /**
     * @return array<string, BlogCategory>
     */
    private function categories(User $author): array
    {
        $rows = [
            'uz' => ['title' => "Ta'lim va AI yangiliklari", 'slug' => 'talim-ai-yangiliklari', 'description' => "Maktab, raqamli ta'lim va sun'iy intellekt haqida qisqa xabarlar."],
            'en' => ['title' => 'Education and AI News', 'slug' => 'education-ai-news', 'description' => 'Short updates about schools, digital learning, and artificial intelligence.'],
            'ru' => ['title' => 'Новости образования и ИИ', 'slug' => 'education-ai-news-ru', 'description' => 'Короткие заметки о школе, цифровом обучении и искусственном интеллекте.'],
            'de' => ['title' => 'Bildung und KI News', 'slug' => 'bildung-ki-news', 'description' => 'Kurze Meldungen zu Schule, digitalem Lernen und künstlicher Intelligenz.'],
            'es' => ['title' => 'Noticias de educación e IA', 'slug' => 'educacion-ia-noticias', 'description' => 'Actualizaciones breves sobre escuela, aprendizaje digital e inteligencia artificial.'],
        ];

        $categories = [];

        foreach ($rows as $locale => $row) {
            $category = BlogCategory::query()->firstOrNew([
                'translation_key' => self::CATEGORY_KEY,
                'locale' => $locale,
            ]);

            if (! $category->exists) {
                $category->public_id = (string) Str::ulid();
            }

            $category->forceFill([
                'created_by_id' => $author->getKey(),
                'title' => $row['title'],
                'slug' => $row['slug'],
                'description' => $row['description'],
                'image_media_id' => null,
                'sort_order' => 10,
                'is_active' => true,
            ])->save();

            $categories[$locale] = $category;
        }

        return $categories;
    }

    private function cover(User $author, string $locale, string $postKey, int $index): MediaAsset
    {
        $binary = base64_decode($index === 0
            ? 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lY8ScwAAAABJRU5ErkJggg=='
            : 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==', true);

        if ($binary === false) {
            throw new \RuntimeException('Demo cover image could not be decoded.');
        }

        $path = "blog/demo/{$postKey}-{$locale}.png";

        Storage::disk('public')->put($path, $binary);

        return MediaAsset::query()->updateOrCreate([
            'disk' => 'public',
            'path' => $path,
        ], [
            'user_id' => $author->getKey(),
            'original_name' => "{$postKey}-{$locale}.png",
            'mime_type' => 'image/png',
            'size_bytes' => strlen($binary),
            'kind' => 'blog-cover',
            'metadata' => ['width' => 1, 'height' => 1, 'demo' => true],
        ]);
    }

    /**
     * @return array<int, array{key: string, translations: array<string, array{title: string, slug: string, excerpt: string, content: string}>}>
     */
    private function posts(): array
    {
        return [
            [
                'key' => 'demo-ai-lesson-plan',
                'translations' => [
                    'uz' => ['title' => 'AI yordamida dars rejasini tezroq tayyorlash', 'slug' => 'ai-yordamida-dars-rejasi', 'excerpt' => "O'qituvchi mavzu, sinf va maqsadni kiritsa, AI asosiy bosqichlarni tartiblab beradi.", 'content' => "<p>Sun'iy intellekt dars rejasini tayyorlashda qora ishni kamaytiradi: kirish savoli, mashq, mustahkamlash va uy vazifasi bir oqimga joylanadi.</p><p>Demo maqola sinov uchun yozilgan, lekin undagi g'oya amaliy: AI tayyor javob emas, o'qituvchi uchun tezkor yordamchi bo'lib ishlaydi.</p>"],
                    'en' => ['title' => 'Faster Lesson Planning With AI', 'slug' => 'faster-lesson-planning-with-ai', 'excerpt' => 'A teacher can enter the topic, grade, and goal while AI drafts the lesson flow.', 'content' => '<p>Artificial intelligence can reduce the routine work of preparing lesson plans by arranging warmups, practice, review, and homework into one clear flow.</p><p>This demo post is test content, but the idea is practical: AI is not the final answer, it is a fast planning assistant for teachers.</p>'],
                    'ru' => ['title' => 'Быстрое планирование урока с ИИ', 'slug' => 'bystroe-planirovanie-uroka-s-ii', 'excerpt' => 'Учитель задает тему, класс и цель, а ИИ помогает собрать ход занятия.', 'content' => '<p>Искусственный интеллект помогает сократить рутинную подготовку: вступительный вопрос, практика, закрепление и домашнее задание складываются в понятный план.</p><p>Это демонстрационная запись для тестирования, но идея прикладная: ИИ не заменяет учителя, а ускоряет подготовку.</p>'],
                    'de' => ['title' => 'Unterricht schneller mit KI planen', 'slug' => 'unterricht-schneller-mit-ki-planen', 'excerpt' => 'Lehrkräfte geben Thema, Klasse und Ziel ein, KI ordnet daraus einen Stundenablauf.', 'content' => '<p>Künstliche Intelligenz kann Routinearbeit in der Unterrichtsplanung reduzieren, indem Einstieg, Übung, Sicherung und Hausaufgabe zu einem Ablauf werden.</p><p>Dieser Demo-Beitrag dient dem Testen, beschreibt aber eine reale Idee: KI ersetzt nicht die Lehrkraft, sondern beschleunigt die Vorbereitung.</p>'],
                    'es' => ['title' => 'Planificar clases más rápido con IA', 'slug' => 'planificar-clases-mas-rapido-con-ia', 'excerpt' => 'El docente escribe tema, grado y objetivo, y la IA propone una secuencia de clase.', 'content' => '<p>La inteligencia artificial puede reducir tareas repetitivas al ordenar pregunta inicial, práctica, repaso y tarea en una secuencia clara.</p><p>Esta entrada es contenido de prueba, pero la idea es útil: la IA no sustituye al docente, funciona como asistente de preparación.</p>'],
                ],
            ],
            [
                'key' => 'demo-digital-assess',
                'translations' => [
                    'uz' => ['title' => "Raqamli baholash o'quvchiga tezroq fikr bildiradi", 'slug' => 'raqamli-baholash-tezkor-fikr', 'excerpt' => "Onlayn testlar natijani darhol ko'rsatib, qayta mashq qilish uchun aniq yo'nalish beradi.", 'content' => "<p>Raqamli baholashning eng katta foydasi tezkor fikr-mulohaza: o'quvchi xatoni kutib o'tirmaydi, keyingi mashqni shu zahoti tanlay oladi.</p><p>O'qituvchi uchun esa umumiy sinf holatini ko'rish, ko'p xato qilingan mavzuni ajratish va keyingi darsni moslash osonlashadi.</p>"],
                    'en' => ['title' => 'Digital Assessment Gives Learners Faster Feedback', 'slug' => 'digital-assessment-faster-feedback', 'excerpt' => 'Online checks show results immediately and point learners toward targeted practice.', 'content' => '<p>The strongest benefit of digital assessment is quick feedback. Learners do not wait long to see mistakes and can move straight into focused practice.</p><p>For teachers, the same data makes it easier to see class trends, spot difficult topics, and adjust the next lesson.</p>'],
                    'ru' => ['title' => 'Цифровое оценивание быстрее возвращает обратную связь', 'slug' => 'cifrovoe-ocenivanie-bystraja-obratnaja-svjaz', 'excerpt' => 'Онлайн-проверки сразу показывают результат и подсказывают, что повторить.', 'content' => '<p>Главное преимущество цифрового оценивания - быстрая обратная связь. Ученик сразу видит ошибку и может перейти к нужной практике.</p><p>Учителю такие данные помогают увидеть картину класса, найти сложные темы и точнее спланировать следующий урок.</p>'],
                    'de' => ['title' => 'Digitale Bewertung gibt schnelleres Feedback', 'slug' => 'digitale-bewertung-schnelleres-feedback', 'excerpt' => 'Online-Aufgaben zeigen Ergebnisse sofort und weisen den Weg zu gezielter Übung.', 'content' => '<p>Der größte Vorteil digitaler Bewertung ist schnelles Feedback. Lernende sehen Fehler direkt und können sofort gezielt weiterüben.</p><p>Lehrkräfte erkennen zugleich Muster in der Klasse, finden schwierige Themen und passen die nächste Stunde besser an.</p>'],
                    'es' => ['title' => 'La evaluación digital da retroalimentación más rápida', 'slug' => 'evaluacion-digital-retroalimentacion-rapida', 'excerpt' => 'Las pruebas en línea muestran resultados al momento y orientan la práctica.', 'content' => '<p>El mayor beneficio de la evaluación digital es la retroalimentación inmediata. El estudiante ve el error pronto y puede practicar justo lo que necesita.</p><p>Para el docente, esos datos ayudan a ver tendencias del grupo, detectar temas difíciles y ajustar la siguiente clase.</p>'],
                ],
            ],
            [
                'key' => 'demo-ai-literacy',
                'translations' => [
                    'uz' => ['title' => "AI savodxonligi endi alohida ko'nikma", 'slug' => 'ai-savodxonligi-konikma', 'excerpt' => "O'quvchilar prompt yozish, manbani tekshirish va AI javobini tanqidiy baholashni o'rganadi.", 'content' => "<p>AI savodxonligi faqat texnik mavzu emas. U savolni aniq berish, javobdagi taxminlarni ko'rish va manbalarni tekshirish madaniyatini ham o'z ichiga oladi.</p><p>Maktabdagi kichik loyiha ishlari bu ko'nikmani tabiiy mashq qildiradi: o'quvchi AI taklifini qabul qilishdan oldin dalil so'raydi.</p>"],
                    'en' => ['title' => 'AI Literacy Is Becoming Its Own Skill', 'slug' => 'ai-literacy-own-skill', 'excerpt' => 'Students learn to write prompts, check sources, and review AI answers critically.', 'content' => '<p>AI literacy is not only a technical topic. It includes asking clear questions, noticing assumptions, and checking sources before accepting an answer.</p><p>Small school projects can train this habit naturally: students ask for evidence before they use an AI suggestion.</p>'],
                    'ru' => ['title' => 'Грамотность в ИИ становится отдельным навыком', 'slug' => 'gramotnost-v-ii-otdelnyj-navyk', 'excerpt' => 'Ученики учатся писать запросы, проверять источники и критически оценивать ответы ИИ.', 'content' => '<p>Грамотность в ИИ - это не только техника. Она включает ясные вопросы, внимательность к допущениям и проверку источников.</p><p>Небольшие школьные проекты естественно развивают этот навык: ученик просит доказательства перед тем, как использовать подсказку ИИ.</p>'],
                    'de' => ['title' => 'KI-Kompetenz wird eine eigene Fähigkeit', 'slug' => 'ki-kompetenz-eigene-faehigkeit', 'excerpt' => 'Schüler lernen Prompts zu schreiben, Quellen zu prüfen und KI-Antworten kritisch zu lesen.', 'content' => '<p>KI-Kompetenz ist nicht nur ein technisches Thema. Sie bedeutet klare Fragen, Aufmerksamkeit für Annahmen und Quellenprüfung.</p><p>Kleine Schulprojekte üben diese Haltung ganz natürlich: Lernende fragen nach Belegen, bevor sie einen KI-Vorschlag übernehmen.</p>'],
                    'es' => ['title' => 'La alfabetización en IA ya es una habilidad propia', 'slug' => 'alfabetizacion-ia-habilidad-propia', 'excerpt' => 'El alumnado aprende a escribir prompts, revisar fuentes y evaluar respuestas de IA.', 'content' => '<p>La alfabetización en IA no es solo técnica. Incluye formular preguntas claras, detectar supuestos y comprobar fuentes.</p><p>Los proyectos pequeños en clase entrenan este hábito: el estudiante pide evidencias antes de usar una sugerencia de IA.</p>'],
                ],
            ],
            [
                'key' => 'demo-game-learning',
                'translations' => [
                    'uz' => ['title' => "O'yinli mashqlar darsdagi faollikni oshiradi", 'slug' => 'oyinli-mashqlar-faollik', 'excerpt' => 'Qisqa viktorina va juftini topish topshiriqlari mavzuni takrorlashni jonlantiradi.', 'content' => "<p>O'yinli mashqlar darsni shunchaki ko'ngilochar qilmaydi; ular takrorlashni qisqa, o'lchanadigan va ko'rinadigan qiladi.</p><p>Viktorina, moslashtirish yoki tezkor savol-javob kabi formatlar mavzuni mustahkamlashda ayniqsa qulay.</p>"],
                    'en' => ['title' => 'Game-Based Practice Raises Classroom Engagement', 'slug' => 'game-based-practice-engagement', 'excerpt' => 'Short quizzes and matching tasks make review sessions more active.', 'content' => '<p>Game-based practice does more than make a lesson entertaining. It turns review into something short, measurable, and visible.</p><p>Formats such as quizzes, matching tasks, and quick question rounds are especially useful for reinforcing a topic.</p>'],
                    'ru' => ['title' => 'Игровые задания повышают активность на уроке', 'slug' => 'igrovye-zadanija-aktivnost-na-uroke', 'excerpt' => 'Короткие викторины и задания на сопоставление оживляют повторение темы.', 'content' => '<p>Игровые задания не просто развлекают. Они делают повторение коротким, измеримым и заметным для класса.</p><p>Викторины, сопоставления и быстрые вопросы особенно удобны для закрепления материала.</p>'],
                    'de' => ['title' => 'Spielerisches Üben steigert die Aktivität im Unterricht', 'slug' => 'spielerisches-ueben-aktivitaet-unterricht', 'excerpt' => 'Kurze Quiz- und Zuordnungsaufgaben machen Wiederholung lebendiger.', 'content' => '<p>Spielerisches Üben macht Unterricht nicht nur unterhaltsamer. Es macht Wiederholung kurz, messbar und sichtbar.</p><p>Quiz, Zuordnungsaufgaben und schnelle Fragerunden eignen sich besonders gut, um ein Thema zu festigen.</p>'],
                    'es' => ['title' => 'La práctica con juegos aumenta la participación en clase', 'slug' => 'practica-con-juegos-participacion-clase', 'excerpt' => 'Cuestionarios breves y actividades de emparejar hacen más activa la revisión.', 'content' => '<p>La práctica con juegos no solo hace la clase más entretenida. Convierte el repaso en algo breve, medible y visible.</p><p>Los cuestionarios, las actividades de emparejar y las rondas rápidas de preguntas ayudan mucho a reforzar un tema.</p>'],
                ],
            ],
        ];
    }

    private function readingTime(string $content): int
    {
        preg_match_all('/[\pL\pN\']+/u', strip_tags($content), $matches);

        return max(1, (int) ceil(count($matches[0] ?? []) / 200));
    }
}
