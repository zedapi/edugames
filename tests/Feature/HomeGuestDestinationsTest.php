<?php

use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * The landing page is the only page an anonymous visitor is guaranteed to see, and a card
 * whose own page refuses a guest sends them to the login form instead of the product. The
 * rule, not the one card: a link this page renders inside `<main>` opens for a guest. The
 * two exceptions are funnels an account is required for by design — the register or login
 * call to action, and the paid plans' checkout.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PlansSeeder::class);
});

function homeMainLinks(string $body): array
{
    preg_match('#<main\b[^>]*>(.*)</main>#s', $body, $main);

    expect($main[1] ?? '')->not->toBe('', 'the home page rendered no <main>');

    preg_match_all('#href="([^"]+)"#', $main[1], $matches);

    return collect($matches[1])
        ->map(fn (string $href): string => (string) parse_url(html_entity_decode($href), PHP_URL_PATH))
        ->filter(fn (string $path): bool => str_starts_with($path, '/uz/') || $path === '/uz')
        ->reject(fn (string $path): bool => in_array($path, ['/uz/register', '/uz/login', '/uz/checkout'], true))
        ->unique()
        ->values()
        ->all();
}

function homeMaterialCtaUrls(string $body): array
{
    $label = preg_quote((string) __('home.hero.material_cta', [], 'uz'), '#');

    preg_match_all('#<a\\b[^>]*href="([^"]+)"[^>]*>\\s*'.$label.'#s', $body, $matches);

    expect($matches[1])->not->toBeEmpty('the home page renders no material call to action');

    return collect($matches[1])
        ->map(fn (string $href): string => (string) parse_url(html_entity_decode($href), PHP_URL_PATH))
        ->unique()
        ->values()
        ->all();
}

it('renders no link inside main that refuses an anonymous visitor', function () {
    $links = homeMainLinks($this->get('/uz')->assertOk()->getContent());

    expect($links)->not->toBeEmpty();

    foreach ($links as $path) {
        expect($this->get($path)->getStatusCode())
            ->toBe(200, $path.' is linked from the home page but does not answer 200 to a guest');
    }
});

it('sends the material call to action to the register funnel for a guest', function () {
    config(['edugames.security.registration_enabled' => true]);

    expect(homeMaterialCtaUrls($this->get('/uz')->assertOk()->getContent()))
        ->toBe(['/uz/register']);
});

it('sends the material call to action to the login form when registration is closed', function () {
    config(['edugames.security.registration_enabled' => false]);

    expect(homeMaterialCtaUrls($this->get('/uz')->assertOk()->getContent()))
        ->toBe(['/uz/login']);
});

it('sends the material call to action to the material chooser for a signed in user', function () {
    $this->actingAs(User::factory()->create());

    expect(homeMaterialCtaUrls($this->get('/uz')->assertOk()->getContent()))
        ->toBe(['/uz/materials']);
});
