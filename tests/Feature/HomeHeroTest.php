<?php

use App\Models\User;
use App\Services\Home\HomeCardExperiment;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\HomeCardRun;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function homeHero(Tests\TestCase $test, string $locale = 'uz'): string
{
    $html = (string) $test->get('/'.$locale)->assertOk()->getContent();

    return (string) Str::match('#<section\s[^>]*\sdata-home-hero.*?</section>#s', $html);
}

/**
 * @return list<string>
 */
function heroItems(string $hero, string $kind): array
{
    preg_match_all('/data-hero-item="'.$kind.':([^"]+)"/', $hero, $items);

    return $items[1];
}

it('decorates the hero only inside its term in Tashkent', function (string $moment, bool $inSeason): void {
    $this->travelTo(CarbonImmutable::parse($moment, 'Asia/Tashkent'));

    $hero = homeHero($this);

    expect(str_contains($hero, 'home-hero--season'))->toBe($inSeason)
        ->and(substr_count($hero, 'season-tree'))->toBe($inSeason ? 3 : 0)
        ->and(str_contains($hero, 'home-hero__garland'))->toBe($inSeason);
})->with([
    'the day before' => ['2026-12-26 23:59:59', false],
    'the first day' => ['2026-12-27 00:00:00', true],
    'the last day' => ['2027-01-05 23:59:59', true],
    'the day after' => ['2027-01-06 00:00:00', false],
]);

it('orders the games as the catalogue does with tug of war last', function (): void {
    $games = array_keys(config('games.catalog'));

    expect(heroItems(homeHero($this), 'game'))
        ->toBe([...array_values(array_diff($games, ['online_tug_of_war', 'tug_of_war'])), 'tug_of_war']);
});

it('offers the five materials in the order of their hub', function (): void {
    expect(heroItems(homeHero($this), 'material'))
        ->toBe(['crossword', 'worksheet', 'math-crossword', 'topic', 'presentation']);
});

it('has both small copies of every cover it names, chess included', function (): void {
    config()->set('games.catalog.chess', ['guest_playable' => false, 'label' => 'chess.meta.title', 'image' => 'images/games/chess.webp', 'route_name' => 'games.chess.hub']);
    preg_match_all('#https?://[^/"]+(/images/(?:games|materials)/[^ ",]+\.webp)#', homeHero($this), $covers);
    $covers = array_unique($covers[1]);

    foreach ($covers as $cover) {
        expect($cover)->toMatch('/-(320|480)\.webp$/')
            ->and(is_file(public_path($cover)))->toBeTrue("{$cover} is missing");
        [$width, $height] = getimagesize(public_path($cover));
        expect($width)->toBe((int) Str::match('/-(\d+)\.webp$/', $cover))
            ->and(round($width / $height, 1))->toBe(1.8);
    }

    expect(implode(' ', $covers))->toContain('/chess-320.webp')
        ->and($covers)->toHaveCount(2 * (count(config('games.catalog')) - 1 + 5));
});

it('gives a waiting card no picture to load', function (): void {
    $waiting = Str::betweenFirst(homeHero($this), '<template>', '</template>');

    expect($waiting)->toContain('data-src="')
        ->and($waiting)->not->toMatch('/\ssrc(set)?="/');
});

it('says which game asks for an account to a guest only', function (): void {
    $note = 'aria-label="'.e(__('games.hub_badges.sign_in_to_host', [], 'uz')).'"';
    $locked = collect(config('games.catalog'))->except('online_tug_of_war')->where('guest_playable', false)->count();

    expect($locked)->toBeGreaterThan(0)
        ->and(substr_count(homeHero($this), $note))->toBe($locked);

    $this->actingAs(User::factory()->create());
    expect(homeHero($this))->not->toContain($note);
});

it('counts presses only while the card experiment runs and the term lasts', function (string $day, bool $enabled, ?string $until, bool $isCounted): void {
    $this->travelTo(CarbonImmutable::parse($day));
    config()->set('home.hero.count_until', $until);
    config()->set('home.cards.layout', 'daily');
    config()->set('home.cards.enabled', $enabled);
    config()->set('home.cards.experiment.id', 'five-games-hero');
    config()->set('home.cards.experiment.salt', 'home-hero-test-salt');
    config()->set('edugames.analytics.visitor_cookie_enabled', true);
    expect(app(HomeCardExperiment::class)->enabled())->toBe($enabled);

    $view = (string) $this->blade('<x-home.hero :games="[]" :materials="[]" games-url="/uz/games" materials-url="/uz/materials" />');

    expect(str_contains($view, 'data-hero-count="'.route('api.home-cards.events.store').'"'))->toBe($isCounted)
        ->and(str_contains($view, 'data-hero-count'))->toBe($isCounted);
})->with([
    'the last day' => ['2027-01-10 23:59:59', true, '2027-01-10', true],
    'the day after' => ['2027-01-11 00:00:00', true, '2027-01-10', false],
    'no term' => ['2027-01-10 12:00:00', true, null, false],
    'a day that is written badly' => ['2027-01-10 12:00:00', true, '2027-1-31', false],
    'a day that does not exist' => ['2027-01-10 12:00:00', true, '2027-02-30', false],
    'the experiment is off' => ['2027-01-10 12:00:00', false, '2027-01-10', false],
]);

it('keeps the words, the field and the buttons when the catalogue is empty', function (): void {
    config()->set('games.catalog', []);

    $hero = homeHero($this);

    expect($hero)->toContain('home-hero--words')
        ->and($hero)->toContain('id="home-hero-search-input"')
        ->and(substr_count($hero, 'class="home-hero__button'))->toBe(2)
        ->and($hero)->not->toContain('data-turn-row');
});

it('names the page and its search field in the language of the page', function (string $locale, string $title, string $sentence, string $placeholder): void {
    $hero = html_entity_decode(homeHero($this, $locale), ENT_QUOTES);

    expect(substr_count($hero, '<h1'))->toBe(1)
        ->and($hero)->toContain('class="home-hero__title">'.$title.'</h1>')
        ->and($hero)->toContain($sentence)
        ->and($hero)->toContain('placeholder="'.$placeholder.'"')
        ->and($hero)->not->toMatch('/home\.hero\.|materials\.[a-z_]+title/');
})->with([
    ['uz', "Dars uchun o'yinlar va materiallar", "O'qituvchilar uchun: tayyor o'yinni oching yoki o'z savollaringizdan yangisini tuzing.", 'Qidiring: matematika, bayroq'],
    ['ru', 'Игры и материалы для урока', 'Для учителей: откройте готовую игру или соберите новую из своих вопросов.', 'Найдите: математика, флаги'],
    ['de', 'Spiele und Materialien für den Unterricht', 'Kreuzworträtsel und Aufgaben erstellt die KI.', 'Suchen: Mathe, Flaggen'],
]);

it('leaves the counters of the twelve cards alone', function (): void {
    expect(homeHero($this))->not->toContain('data-home-card-slot');
});

it('names in the page only things the counter accepts, until the configured last day', function (): void {
    $lastDay = CarbonImmutable::parse(config('home.hero.count_until').' 23:59:59');
    $this->travelTo($lastDay);
    $cards = HomeCardRun::start($this);

    try {
        config()->set('home.cards.layout', 'daily');
        $hero = homeHero($this);
        preg_match_all('/data-hero-item="([^"]+)"/', $hero, $pressed);
        $items = array_values(array_unique([...$pressed[1], 'search']));

        expect($hero)->toContain('data-hero-count="'.route('api.home-cards.events.store').'"')
            ->and(count($items))->toBeGreaterThan(20);

        foreach (array_chunk($items, 20) as $chunk) {
            $cards->send('one', null, array_map(fn (string $item): array => ['event' => 'hero_pressed', 'item' => $item], $chunk))
                ->assertOk()
                ->assertJson(['accepted' => count($chunk), 'refused' => 0]);
        }

        $this->travelTo($lastDay->addSecond());
        expect(homeHero($this))->not->toContain('data-hero-count');
    } finally {
        $cards->stop();
    }
});
