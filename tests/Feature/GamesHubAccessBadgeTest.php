<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const BADGE_LOCALES = ['uz', 'ru', 'en', 'de', 'es'];

function badgeCatalog(): array
{
    return (array) config('games.catalog', []);
}

function badgeExpectedKind(array $game): string
{
    return ($game['guest_playable'] ?? false) === true ? 'guest' : 'sign-in';
}

function badgeXpath(string $html): DOMXPath
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

/**
 * Card heading text => the single access badge rendered inside that card.
 */
function badgeCardMap(string $html): array
{
    $xpath = badgeXpath($html);
    $map = [];

    foreach ($xpath->query('//article[.//span[@data-game-access-badge]]') as $card) {
        $heading = $xpath->query('.//h2', $card)->item(0);
        $badges = $xpath->query('.//span[@data-game-access-badge]', $card);

        if ($heading === null || $badges->length !== 1) {
            continue;
        }

        $map[trim($heading->textContent)] = [
            'kind' => $badges->item(0)->getAttribute('data-game-access-badge'),
            'text' => trim($badges->item(0)->textContent),
        ];
    }

    return $map;
}

it('declares an explicit guest capability flag for every catalog game', function (): void {
    $catalog = badgeCatalog();

    $this->assertCount(13, $catalog);

    $kinds = [];

    foreach ($catalog as $key => $game) {
        $this->assertArrayHasKey('guest_playable', $game, "catalog entry {$key} has no guest_playable flag");
        $this->assertIsBool($game['guest_playable'], "catalog entry {$key} guest_playable is not a boolean");
        $kinds[$key] = badgeExpectedKind($game);
    }

    $this->assertSame('sign-in', $kinds['online_quiz']);
    $this->assertSame(['guest' => 12, 'sign-in' => 1], array_count_values($kinds));
});

it('renders one access badge per card that agrees with the catalog flag', function (string $locale): void {
    $html = (string) $this->get("/{$locale}/games")->assertOk()->getContent();
    $cards = badgeCardMap($html);

    $this->assertCount(13, $cards, "the {$locale} hub did not render 13 single-badge cards");

    $expectedText = [
        'guest' => trans('games.hub_badges.no_registration', [], $locale),
        'sign-in' => trans('games.hub_badges.sign_in_to_host', [], $locale),
    ];

    foreach (['guest' => 'no_registration', 'sign-in' => 'sign_in_to_host'] as $kind => $key) {
        $english = trans("games.hub_badges.{$key}", [], 'en');

        if ($locale === 'en') {
            continue;
        }

        $this->assertNotSame(
            $english,
            $expectedText[$kind],
            "locale {$locale} inherits the English {$kind} badge instead of its own wording",
        );
    }

    foreach (badgeCatalog() as $key => $game) {
        $label = trans((string) $game['label'], [], $locale);
        $kind = badgeExpectedKind($game);

        $this->assertArrayHasKey($label, $cards, "no card rendered for {$key} in {$locale}");
        $this->assertSame($kind, $cards[$label]['kind'], "wrong badge kind on the {$key} card in {$locale}");
        $this->assertSame($expectedText[$kind], $cards[$label]['text'], "wrong badge text on the {$key} card in {$locale}");
    }
})->with(BADGE_LOCALES);

it('moves the badge with the catalog flag rather than hard-coding it', function (): void {
    $flagsLabel = trans('games.flags_title', [], 'uz');
    $quizLabel = trans('games.online_quiz_title', [], 'uz');

    $before = badgeCardMap((string) $this->get('/uz/games')->assertOk()->getContent());

    $this->assertSame('guest', $before[$flagsLabel]['kind']);
    $this->assertSame('sign-in', $before[$quizLabel]['kind']);

    config()->set('games.catalog.flags.guest_playable', false);
    config()->set('games.catalog.online_quiz.guest_playable', true);

    $after = badgeCardMap((string) $this->get('/uz/games')->assertOk()->getContent());

    $this->assertSame('sign-in', $after[$flagsLabel]['kind'], 'the flags badge ignored the flipped catalog flag');
    $this->assertSame(trans('games.hub_badges.sign_in_to_host', [], 'uz'), $after[$flagsLabel]['text']);
    $this->assertSame('guest', $after[$quizLabel]['kind'], 'the online quiz badge ignored the flipped catalog flag');
    $this->assertSame(trans('games.hub_badges.no_registration', [], 'uz'), $after[$quizLabel]['text']);
});

it('keeps the badge claim true for a guest on every card target', function (): void {
    foreach (badgeCatalog() as $key => $game) {
        $routeName = (string) ($game['guest_route_name'] ?? $game['route_name']);
        $url = route($routeName, ['locale' => 'uz', ...((array) ($game['route_params'] ?? []))]);
        $html = (string) $this->get($url)->assertOk()->getContent();

        if (badgeExpectedKind($game) === 'guest') {
            $this->assertStringNotContainsString(
                'oq-auth-note',
                $html,
                "{$key} is flagged guest-playable but its guest target asks for a sign-in",
            );

            continue;
        }

        $this->assertStringContainsString(
            'class="oq-auth-note"',
            $html,
            "{$key} is flagged sign-in-to-host but its guest target shows no visible sign-in gate",
        );
    }
});
