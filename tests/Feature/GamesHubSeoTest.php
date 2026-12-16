<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function gamesHubJsonLd(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    return array_map(function (string $block): array {
        $decoded = json_decode(trim($block), true);

        expect($decoded)->toBeArray();

        return $decoded;
    }, $matches[1]);
}

it('serves the games hub with its search snippet and heading in every locale', function (string $locale): void {
    $title = trans('seo.pages.games_index.title', [], $locale);
    $description = trans('seo.pages.games_index.description', [], $locale);
    $heading = trans('games.hub_heading', [], $locale);

    expect([$title, $description, $heading])->each->not->toStartWith('seo.')
        ->and($heading)->not->toBe('games.hub_heading')
        ->and(mb_strlen($title))->toBeLessThanOrEqual(60)
        ->and(mb_strlen($description))->toBeLessThanOrEqual(160);

    $response = $this->get("/{$locale}/games");

    expect(substr_count((string) $response->getContent(), '<h1'))->toBe(1);

    $response
        ->assertOk()
        ->assertSee('<title>'.e($title).'</title>', false)
        ->assertSee('<meta name="description" content="'.e($description).'"', false)
        ->assertSee('<h1 class="dashboard-page-title">'.e($heading).'</h1>', false);
})->with(['uz', 'ru', 'en', 'de', 'es']);

it('pins the hub title, description and heading per locale', function (string $locale, string $title, string $description, string $heading): void {
    $this->get("/{$locale}/games")
        ->assertOk()
        ->assertSee('<title>'.e($title).'</title>', false)
        ->assertSee('<meta name="description" content="'.e($description).'"', false)
        ->assertSee('<h1 class="dashboard-page-title">'.e($heading).'</h1>', false);
})->with([
    'uz' => ['uz', "Ta'limiy o'yinlar — bepul onlayn o'yinlar - EduGames.uz", "Arqon tortish, bayroqlar, xotira, mental arifmetika va boshqa bepul ta'limiy o'yinlar. Ro'yxatdan o'tmasdan telefon yoki kompyuterda o'ynang.", "Bepul ta'limiy o'yinlar"],
    'en' => ['en', 'Games — free online educational games - EduGames.uz', 'Tug of war, flags, memory, mental arithmetic and more free educational games. Play on your phone or computer without signing up.', 'Free online educational games'],
    'ru' => ['ru', 'Игры — бесплатные онлайн-игры без регистрации - EduGames.uz', 'Перетягивание каната, флаги, память, ментальная арифметика и другие бесплатные обучающие игры. Играйте на телефоне или компьютере без регистрации.', 'Бесплатные онлайн-игры'],
    'de' => ['de', 'Spiele — kostenlose Online-Lernspiele - EduGames.uz', 'Tauziehen, Flaggen, Memory, Kopfrechnen und weitere kostenlose Lernspiele. Ohne Anmeldung auf dem Handy oder Computer spielen.', 'Kostenlose Online-Spiele'],
    'es' => ['es', 'Juegos — juegos educativos online gratis - EduGames.uz', 'Tira y afloja, banderas, memoria, cálculo mental y más juegos educativos gratis. Juega en el móvil o el ordenador sin registrarte.', 'Juegos online gratis'],
]);

it('keeps both search phrases in the uz hub title or heading', function (): void {
    $title = mb_strtolower(trans('seo.pages.games_index.title', [], 'uz'));
    $heading = mb_strtolower(trans('games.hub_heading', [], 'uz'));

    expect($title)->toContain("ta'limiy o'yinlar")
        ->and(str_contains($title, "onlayn o'yinlar") || str_contains($heading, "onlayn o'yinlar"))->toBeTrue();
});

it('describes the hub as a collection of the catalog games with a breadcrumb', function (string $locale): void {
    $html = (string) $this->get("/{$locale}/games")->assertOk()->getContent();
    $blocks = gamesHubJsonLd($html);
    $types = array_column($blocks, '@type');

    expect($types)->toBe(['CollectionPage', 'BreadcrumbList'])
        ->and($html)->not->toContain('FAQPage');

    $collection = $blocks[0];
    $items = $collection['mainEntity']['itemListElement'];

    expect($collection['name'])->toBe(trans('games.hub_heading', [], $locale))
        ->and($collection['description'])->toBe(trans('seo.pages.games_index.description', [], $locale))
        ->and($collection['url'])->toBe("http://localhost/{$locale}/games")
        ->and($collection['inLanguage'])->toBe($locale)
        ->and($collection['mainEntity']['@type'])->toBe('ItemList')
        ->and($items)->toHaveCount(15)
        ->and(array_column($items, 'position'))->toBe(range(1, 15));

    foreach ($items as $item) {
        expect($item['@type'])->toBe('ListItem')
            ->and($item['url'])->toStartWith("http://localhost/{$locale}/games");

        $this->get(substr($item['url'], strlen('http://localhost')))->assertOk();
    }

    expect(array_column($items, 'url'))->toBe(array_map(fn (string $path): string => "http://localhost/{$locale}/games{$path}", [
        '/tug-of-war', '/baraban', '/match-pairs', '/grouping', '/jeopardy', '/tickets', '/true-false',
        '/odd-one-out', '/colors', '/memory', '/mental-arithmetic', '/flags', '/online', '/speed-reading', '/online-quiz/live',
    ]))
        ->and(array_column($items, 'name'))->toBe(array_values(array_map(
            fn (array $game): string => trans($game['label'], [], $locale),
            config('games.catalog'),
        )));

    expect(array_column($blocks[1]['itemListElement'], 'item'))->toBe([
        "http://localhost/{$locale}",
        "http://localhost/{$locale}/games",
    ]);
})->with(['uz', 'ru', 'en', 'de', 'es']);

it('renders locale head tags from every enabled locale on the hub and a game hub', function (string $locale, string $path): void {
    $html = (string) $this->get("/{$locale}{$path}")->assertOk()->getContent();
    $regional = config("localization.enabled.{$locale}.regional");

    expect($html)->toContain('<link rel="canonical" href="http://localhost/'.$locale.$path.'">')
        ->toContain('<link rel="alternate" hreflang="x-default" href="http://localhost/uz'.$path.'">')
        ->toContain('<meta property="og:locale" content="'.$regional.'">');

    foreach (array_keys(config('localization.enabled')) as $alternate) {
        expect($html)->toContain('<link rel="alternate" hreflang="'.$alternate.'" href="http://localhost/'.$alternate.$path.'">');
    }
})->with(['uz', 'ru', 'en', 'de', 'es'])->with(['/games', '/games/tug-of-war', '/games/colors']);

it('builds every JSON-LD URL on the canonical origin, not the request host', function (string $path): void {
    config(['app.public_url' => 'https://edugames.example']);

    $html = (string) $this->get('http://stray-host.example/uz'.$path)->assertOk()->getContent();
    $urls = [];

    foreach (gamesHubJsonLd($html) as $block) {
        array_push($urls, ...array_column($block['itemListElement'] ?? $block['mainEntity']['itemListElement'] ?? [], 'item'));
        array_push($urls, ...array_column($block['mainEntity']['itemListElement'] ?? [], 'url'));
        if (isset($block['url']) && in_array($block['@type'] ?? '', ['CollectionPage', 'Game'], true)) {
            $urls[] = $block['url'];
        }
    }

    expect($html)->toContain('<link rel="canonical" href="https://edugames.example/uz'.$path.'">')
        ->and($urls)->not->toBeEmpty();

    foreach ($urls as $url) {
        expect($url)->toStartWith('https://edugames.example/uz');
    }
})->with(['/games', '/games/jeopardy', '/games/colors', '/games/flags', '/games/memory', '/games/mental-arithmetic']);

it('pins the uz lead and definition heading the owner reviews', function (): void {
    $this->get('/uz/games')
        ->assertOk()
        ->assertSee(e("Darsda va uyda o'ynaladigan bepul ta'limiy o'yinlar: ko'pchiligi uchun ro'yxatdan o'tish shart emas."), false)
        ->assertSee(e("Ta'limiy o'yinlar nima va darsda qanday ishlatiladi?"), false);
});

it('pins the uz titles of the curated game pages and one explainer heading', function (string $path, string $title): void {
    $this->get('/uz'.$path)->assertOk()->assertSee('<title>'.e($title).'</title>', false);
})->with([
    ['/games/tug-of-war', "Arqon tortish o'yini - EduGames.uz"],
    ['/games/baraban', "Baraban o'yini - EduGames.uz"],
    ['/games/match-pairs', "Juftini top o'yini - EduGames.uz"],
    ['/games/grouping', "Guruhlash o'yini - EduGames.uz"],
    ['/games/jeopardy', "Jeopardy o'yini - EduGames.uz"],
    ['/games/tickets', "Biletlar o'yini - EduGames.uz"],
    ['/games/true-false', "To'g'ri / Noto'g'ri o'yini - EduGames.uz"],
    ['/games/online', "Online arqon tortish o'yini - EduGames.uz"],
    ['/games/online-quiz/live', "Edu Quiz - sinf uchun jonli o'yin - EduGames.uz"],
    ['/games/speed-reading', "O'qish marafoni - EduGames.uz"],
]);

it('pins the tug of war explainer heading', function (): void {
    $this->get('/uz/games/tug-of-war')
        ->assertOk()
        ->assertSee(e("Arqon tortish o'yini qanday o'ynaladi?"), false);
});
