<?php

use App\Enums\MailSendResult;
use App\Models\User;
use App\Services\Auth\WelcomeMailService;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    keepBrowserSession($this);
    $this->withCookie('locale', 'uz')->withHeader('Sec-Fetch-Site', 'same-origin');
});

function guestGateGoogle(TestCase $t, string $locale, string $path, string $query = ''): TestResponse
{
    return $t->get('/'.$locale.'/games/continue/google?'.$query.'path='.urlencode($path))
        ->assertRedirect('http://localhost/auth/google/redirect');
}

function signUpThroughGuestGateGoogle(TestCase $t, string $locale, string $path, string $welcomeLocale): User
{
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.google.redirect_uri', 'https://edugames.test/auth/google/callback');
    Queue::fake();
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'guest-gate-language',
            'email' => 'guest-gate-language@example.com',
            'email_verified' => true,
            'name' => 'Guest Gate Language',
        ]),
    ]);
    $welcome = Mockery::mock(WelcomeMailService::class);
    $welcome->shouldReceive('send')
        ->once()
        ->withArgs(fn (User $user, string $locale): bool => $locale === $welcomeLocale)
        ->andReturn(MailSendResult::Sent);
    app()->instance(WelcomeMailService::class, $welcome);

    $recorded = guestGateGoogle($t, $locale, $path)->getCookie('locale');

    if ($recorded !== null) {
        $t->withCookie('locale', (string) $recorded->getValue());
    }

    $t->get('/auth/google/redirect')->assertRedirectContains('https://accounts.google.com/');
    $t->get('/auth/google/callback?state='.session('auth.google_state').'&code=google-code')
        ->assertRedirect('http://localhost'.$path);

    return User::query()->where('email', 'guest-gate-language@example.com')->firstOrFail();
}

it('creates the account in the language a flag chose on a subject demo', function (): void {
    $user = signUpThroughGuestGateGoogle($this, 'ru', '/ru/games/tug-of-war/chemistry', 'ru');

    expect($user->locale)->toBe('ru');
});

it('keeps the language of a reader who signs up from a set in another language', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR, ['language' => 'en']);
    Auth::logout();

    $user = signUpThroughGuestGateGoogle($this, 'en', '/en/games/tug-of-war/'.$set->uuid, 'uz');

    expect($user->locale)->toBe('uz');
});

it('records the language of a page whose address is a choice as a page visit records it', function (string $page): void {
    $visited = $this->get('/ru/games')->assertOk()->getCookie('locale');
    $recorded = guestGateGoogle($this, 'ru', '/ru'.$page)->getCookie('locale');

    expect($recorded?->getValue())->toBe('ru')
        ->and($recorded->getExpiresTime())->toEqualWithDelta($visited->getExpiresTime(), 5)
        ->and($recorded->getMaxAge())->toEqualWithDelta(60 * 60 * 24 * 365, 5)
        ->and([$recorded->getPath(), $recorded->getDomain(), $recorded->isSecure(), $recorded->isHttpOnly(), $recorded->getSameSite()])
        ->toBe([$visited->getPath(), $visited->getDomain(), $visited->isSecure(), $visited->isHttpOnly(), $visited->getSameSite()]);
})->with([
    'a subject demo' => ['/games/tug-of-war/chemistry'],
    'the maths demo' => ['/games/tug-of-war/math'],
    'a free game' => ['/games/flags'],
    'a library book' => ['/library/some-book'],
    'the library reader' => ['/library/some-book/read'],
]);

it('never takes the address of a set for the language of its reader', function (string $game): void {
    guestGateGoogle($this, 'en', '/en/games/'.$game.'/0199a3c4-5f0e-7a63-9d0f-0a4b8a7f3c21')->assertCookieMissing('locale');

    expect(session('url.intended'))->toContain('/en/games/'.$game.'/');
})->with(['tug-of-war', 'baraban', 'match-pairs', 'grouping', 'jeopardy', 'tickets', 'true-false', 'odd-one-out']);

it('changes nothing for a path that names no page of this site', function (string $path): void {
    guestGateGoogle($this, 'ru', $path)->assertCookieMissing('locale');
})->with([
    'nothing at all' => [''],
    'an absolute url' => ['https://evil.example/ru/games/tug-of-war/chemistry'],
    'a protocol-relative url' => ['//evil.example/ru/games/tug-of-war/chemistry'],
    'an unknown page' => ['/ru/no-such-page-at-all'],
    'a language the site does not have' => ['/it/games/tug-of-war/chemistry'],
    'a page that shows no guest window' => ['/ru/pricing'],
]);

it('changes nothing for a navigation another site started or one of unknown origin', function (): void {
    $this->withHeader('Sec-Fetch-Site', 'cross-site');
    guestGateGoogle($this, 'ru', '/ru/games/tug-of-war/chemistry')->assertCookieMissing('locale');

    $this->withoutHeader('Sec-Fetch-Site');
    guestGateGoogle($this, 'ru', '/ru/games/tug-of-war/chemistry')->assertCookieMissing('locale');
});

it('takes the language from the address alone, never from the query', function (): void {
    guestGateGoogle($this, 'ru', '/de/games/tug-of-war/chemistry', 'locale=it&')->assertCookie('locale', 'ru');

    $this->get('/it/games/continue/google?path=%2Fru%2Fgames%2Ftug-of-war%2Fchemistry')
        ->assertNotFound()
        ->assertCookieMissing('locale');
});

it('writes no second cookie for a language already kept', function (): void {
    guestGateGoogle($this, 'uz', '/uz/games/tug-of-war/chemistry')->assertCookieMissing('locale');
});
