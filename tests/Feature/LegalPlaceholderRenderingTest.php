<?php

use App\Services\Legal\LegalDocumentRenderer;
use App\Support\Localization;

/**
 * A placeholder the view does not define renders literally, so the published page
 * shows `:guest_days` to the reader instead of the window the sweep enforces.
 */
it('resolves every placeholder in every legal page and locale', function (string $page): void {
    foreach (Localization::enabledLocales() as $locale) {
        $response = $this->get(route('legal.'.$page, ['locale' => $locale]));

        $response->assertOk();

        expect($response->getContent())
            ->not->toMatch('/:(days|guest_days|suppression_days|library_event_days|fair_use_sets|fair_use_days|plus_game_sets|premium_game_sets|team_game_sets|email)\b/');
    }
})->with(['offer', 'refund', 'privacy', 'terms', 'cookies']);

it('renders the guest ranking window from the config the sweep reads', function (): void {
    config()->set('games.free_game_rankings.guest_retention_days', 400);

    $content = (string) $this->get(route('legal.privacy', ['locale' => 'en']))->getContent();

    expect($content)->toContain('400 days after the round');
});

it('publishes the game-set fair-use cap the quota enforces on the offer page and its snapshot', function (string $locale, string $fragment): void {
    config()->set('plans.game_set_fair_use.limit', 150);
    config()->set('plans.game_set_fair_use.window_days', 45);

    $content = (string) $this->get(route('legal.offer', ['locale' => $locale]))->assertOk()->getContent();
    $snapshot = app(LegalDocumentRenderer::class)->render('offer', $locale);

    expect($content)->toContain(e($fragment))
        ->and($snapshot['sections'][3]['body'])->toContain($fragment);
})->with([
    'en' => ['en', 'up to 150 new game sets can be created in any 45-day period'],
    'uz' => ['uz', "istalgan 45 kunlik davr ichida ko'pi bilan 150 ta yangi o'yin to'plami yaratish mumkin"],
    'ru' => ['ru', 'за любой период в 45 дней можно создать не более 150 новых наборов игр'],
    'de' => ['de', 'in einem beliebigen Zeitraum von 45 Tagen höchstens 150 neue Spielsätze'],
    'es' => ['es', 'como máximo 150 conjuntos de juegos nuevos en cualquier periodo de 45 días'],
]);

it('publishes the fallback cap when the fair-use config is empty, as the quota enforces it', function (): void {
    config()->set('plans.game_set_fair_use.limit', 0);
    config()->set('plans.game_set_fair_use.window_days', '');

    $content = (string) $this->get(route('legal.offer', ['locale' => 'en']))->getContent();

    expect($content)->toContain('up to 100 new game sets can be created in any 30-day period');
});
