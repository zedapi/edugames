<?php

use App\Models\User;
use App\Models\VideoLesson;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config([
        'edugames.social_links.telegram.href' => 'https://t.me/home-links',
        'edugames.social_links.instagram.href' => 'https://instagram.com/home-links',
        'edugames.social_links.facebook.href' => 'https://facebook.com/home-links',
        'edugames.social_links.youtube.href' => 'https://youtube.com/home-links',
        'edugames.social_links.x.href' => 'https://x.com/home-links',
        'edugames.contact.public_email' => 'support@edugames.uz',
    ]);
});

const HOME_SUBJECT_SLUGS = [
    'math' => 'math', 'english' => 'en', 'russian' => 'ru', 'native' => 'uz', 'biology' => 'biology', 'chemistry' => 'chemistry',
    'physics' => 'physics', 'history' => 'history', 'geography' => 'geography', 'informatics' => 'informatics', 'literature' => 'literature', 'turkish' => 'tr',
];

const HOME_SET_CARD_PATH = '#^/[a-z]{2}/games/(?:tug-of-war|true-false|odd-one-out|jeopardy|baraban)/[A-Za-z0-9-]+$#';

/**
 * @return array<string, string>
 */
function homeLinkTable(string $locale, bool $teacher, bool $videos): array
{
    $tool = fn (string $path): string => $teacher
        ? "/{$locale}{$path}"
        : "/{$locale}/games/continue/register?path=".rawurlencode("/{$locale}{$path}");

    $rows = [
        ['home.hero.material_cta', $tool('/materials')],
        ['home.hero.games_cta', "/{$locale}/games"],
        ['home.cards.all_games', "/{$locale}/games"],
        ['home.products.cards.games.action', "/{$locale}/games"],
        ['home.products.cards.materials.action', $tool('/materials')],
        ['home.products.cards.quiz.action', $teacher ? "/{$locale}/games/online-quiz" : "/{$locale}/games/online-quiz/live"],
        ...($videos ? [['home.products.cards.videos.action', "/{$locale}/videos"]] : []),
        ['home.products.cards.blog.action', "/{$locale}/blog"],
        ['home.products.cards.pricing.action', "/{$locale}/pricing"],
        ['home.games.section_cta', "/{$locale}/games"],
        ['games.tug_of_war_hub_title', "/{$locale}/games/tug-of-war"],
        ['baraban.catalog_title', "/{$locale}/games/baraban"],
        ['games.match_pairs_hub_title', "/{$locale}/games/match-pairs"],
        ['grouping.title', "/{$locale}/games/grouping"],
        ['jeopardy.hub_title', "/{$locale}/games/jeopardy"],
        ['tickets.hub_title', "/{$locale}/games/tickets"],
        ['true_false.hub_title', "/{$locale}/games/true-false"],
        ['odd_one_out.hub_title', "/{$locale}/games/odd-one-out"],
        ['games.colors_title', "/{$locale}/games/colors"],
        ['games.memory_title', "/{$locale}/games/memory"],
        ['games.mental_arithmetic_title', "/{$locale}/games/mental-arithmetic"],
        ['games.flags_title', "/{$locale}/games/flags"],
        ['speed_reading.hub_title', "/{$locale}/games/speed-reading"],
        ['games.online_quiz_title', $teacher ? "/{$locale}/games/online-quiz" : "/{$locale}/games/online-quiz/live"],
        ['home.online.cta', "/{$locale}/games/online"],
        ['home.materials.section_cta', $tool('/materials')],
        ['home.materials.crossword_action', $tool('/materials/crossword/create')],
        ['home.materials.worksheet_action', $tool('/materials/worksheet/create')],
        ['home.materials.topic_action', $tool('/materials/topic/create')],
        ['materials.crossword_card_title', $tool('/materials/crossword/create')],
        ['materials.worksheet_card_title', $tool('/materials/worksheet/create')],
        ['materials.math_crossword_card_title', $tool('/materials/math-crossword/create')],
        ['materials.topic_card_title', $tool('/materials/topic/create')],
        ['materials.presentation_card_title', $tool('/materials/presentation/create')],
        ...($teacher ? [['home.hero.dashboard_cta', "/{$locale}/dashboard"]] : [['pricing.free_cta', "/{$locale}/register"]]),
        ...($videos ? [['home.resources.cards.videos.action', "/{$locale}/videos"]] : []),
        ['home.resources.cards.blog.action', "/{$locale}/blog"],
        ['home.resources.cards.faq.action', "/{$locale}/faq"],
        ['home.faq.all_link', "/{$locale}/faq"],
        ['home.footer.social.telegram', 'https://t.me/home-links'],
        ['home.footer.social.instagram', 'https://instagram.com/home-links'],
        ['home.footer.social.facebook', 'https://facebook.com/home-links'],
        ['home.footer.social.youtube', 'https://youtube.com/home-links'],
        ['home.footer.social.x', 'https://x.com/home-links'],
        ['home.footer.columns.platform.links.about', "/{$locale}/about"],
        ['home.footer.columns.platform.links.free_games', "/{$locale}/games"],
        ['home.footer.columns.platform.links.materials', $teacher ? "/{$locale}/materials" : "/{$locale}/materials/public"],
        ['home.footer.columns.platform.links.pricing', "/{$locale}/pricing"],
        ['home.footer.columns.support.links.contact', "/{$locale}/contact"],
        ['home.footer.columns.support.links.blog', "/{$locale}/blog"],
        ...($videos ? [['home.footer.columns.support.links.videos', "/{$locale}/videos"]] : []),
        ['home.footer.columns.support.links.helpdesk', $teacher ? "/{$locale}/support" : "/{$locale}/contact"],
        ['home.footer.columns.support.links.faq', "/{$locale}/faq"],
        ['home.footer.legal.offer', "/{$locale}/public-offer"],
        ['home.footer.legal.terms', "/{$locale}/terms"],
        ['home.footer.legal.privacy', "/{$locale}/privacy"],
        ['home.footer.legal.cookies', "/{$locale}/cookies"],
        ['home.footer.legal.refund', "/{$locale}/refund"],
    ];

    $table = ['EduGames.uz' => "/{$locale}", 'support@edugames.uz' => 'mailto:support@edugames.uz'];

    foreach ($teacher ? [] : ['plus' => 'PLUS', 'premium' => 'PREMIUM', 'vip' => 'VIP'] as $code => $name) {
        $table[__('pricing.select_plan_cta', ['plan' => $name], $locale)] = "/{$locale}/checkout?plan={$code}";
    }

    foreach ($rows as [$key, $destination]) {
        $label = __($key, [], $locale);
        expect($table[$label] ?? $destination)->toBe($destination, "\"{$label}\" ({$locale}) is one label for two destinations");
        $table[$label] = $destination;
    }

    return $table;
}

/**
 * @return list<array{label: string, destination: string, card: bool, subject: bool}>
 */
function homeRenderedLinks(string $html): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $links = [];

    foreach ($xpath->query("//main[@id='main']//a[not(ancestor::*[contains(@class, 'header-global-search__panel')])] | //footer[@id='footer']//a") as $link) {
        assert($link instanceof DOMElement);
        $text = trim((string) preg_replace('/\s+/u', ' ', $link->textContent));
        $links[] = [
            'label' => $text !== '' ? $text : (trim($link->getAttribute('aria-label')) ?: trim((string) $xpath->evaluate('string(.//img/@alt)', $link))),
            'destination' => (string) preg_replace('#^http://localhost(?=/|$)#', '', $link->getAttribute('href')),
            'card' => $xpath->query('.//h3', $link)->length > 0,
            'subject' => $xpath->query("ancestor::nav[@aria-labelledby='home-more-subjects-title']", $link)->length > 0,
        ];
    }

    return $links;
}

function homeLinkVideo(string $locale): void
{
    VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => User::factory()->create()->getKey(),
        'locale' => $locale,
        'title' => 'Home lesson',
        'slug' => 'home-lesson',
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => true,
        'published_at' => now()->subMinute(),
    ]);
}

it('sends every home link where its label says', function (string $locale, bool $teacher, string $layout, bool $videos): void {
    config(['home.cards.layout' => $layout]);

    if ($videos) {
        homeLinkVideo($locale);
    }

    if ($teacher) {
        $this->actingAs(User::factory()->create());
    }

    $html = (string) $this->get('/'.$locale)->assertOk()->getContent();
    $links = homeRenderedLinks($html);
    $table = homeLinkTable($locale, $teacher, $videos);

    expect(preg_match('#href="[^"]*/'.$locale.'/videos["/?]#', $html))->toBe($videos ? 1 : 0)
        ->and(str_contains($html, e(__('home.resources.subtitle', [], $locale))))->toBe($videos)
        ->and(str_contains($html, e(__('home.resources.subtitle_without_videos', [], $locale))))->toBe(! $videos);
    $subjects = [];

    foreach (HOME_SUBJECT_SLUGS as $subject => $slug) {
        $subjects["/{$locale}/games/tug-of-war/{$slug}"] = __('home.subjects.items.'.$subject.'.name', [], $locale);
    }

    foreach ($links as ['label' => $label, 'destination' => $destination, 'card' => $card, 'subject' => $subject]) {
        if ($subject) {
            expect($label)->toBe($subjects[$destination] ?? null, "The subject link \"{$label}\" goes to {$destination}");

            continue;
        }

        if ($card) {
            expect($destination)->toMatch(HOME_SET_CARD_PATH, "The set card \"{$label}\" goes to {$destination}");

            if (isset($subjects[$destination])) {
                expect($label)->toContain($subjects[$destination]);
            }

            continue;
        }

        expect(array_key_exists($label, $table))->toBeTrue("The home link \"{$label}\" -> {$destination} is not in homeLinkTable(): state its label and its destination there.");
        expect($destination)->toBe($table[$label], "The home link \"{$label}\" goes to {$destination}, its label promises {$table[$label]}");
    }

    expect(array_values(array_diff(array_keys($table), array_column($links, 'label'))))->toBe([], 'homeLinkTable() states links the page no longer has')
        ->and(array_filter(array_column($links, 'card')))->not->toBeEmpty()
        ->and(array_filter(array_column($links, 'subject')) !== [])->toBe($layout === 'daily');
})->with(['uz', 'en', 'ru', 'de', 'es'])
    ->with(['guest' => false, 'teacher' => true])
    ->with(['subjects', 'daily'])
    ->with(['without video' => false, 'with video' => true]);

it('opens every home destination for a guest without asking to sign in first', function (): void {
    $links = homeRenderedLinks((string) $this->get('/uz')->assertOk()->getContent());
    $askForAnAccount = ['/uz/login', '/uz/register', '/uz/checkout', '/uz/games/continue/register', '/uz/games/continue/login'];
    $checked = 0;

    foreach (array_unique(array_column($links, 'destination')) as $destination) {
        if (! str_starts_with($destination, '/') || in_array((string) parse_url($destination, PHP_URL_PATH), $askForAnAccount, true)) {
            continue;
        }

        $response = $this->get($destination);

        expect((string) $response->headers->get('Location'))->not->toContain('/login', "{$destination} sends a guest from the home page to sign in")
            ->and($response->getStatusCode())->toBe(200, "{$destination} does not open for a guest");
        $checked++;
    }

    expect($checked)->toBeGreaterThan(30);
});

it('sends the material tools to sign in while registration is closed', function (): void {
    config(['edugames.security.registration_enabled' => false]);

    $destinations = array_column(homeRenderedLinks((string) $this->get('/uz')->assertOk()->getContent()), 'destination', 'label');

    expect($destinations[__('home.hero.material_cta')])->toBe('/uz/games/continue/login?path=%2Fuz%2Fmaterials')
        ->and($destinations[__('materials.presentation_card_title')])->toBe('/uz/games/continue/login?path=%2Fuz%2Fmaterials%2Fpresentation%2Fcreate')
        ->and($destinations[__('home.materials.topic_action')])->toBe('/uz/games/continue/login?path=%2Fuz%2Fmaterials%2Ftopic%2Fcreate');
});
