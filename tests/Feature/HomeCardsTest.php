<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationSubjectLevel;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\OfficialSetImporter;
use App\Services\Home\HomeCardPools;
use App\Support\GuestBinding;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie as CookieFacade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\NullHandler;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

// Each id falls in the named group under the experiment id and salt set in beforeEach.
const HOME_CARDS_SUBJECTS_FIXED = '222222222222222222222222222222222222222222222222';
const HOME_CARDS_SUBJECTS_RANDOM = '777777777777777777777777777777777777777777777777';
const HOME_CARDS_GAMES_FIXED = '000000000000000000000000000000000000000000000000';
const HOME_CARDS_GAMES_RANDOM = '555555555555555555555555555555555555555555555555';

const HOME_CARDS_SUBJECT_SLUGS = ['math', 'en', 'ru', 'uz', 'biology', 'chemistry', 'physics', 'history', 'geography', 'informatics', 'literature', 'tr'];

const HOME_CARDS_POOL_KEYS = ['true_false_math', 'odd_one_out_math', 'jeopardy_math', 'true_false_english', 'odd_one_out_english', 'jeopardy_english'];

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    fakeAnalyticsRedis();

    $this->official = User::factory()->create();

    config([
        'edugames.analytics.visitor_cookie_enabled' => true,
        'edugames.official_sets.owner_id' => $this->official->id,
        'home.cards.enabled' => true,
        'home.cards.experiment.id' => 'home-cards-test',
        'home.cards.experiment.salt' => 'test-salt',
    ]);
});

function homeCardsPage(?string $browser, string $path = '/uz', array $headers = []): TestResponse
{
    $test = test();

    if ($browser !== null) {
        $test->withCookie(GuestBinding::COOKIE, $browser);
    }

    return $test->get($path, $headers)->assertOk();
}

function homeCardsXpath(TestResponse $response): DOMXPath
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());

    return new DOMXPath($document);
}

/**
 * @return list<string>
 */
function homeCardsHubLinks(TestResponse $response): array
{
    $links = homeCardsXpath($response)->query('//section[@aria-labelledby="home-subjects-title"]//a[not(.//h3)]');

    return array_map(fn (DOMElement $link): string => trim($link->textContent), iterator_to_array($links, false));
}

/**
 * @return list<array{path: string, name: string, text: string, button: string, alt: string, loading: string, image: array{src: string, srcset: string|null, width: string, height: string}}>
 */
function homeCardsPrinted(TestResponse $response): array
{
    $xpath = homeCardsXpath($response);
    $cards = [];

    foreach ($xpath->query('//section[@aria-labelledby="home-subjects-title"]//a[.//h3]') as $link) {
        $image = $xpath->query('.//img', $link)->item(0);

        $cards[] = [
            'path' => Str::after($link->getAttribute('href'), 'http://localhost'),
            'name' => trim($xpath->query('.//h3', $link)->item(0)->textContent),
            'text' => trim($xpath->query('.//p', $link)->item(0)->textContent),
            'button' => trim($xpath->query('.//span', $link)->item(0)->textContent),
            'alt' => $image->getAttribute('alt'),
            'loading' => $image->getAttribute('loading'),
            'image' => [
                'src' => Str::after($image->getAttribute('src'), 'http://localhost/'),
                'srcset' => $image->hasAttribute('srcset') ? $image->getAttribute('srcset') : null,
                'width' => $image->getAttribute('width'),
                'height' => $image->getAttribute('height'),
            ],
        ];
    }

    return $cards;
}

/**
 * @return list<string>
 */
function homeCardsPaths(TestResponse $response): array
{
    return array_column(homeCardsPrinted($response), 'path');
}

/**
 * @param  list<string>  $slugs
 * @return list<string>
 */
function homeCardsDemoPaths(array $slugs, string $locale = 'uz'): array
{
    return array_map(fn (string $slug): string => '/'.$locale.'/games/tug-of-war/'.$slug, $slugs);
}

function homeCardsSet(string $source, string $game, string $language, array $overrides = []): ContentSet
{
    return ContentSet::query()->create(array_replace([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => test()->official->id,
        'type' => 'game_questions',
        'title' => $source,
        'language' => $language,
        'visibility' => 'public',
        'status' => 'published',
        'config' => ['game_key' => $game, 'supported_games' => [$game], 'official_source' => $source],
        'items_count' => 20,
        'plays_count' => 0,
    ], $overrides));
}

/**
 * @return array<string, string> the uuid of the one set of each pool
 */
function homeCardsOneSetPerPool(string $locale): array
{
    return [
        'true_false_math' => homeCardsSet("math-{$locale}-true-false-01", 'true_false', $locale)->uuid,
        'odd_one_out_math' => homeCardsSet("math-{$locale}-odd-one-out-01", 'odd_one_out', $locale)->uuid,
        'jeopardy_math' => homeCardsSet("math-{$locale}-arithmetic-board-01", 'jeopardy', $locale)->uuid,
        'true_false_english' => homeCardsSet('en-grammar-comparatives-a2', 'true_false', 'en')->uuid,
        'odd_one_out_english' => homeCardsSet('en-odd-one-out-pictures-01', 'odd_one_out', 'en')->uuid,
        'jeopardy_english' => homeCardsSet('en-vocab-everyday-board-a1', 'jeopardy', 'en')->uuid,
    ];
}

/**
 * @return array<string, mixed>
 */
function homeCardsEdit(string $language, int $questions): array
{
    return GameSetFactory::payload('true_false', [
        'language' => $language,
        'visibility' => 'public',
        'questions' => array_map(fn (int $number): array => [
            'type' => 'yes_no',
            'prompt' => $number.' + 1 = '.($number + 1),
            'correct_bool' => true,
        ], range(1, $questions)),
    ]);
}

/**
 * @return list<string>
 */
function homeCardsSecondSlots(int $renders, int $enough): array
{
    $seen = [];

    for ($render = 0; $render < $renders && count($seen) < $enough; $render++) {
        $seen[homeCardsPaths(homeCardsPage(HOME_CARDS_GAMES_FIXED))[1]] = true;
    }

    return array_keys($seen);
}

/**
 * @return ArrayObject<int, string>
 */
function homeCardsPoolQueries(): ArrayObject
{
    $queries = new ArrayObject;

    DB::listen(function ($query) use ($queries): void {
        if (str_contains($query->sql, 'content_sets')) {
            $queries->append($query->sql);
        }
    });

    return $queries;
}

/**
 * @return ArrayObject<int, array<string, mixed>>
 */
function homeCardsFailureWarnings(): ArrayObject
{
    config()->set('logging.channels.home_cards_page_capture', [
        'driver' => 'monolog',
        'handler' => NullHandler::class,
        'level' => 'debug',
    ]);
    Log::setDefaultDriver('home_cards_page_capture');

    $contexts = new ArrayObject;

    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($contexts): void {
        if ($event->level === 'warning' && $event->message === 'home_cards.failed') {
            $contexts->append($event->context);
        }
    });

    return $contexts;
}

function homeCardsBrokenStore(): void
{
    Cache::extend('home-cards-fault', fn (): Repository => new Repository(new class extends ArrayStore
    {
        public function get($key)
        {
            throw new RuntimeException('cache unavailable');
        }

        public function put($key, $value, $seconds)
        {
            throw new RuntimeException('cache unavailable');
        }
    }));
    config(['cache.stores.home-cards-fault' => ['driver' => 'home-cards-fault']]);
}

function homeCardsImported(string $language, string $source): ContentSet
{
    $importer = app(OfficialSetImporter::class);
    homeCardsLinkSubjects();
    $plan = $importer->plan(base_path("database/official-sets/{$language}/{$source}.json"), test()->official);

    expect($plan['errors'])->toBe([]);

    return $importer->apply(test()->official, $plan);
}

function homeCardsLinkSubjects(): void
{
    foreach (['matematika', 'ENGLISH', 'tabiiy_fanlar'] as $code) {
        $subject = EducationSubject::query()->firstOrCreate(['code' => $code], [
            'source_uuid' => 'home-cards-subject-'.$code,
            'category' => 'curriculum',
            'name' => $code,
            'slug' => 'home-cards-'.Str::lower($code),
            'is_active' => true,
            'sort_order' => 1,
        ]);

        EducationGrade::query()->whereBetween('number', [1, 7])->get()->each(fn (EducationGrade $grade) => EducationSubjectLevel::query()->firstOrCreate(
            ['subject_id' => $subject->id, 'grade_id' => $grade->id],
            ['grade_number' => $grade->number],
        ));
    }
}

it('prints the control page without a group and without a pool query', function (array $config, array $headers, ?string $browser): void {
    config($config);
    $queries = homeCardsPoolQueries();

    $page = homeCardsPage($browser, '/uz', $headers);

    expect($page->viewData('homeCards')['variant'])->toBeNull()
        ->and($page->viewData('homeCards')['substitutions'])->toBe([])
        ->and(homeCardsPaths($page))->toBe(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS))
        ->and($queries->getArrayCopy())->toBe([]);
})->with([
    'switched off' => [['home.cards.enabled' => false], [], HOME_CARDS_GAMES_FIXED],
    'no salt' => [['home.cards.experiment.salt' => ''], [], HOME_CARDS_GAMES_FIXED],
    'a blank salt' => [['home.cards.experiment.salt' => '  '], [], HOME_CARDS_GAMES_FIXED],
    'no experiment id' => [['home.cards.experiment.id' => ''], [], HOME_CARDS_GAMES_FIXED],
    'a declared bot with an old cookie' => [[], ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'], HOME_CARDS_GAMES_FIXED],
    'the visitor cookie switched off, for a browser with an old cookie' => [['edugames.analytics.visitor_cookie_enabled' => false], [], HOME_CARDS_GAMES_FIXED],
    'a page without an id' => [[], ['X-Requested-With' => 'XMLHttpRequest'], null],
]);

it('prints the same 12 subjects in the same order to the control group in every language', function (string $locale, string $button, string $hub, array $subjects): void {
    $queries = homeCardsPoolQueries();

    $page = homeCardsPage(HOME_CARDS_SUBJECTS_FIXED, '/'.$locale);
    $cards = homeCardsPrinted($page);

    expect($page->viewData('homeCards')['variant'])->toBe('subjects_fixed')
        ->and(array_column($cards, 'path'))->toBe(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS, $locale))
        ->and(array_map(fn (array $card): array => [$card['name'], $card['text']], $cards))->toBe($subjects)
        ->and(array_column($cards, 'alt'))->toBe(array_column($subjects, 0))
        ->and(array_unique(array_column($cards, 'loading')))->toBe(['lazy'])
        ->and(array_filter(array_column(array_column($cards, 'image'), 'srcset')))->toHaveCount(12)
        ->and(array_unique(array_column($cards, 'button')))->toBe([$button])
        ->and(homeCardsHubLinks($page))->toBe([$hub])
        ->and(homeCardsXpath($page)->evaluate('string(//section[@aria-labelledby="home-subjects-title"]//a[not(.//h3)]/@href)'))->toEndWith('/'.$locale.'/games/tug-of-war')
        ->and($queries->getArrayCopy())->toBe([]);
})->with([
    'uz' => ['uz', "O'ynash", "Barcha o'yinlarni ko'rish", [
        ['Matematika', 'Hisoblash va mantiqiy fikrlash'],
        ['Ingliz tili', "So'z boyligi va grammatika"],
        ['Rus tili', "Imlo va lug'at bilan ishlash"],
        ['Ona tili', "Til me'yorlari va uslub"],
        ['Biologiya', 'Tirik tabiat mavzulari'],
        ['Kimyo', 'Elementlar va formulalar'],
        ['Fizika', 'Qonuniyatlar va formulalar'],
        ['Tarix', 'Tarixiy voqealar va sanalar'],
        ['Geografiya', 'Xaritalar va mamlakatlar'],
        ['Informatika', 'Dasturlash asoslari'],
        ['Adabiyot', 'Asarlar va mualliflar'],
        ['Turk tili', "Lug'at va grammatika"],
    ]],
    'en' => ['en', 'Play', 'View all subjects', [
        ['Mathematics', 'Calculation and logical thinking'],
        ['English', 'Vocabulary and grammar'],
        ['Russian', 'Spelling and vocabulary'],
        ['Native language', 'Language rules and style'],
        ['Biology', 'Living nature topics'],
        ['Chemistry', 'Elements and formulas'],
        ['Physics', 'Laws and formulas'],
        ['History', 'Events and important dates'],
        ['Geography', 'Maps and countries'],
        ['Computer science', 'Programming basics'],
        ['Literature', 'Works and authors'],
        ['Turkish', 'Vocabulary and grammar'],
    ]],
    'ru' => ['ru', 'Играть', 'Посмотреть все предметы', [
        ['Математика', 'Счёт и логическое мышление'],
        ['Английский язык', 'Словарь и грамматика'],
        ['Русский язык', 'Орфография и словарь'],
        ['Родной язык', 'Нормы языка и стиль'],
        ['Биология', 'Темы о живой природе'],
        ['Химия', 'Элементы и формулы'],
        ['Физика', 'Законы и формулы'],
        ['История', 'События и даты'],
        ['География', 'Карты и страны'],
        ['Информатика', 'Основы программирования'],
        ['Литература', 'Произведения и авторы'],
        ['Турецкий язык', 'Словарь и грамматика'],
    ]],
    'de' => ['de', 'Spielen', 'Alle Fächer ansehen', [
        ['Mathematik', 'Rechnen und logisches Denken'],
        ['Englisch', 'Wortschatz und Grammatik'],
        ['Russisch', 'Rechtschreibung und Wortschatz'],
        ['Muttersprache', 'Sprachregeln und Stil'],
        ['Biologie', 'Themen zur belebten Natur'],
        ['Chemie', 'Elemente und Formeln'],
        ['Physik', 'Gesetze und Formeln'],
        ['Geschichte', 'Ereignisse und Daten'],
        ['Geografie', 'Karten und Länder'],
        ['Informatik', 'Grundlagen der Programmierung'],
        ['Literatur', 'Werke und Autoren'],
        ['Türkisch', 'Wortschatz und Grammatik'],
    ]],
    'es' => ['es', 'Jugar', 'Ver todas las asignaturas', [
        ['Matemáticas', 'Cálculo y pensamiento lógico'],
        ['Inglés', 'Vocabulario y gramática'],
        ['Ruso', 'Ortografía y vocabulario'],
        ['Lengua materna', 'Normas del idioma y estilo'],
        ['Biología', 'Temas sobre la naturaleza viva'],
        ['Química', 'Elementos y fórmulas'],
        ['Física', 'Leyes y fórmulas'],
        ['Historia', 'Acontecimientos y fechas'],
        ['Geografía', 'Mapas y países'],
        ['Informática', 'Fundamentos de programación'],
        ['Literatura', 'Obras y autores'],
        ['Turco', 'Vocabulario y gramática'],
    ]],
]);

it('prints the mixed list with its names, texts and addresses in every language', function (string $locale, string $button, array $expected): void {
    $uuids = homeCardsOneSetPerPool($locale);

    $page = homeCardsPage(HOME_CARDS_GAMES_FIXED, '/'.$locale);
    $result = $page->viewData('homeCards');
    $cards = homeCardsPrinted($page);

    expect($result['variant'])->toBe('games_fixed')
        ->and($result['substitutions'])->toBe([])
        ->and(array_column($result['cards'], 'key'))->toBe([
            'tug_math', 'true_false_math', 'odd_one_out_math', 'jeopardy_math', 'colors', 'tug_english',
            'true_false_english', 'odd_one_out_english', 'jeopardy_english', 'tug_history', 'tug_biology', 'tug_informatics',
        ])
        ->and(array_column($result['cards'], 'target'))->toBe([
            'math', $uuids['true_false_math'], $uuids['odd_one_out_math'], $uuids['jeopardy_math'], 'colors', 'en',
            $uuids['true_false_english'], $uuids['odd_one_out_english'], $uuids['jeopardy_english'], 'history', 'biology', 'informatics',
        ])
        ->and(array_column($cards, 'path'))->toBe([
            "/{$locale}/games/tug-of-war/math",
            "/{$locale}/games/true-false/{$uuids['true_false_math']}",
            "/{$locale}/games/odd-one-out/{$uuids['odd_one_out_math']}",
            "/{$locale}/games/jeopardy/{$uuids['jeopardy_math']}",
            "/{$locale}/games/colors",
            "/{$locale}/games/tug-of-war/en",
            "/en/games/true-false/{$uuids['true_false_english']}",
            "/en/games/odd-one-out/{$uuids['odd_one_out_english']}",
            "/en/games/jeopardy/{$uuids['jeopardy_english']}",
            "/{$locale}/games/tug-of-war/history",
            "/{$locale}/games/tug-of-war/biology",
            "/{$locale}/games/tug-of-war/informatics",
        ])
        ->and(array_map(fn (array $card): array => [$card['name'], $card['text']], $cards))->toBe($expected)
        ->and(array_unique(array_column($cards, 'button')))->toBe([$button]);
})->with([
    'uz' => ['uz', "O'ynash", [
        ['Matematika: Arqon tortish', 'Hisoblash va mantiqiy fikrlash'],
        ["Matematika: To'g'ri / Noto'g'ri", "Tenglik to'g'rimi yoki yo'qmi?"],
        ['Matematika: Ortiqchasini top', 'Qiymati boshqacha ifodani toping'],
        ['Matematika: Jeopardy', 'Doskadan misol tanlab yeching'],
        ['Farqli rangni toping', 'Tusi boshqacha rangni tez toping'],
        ['Ingliz tili: Arqon tortish', "So'z boyligi va grammatika"],
        ["Ingliz tili: To'g'ri / Noto'g'ri", "Inglizcha gap to'g'rimi?"],
        ['Ingliz tili: Ortiqchasini top', "Ortiqcha inglizcha so'zni toping"],
        ['Ingliz tili: Jeopardy', 'Ingliz tili savollari doskasi'],
        ['Tarix: Arqon tortish', 'Tarixiy voqealar va sanalar'],
        ['Biologiya: Arqon tortish', 'Tirik tabiat mavzulari'],
        ['Informatika: Arqon tortish', 'Dasturlash asoslari'],
    ]],
    'en' => ['en', 'Play', [
        ['Mathematics: Tug of War', 'Calculation and logical thinking'],
        ['Mathematics: True / False', 'Is the equation correct?'],
        ['Mathematics: Odd One Out', 'Find the expression with a different value'],
        ['Mathematics: Jeopardy', 'Pick a cell and solve the problem'],
        ['Find the Odd Color', 'Quickly spot the different shade'],
        ['English: Tug of War', 'Vocabulary and grammar'],
        ['English: True / False', 'Is the English sentence correct?'],
        ['English: Odd One Out', 'Find the English word that does not belong'],
        ['English: Jeopardy', 'A board of questions about English'],
        ['History: Tug of War', 'Events and important dates'],
        ['Biology: Tug of War', 'Living nature topics'],
        ['Computer science: Tug of War', 'Programming basics'],
    ]],
    'ru' => ['ru', 'Играть', [
        ['Математика: Перетягивание каната', 'Счёт и логическое мышление'],
        ['Математика: Правда / Ложь', 'Верно ли равенство?'],
        ['Математика: Найди лишнее', 'Найдите выражение с другим значением'],
        ['Математика: Jeopardy', 'Выберите клетку и решите пример'],
        ['Найдите другой цвет', 'Быстро найдите другой оттенок'],
        ['Английский язык: Перетягивание каната', 'Словарь и грамматика'],
        ['Английский язык: Правда / Ложь', 'Верно ли английское предложение?'],
        ['Английский язык: Найди лишнее', 'Найдите лишнее английское слово'],
        ['Английский язык: Jeopardy', 'Доска вопросов по английскому языку'],
        ['История: Перетягивание каната', 'События и даты'],
        ['Биология: Перетягивание каната', 'Темы о живой природе'],
        ['Информатика: Перетягивание каната', 'Основы программирования'],
    ]],
    'de' => ['de', 'Spielen', [
        ['Mathematik: Tauziehen', 'Rechnen und logisches Denken'],
        ['Mathematik: Richtig / Falsch', 'Stimmt die Gleichung?'],
        ['Mathematik: Was passt nicht?', 'Finde die Aufgabe mit dem anderen Ergebnis'],
        ['Mathematik: Jeopardy', 'Wähle ein Feld und löse die Aufgabe'],
        ['Finde die andere Farbe', 'Finde schnell den anderen Farbton'],
        ['Englisch: Tauziehen', 'Wortschatz und Grammatik'],
        ['Englisch: Richtig / Falsch', 'Ist der englische Satz richtig?'],
        ['Englisch: Was passt nicht?', 'Finde das englische Wort, das nicht passt'],
        ['Englisch: Jeopardy', 'Ein Spielfeld mit Fragen zu Englisch'],
        ['Geschichte: Tauziehen', 'Ereignisse und Daten'],
        ['Biologie: Tauziehen', 'Themen zur belebten Natur'],
        ['Informatik: Tauziehen', 'Grundlagen der Programmierung'],
    ]],
    'es' => ['es', 'Jugar', [
        ['Matemáticas: Tira y afloja', 'Cálculo y pensamiento lógico'],
        ['Matemáticas: Verdadero / Falso', '¿Es correcta la igualdad?'],
        ['Matemáticas: El intruso', 'Encuentra la operación con otro resultado'],
        ['Matemáticas: Jeopardy', 'Elige una casilla y resuelve la operación'],
        ['Encuentra el color diferente', 'Encuentra rápido el tono diferente'],
        ['Inglés: Tira y afloja', 'Vocabulario y gramática'],
        ['Inglés: Verdadero / Falso', '¿Es correcta la frase en inglés?'],
        ['Inglés: El intruso', 'Encuentra la palabra inglesa que no encaja'],
        ['Inglés: Jeopardy', 'Un tablero de preguntas de inglés'],
        ['Historia: Tira y afloja', 'Acontecimientos y fechas'],
        ['Biología: Tira y afloja', 'Temas sobre la naturaleza viva'],
        ['Informática: Tira y afloja', 'Fundamentos de programación'],
    ]],
]);

it('prints the catalogue image of each new game and the unchanged image of each demo', function (): void {
    homeCardsOneSetPerPool('uz');

    $images = array_column(homeCardsPrinted(homeCardsPage(HOME_CARDS_GAMES_FIXED)), 'image');
    $control = array_column(homeCardsPrinted(homeCardsPage(HOME_CARDS_SUBJECTS_FIXED)), 'image', 'path');
    $new = fn (string $file): array => ['src' => 'images/games/'.$file, 'srcset' => null, 'width' => '1672', 'height' => '941'];
    $english = fn (string $file): array => ['src' => 'images/games/'.$file, 'srcset' => null, 'width' => '1024', 'height' => '576'];

    expect($images)->toBe([
        $control['/uz/games/tug-of-war/math'],
        $new('ea2d78f1-b624-5827-a24d-1eac104cc0b0.webp'),
        $new('odd-one-out.webp'),
        $new('ac598e37-6d8a-5bc9-a3c5-961d2ef8a15e.webp'),
        $new('e6c11fe0-ce0c-53c5-a5e9-9d40c253faca.webp'),
        $control['/uz/games/tug-of-war/en'],
        $english('english-true-false.webp'),
        $english('english-odd-one-out.webp'),
        $english('english-jeopardy.webp'),
        $control['/uz/games/tug-of-war/history'],
        $control['/uz/games/tug-of-war/biology'],
        $control['/uz/games/tug-of-war/informatics'],
    ])
        ->and(array_unique(array_column($images, 'src')))->toHaveCount(12)
        ->and($images[0]['src'])->toBe('images/games/tug-of-war-demo/97566b1a-b527-58eb-bd65-fa2effb533c5-textless.webp')
        ->and($images[0]['width'])->toBe('1280')
        ->and($images[0]['height'])->toBe('720')
        ->and($images[0]['srcset'])->toContain(' 800w, ')
        ->and($images[0]['srcset'])->toEndWith(' 1280w');
});

it('puts a browser in a group on its first visit and keeps it there on the second', function (): void {
    $groups = [];

    foreach (range(1, 8) as $browser) {
        $this->flushSession();
        $this->defaultCookies = [];
        CookieFacade::flushQueuedCookies();

        $first = homeCardsPage(null);
        $issued = (string) $first->getCookie(GuestBinding::COOKIE)?->getValue();
        $group = $first->viewData('homeCards')['variant'];

        expect($issued)->toMatch('/^[a-f0-9]{48}$/')
            ->and($group)->toBeIn(['subjects_fixed', 'subjects_random', 'games_fixed', 'games_random']);

        $this->flushSession();
        CookieFacade::flushQueuedCookies();

        $second = homeCardsPage($issued);

        expect($second->viewData('homeCards')['variant'])->toBe($group);
        $groups[] = $issued;
    }

    expect(array_unique($groups))->toHaveCount(8);
});

it('keeps the group of a browser over days and sign-in and draws its order from the Tashkent day', function (): void {
    $saturday = homeCardsDemoPaths(['physics', 'biology', 'history', 'en', 'geography', 'chemistry', 'informatics', 'uz', 'literature', 'ru', 'math', 'tr']);
    $sunday = homeCardsDemoPaths(['physics', 'uz', 'en', 'chemistry', 'ru', 'literature', 'biology', 'history', 'tr', 'informatics', 'math', 'geography']);
    $at = function (string $time): TestResponse {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Tashkent'));
        $page = homeCardsPage(HOME_CARDS_SUBJECTS_RANDOM);

        expect($page->viewData('homeCards')['variant'])->toBe('subjects_random');

        return $page;
    };

    expect(homeCardsPaths($at('2026-12-26 00:00:01')))->toBe($saturday)
        ->and(homeCardsPaths($at('2026-12-26 12:00:00')))->toBe($saturday);

    $this->actingAs(User::factory()->create());

    expect(homeCardsPaths($at('2026-12-26 23:59:59')))->toBe($saturday)
        ->and(homeCardsPaths($at('2026-12-27 00:00:01')))->toBe($sunday);

    $at('2027-01-25 12:00:00');
});

it('fills the slots of six empty pools with the unused demos in their order', function (): void {
    $page = homeCardsPage(HOME_CARDS_GAMES_FIXED);
    $paths = homeCardsPaths($page);

    expect($page->viewData('homeCards')['variant'])->toBe('games_fixed')
        ->and($page->viewData('homeCards')['substitutions'])->toBe(HOME_CARDS_POOL_KEYS)
        ->and(array_unique($paths))->toHaveCount(12)
        ->and($paths)->toBe([
            '/uz/games/tug-of-war/math',
            '/uz/games/tug-of-war/chemistry',
            '/uz/games/tug-of-war/geography',
            '/uz/games/tug-of-war/literature',
            '/uz/games/colors',
            '/uz/games/tug-of-war/en',
            '/uz/games/tug-of-war/physics',
            '/uz/games/tug-of-war/ru',
            '/uz/games/tug-of-war/uz',
            '/uz/games/tug-of-war/history',
            '/uz/games/tug-of-war/biology',
            '/uz/games/tug-of-war/informatics',
        ])
        ->and(array_column(homeCardsPrinted($page), 'name'))->toBe([
            'Matematika: Arqon tortish',
            'Kimyo: Arqon tortish',
            'Geografiya: Arqon tortish',
            'Adabiyot: Arqon tortish',
            'Farqli rangni toping',
            'Ingliz tili: Arqon tortish',
            'Fizika: Arqon tortish',
            'Rus tili: Arqon tortish',
            'Ona tili: Arqon tortish',
            'Tarix: Arqon tortish',
            'Biologiya: Arqon tortish',
            'Informatika: Arqon tortish',
        ]);
});

it('gives the slot of a single empty pool to the first unused demo and keeps the other sets', function (): void {
    $uuids = homeCardsOneSetPerPool('uz');
    ContentSet::query()->where('uuid', $uuids['odd_one_out_english'])->delete();

    $page = homeCardsPage(HOME_CARDS_GAMES_FIXED);

    expect($page->viewData('homeCards')['substitutions'])->toBe(['odd_one_out_english'])
        ->and(homeCardsPaths($page))->toBe([
            '/uz/games/tug-of-war/math',
            '/uz/games/true-false/'.$uuids['true_false_math'],
            '/uz/games/odd-one-out/'.$uuids['odd_one_out_math'],
            '/uz/games/jeopardy/'.$uuids['jeopardy_math'],
            '/uz/games/colors',
            '/uz/games/tug-of-war/en',
            '/en/games/true-false/'.$uuids['true_false_english'],
            '/uz/games/tug-of-war/chemistry',
            '/en/games/jeopardy/'.$uuids['jeopardy_english'],
            '/uz/games/tug-of-war/history',
            '/uz/games/tug-of-war/biology',
            '/uz/games/tug-of-war/informatics',
        ]);
});

it('shuffles the finished mixed list after the empty pools were filled', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Tashkent'));

    $page = homeCardsPage(HOME_CARDS_GAMES_RANDOM);

    expect($page->viewData('homeCards')['variant'])->toBe('games_random')
        ->and($page->viewData('homeCards')['substitutions'])->toBe(HOME_CARDS_POOL_KEYS)
        ->and(homeCardsPaths($page))->toBe([
            '/uz/games/tug-of-war/geography',
            '/uz/games/tug-of-war/math',
            '/uz/games/tug-of-war/informatics',
            '/uz/games/tug-of-war/physics',
            '/uz/games/tug-of-war/en',
            '/uz/games/colors',
            '/uz/games/tug-of-war/ru',
            '/uz/games/tug-of-war/uz',
            '/uz/games/tug-of-war/chemistry',
            '/uz/games/tug-of-war/literature',
            '/uz/games/tug-of-war/history',
            '/uz/games/tug-of-war/biology',
        ]);
});

it('opens every card of the mixed list at its printed address after an import of the real files', function (): void {
    $expected = [];

    foreach ((array) config('home.cards.pools') as $pool => $settings) {
        foreach ($settings['sources'] as $language => $sources) {
            $expected[$pool][$language] = homeCardsImported($language, $sources[0])->uuid;
        }
    }

    foreach (['uz', 'en', 'ru', 'de', 'es'] as $locale) {
        $paths = homeCardsPaths(homeCardsPage(HOME_CARDS_GAMES_FIXED, '/'.$locale));

        expect([$paths[1], $paths[2], $paths[3], $paths[6], $paths[7], $paths[8]])->toBe([
            "/{$locale}/games/true-false/{$expected['true_false_math'][$locale]}",
            "/{$locale}/games/odd-one-out/{$expected['odd_one_out_math'][$locale]}",
            "/{$locale}/games/jeopardy/{$expected['jeopardy_math'][$locale]}",
            "/en/games/true-false/{$expected['true_false_english']['en']}",
            "/en/games/odd-one-out/{$expected['odd_one_out_english']['en']}",
            "/en/games/jeopardy/{$expected['jeopardy_english']['en']}",
        ]);

        foreach ($paths as $path) {
            expect($this->get($path)->getStatusCode())->toBe(200, $locale.' '.$path);
        }
    }
});

it('gives the slot to a demo when the only set of the pool cannot be offered', function (Closure $overrides, bool $deleted = false): void {
    $config = ['game_key' => 'true_false', 'supported_games' => ['true_false'], 'official_source' => 'math-uz-true-false-01'];
    $set = homeCardsSet('math-uz-true-false-01', 'true_false', 'uz', $overrides($config));

    if ($deleted) {
        $set->delete();
    }

    $page = homeCardsPage(HOME_CARDS_GAMES_FIXED);

    expect($page->viewData('homeCards')['variant'])->toBe('games_fixed')
        ->and($page->viewData('homeCards')['substitutions'])->toContain('true_false_math')
        ->and(homeCardsPaths($page)[1])->toBe('/uz/games/tug-of-war/chemistry');
})->with([
    'private' => [fn (array $config): array => ['visibility' => 'private']],
    'deleted' => [fn (array $config): array => [], true],
    'of another owner with the same source' => [fn (array $config): array => ['owner_id' => User::factory()->create()->id]],
    'in another language' => [fn (array $config): array => ['language' => 'ru']],
    'of another game' => [fn (array $config): array => ['config' => ['game_key' => 'odd_one_out'] + $config]],
    'with 19 questions' => [fn (array $config): array => ['items_count' => 19]],
    'not published' => [fn (array $config): array => ['status' => 'draft']],
    'of another type' => [fn (array $config): array => ['type' => 'reading']],
    'with a source outside the pool' => [fn (array $config): array => ['config' => ['official_source' => 'math-uz-other-01'] + $config]],
    'without a public address' => [fn (array $config): array => ['uuid' => null]],
]);

it('draws one of the offered sets anew on every render', function (): void {
    $paths = array_map(
        fn (int $number): string => '/uz/games/true-false/'.homeCardsSet('math-uz-true-false-0'.$number, 'true_false', 'uz')->uuid,
        [1, 2, 3],
    );

    expect(homeCardsSecondSlots(80, 3))->toEqualCanonicalizing($paths);
});

it('stops offering a set on the next page after an ordinary edit and keeps the rest of the pool', function (Closure $edit): void {
    Subscription::query()->create([
        'user_id' => $this->official->id,
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'test',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
    $set = homeCardsImported('uz', 'math-uz-true-false-01');
    $other = homeCardsSet('math-uz-true-false-02', 'true_false', 'uz');

    expect(homeCardsSecondSlots(60, 2))->toEqualCanonicalizing(['/uz/games/true-false/'.$set->uuid, '/uz/games/true-false/'.$other->uuid]);

    $this->actingAs($this->official);
    $edit($set);

    expect(homeCardsSecondSlots(12, 2))->toBe(['/uz/games/true-false/'.$other->uuid]);
})->with([
    'made private' => [fn (ContentSet $set) => test()->patchJson("/uz/games/{$set->uuid}/visibility", ['visibility' => 'private'])->assertOk()],
    'moved to another language' => [fn (ContentSet $set) => test()->put('/uz/games/'.$set->uuid, homeCardsEdit('ru', 20))->assertRedirect()->assertSessionHasNoErrors()],
    'cut to 19 questions' => [fn (ContentSet $set) => test()->put('/uz/games/'.$set->uuid, homeCardsEdit('uz', 19))->assertRedirect()->assertSessionHasNoErrors()],
    'deleted' => [fn (ContentSet $set) => test()->delete('/uz/games/'.$set->uuid)->assertRedirect()],
]);

it('asks the database once per pool and language, also for an empty pool, and again after ten minutes', function (): void {
    $this->freezeTime();
    homeCardsSet('math-uz-odd-one-out-01', 'odd_one_out', 'uz');
    homeCardsSet('math-uz-odd-one-out-02', 'odd_one_out', 'uz');
    homeCardsSet('math-uz-odd-one-out-03', 'odd_one_out', 'uz');
    $queries = homeCardsPoolQueries();

    homeCardsPage(HOME_CARDS_GAMES_FIXED);
    expect($queries)->toHaveCount(6);

    homeCardsPage(HOME_CARDS_GAMES_FIXED);
    expect($queries)->toHaveCount(6);

    $late = homeCardsSet('math-uz-true-false-01', 'true_false', 'uz');

    $this->travel(599)->seconds();
    expect(homeCardsPaths(homeCardsPage(HOME_CARDS_GAMES_FIXED))[1])->toBe('/uz/games/tug-of-war/chemistry');

    $this->travel(2)->seconds();
    expect(homeCardsPaths(homeCardsPage(HOME_CARDS_GAMES_FIXED))[1])->toBe('/uz/games/true-false/'.$late->uuid);
});

it('keeps the cached pools of one game apart by subject and by language', function (): void {
    $uzbek = homeCardsSet('math-uz-true-false-01', 'true_false', 'uz');
    $maths = homeCardsSet('math-en-true-false-01', 'true_false', 'en');
    $english = homeCardsSet('en-grammar-comparatives-a2', 'true_false', 'en');

    foreach (['/uz' => $uzbek, '/en' => $maths] as $path => $set) {
        $paths = homeCardsPaths(homeCardsPage(HOME_CARDS_GAMES_FIXED, $path));

        expect($paths[1])->toBe($path.'/games/true-false/'.$set->uuid)
            ->and($paths[6])->toBe('/en/games/true-false/'.$english->uuid);
    }
});

it('takes no lock for the pools', function (): void {
    Cache::extend('home-cards-lockless', fn (): Repository => new Repository(new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null)
        {
            throw new RuntimeException('no lock may be taken');
        }
    }));
    config([
        'cache.stores.home-cards-lockless' => ['driver' => 'home-cards-lockless'],
        'games.hub_cache.store' => 'home-cards-lockless',
    ]);
    $set = homeCardsSet('math-uz-true-false-01', 'true_false', 'uz');

    $page = homeCardsPage(HOME_CARDS_GAMES_FIXED);

    expect($page->viewData('homeCards')['variant'])->toBe('games_fixed')
        ->and(homeCardsPaths($page)[1])->toBe('/uz/games/true-false/'.$set->uuid);
});

it('lists the sets of a pool in the order of their sources', function (): void {
    $uuids = array_map(
        fn (int $number): string => homeCardsSet('math-uz-true-false-0'.$number, 'true_false', 'uz')->uuid,
        [3, 1, 2],
    );

    expect(app(HomeCardPools::class)->offered('true_false_math', 'uz'))->toBe([$uuids[1], $uuids[2], $uuids[0]]);
});

it('answers with the control page and one warning when the pools cannot be read', function (Closure $break, array $context): void {
    homeCardsOneSetPerPool('uz');
    $warnings = homeCardsFailureWarnings();
    $break();

    foreach ([1, 2] as $visit) {
        $page = homeCardsPage(HOME_CARDS_GAMES_FIXED);

        expect($page->viewData('homeCards')['variant'])->toBeNull()
            ->and($page->viewData('homeCards')['substitutions'])->toBe([])
            ->and(homeCardsPaths($page))->toBe(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS));
    }

    expect($warnings->getArrayCopy())->toBe([$context]);
})->with([
    'the hub cache throws' => [function (): void {
        homeCardsBrokenStore();
        config(['games.hub_cache.store' => 'home-cards-fault']);
    }, ['exception' => RuntimeException::class]],
    'Redis is down' => [function (): void {
        $refused = ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'timeout' => 0.2];
        Redis::swap(new RedisManager(app(), 'phpredis', ['default' => $refused, 'cache' => $refused]));
        config(['games.hub_cache.store' => 'redis']);
    }, ['exception' => RedisException::class]],
    'the database query of the pools fails' => [function (): void {
        DB::beforeExecuting(function (string $sql): void {
            if (str_contains($sql, 'from "content_sets"')) {
                throw new QueryException('sqlite', $sql, [], new PDOException('MySQL server has gone away'));
            }
        });
    }, ['exception' => QueryException::class]],
    'the pools fail with an error that is no exception' => [function (): void {
        DB::beforeExecuting(function (string $sql): void {
            if (str_contains($sql, 'from "content_sets"')) {
                throw new TypeError('Unsupported operand types');
            }
        });
    }, ['exception' => TypeError::class]],
]);

it('writes the warning about the failed pools again after an hour', function (): void {
    $this->freezeTime();
    $warnings = homeCardsFailureWarnings();
    homeCardsBrokenStore();
    config(['games.hub_cache.store' => 'home-cards-fault']);

    homeCardsPage(HOME_CARDS_GAMES_FIXED);
    expect($warnings)->toHaveCount(1);

    $this->travel(59)->minutes();
    homeCardsPage(HOME_CARDS_GAMES_FIXED);
    expect($warnings)->toHaveCount(1);

    $this->travel(2)->minutes();
    homeCardsPage(HOME_CARDS_GAMES_FIXED);
    expect($warnings)->toHaveCount(2);
});

it('keeps the group of a visitor when a full cache refuses the pools without an exception', function (): void {
    $uuids = homeCardsOneSetPerPool('uz');
    $warnings = homeCardsFailureWarnings();
    Cache::extend('home-cards-refusing', fn (): Repository => new Repository(new class extends ArrayStore
    {
        public function put($key, $value, $seconds): bool
        {
            return false;
        }
    }));
    config([
        'cache.stores.home-cards-refusing' => ['driver' => 'home-cards-refusing'],
        'games.hub_cache.store' => 'home-cards-refusing',
    ]);

    foreach ([1, 2] as $visit) {
        $page = homeCardsPage(HOME_CARDS_GAMES_FIXED);

        expect($page->viewData('homeCards')['variant'])->toBe('games_fixed')
            ->and($page->viewData('homeCards')['substitutions'])->toBe([])
            ->and(homeCardsPaths($page)[1])->toBe('/uz/games/true-false/'.$uuids['true_false_math']);
    }

    expect($warnings)->toHaveCount(0);
});

it('answers with the control page and one warning per visit when the cache that throttles the warning fails too', function (Closure $break): void {
    homeCardsOneSetPerPool('uz');
    $warnings = homeCardsFailureWarnings();
    $break();

    foreach ([1, 2] as $visit) {
        $page = homeCardsPage(HOME_CARDS_GAMES_FIXED);

        expect($page->viewData('homeCards')['variant'])->toBeNull()
            ->and(homeCardsPaths($page))->toBe(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS))
            ->and($warnings)->toHaveCount($visit);
    }
})->with([
    'every cache call throws' => [function (): void {
        Cache::swap(new class(app()) extends CacheManager
        {
            public function store($name = null)
            {
                throw new RuntimeException('cache unavailable');
            }
        });
    }],
    'the write of the pools throws and the write of the throttle is refused without an exception' => [function (): void {
        Cache::extend('home-cards-full', fn (): Repository => new Repository(new class extends ArrayStore
        {
            public function add($key, $value, $seconds): bool
            {
                return false;
            }

            public function put($key, $value, $seconds)
            {
                throw new RuntimeException('OOM command not allowed');
            }
        }));
        config([
            'cache.stores.home-cards-full' => ['driver' => 'home-cards-full'],
            'games.hub_cache.store' => 'home-cards-full',
            'cache.default' => 'home-cards-full',
        ]);
    }],
]);

it('answers with the control page when the log fails too', function (): void {
    $warnings = homeCardsFailureWarnings();
    homeCardsBrokenStore();
    config(['games.hub_cache.store' => 'home-cards-fault', 'cache.default' => 'home-cards-fault']);
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        if ($event->message === 'home_cards.failed') {
            throw new RuntimeException('log unavailable');
        }
    });

    $page = homeCardsPage(HOME_CARDS_GAMES_FIXED);

    expect($page->viewData('homeCards')['variant'])->toBeNull()
        ->and(homeCardsPaths($page))->toBe(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS))
        ->and($warnings)->toHaveCount(1);
});
