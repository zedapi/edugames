<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.game_online.token_secret', 'test-token-secret-pages');
    config()->set('edugames.game_online.socket_url', 'https://realtime.test');
    config()->set('edugames.seo.index', true);
});

const ONLINE_ROOM_ADDRESSES = [
    '/uz/games/online/new',
    '/uz/games/online/627248',
    '/uz/games/online/invite/abcdef123456',
];

function onlineEntryMarkup(string $html): DOMXPath
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8">'.$html);

    return new DOMXPath($document);
}

function onlineBootValue(string $html, string $key): mixed
{
    expect(preg_match('/^\s*'.$key.': (.*?),?$/m', $html, $match))->toBe(1);

    return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
}

it('allows camera and microphone on the room addresses and keeps them out of search', function (string $address): void {
    $response = $this->actingAs(User::factory()->create())->get($address)
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee('<meta name="robots" content="noindex', false);

    expect((string) $response->headers->get('Permissions-Policy'))
        ->toContain('camera=(self)')
        ->toContain('microphone=(self)');
})->with(ONLINE_ROOM_ADDRESSES);

it('keeps the viewer out of search and the entry page in it', function (): void {
    $this->get('/uz/games/online/watch')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

    $response = $this->get('/uz/games/online')->assertOk()->assertDontSee('content="noindex', false);

    expect((string) $response->headers->get('X-Robots-Tag'))->not->toContain('noindex');
});

it('names no other language on an address that carries a code or a token, and keeps every language on the entry page', function (string $address, string $canonical): void {
    $this->get($address)
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost'.$canonical.'">', false)
        ->assertSee('<meta property="og:url" content="http://localhost'.$canonical.'">', false)
        ->assertDontSee('hreflang=', false);

    $entry = $this->get('/uz/games/online')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/games/online">', false)
        ->assertSee('hreflang="x-default" href="http://localhost/uz/games/online"', false);

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        $entry->assertSee('hreflang="'.$locale.'" href="http://localhost/'.$locale.'/games/online"', false);
    }
})->with([
    'room' => ['/uz/games/online/627248', '/uz/games/online/627248'],
    'invitation' => ['/uz/games/online/invite/abcdef123456', '/uz/games/online/invite/abcdef123456'],
    'watching link' => ['/uz/games/online/watch?token=watch-token_1234', '/uz/games/online/watch'],
]);

it('opens the page for watching with the link and without a room or a seat', function (string $query, string $token): void {
    $html = (string) $this->get('/uz/games/online/watch'.$query)->assertOk()->getContent();

    expect(onlineBootValue($html, 'screen'))->toBe('watch')
        ->and(onlineBootValue($html, 'watchToken'))->toBe($token)
        ->and(onlineBootValue($html, 'roomCode'))->toBe('')
        ->and($html)->toContain('data-screen="watch"')
        ->and($html)->not->toContain('data-view="lobby"');
})->with([
    'the link of today' => ['?token=watch-token_1234', 'watch-token_1234'],
    'the older link' => ['?watch=watch-token_1234', 'watch-token_1234'],
    'no link' => ['', ''],
]);

it('keeps the token of a link to itself: no canonical, language, sign-in or analytics address carries it', function (string $address): void {
    config([
        'edugames.analytics.enabled' => true,
        'edugames.analytics.google_measurement_id' => 'G-TESTID0001',
        'edugames.analytics.yandex_metrika_id' => '12345678',
    ]);

    $html = (string) $this->get($address)->assertOk()->assertDontSee('enabled: true', false)->getContent();

    expect(substr_count($html, 'secret-token_1234'))->toBe(1)
        ->and($html)->toMatch('/watchToken: "secret-token_1234"/');
})->with([
    'the link of today' => ['/uz/games/online/watch?token=secret-token_1234'],
    'the older link' => ['/uz/games/online/watch?watch=secret-token_1234'],
]);

it('reads new, watch and invite as their own addresses and only six digits as a code', function (string $address): void {
    $this->get($address)->assertNotFound();
})->with([
    'five digits' => ['/uz/games/online/62724'],
    'seven digits' => ['/uz/games/online/6272480'],
    'letters' => ['/uz/games/online/abcdef'],
    'a short token' => ['/uz/games/online/invite/abc'],
]);

it('hands each screen to the page with its own values', function (string $address, string $screen, string $code, string $token, string $returnPath): void {
    $html = $this->actingAs(User::factory()->create(['username' => 'bekzod7', 'name' => 'Bekzod Aliyev']))
        ->get($address)
        ->assertOk()
        ->assertSee('<main id="online-game" data-screen="'.$screen.'">', false)
        ->getContent();

    expect(onlineBootValue($html, 'screen'))->toBe($screen)
        ->and(onlineBootValue($html, 'roomCode'))->toBe($code)
        ->and(onlineBootValue($html, 'inviteToken'))->toBe($token)
        ->and(onlineBootValue($html, 'chosenName'))->toBe('bekzod7')
        ->and(onlineBootValue($html, 'entryUrl'))->toBe('http://localhost/uz/games/online')
        ->and(onlineBootValue($html, 'createUrl'))->toBe('http://localhost/uz/games/online/new')
        ->and(onlineBootValue($html, 'roomUrlTemplate'))->toBe('http://localhost/uz/games/online/__CODE__')
        ->and(onlineBootValue($html, 'inviteUrlTemplate'))->toBe('http://localhost/uz/games/online/invite/__TOKEN__')
        ->and(urldecode(onlineBootValue($html, 'loginUrl')))->toEndWith('/uz/games/continue/login?path='.$returnPath)
        ->and(array_keys(onlineBootValue($html, 'messages')))->toBe(['screens', 'errors', 'reasons', 'closed']);

    expect($html)->not->toContain('Bekzod Aliyev');
})->with([
    'setup' => ['/uz/games/online/new', 'create', '', '', '/uz/games/online/new'],
    'room' => ['/uz/games/online/627248', 'room', '627248', '', '/uz/games/online/627248'],
    'invitation' => ['/uz/games/online/invite/abcdef123456', 'invite', '', 'abcdef123456', '/uz/games/online'],
]);

it('leaves the name empty for a visitor who is not signed in', function (): void {
    $html = $this->get('/uz/games/online/627248')->assertOk()->getContent();

    expect(onlineBootValue($html, 'chosenName'))->toBe('')
        ->and(onlineBootValue($html, 'isAuthenticated'))->toBeFalse();
});

it('offers both ways in without JavaScript and never links the entry page to itself', function (): void {
    $html = $this->get('/uz/games/online')->assertOk()->getContent();
    $page = onlineEntryMarkup($html);
    $entry = '//*[@data-online-entry]';

    $links = [];
    foreach ($page->query($entry.'//a[@href]') as $link) {
        $links[] = (string) parse_url($link->getAttribute('href'), PHP_URL_PATH);
    }

    expect($links)->toContain('/uz/games/online/new')->not->toContain('/uz/games/online');

    $form = $page->query($entry.'//form')->item(0);

    expect($form)->not->toBeNull()
        ->and($form->getAttribute('method'))->toBe('get')
        ->and($form->getAttribute('action'))->toBe('http://localhost/uz/games/online')
        ->and($page->query('.//input[@name="typed_code"]', $form)->length)->toBe(1)
        ->and($page->query('.//button[@type="submit"]', $form)->length)->toBe(1)
        ->and($html)->not->toContain('__GAME_ONLINE__');
});

it('shows no text taken from the address', function (): void {
    $html = $this->get('/uz/games/online?flash_error=Kartangiz+raqamini+yuboring')->assertOk()->getContent();

    expect(onlineEntryMarkup($html)->query('//text()[contains(., "Kartangiz")][not(ancestor::script)]')->length)->toBe(0)
        ->and(onlineEntryMarkup($html)->query('//*[@data-online-entry]//*[@role="alert"][not(@hidden)]')->length)->toBe(0)
        ->and($html)->not->toContain('Kartangiz raqamini');
});
