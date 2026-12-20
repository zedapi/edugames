<?php

use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('offers the free plan on the landing page, not only on the pricing page', function (): void {
    $this->seed(PlansSeeder::class);

    $landing = $this->get('/uz')->assertOk()->getContent();
    $pricing = $this->get('/uz/pricing')->assertOk()->getContent();

    $cardsOn = fn (string $html): int => substr_count($html, 'class="pricing-plan-card');

    expect($landing)->toContain(__('pricing.free_cta'))
        ->and($cardsOn($landing))->toBe($cardsOn($pricing))
        // The free card's limits are one-off, and the note that says so travels with it.
        ->and($landing)->toContain(__('pricing.free_billing_note'));
});

it('lists the worksheet builder among the landing material tools', function (): void {
    $this->seed(PlansSeeder::class);

    $this->get('/uz')
        ->assertOk()
        ->assertSee(__('home.materials.worksheet_title'), false)
        ->assertSee(__('home.materials.worksheet_action'), false);

    $this->actingAs(User::factory()->create())
        ->get('/uz')
        ->assertOk()
        ->assertSee('/uz/materials/worksheet/create', false);
});

it('gives every landing image its intrinsic width and height', function (): void {
    $this->seed(PlansSeeder::class);

    $html = str_replace("\n", ' ', $this->get('/uz')->assertOk()->getContent());

    preg_match_all('/<img [^>]*>/', $html, $matches);

    $undimensioned = array_values(array_filter(
        $matches[0],
        fn (string $tag): bool => ! str_contains($tag, 'width=') || ! str_contains($tag, 'height='),
    ));

    expect($matches[0])->not->toBeEmpty()
        ->and($undimensioned)->toBe([]);
});

it('offers three material tools on the landing page, the math crossword among them no longer', function (): void {
    $this->seed(PlansSeeder::class);

    // Signed in: a guest's material cards all link to the register page, so an assertion
    // over the builder routes could not fail for one.
    $html = $this->actingAs(User::factory()->create())->get('/uz')->assertOk()->getContent();

    expect($html)->not->toContain('/materials/math-crossword/create')
        ->and($html)->toContain('/uz/materials/crossword/create')
        ->and($html)->toContain('/uz/materials/worksheet/create')
        ->and($html)->toContain('/uz/materials/topic/create');

    $this->actingAs(User::factory()->create())
        ->get('/uz/materials')
        ->assertOk()
        ->assertSee('/uz/materials/math-crossword/create', false);
});

it('ships a featured subset of the games catalogue, leaving the rest to the games page', function (): void {
    $this->seed(PlansSeeder::class);

    $hubPaths = static function (string $html): array {
        preg_match_all('/href="([^"]*\/games\/[a-z0-9-]+)"/', $html, $matches);

        return array_values(array_unique(array_map(
            static fn (string $url): string => (string) parse_url(html_entity_decode($url), PHP_URL_PATH),
            $matches[1],
        )));
    };

    $catalog = collect((array) config('games.catalog'))->except(['online_tug_of_war']);

    $home = $hubPaths((string) $this->get('/uz')->assertOk()->getContent());
    $index = $hubPaths((string) $this->get('/uz/games')->assertOk()->getContent());

    // The landing page carried every catalogue entry, which is what made its games
    // section as tall as the rest of the page put together.
    expect(count($home))->toBeLessThan($catalog->count())
        ->and(count($home))->toBeGreaterThanOrEqual(6)
        ->and(count($index))->toBeGreaterThan(count($home));
});
