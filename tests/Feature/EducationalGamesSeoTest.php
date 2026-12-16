<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;

uses(RefreshDatabase::class);

const EDUCATIONAL_LOCALES = ['uz', 'ru', 'en', 'de', 'es'];

const GAME_HUB_PAGES = [
    'tug_of_war' => ['/games/tug-of-war', 'games_tug-of-war_hub'],
    'baraban' => ['/games/baraban', 'games_baraban_hub'],
    'match_pairs' => ['/games/match-pairs', 'games_match-pairs_hub'],
    'grouping' => ['/games/grouping', 'games_grouping_hub'],
    'jeopardy' => ['/games/jeopardy', 'games_jeopardy_hub'],
    'tickets' => ['/games/tickets', 'games_tickets_hub'],
    'true_false' => ['/games/true-false', 'games_true-false_hub'],
    'odd_one_out' => ['/games/odd-one-out', 'games_odd-one-out_hub'],
];

function educationalJsonLd(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

    return array_map(fn (string $block): array => json_decode(trim($block), true, flags: JSON_THROW_ON_ERROR), $matches[1]);
}

function educationalBreadcrumb(string $html): array
{
    $crumbs = array_values(array_filter(educationalJsonLd($html), fn (array $block): bool => ($block['@type'] ?? null) === 'BreadcrumbList'));

    expect($crumbs)->toHaveCount(1);

    return $crumbs[0]['itemListElement'];
}

function educationalXpath(string $html): DOMXPath
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

it('opens the hub with the lead, the definition and five questions in every locale', function (string $locale): void {
    $html = (string) $this->get("/{$locale}/games")->assertOk()->getContent();
    $definition = trans('games.hub_intro.definition', [], $locale);
    $firstSentence = preg_split('/(?<=[.?!])\s/u', $definition)[0];

    expect($html)->toContain(e(trans('games.games_hub_subtitle', [], $locale)))
        ->toContain('<h2 class="min-w-0 text-base font-semibold text-gray-900 dark:text-white/90">'.e(trans('games.hub_intro.definition_title', [], $locale)).'</h2>')
        ->toContain(e($firstSentence))
        ->and(substr_count($html, '<details'))->toBe(5);

    foreach (trans('games.hub_faq.items', [], $locale) as $item) {
        expect($html)->toContain(e($item['question']))->toContain(e($item['answer']));
    }

    $definitionAt = strpos($html, e(trans('games.hub_intro.definition_title', [], $locale)));
    $introAt = strpos($html, e(trans('games.hub_intro.title', [], $locale)));
    $faqAt = strpos($html, 'id="games-hub-faq-title"');

    expect($definitionAt)->toBeLessThan($introAt)
        ->and($introAt)->toBeLessThan($faqAt);
})->with(EDUCATIONAL_LOCALES);

it('links the pricing and create answers as separate elements after their text', function (): void {
    $xpath = educationalXpath((string) $this->get('/uz/games')->assertOk()->getContent());
    $links = $xpath->query('//details/a');

    expect($links->length)->toBe(2)
        ->and($links->item(0)->getAttribute('href'))->toBe(route('pricing.index', ['locale' => 'uz']))
        ->and($links->item(1)->getAttribute('href'))->toBe(route('games.create', ['locale' => 'uz']))
        ->and($xpath->query('//details/a/preceding-sibling::p')->length)->toBe(2);

    $this->get(route('games.create', ['locale' => 'uz']))->assertRedirect();
});

it('gives each game hub its own snippet, explainer, breadcrumb trail and JSON-LD', function (string $game, string $locale): void {
    [$path, $pageKey] = GAME_HUB_PAGES[$game];
    $html = (string) $this->get("/{$locale}{$path}")->assertOk()->getContent();
    $about = trans("games.hub_about.{$game}", [], $locale);
    $title = trans("seo.pages.{$pageKey}.title", [], $locale);
    $description = trans("seo.pages.{$pageKey}.description", [], $locale);

    expect(Lang::hasForLocale("seo.pages.{$pageKey}.title", $locale))->toBeTrue()
        ->and(Lang::hasForLocale("seo.pages.{$pageKey}.description", $locale))->toBeTrue()
        ->and(Lang::hasForLocale("games.hub_about.{$game}", $locale))->toBeTrue()
        ->and($html)->toContain('<title>'.e($title).'</title>')
        ->toContain('<meta name="description" content="'.e($description).'"')
        ->not->toContain('content="'.e(trans('seo.pages.default.description', [], $locale)).'"')
        ->toContain(e($about['title']))
        ->toContain(e($about['what']))
        ->toContain(e($about['fit']));

    foreach ($about['steps'] as $step) {
        expect($html)->toContain('<li>'.e($step).'</li>');
    }

    foreach ($about['faq'] as $item) {
        expect($html)->toContain(e($item['question']))->toContain(e($item['answer']));
    }

    $xpath = educationalXpath($html);
    $gamesUrl = "/{$locale}/games";

    // The visual breadcrumb went with O-369; the one in-page route upward is
    // the header's back control, and the trail itself stays in the JSON-LD.
    expect($xpath->query('//div[contains(@class, "dashboard-page-header")]//a[@href="'.$gamesUrl.'"]')->length)->toBe(1)
        ->and($xpath->query('//a[contains(@class, "dashboard-page-tile--back")][@href="'.$gamesUrl.'"][@aria-label]')->length)->toBe(1)
        ->and($xpath->query('//div[contains(@class, "dashboard-page-header")]//nav[@aria-label]/ol')->length)->toBe(0)
        ->and(trim($xpath->query('//h1')->item(0)?->textContent ?? ''))->not->toBe('');

    $crumbs = educationalBreadcrumb($html);

    expect(array_column($crumbs, 'position'))->toBe([1, 2, 3])
        ->and(array_column($crumbs, 'item'))->toBe([
            "http://localhost/{$locale}",
            "http://localhost/{$locale}/games",
            "http://localhost/{$locale}{$path}",
        ]);
})->with(array_keys(GAME_HUB_PAGES))->with(EDUCATIONAL_LOCALES);

it('gives the two online pages a curated snippet and a breadcrumb trail', function (string $path, string $pageKey, string $locale): void {
    $html = (string) $this->get("/{$locale}{$path}")->assertOk()->getContent();
    $description = trans("seo.pages.{$pageKey}.description", [], $locale);

    expect(Lang::hasForLocale("seo.pages.{$pageKey}.title", $locale))->toBeTrue()
        ->and(Lang::hasForLocale("seo.pages.{$pageKey}.description", $locale))->toBeTrue()
        ->and($html)->toContain('<title>'.e(trans("seo.pages.{$pageKey}.title", [], $locale)).'</title>')
        ->toContain('<meta name="description" content="'.e($description).'"')
        ->not->toContain('content="'.e(trans('seo.pages.default.description', [], $locale)).'"')
        ->and(array_column(educationalBreadcrumb($html), 'item'))->toBe([
            "http://localhost/{$locale}",
            "http://localhost/{$locale}/games",
            "http://localhost/{$locale}{$path}",
        ]);
})->with([
    'online tug of war' => ['/games/online', 'games_online'],
    'online quiz' => ['/games/online-quiz/live', 'games_online-quiz_live'],
])->with(EDUCATIONAL_LOCALES);

it('keeps breadcrumb JSON-LD off the spectator and join-only online pages', function (string $path): void {
    $html = (string) $this->get($path)->assertOk()->getContent();

    expect(array_column(educationalJsonLd($html), '@type'))->not->toContain('BreadcrumbList');
})->with(['/uz/games/online/watch', '/uz/games/online-quiz/room']);

it('lists the free games with their game block and a breadcrumb trail', function (string $game): void {
    $html = (string) $this->get("/uz/games/{$game}")->assertOk()->getContent();

    expect(array_column(educationalJsonLd($html), '@type'))->toBe(['Game', 'BreadcrumbList'])
        ->and(array_column(educationalBreadcrumb($html), 'item'))->toBe([
            'http://localhost/uz',
            'http://localhost/uz/games',
            "http://localhost/uz/games/{$game}",
        ]);
})->with(['colors', 'flags', 'memory', 'mental-arithmetic']);

it('sends guests from the online quiz card to the live page and members to their subjects', function (): void {
    $live = route('games.online-quiz.live', ['locale' => 'uz']);
    $hub = route('games.online-quiz.hub', ['locale' => 'uz']);
    $cardLinks = fn (string $html, string $href): int => educationalXpath($html)->query('//article//a[@href="'.$href.'"]')->length;

    $guest = (string) $this->get('/uz/games')->assertOk()->getContent();

    expect($cardLinks($guest, $live))->toBe(2)
        ->and($cardLinks($guest, $hub))->toBe(0);

    $this->actingAs(User::factory()->create());
    $member = (string) $this->get('/uz/games')->assertOk()->getContent();

    expect($cardLinks($member, $hub))->toBe(2)
        ->and($cardLinks($member, $live))->toBe(0);
});

it('points the live page back and brand links at the games hub for guests', function (string $path): void {
    $xpath = educationalXpath((string) $this->get($path)->assertOk()->getContent());
    $hrefs = fn (DOMXPath $xpath): array => array_map(
        fn (DOMElement $link): string => $link->getAttribute('href'),
        iterator_to_array($xpath->query('//*[@id="oqPageHeader"]//a')),
    );

    expect(array_unique($hrefs($xpath)))->toBe([route('games.index', ['locale' => 'uz'])]);

    $this->actingAs(User::factory()->create());
    // O-397: the bare host page returns a signed-in host to the question sets, so
    // the signed-in half asks for the page a host still gets.
    $memberPath = $path === '/uz/games/online-quiz/live' ? $path.'?room=123456' : $path;
    $member = educationalXpath((string) $this->get($memberPath)->assertOk()->getContent());

    expect(array_values(array_unique($hrefs($member))))->toBe([route('games.online-quiz.hub', ['locale' => 'uz'])]);
})->with(['/uz/games/online-quiz/live', '/uz/games/online-quiz/room']);

it('writes no digit into any new copy and translates every new key in every locale', function (): void {
    $digits = [];
    $shapes = [];
    $flats = [];

    foreach (EDUCATIONAL_LOCALES as $locale) {
        $games = require lang_path("{$locale}/games.php");
        $seo = require lang_path("{$locale}/seo.php");
        $values = [
            'games.hub_heading' => $games['hub_heading'] ?? null,
            'games.games_hub_subtitle' => $games['games_hub_subtitle'] ?? null,
            'games.hub_intro.definition_title' => $games['hub_intro']['definition_title'] ?? null,
            'games.hub_intro.definition' => $games['hub_intro']['definition'] ?? null,
            'games.hub_faq' => $games['hub_faq'] ?? null,
            'games.hub_about' => $games['hub_about'] ?? null,
            'seo.pages.games_index.title' => $seo['pages']['games_index']['title'] ?? null,
        ];

        foreach (['games_match-pairs_hub', 'games_grouping_hub', 'games_jeopardy_hub', 'games_tickets_hub', 'games_true-false_hub', 'games_odd-one-out_hub', 'games_online', 'games_online-quiz_live'] as $pageKey) {
            $values["seo.pages.{$pageKey}"] = $seo['pages'][$pageKey] ?? null;
        }

        $flat = Arr::dot($values);
        $shapes[$locale] = array_keys($flat);
        $flats[$locale] = $flat;

        foreach ($flat as $key => $value) {
            expect($value)->toBeString()->not->toBe('');

            if (preg_match('/\d/', (string) $value)) {
                $digits[] = "{$locale}:{$key}";
            }
        }
    }

    expect($digits)->toBe([]);

    foreach (EDUCATIONAL_LOCALES as $locale) {
        expect($shapes[$locale])->toBe($shapes['en']);

        if ($locale !== 'en') {
            expect(array_keys(array_intersect_assoc($flats[$locale], $flats['en'])))->toBe([]);
        }
    }
});
