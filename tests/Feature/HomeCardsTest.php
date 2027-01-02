<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationSubjectLevel;
use App\Models\MediaAsset;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OfficialSetImporter;
use App\Services\Home\HomeCardDeal;
use App\Services\Home\HomeCardPools;
use App\Services\Home\HomeCardWeek;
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
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

const HOME_CARDS_SUBJECT_SLUGS = ['math', 'en', 'ru', 'uz', 'biology', 'chemistry', 'physics', 'history', 'geography', 'informatics', 'literature', 'tr'];

const HOME_CARDS_STORED_GAMES = ['tug_of_war', 'true_false', 'odd_one_out', 'jeopardy'];

const HOME_CARDS_PATHS = ['tug_of_war' => 'tug-of-war', 'true_false' => 'true-false', 'odd_one_out' => 'odd-one-out', 'jeopardy' => 'jeopardy', 'baraban' => 'baraban'];

const HOME_CARDS_DEMO_SUBSTITUTES = ['chemistry', 'geography', 'literature', 'physics', 'russian', 'native', 'turkish', 'english', 'history', 'biology', 'informatics'];

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    fakeAnalyticsRedis();

    $this->official = User::factory()->create();

    config([
        'edugames.analytics.visitor_cookie_enabled' => true,
        'edugames.official_sets.owner_id' => $this->official->id,
        'home.cards.layout' => 'daily',
        'home.cards.enabled' => true,
        'home.cards.experiment.id' => 'five-games-test',
        'home.cards.experiment.salt' => 'test-salt',
    ]);
});

function homeCardsBrowser(int $number): string
{
    return substr(hash('sha256', 'browser-'.$number), 0, 48);
}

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
    $links = homeCardsXpath($response)->query('//section[@aria-labelledby="home-subjects-title"]//a[not(.//h3) and not(ancestor::nav)]');

    return array_map(fn (DOMElement $link): string => trim($link->textContent), iterator_to_array($links, false));
}

/**
 * @return array<string, string>
 */
function homeCardsSubjectLinks(TestResponse $response): array
{
    $links = [];

    foreach (homeCardsXpath($response)->query('//section[@aria-labelledby="home-subjects-title"]//nav[@aria-labelledby="home-more-subjects-title"]//a') as $link) {
        $links[Str::after($link->getAttribute('href'), 'http://localhost')] = trim($link->textContent);
    }

    return $links;
}

function homeCardsText(TestResponse $response, string $query): string
{
    return trim(homeCardsXpath($response)->evaluate('string(//section[@aria-labelledby="home-subjects-title"]'.$query.')'));
}

/**
 * @return list<array{path: string, label: string|null, name: string, text: string, button: string, alt: string, loading: string, image: array{src: string, srcset: string|null, width: string, height: string}}>
 */
function homeCardsPrinted(TestResponse $response): array
{
    $xpath = homeCardsXpath($response);
    $cards = [];

    foreach ($xpath->query('//section[@aria-labelledby="home-subjects-title"]//a[.//h3]') as $link) {
        $image = $xpath->query('.//img', $link)->item(0);
        $paragraphs = array_map(fn (DOMElement $p): string => trim($p->textContent), iterator_to_array($xpath->query('.//p', $link), false));

        $cards[] = [
            'path' => Str::after($link->getAttribute('href'), 'http://localhost'),
            'label' => count($paragraphs) === 2 ? $paragraphs[0] : null,
            'name' => trim($xpath->query('.//h3', $link)->item(0)->textContent),
            'text' => $paragraphs[count($paragraphs) - 1],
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

function homeCardsSet(string $identifier, string $game, string $language, array $overrides = []): ContentSet
{
    $isUuid = Str::isUuid($identifier);

    return ContentSet::query()->create(array_replace([
        'public_id' => (string) Str::ulid(),
        'uuid' => $isUuid ? $identifier : (string) Str::uuid(),
        'owner_id' => test()->official->id,
        'type' => 'game_questions',
        'title' => 'Set '.$identifier,
        'language' => $language,
        'visibility' => 'public',
        'status' => 'published',
        'config' => ['game_key' => $game, 'supported_games' => [$game], ...($isUuid ? [] : ['official_source' => $identifier])],
        'items_count' => 20,
        'plays_count' => 0,
    ], $overrides));
}

/**
 * @return array<string, string> the stored game of every identifier of the language
 */
function homeCardsStoredGames(string $language): array
{
    $games = [];

    foreach (HOME_CARDS_STORED_GAMES as $game) {
        foreach ((array) config('home.cards.pools.'.$game) as $languages) {
            foreach ($languages[$language] ?? [] as $identifier) {
                $games[$identifier] = $game;
            }
        }
    }

    return $games;
}

/**
 * @return array<string, ContentSet>
 */
function homeCardsAllSets(string $language): array
{
    $sets = [];

    foreach (homeCardsStoredGames($language) as $identifier => $game) {
        $sets[$identifier] = homeCardsSet($identifier, $game, $language);
    }

    return $sets;
}

/**
 * @return array<string, array<string, list<string>>>
 */
function homeCardsPools(string $language): array
{
    return array_map(
        fn (array $topics): array => array_map(fn (array $languages): array => $languages[$language] ?? [], $topics),
        (array) config('home.cards.pools'),
    );
}

/**
 * @return array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}
 */
function homeCardsPublic(string $language): array
{
    return app(HomeCardDeal::class)->deal(homeCardsPools($language), homeCardsStoredGames($language), HOME_CARDS_DEMO_SUBSTITUTES, HomeCardDeal::PUBLIC_SEED);
}

/**
 * @return array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}
 */
function homeCardsDealt(string $language, string $browser, string $day): array
{
    return app(HomeCardWeek::class)->deal(homeCardsPools($language), homeCardsStoredGames($language), HOME_CARDS_DEMO_SUBSTITUTES, sha1($browser), $day);
}

/**
 * @param  array{cards: list<array{key: string, set: string|null}>}  $dealt
 * @param  array<string, ContentSet>  $sets
 * @return list<string>
 */
function homeCardsDealtPaths(array $dealt, array $sets, string $locale): array
{
    return array_map(function (array $card) use ($sets, $locale): string {
        if ($card['set'] === null) {
            $slug = $card['key'] === 'tug_math' ? 'math' : App\Support\HomeCards::DEMOS[Str::after($card['key'], 'tug_')]['slug'];

            return '/'.$locale.'/games/tug-of-war/'.$slug;
        }

        return '/'.$locale.'/games/'.HOME_CARDS_PATHS[App\Support\HomeCards::gameFor($card['key'])].'/'.$sets[$card['set']]->uuid;
    }, $dealt['cards']);
}

function homeCardsSyntheticPools(string $language): void
{
    $pools = [];

    foreach (HOME_CARDS_STORED_GAMES as $game) {
        foreach (['math', 'other'] as $topic) {
            $pools[$game][$topic][$language] = array_map(
                fn (int $number): string => "math-{$language}-test-{$game}-{$topic}-{$number}",
                range(1, 6),
            );
        }
    }

    config(['home.cards.pools' => [...$pools, 'baraban' => $pools['tug_of_war']]]);
}

function homeCardsSubscribeOfficial(): void
{
    Subscription::query()->create([
        'user_id' => test()->official->id,
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => 'active',
        'source' => 'test',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
}

/**
 * @return array<string, mixed>
 */
function homeCardsEdit(string $language, int $questions, array $overrides = []): array
{
    return GameSetFactory::payload('true_false', [
        'language' => $language,
        'visibility' => 'public',
        'questions' => array_map(fn (int $number): array => [
            'type' => 'yes_no',
            'prompt' => $number.' + 1 = '.($number + 1),
            'correct_bool' => true,
        ], range(1, $questions)),
        ...$overrides,
    ]);
}

function homeCardsCover(ContentSet $set): string
{
    $uuid = (string) Str::uuid();
    $cdn = 'https://cdn.example.test/f/'.$uuid;
    $asset = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $set->owner_id,
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'width' => 1600,
            'height' => 900,
            'preview_url' => $cdn.'/full.webp',
            'variants' => ['thumb' => $cdn.'/thumb.webp', 'small' => $cdn.'/small.webp', 'medium' => $cdn.'/medium.webp'],
        ]],
    ]);
    $set->forceFill(['cover_media_id' => $asset->getKey()])->save();

    return $cdn;
}

/**
 * @return ArrayObject<int, string>
 */
function homeCardsPoolQueries(): ArrayObject
{
    $queries = new ArrayObject;

    DB::listen(function ($query) use ($queries): void {
        if (str_contains($query->sql, 'from "content_sets"')) {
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
    foreach (['matematika', 'algebra', 'ENGLISH', 'tabiiy_fanlar', 'geografiya', 'informatika', 'rus_tili', 'DE_LANG', 'ES_LANG', 'fizika', 'astronomiya', 'biologiya', 'iqtisodiy_bilim'] as $code) {
        $subject = EducationSubject::query()->firstOrCreate(['code' => $code], [
            'source_uuid' => 'home-cards-subject-'.$code,
            'category' => 'curriculum',
            'name' => $code,
            'slug' => 'home-cards-'.Str::lower($code),
            'is_active' => true,
            'sort_order' => 1,
        ]);

        EducationGrade::query()->whereBetween('number', [1, 11])->get()->each(fn (EducationGrade $grade) => EducationSubjectLevel::query()->firstOrCreate(
            ['subject_id' => $subject->id, 'grade_id' => $grade->id],
            ['grade_number' => $grade->number],
        ));
    }
}

it('prints the twelve demos to everybody under the subjects layout, without counting or a pool query', function (string $layout, array $headers, ?int $browser): void {
    config(['home.cards.layout' => $layout]);
    $queries = homeCardsPoolQueries();

    $page = homeCardsPage($browser === null ? null : homeCardsBrowser($browser), '/uz', $headers);
    $result = $page->viewData('homeCards');

    expect([$result['variant'], $result['context'], $result['day'], $result['daily'], $result['subjects'], $result['substitutions']])
        ->toBe([null, null, null, false, [], []])
        ->and(homeCardsPaths($page))->toBe(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS))
        ->and(array_unique(array_column(homeCardsPrinted($page), 'label')))->toBe([null])
        ->and(homeCardsSubjectLinks($page))->toBe([])
        ->and($page->getContent())->not->toContain('data-home-cards=')
        ->not->toContain('data-home-card-slot')
        ->not->toContain('home-more-subjects-title')
        ->not->toContain('line-clamp-5')
        ->and(homeCardsText($page, '//h2'))->toBe(__('home.subjects.title'))
        ->and($queries->getArrayCopy())->toBe([]);
})->with([
    'a person' => ['subjects', [], 1],
    'a declared bot' => ['subjects', ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'], 1],
    'a visitor without an id' => ['subjects', ['X-Requested-With' => 'XMLHttpRequest'], null],
    'an empty layout' => ['', [], 1],
    'an unknown layout' => ['weekly', [], 1],
    'a layout in capitals' => ['Daily', [], 1],
]);

it('prints the same 12 subjects in the same order under the subjects layout in every language', function (string $locale, string $button, string $hub, array $subjects): void {
    config(['home.cards.layout' => 'subjects']);

    $page = homeCardsPage(homeCardsBrowser(1), '/'.$locale);
    $cards = homeCardsPrinted($page);

    expect(array_column($cards, 'path'))->toBe(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS, $locale))
        ->and(array_map(fn (array $card): array => [$card['name'], $card['text']], $cards))->toBe($subjects)
        ->and(array_column($cards, 'alt'))->toBe(array_column($subjects, 0))
        ->and(array_unique(array_column($cards, 'loading')))->toBe(['lazy'])
        ->and(array_filter(array_column(array_column($cards, 'image'), 'srcset')))->toHaveCount(12)
        ->and(array_unique(array_column($cards, 'button')))->toBe([$button])
        ->and(homeCardsHubLinks($page))->toBe([$hub])
        ->and(homeCardsText($page, '//a[not(.//h3)]/@href'))->toEndWith('/'.$locale.'/games');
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
    'en' => ['en', 'Play', 'View all games', [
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
    'ru' => ['ru', 'Играть', 'Посмотреть все игры', [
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
    'de' => ['de', 'Spielen', 'Alle Spiele ansehen', [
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
    'es' => ['es', 'Jugar', 'Ver todos los juegos', [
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

it('prints twelve cards of the five games in the language of the page', function (string $locale, array $texts): void {
    $sets = homeCardsAllSets($locale);
    $browser = homeCardsBrowser(1);
    $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Tashkent'));
    $dealt = homeCardsDealt($locale, $browser, '20261226');

    $page = homeCardsPage($browser, '/'.$locale);
    $result = $page->viewData('homeCards');
    $cards = homeCardsPrinted($page);
    $keys = array_column($result['cards'], 'key');

    expect($result['daily'])->toBeTrue()
        ->and($result['substitutions'])->toBe([])
        ->and($keys)->toBe(array_column($dealt['cards'], 'key'))
        ->and($cards)->toHaveCount(12)
        ->and(array_column($cards, 'path'))->toBe(homeCardsDealtPaths($dealt, $sets, $locale))
        ->and(array_keys($keys, 'tug_math', true))->toHaveCount(1)
        ->and(array_values(array_unique(array_column($cards, 'loading'))))->toBe(['lazy'])
        ->and(homeCardsText($page, '//h2'))->toBe($texts['title'])
        ->and(homeCardsText($page, '/p'))->toBe($texts['subtitle'])
        ->and(homeCardsText($page, '//nav/h3'))->toBe($texts['more_subjects'])
        ->and(homeCardsHubLinks($page))->toBe([$texts['all_games']])
        ->and(homeCardsText($page, '//a[not(.//h3) and not(ancestor::nav)]/@href'))->toEndWith('/'.$locale.'/games');

    $seen = [];

    foreach ($dealt['cards'] as $place => $card) {
        $printed = $cards[$place];

        expect($printed['alt'])->toBe('');

        if ($card['set'] === null) {
            expect([$printed['label'], $printed['name'], $printed['text']])->toBe([
                __('games.tug_of_war_hub_title', [], $locale),
                __('home.subjects.items.math.name', [], $locale),
                __('home.subjects.items.math.text', [], $locale),
            ]);

            continue;
        }

        $game = App\Support\HomeCards::gameFor($card['key']);
        $seen[$game] = true;

        expect([$printed['label'], $printed['name'], $printed['text'], $printed['button']])->toBe([
            __((string) config('games.supported_games.'.$game.'.label'), [], $locale),
            'Set '.$card['set'],
            $texts[$game],
            __('games.play', [], $locale),
        ], $card['key']);
    }

    expect(array_keys($seen))->toEqualCanonicalizing(['tug_of_war', 'true_false', 'odd_one_out', 'jeopardy', 'baraban']);
})->with([
    'uz' => ['uz', [
        'title' => 'Matematika va mantiq o\'yinlari',
        'subtitle' => 'Rasmli misollar, topqirlik va jamoaviy bellashuv: birini tanlang va sinf bilan boshlang.',
        'tug_of_war' => 'Ikki jamoa savollarga javob berib arqon tortadi',
        'true_false' => 'Gap to\'g\'rimi yoki noto\'g\'rimi, tez toping',
        'odd_one_out' => 'To\'rttadan ortiqchasini toping',
        'jeopardy' => 'Doskadan savol tanlang va ochko to\'plang',
        'baraban' => 'Barabanni aylantiring va chiqqan savolga javob bering',
        'more_subjects' => 'Boshqa fanlar',
        'all_games' => 'Barcha o\'yinlarni ko\'rish',
    ]],
    'en' => ['en', [
        'title' => 'Math and logic games',
        'subtitle' => 'Quick sums, clever puzzles and team contests: pick one and start with your class.',
        'tug_of_war' => 'Two teams answer questions and pull the rope',
        'true_false' => 'Decide quickly whether it is true or false',
        'odd_one_out' => 'Find the one of four that does not belong',
        'jeopardy' => 'Choose a question from the board and score points',
        'baraban' => 'Spin the wheel and answer the question it lands on',
        'more_subjects' => 'Other subjects',
        'all_games' => 'View all games',
    ]],
    'ru' => ['ru', [
        'title' => 'Игры по математике и логике',
        'subtitle' => 'Примеры, задачи на смекалку и командные состязания: выберите игру и начните с классом.',
        'tug_of_war' => 'Две команды отвечают на вопросы и тянут канат',
        'true_false' => 'Быстро решите, верно это или нет',
        'odd_one_out' => 'Найдите лишнее из четырёх',
        'jeopardy' => 'Выбирайте вопросы на доске и набирайте очки',
        'baraban' => 'Крутите барабан и отвечайте на выпавший вопрос',
        'more_subjects' => 'Другие предметы',
        'all_games' => 'Посмотреть все игры',
    ]],
    'de' => ['de', [
        'title' => 'Mathe- und Logikspiele',
        'subtitle' => 'Rechenaufgaben, Knobeleien und Teamwettkämpfe: Wählen Sie ein Spiel und legen Sie mit Ihrer Klasse los.',
        'tug_of_war' => 'Zwei Teams beantworten Fragen und ziehen am Seil',
        'true_false' => 'Entscheide schnell: richtig oder falsch',
        'odd_one_out' => 'Finde unter vieren, was nicht dazugehört',
        'jeopardy' => 'Wähle Fragen vom Brett und sammle Punkte',
        'baraban' => 'Dreh das Rad und beantworte die Frage',
        'more_subjects' => 'Weitere Fächer',
        'all_games' => 'Alle Spiele ansehen',
    ]],
    'es' => ['es', [
        'title' => 'Juegos de matemáticas y lógica',
        'subtitle' => 'Cálculo, ingenio y duelos por equipos: elige uno y empieza con tu clase.',
        'tug_of_war' => 'Dos equipos responden preguntas y tiran de la cuerda',
        'true_false' => 'Decide rápido si es verdadero o falso',
        'odd_one_out' => 'Encuentra el que sobra entre cuatro',
        'jeopardy' => 'Elige preguntas del tablero y suma puntos',
        'baraban' => 'Gira la ruleta y responde la pregunta que salga',
        'more_subjects' => 'Otras asignaturas',
        'all_games' => 'Ver todos los juegos',
    ]],
]);

it('keeps the page of a browser through the day and sign-in and deals anew after midnight in Tashkent', function (): void {
    $sets = homeCardsAllSets('uz');
    $browser = homeCardsBrowser(1);
    $at = function (string $time) use ($browser): array {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Tashkent'));

        return homeCardsPaths(homeCardsPage($browser));
    };
    $saturday = homeCardsDealtPaths(homeCardsDealt('uz', $browser, '20261226'), $sets, 'uz');
    $sunday = homeCardsDealtPaths(homeCardsDealt('uz', $browser, '20261227'), $sets, 'uz');

    expect($saturday)->not->toBe($sunday)
        ->and($at('2026-12-26 00:00:01'))->toBe($saturday)
        ->and($at('2026-12-26 12:00:00'))->toBe($saturday);

    $this->actingAs(User::factory()->create());

    expect($at('2026-12-26 23:59:59'))->toBe($saturday)
        ->and($at('2026-12-27 00:00:01'))->toBe($sunday);
});

it('deals two browsers different pages', function (): void {
    homeCardsAllSets('uz');

    $first = homeCardsPaths(homeCardsPage(homeCardsBrowser(1)));
    $this->flushSession();
    CookieFacade::flushQueuedCookies();

    expect(homeCardsPaths(homeCardsPage(homeCardsBrowser(2))))->not->toBe($first);
});

it('gives a robot and a visitor without an id the same public list with the demo first and no context', function (array $headers, ?int $browser): void {
    $sets = homeCardsAllSets('uz');

    $page = homeCardsPage($browser === null ? null : homeCardsBrowser($browser), '/uz', $headers);
    $result = $page->viewData('homeCards');

    expect([$result['variant'], $result['context'], $result['day'], $result['daily']])->toBe([null, null, null, true])
        ->and(homeCardsPaths($page))->toBe(homeCardsDealtPaths(homeCardsPublic('uz'), $sets, 'uz'))
        ->and(homeCardsPaths($page)[0])->toBe('/uz/games/tug-of-war/math')
        ->and($page->getContent())->not->toContain('data-home-cards=')
        ->not->toContain('data-home-card-slot');
})->with([
    'a declared bot' => [['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'], 1],
    'another declared bot' => [['User-Agent' => 'Mozilla/5.0 (compatible; bingbot/2.0)'], 2],
    'a visitor without an id' => [['X-Requested-With' => 'XMLHttpRequest'], null],
]);

it('signs a context of the printed cards while the counting is on', function (): void {
    homeCardsAllSets('uz');
    $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Tashkent'));
    $browser = homeCardsBrowser(1);

    $page = homeCardsPage($browser);
    $result = $page->viewData('homeCards');
    $context = app(App\Services\Home\HomeCardContexts::class)->read($result['context'], sha1($browser));

    expect($result['variant'])->toBe('five_games_daily')
        ->and($result['day'])->toBe('20261226')
        ->and($context?->variant)->toBe('five_games_daily')
        ->and($context?->day)->toBe('20261226')
        ->and($context?->cards)->toBe(array_map(fn (array $card): array => [$card['key'], $card['target']], $result['cards']))
        ->and($page->getContent())->toContain('data-home-cards=')
        ->toContain('data-home-card-slot="12"');
});

it('shows the daily cards without any counting mark while the experiment is off', function (array $config): void {
    config($config);
    $sets = homeCardsAllSets('uz');
    $this->travelTo(CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Tashkent'));
    $browser = homeCardsBrowser(1);

    $page = homeCardsPage($browser);

    expect($page->viewData('homeCards')['context'])->toBeNull()
        ->and($page->viewData('homeCards')['variant'])->toBeNull()
        ->and(homeCardsPaths($page))->toBe(homeCardsDealtPaths(homeCardsDealt('uz', $browser, '20261226'), $sets, 'uz'))
        ->and($page->getContent())->not->toContain('data-home-cards')
        ->not->toContain('data-home-card-slot');
})->with([
    'switched off' => [['home.cards.enabled' => false]],
    'no salt' => [['home.cards.experiment.salt' => '']],
    'no visitor cookie, for a browser with an old cookie' => [['edugames.analytics.visitor_cookie_enabled' => false]],
]);

it('replaces a set unpublished during the day, and nothing else while the week has no memory', function (string $day, bool $onlyOne): void {
    $this->travelTo(CarbonImmutable::parse($day.' 12:00:00', 'Asia/Tashkent'));
    homeCardsSubscribeOfficial();
    $sets = homeCardsAllSets('uz');
    $browser = homeCardsBrowser(1);
    $before = homeCardsPaths(homeCardsPage($browser));
    $position = collect($before)->search(fn (string $path): bool => str_contains($path, '/true-false/'));
    $gone = collect($sets)->first(fn (ContentSet $set): bool => str_ends_with($before[$position], '/'.$set->uuid));

    $this->actingAs($this->official)->patchJson("/uz/games/{$gone->uuid}/visibility", ['visibility' => 'private'])->assertOk();

    $after = homeCardsPaths(homeCardsPage($browser));
    $changed = array_keys(array_diff_assoc($before, $after));

    expect($after)->not->toContain($before[$position])
        ->and(array_unique($after))->toHaveCount(12);

    if ($onlyOne) {
        expect($changed)->toBe([$position]);
    }
})->with([
    'on Monday' => ['2026-12-28', true],
    'on Sunday' => ['2027-01-03', false],
]);

it('shows a renamed set under its new title on the next load', function (string $segment): void {
    homeCardsSubscribeOfficial();
    $sets = homeCardsAllSets('uz');
    $uuidSets = collect($sets)->filter(fn (ContentSet $set, string $identifier): bool => Str::isUuid($identifier) && data_get($set->config, 'game_key') === 'true_false');

    foreach (range(1, 40) as $number) {
        $this->flushSession();
        CookieFacade::flushQueuedCookies();
        $browser = homeCardsBrowser($number);
        $cards = homeCardsPrinted(homeCardsPage($browser));
        $place = collect($cards)->search(fn (array $card): bool => str_contains($card['path'], '/games/'.$segment.'/')
            && $uuidSets->has(Str::afterLast($card['path'], '/')));

        if ($place !== false) {
            break;
        }
    }

    expect($place)->not->toBeFalse();
    $uuid = Str::afterLast($cards[$place]['path'], '/');

    $this->actingAs($this->official)
        ->put('/uz/games/'.$uuid, GameSetEdit::opened($uuidSets[$uuid], homeCardsEdit('uz', 20, ['title' => 'A renamed set'])))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $renamed = homeCardsPrinted(homeCardsPage($browser))[$place];

    expect([$renamed['name'], $renamed['path']])->toBe(['A renamed set', $cards[$place]['path']]);
})->with([
    'its own card' => ['true-false'],
    'as a Baraban card' => ['baraban'],
]);

it('prints the cover of a set in its small size with the other sizes', function (): void {
    config(['edugames.media.cdn.base_url' => 'https://cdn.example.test']);
    $covers = [];

    foreach (homeCardsAllSets('uz') as $set) {
        $covers[$set->uuid] = homeCardsCover($set);
    }

    $cards = array_filter(homeCardsPrinted(homeCardsPage(homeCardsBrowser(1))), fn (array $card): bool => Str::isUuid(Str::afterLast($card['path'], '/')));

    expect($cards)->toHaveCount(11);

    foreach ($cards as $card) {
        $cdn = $covers[Str::afterLast($card['path'], '/')];

        expect($card['image'])->toBe([
            'src' => $cdn.'/small.webp',
            'srcset' => "{$cdn}/thumb.webp 256w, {$cdn}/small.webp 640w, {$cdn}/medium.webp 1280w, {$cdn}/full.webp 1600w",
            'width' => '1600',
            'height' => '900',
        ]);
    }
});

it('falls back without a cover to the picture of the set and then to the picture of the game', function (string $locale): void {
    homeCardsSyntheticPools($locale);
    $sets = homeCardsAllSets($locale);
    $browser = homeCardsBrowser(1);
    $cards = homeCardsPrinted(homeCardsPage($browser, '/'.$locale));
    $identifiers = array_flip(array_map(fn (ContentSet $set): string => $set->uuid, $sets));
    $english = ['true_false' => 'english-true-false.webp', 'odd_one_out' => 'english-odd-one-out.webp', 'jeopardy' => 'english-jeopardy.webp'];
    $games = array_flip(HOME_CARDS_PATHS);
    $checked = 0;

    foreach ($cards as $card) {
        $identifier = $identifiers[Str::afterLast($card['path'], '/')] ?? null;

        if ($identifier === null) {
            continue;
        }

        $game = $games[explode('/', $card['path'])[3]];
        $expected = $locale === 'en' && str_contains($identifier, '-other-') && isset($english[$game])
            ? 'images/games/'.$english[$game]
            : (string) config('games.supported_games.'.$game.'.image');

        expect($card['image']['src'])->toBe($expected, $identifier)
            ->and($card['image']['srcset'])->toBeNull();
        $checked++;
    }

    expect($checked)->toBe(11);

    $shown = collect($cards)->map(fn (array $card): ?string => $identifiers[Str::afterLast($card['path'], '/')] ?? null)->filter()->first();
    $name = str_replace('math-'.$locale.'-', 'math-', $shown);
    $directory = public_path('images/home-cards');
    $created = ! is_dir($directory) && mkdir($directory);
    copy(public_path('images/games/english-jeopardy.webp'), $directory.'/'.$name.'.webp');

    try {
        $own = collect(homeCardsPrinted(homeCardsPage($browser, '/'.$locale)))
            ->first(fn (array $card): bool => str_ends_with($card['path'], '/'.$sets[$shown]->uuid));

        expect($own['image'])->toBe(['src' => 'images/home-cards/'.$name.'.webp', 'srcset' => null, 'width' => '1024', 'height' => '576']);
    } finally {
        unlink($directory.'/'.$name.'.webp');

        if ($created) {
            rmdir($directory);
        }
    }
})->with(['uz', 'en']);

it('asks the database at most four times on a cold cache and not at all on a warm one', function (): void {
    homeCardsAllSets('en');
    $queries = homeCardsPoolQueries();

    homeCardsPage(homeCardsBrowser(1), '/en');
    expect($queries)->toHaveCount(4);

    homeCardsPage(homeCardsBrowser(1), '/en');
    expect($queries)->toHaveCount(4);
});

it('asks again after ten minutes, also about an empty pool', function (): void {
    $this->freezeTime();
    $queries = homeCardsPoolQueries();

    homeCardsPage(homeCardsBrowser(1));
    homeCardsPage(homeCardsBrowser(1));
    expect($queries)->toHaveCount(4);

    $this->travel(601)->seconds();
    homeCardsPage(homeCardsBrowser(1));
    expect($queries)->toHaveCount(8);
});

it('offers a set of a pool under its identifier, by source and by uuid', function (): void {
    $uuid = 'a3d7af3f-d3f4-46af-8bd0-7be570408a16';
    $bySource = homeCardsSet('math-uz-true-false-01', 'true_false', 'uz');
    homeCardsSet($uuid, 'true_false', 'uz', ['items_count' => 10]);

    $offered = app(HomeCardPools::class)->offered('uz');

    expect(array_keys($offered))->toEqualCanonicalizing(['math-uz-true-false-01', $uuid])
        ->and($offered['math-uz-true-false-01'])->toBe(['uuid' => $bySource->uuid, 'title' => 'Set math-uz-true-false-01', 'image' => null])
        ->and(app(HomeCardPools::class)->offered('uz'))->toBe($offered);
});

it('does not offer a set that cannot be shown and reports it as missing', function (string $identifier, Closure $overrides, bool $deleted = false): void {
    $base = ['game_key' => 'true_false', 'supported_games' => ['true_false'], ...(Str::isUuid($identifier) ? [] : ['official_source' => $identifier])];
    $set = homeCardsSet($identifier, 'true_false', 'uz', $overrides($base));

    if ($deleted) {
        $set->delete();
    }

    expect(app(HomeCardPools::class)->offered('uz'))->toBe([])
        ->and(app(HomeCardPools::class)->missing()['true_false_math']['uz'])->toContain($identifier);
})->with([
    'a source' => ['math-uz-true-false-01'],
    'a uuid' => ['a3d7af3f-d3f4-46af-8bd0-7be570408a16'],
])->with([
    'private' => [fn (array $config): array => ['visibility' => 'private']],
    'deleted' => [fn (array $config): array => [], true],
    'of another owner' => [fn (array $config): array => ['owner_id' => User::factory()->create()->id]],
    'in another language' => [fn (array $config): array => ['language' => 'ru']],
    'of another game' => [fn (array $config): array => ['config' => ['game_key' => 'odd_one_out'] + $config]],
    'with 9 questions' => [fn (array $config): array => ['items_count' => 9]],
    'not published' => [fn (array $config): array => ['status' => 'draft']],
    'of another type' => [fn (array $config): array => ['type' => 'reading']],
    'without a public address' => [fn (array $config): array => ['uuid' => null]],
]);

it('reports the missing identifiers of all ten pools, Baraban included', function (): void {
    $sets = homeCardsAllSets('uz');
    $pools = app(HomeCardPools::class);

    expect(array_filter($pools->missing(), fn (array $languages): bool => isset($languages['uz'])))->toBe([]);

    $gone = config('home.cards.pools.baraban.math.uz.0');
    $sets[$gone]->update(['visibility' => 'private']);
    $missing = $pools->missing();

    expect($missing['baraban_math']['uz'])->toBe([$gone])
        ->and(array_keys(array_filter($missing, fn (array $languages): bool => isset($languages['uz']))))
        ->toContain('baraban_math')
        ->toHaveCount(2);
});

it('stops offering a set after an ordinary edit and keeps the others', function (Closure $edit): void {
    homeCardsSubscribeOfficial();
    $set = homeCardsImported('uz', 'math-uz-true-false-01');
    homeCardsSet('math-uz-true-false-02', 'true_false', 'uz');
    $pools = app(HomeCardPools::class);

    expect(array_keys($pools->offered('uz')))->toEqualCanonicalizing(['math-uz-true-false-01', 'math-uz-true-false-02']);

    $this->actingAs($this->official);
    $edit($set);

    expect(array_keys($pools->offered('uz')))->toBe(['math-uz-true-false-02']);
})->with([
    'made private' => [fn (ContentSet $set) => test()->patchJson("/uz/games/{$set->uuid}/visibility", ['visibility' => 'private'])->assertOk()],
    'moved to another language' => [fn (ContentSet $set) => test()->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, homeCardsEdit('ru', 20)))->assertRedirect()->assertSessionHasNoErrors()],
    'cut to 9 questions' => [fn (ContentSet $set) => test()->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, homeCardsEdit('uz', 9)))->assertRedirect()->assertSessionHasNoErrors()],
    'deleted' => [fn (ContentSet $set) => test()->delete('/uz/games/'.$set->uuid)->assertRedirect()],
]);

it('fills every place with a demo when no set is offered', function (): void {
    $page = homeCardsPage(homeCardsBrowser(1));
    $paths = homeCardsPaths($page);

    expect($page->viewData('homeCards')['substitutions'])->toHaveCount(11)
        ->and($paths)->toEqualCanonicalizing(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS))
        ->and(array_unique(array_column(homeCardsPrinted($page), 'label')))->toBe(['Arqon tortish']);
});

it('links the eleven other subjects under the daily cards, for people and robots', function (array $headers): void {
    $page = homeCardsPage(homeCardsBrowser(1), '/de', $headers);
    $links = homeCardsSubjectLinks($page);
    $slugs = array_slice(HOME_CARDS_SUBJECT_SLUGS, 1);

    expect(array_keys($links))->toBe(homeCardsDemoPaths($slugs, 'de'))
        ->and(array_values($links))->toBe(array_map(
            fn (string $subject): string => __('home.subjects.items.'.$subject.'.name', [], 'de'),
            array_slice(array_keys(App\Support\HomeCards::DEMOS), 1),
        ))
        ->and($page->getContent())->toContain('min-h-11');

    $this->get(array_keys($links)[0])->assertOk();
    $this->get(array_keys($links)[10])->assertOk();
})->with([
    'a person' => [[]],
    'a robot' => [['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']],
]);

it('opens every card of a daily page at its printed address after an import of the real files', function (string $locale): void {
    $stored = homeCardsStoredGames($locale);
    $printed = array_values(array_filter(array_column(homeCardsPublic($locale)['cards'], 'set')));
    $imported = 0;

    foreach ($stored as $identifier => $game) {
        if (! in_array($identifier, $printed, true)) {
            homeCardsSet($identifier, $game, $locale);
        } elseif (! Str::isUuid($identifier)) {
            homeCardsImported($locale, $identifier);
            $imported++;
        }
    }

    foreach (array_filter($printed, fn (string $identifier): bool => Str::isUuid($identifier)) as $uuid) {
        $source = collect($stored)->filter(fn (string $game, string $identifier): bool => $game === $stored[$uuid]
            && ! Str::isUuid($identifier) && ! in_array($identifier, $printed, true))->keys()->first();
        ContentSet::query()->where('config->official_source', $source)->get()->each->forceDelete();
        homeCardsImported($locale, $source)->forceFill(['uuid' => $uuid, 'config->official_source' => null])->save();
    }

    $paths = homeCardsPaths(homeCardsPage(null, '/'.$locale, ['X-Requested-With' => 'XMLHttpRequest']));

    expect($imported)->toBeGreaterThan(0)
        ->and($paths)->toHaveCount(12);

    foreach ($paths as $path) {
        expect($this->get($path)->getStatusCode())->toBe(200, $locale.' '.$path);
    }
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('prints the unchanged image of the demo on a daily page', function (): void {
    homeCardsAllSets('uz');
    $demo = fn (): array => collect(homeCardsPrinted(homeCardsPage(homeCardsBrowser(1))))->firstWhere('path', '/uz/games/tug-of-war/math')['image'];

    $daily = $demo();
    config(['home.cards.layout' => 'subjects']);

    expect($daily)->toBe($demo())
        ->and($daily['src'])->toBe('images/games/tug-of-war-demo/97566b1a-b527-58eb-bd65-fa2effb533c5-textless.webp')
        ->and($daily['srcset'])->toEndWith(' 1280w');
});

it('keeps the cached pools apart by language', function (): void {
    $uzbek = homeCardsSet('math-uz-true-false-01', 'true_false', 'uz');
    $english = homeCardsSet('math-en-true-false-01', 'true_false', 'en');
    $pools = app(HomeCardPools::class);

    expect($pools->offered('uz')['math-uz-true-false-01']['uuid'])->toBe($uzbek->uuid)
        ->and(array_keys($pools->offered('en')))->toBe(['math-en-true-false-01'])
        ->and($pools->offered('en')['math-en-true-false-01']['uuid'])->toBe($english->uuid);
});

it('asks again at once when the configured list or the smallest size changes', function (): void {
    $queries = homeCardsPoolQueries();
    $pools = app(App\Services\Home\HomeCardPools::class);
    $pools->offered('uz');
    $asked = count($queries);
    $pools->offered('uz');

    expect($asked)->toBeGreaterThan(0)
        ->and($queries)->toHaveCount($asked);

    config(['home.cards.pools.jeopardy.math.uz' => array_slice(config('home.cards.pools.jeopardy.math.uz'), 1)]);
    $pools->offered('uz');

    expect($queries)->toHaveCount($asked + 1);

    config(['home.cards.pool_min_questions' => 11]);
    $pools->offered('uz');

    expect(count($queries))->toBeGreaterThan($asked + 1);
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

    $page = homeCardsPage(homeCardsBrowser(1));

    expect($page->viewData('homeCards')['daily'])->toBeTrue()
        ->and(app(HomeCardPools::class)->offered('uz')['math-uz-true-false-01']['uuid'])->toBe($set->uuid);
});

it('answers with the control page and one warning when the pools cannot be read', function (Closure $break, array $context): void {
    homeCardsAllSets('uz');
    $warnings = homeCardsFailureWarnings();
    $break();

    foreach ([1, 2] as $visit) {
        $page = homeCardsPage(homeCardsBrowser(1));

        expect($page->viewData('homeCards')['variant'])->toBeNull()
            ->and($page->viewData('homeCards')['daily'])->toBeFalse()
            ->and($page->viewData('homeCards')['subjects'])->toBe([])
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

    homeCardsPage(homeCardsBrowser(1));
    expect($warnings)->toHaveCount(1);

    $this->travel(59)->minutes();
    homeCardsPage(homeCardsBrowser(1));
    expect($warnings)->toHaveCount(1);

    $this->travel(2)->minutes();
    homeCardsPage(homeCardsBrowser(1));
    expect($warnings)->toHaveCount(2);
});

it('keeps the daily cards when a full cache refuses the pools without an exception', function (): void {
    homeCardsAllSets('uz');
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
        $page = homeCardsPage(homeCardsBrowser(1));

        expect($page->viewData('homeCards')['daily'])->toBeTrue()
            ->and($page->viewData('homeCards')['variant'])->toBe('five_games_daily')
            ->and($page->viewData('homeCards')['substitutions'])->toBe([]);
    }

    expect($warnings)->toHaveCount(0);
});

it('answers with the control page and one warning per visit when the cache that throttles the warning fails too', function (Closure $break): void {
    homeCardsAllSets('uz');
    $warnings = homeCardsFailureWarnings();
    $break();

    foreach ([1, 2] as $visit) {
        $page = homeCardsPage(homeCardsBrowser(1));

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

    $page = homeCardsPage(homeCardsBrowser(1));

    expect($page->viewData('homeCards')['variant'])->toBeNull()
        ->and(homeCardsPaths($page))->toBe(homeCardsDemoPaths(HOME_CARDS_SUBJECT_SLUGS))
        ->and($warnings)->toHaveCount(1);
});
