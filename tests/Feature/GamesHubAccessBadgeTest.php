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
 * Card heading text => the access badge inside that card, or null where the card carries none.
 */
function badgeCardMap(string $html): array
{
    $xpath = badgeXpath($html);
    $map = [];

    foreach ($xpath->query('//article[.//h2]') as $card) {
        $heading = $xpath->query('.//h2', $card)->item(0);
        $badges = $xpath->query('.//span[@data-game-access-badge]', $card);

        if ($heading === null || $badges->length > 1) {
            continue;
        }

        $map[trim($heading->textContent)] = $badges->length === 0 ? null : [
            'kind' => $badges->item(0)->getAttribute('data-game-access-badge'),
            'text' => trim($badges->item(0)->textContent),
        ];
    }

    return $map;
}

it('declares an explicit guest capability flag for every catalog game', function (): void {
    $catalog = badgeCatalog();

    $this->assertCount(14, $catalog);

    $kinds = [];

    foreach ($catalog as $key => $game) {
        $this->assertArrayHasKey('guest_playable', $game, "catalog entry {$key} has no guest_playable flag");
        $this->assertIsBool($game['guest_playable'], "catalog entry {$key} guest_playable is not a boolean");
        $kinds[$key] = badgeExpectedKind($game);
    }

    $this->assertSame('sign-in', $kinds['online_quiz']);
    $this->assertSame(['guest' => 13, 'sign-in' => 1], array_count_values($kinds));
});

it('badges only the card that needs an account, and leaves the other thirteen silent', function (string $locale): void {
    $html = (string) $this->get("/{$locale}/games")->assertOk()->getContent();
    $cards = badgeCardMap($html);

    $signIn = trans('games.hub_badges.sign_in_to_host', [], $locale);

    if ($locale !== 'en') {
        $this->assertNotSame(
            trans('games.hub_badges.sign_in_to_host', [], 'en'),
            $signIn,
            "locale {$locale} inherits the English sign-in badge instead of its own wording",
        );
    }

    $badged = 0;

    foreach (badgeCatalog() as $key => $game) {
        $label = trans((string) $game['label'], [], $locale);

        $this->assertArrayHasKey($label, $cards, "no card rendered for {$key} in {$locale}");

        if (badgeExpectedKind($game) === 'guest') {
            $this->assertNull($cards[$label], "the guest-playable {$key} card still carries a badge in {$locale}");

            continue;
        }

        $badged++;
        $this->assertSame('sign-in', $cards[$label]['kind'], "wrong badge kind on the {$key} card in {$locale}");
        $this->assertSame($signIn, $cards[$label]['text'], "wrong badge text on the {$key} card in {$locale}");
    }

    $this->assertSame(1, $badged, "the {$locale} hub badged {$badged} cards instead of one");
    // The phrase is a substring of this page's JSON-LD description, so the badge is
    // looked for as markup.
    $this->assertSame(
        0,
        badgeXpath($html)->query('//span[@data-game-access-badge="guest"]')->length,
        "the {$locale} hub still renders a guest access badge",
    );
})->with(BADGE_LOCALES);

it('leaves no empty badge band on the twelve cards that lost their badge', function (): void {
    $xpath = badgeXpath((string) $this->get('/uz/games')->assertOk()->getContent());
    $bands = $xpath->query('//article//div[contains(@class, "mb-3")][contains(@class, "flex-wrap")]');

    expect($bands->length)->toBe(1)
        ->and($bands->item(0)->getElementsByTagName('span')->length)->toBeGreaterThan(0);
});

it('moves the badge with the catalog flag rather than hard-coding it', function (): void {
    $flagsLabel = trans('games.flags_title', [], 'uz');
    $quizLabel = trans('games.online_quiz_title', [], 'uz');

    $before = badgeCardMap((string) $this->get('/uz/games')->assertOk()->getContent());

    $this->assertNull($before[$flagsLabel], 'a guest-playable game carried a badge before the flip');
    $this->assertSame('sign-in', $before[$quizLabel]['kind']);

    config()->set('games.catalog.flags.guest_playable', false);
    config()->set('games.catalog.online_quiz.guest_playable', true);

    $after = badgeCardMap((string) $this->get('/uz/games')->assertOk()->getContent());

    $this->assertSame('sign-in', $after[$flagsLabel]['kind'], 'the flags badge ignored the flipped catalog flag');
    $this->assertSame(trans('games.hub_badges.sign_in_to_host', [], 'uz'), $after[$flagsLabel]['text']);
    $this->assertNull($after[$quizLabel], 'the online quiz card kept a badge after it became guest playable');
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
