<?php

use App\Enums\MailSendResult;
use App\Models\ContentSet;
use App\Models\Lesson;
use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\RegistrationReturn;
use App\Services\Games\GameContentService;
use App\Services\Games\TugOfWarDemoCatalog;
use App\Services\Profile\AccountDeletionService;
use App\Support\ReturnableGamePath;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;
use Tests\Support\LanguageLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    keepBrowserSession($this);
    $this->withCookie('locale', 'uz');
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.google.redirect_uri', 'https://edugames.test/auth/google/callback');
    config()->set('edugames.google.one_tap_registration', true);
    $this->codes = new ArrayObject;
    $this->subject = 'return-subject';
    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->andReturnUsing(function (string $email, string $name, string $purpose, string $code): MailSendResult {
            $this->codes[$email] = $code;

            return MailSendResult::Sent;
        });
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => fn () => Http::response([
            'sub' => $this->subject, 'email' => $this->subject.'@example.com', 'email_verified' => true, 'name' => 'Return Visitor',
        ]),
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([]),
        'https://oauth2.googleapis.com/tokeninfo*' => fn () => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => $this->subject, 'email' => $this->subject.'@example.com', 'email_verified' => 'true', 'name' => 'Return Visitor',
            'nonce' => 'return-nonce',
            'exp' => time() + 300,
            'iat' => time() - 60,
        ]),
    ]);
});

const RETURN_GAME = 'http://localhost/uz/games/flags';

const RETURN_DASHBOARD = '/uz/dashboard';

function openFrom(Tests\TestCase $test, string $page, ?string $referer): TestResponse
{
    return $test->get($page, $referer === null ? [] : ['Referer' => $referer]);
}

function signUpByEmail(Tests\TestCase $test, string $subject = 'return-subject', string $locale = 'uz'): TestResponse
{
    $test->post('/'.$locale.'/register', [
        'name' => 'Return Visitor',
        'username' => str_replace('-', '_', $subject),
        'email' => $subject.'@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
    ], ['Referer' => 'http://localhost/'.$locale.'/register'])->assertRedirect();

    return $test->post('/'.$locale.'/register/verify', ['code' => $test->codes[$subject.'@example.com']], [
        'Referer' => 'http://localhost/'.$locale.'/register/verify',
    ]);
}

function signUpByGoogle(Tests\TestCase $test, ?string $referer): TestResponse
{
    openFrom($test, '/auth/google/redirect', $referer)->assertRedirect();

    return $test->get('/auth/google/callback?state='.session('auth.google_state').'&code=google-code', [
        'Referer' => 'https://accounts.google.com/',
    ]);
}

function signUpByOneTap(Tests\TestCase $test, string $referer): TestResponse
{
    $test->withSession(['auth.google_one_tap_nonces' => ['return-nonce' => time() + 600]]);
    session()->save();

    return $test->postJson('/auth/google/one-tap', ['credential' => 'google-one-tap-id-token', 'locale' => 'uz'], ['Referer' => $referer])
        ->assertOk();
}

function returnSet(array $attributes = []): ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ...$attributes,
    ]);
    auth()->logout();

    return $set;
}

it('returns a new e-mail account to the game it came from', function (): void {
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();

    signUpByEmail($this)->assertRedirect(RETURN_GAME)->assertSessionHas('status');
});

it('returns a new account to the lesson it came from, in the language of the lesson', function (): void {
    config()->set('edugames.lessons.enabled', true);
    LanguageLesson::create('en', 'sample');
    LanguageLesson::create('en', 'draft', ['status' => Lesson::STATUS_DRAFT]);
    $from = 'http://localhost/en/lessons/sample/present';
    openFrom($this, $from, 'https://www.google.com/')->assertOk();
    openFrom($this, '/en/register', $from)->assertOk();

    signUpByEmail($this)->assertRedirect($from);
    auth()->logout();
    $this->subject = 'draft-subject';

    signUpByGoogle($this, 'http://localhost/en/lessons/draft/present')->assertRedirectContains('/dashboard');
});

it('keeps the game while the guest moves between the sign-in pages', function (string $between): void {
    openFrom($this, '/uz/login', RETURN_GAME)->assertOk();
    openFrom($this, '/uz/register', $between)->assertOk();

    signUpByEmail($this)->assertRedirect(RETURN_GAME);
})->with([
    'login page' => ['http://localhost/uz/login'],
    'register page' => ['http://localhost/uz/register'],
    'verification page' => ['http://localhost/uz/register/verify'],
    'password page' => ['http://localhost/uz/forgot-password/verify'],
    'google' => ['http://localhost/auth/google/redirect'],
    'another site' => ['https://accounts.google.com/'],
]);

it('keeps the game when a sign-in page is opened without a referer', function (): void {
    openFrom($this, '/uz/login', RETURN_GAME)->assertOk();
    openFrom($this, '/uz/register', null)->assertOk();

    signUpByEmail($this)->assertRedirect(RETURN_GAME);
});

it('returns a new Google account to the game it came from', function (): void {
    signUpByGoogle($this, RETURN_GAME)->assertRedirect(RETURN_GAME);
});

it('keeps the dashboard for an existing Google account', function (): void {
    User::factory()->create(['email' => $this->subject.'@example.com', 'email_verified_at' => now(), 'locale' => 'uz']);

    signUpByGoogle($this, RETURN_GAME)->assertRedirectContains('/dashboard');
});

it('keeps the dashboard for an existing account on One Tap', function (): void {
    User::factory()->create(['email' => $this->subject.'@example.com', 'email_verified_at' => now()]);

    expect(signUpByOneTap($this, RETURN_GAME)->json('redirect'))->toBe(RETURN_DASHBOARD);
});

it('returns a new One Tap account to the game page it was used on', function (): void {
    openFrom($this, '/uz/login', 'http://localhost/uz/games/colors')->assertOk();

    expect(signUpByOneTap($this, RETURN_GAME)->json('redirect'))->toBe(RETURN_GAME);
});

it('returns a new One Tap account from the register page to the game', function (): void {
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();

    expect(signUpByOneTap($this, 'http://localhost/uz/register')->json('redirect'))->toBe(RETURN_GAME);
});

it('lets a chosen paid plan win over the game', function (string $way): void {
    $this->get('/uz/checkout?plan=premium')->assertRedirect('/uz/login');
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();
    $plan = 'http://localhost/uz/checkout?plan=premium';

    match ($way) {
        'email' => signUpByEmail($this)->assertRedirect($plan),
        'google' => signUpByGoogle($this, RETURN_GAME)->assertRedirect($plan),
        'one tap' => expect(signUpByOneTap($this, RETURN_GAME)->json('redirect'))->toBe($plan),
    };

    expect(session()->has('post_register.game_path'))->toBeFalse();
})->with(['email', 'google', 'one tap']);

it('ignores a game path on another host', function (): void {
    openFrom($this, '/uz/register', 'https://evil.example/uz/games/flags')->assertOk();

    signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD);
});

it('forgets the game once another page of this site comes in between', function (string $page): void {
    openFrom($this, '/uz/login', RETURN_GAME)->assertOk();
    openFrom($this, '/uz/register', $page)->assertOk();

    signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD);
})->with([
    'pricing' => ['http://localhost/uz/pricing'],
    'home without a path' => ['http://localhost'],
]);

it('returns to a public set', function (): void {
    $page = 'http://localhost/uz/games/tug-of-war/'.returnSet()->uuid;
    openFrom($this, '/uz/register', $page)->assertOk();

    signUpByEmail($this)->assertRedirect($page);
});

it('falls back to the dashboard when the set is not openable by anyone', function (string $case): void {
    $set = returnSet();
    $game = $case === 'a game the set cannot be played as' ? 'odd-one-out' : 'tug-of-war';
    openFrom($this, '/uz/register', 'http://localhost/uz/games/'.$game.'/'.$set->uuid)->assertOk();

    match ($case) {
        'private' => $set->forceFill(['visibility' => GameContentService::VISIBILITY_PRIVATE])->save(),
        'deleted' => $set->delete(),
        default => null,
    };

    signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD);
})->with(['private', 'deleted', 'a game the set cannot be played as']);

it('follows no open redirect from the referer', function (string $referer): void {
    openFrom($this, '/uz/register', $referer)->assertOk();

    signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD);
})->with([
    'protocol relative' => ['//evil.example/uz/games/flags'],
    'double slash path' => ['http://localhost//evil.example/uz/games/flags'],
    'backslash path' => ['http://localhost/\\evil.example/uz/games/flags'],
    'bare backslashes' => ['/\\evil.example/uz/games/flags'],
    'foreign scheme url' => ['https://evil/uz/games/flags'],
    'userinfo trick' => ['http://localhost@evil.example/uz/games/flags'],
]);

it('checks the stored path again before following it', function (string $stored): void {
    $this->withSession(['post_register' => ['game_path' => $stored]]);

    signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD);
})->with([
    'protocol relative' => ['//evil.example/uz/games/flags'],
    'absolute' => ['https://evil.example/uz/games/flags'],
    'out of scope' => ['/uz/pricing'],
]);

it('does not hand the first game to a second registration on the same browser', function (): void {
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();
    signUpByEmail($this)->assertRedirect(RETURN_GAME);

    auth()->logout();
    app('auth')->forgetGuards();
    session()->save();
    keepBrowserSession($this, session()->getId());

    signUpByEmail($this, 'second-subject')->assertRedirect(RETURN_DASHBOARD);
});

it('stores nothing for a signed-in visitor starting Google', function (): void {
    $this->actingAs(User::factory()->create());

    openFrom($this, '/auth/google/redirect', RETURN_GAME)->assertRedirect();

    expect(session()->has('post_register.game_path'))->toBeFalse();
});

it('keeps the locale prefix of the game', function (string $locale): void {
    $page = 'http://localhost/'.$locale.'/games/flags';
    openFrom($this, '/'.$locale.'/register', $page)->assertOk();

    signUpByEmail($this, 'return-subject', $locale)->assertRedirect($page);
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('drops the stored game when One Tap is used on another page of this site', function (string $page): void {
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();

    expect(signUpByOneTap($this, $page)->json('redirect'))->toBe(RETURN_DASHBOARD);
})->with([
    'home' => ['http://localhost/uz'],
    'blog post' => ['http://localhost/uz/blog/some-post'],
]);

it('returns to the public page of a set without asking whether it plays as a game', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_ODD_ONE_OUT, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    auth()->logout();
    expect(app(App\Services\Games\GameProjectionService::class)->canPlayAs($set, GameContentService::GAME_TUG_OF_WAR))->toBeFalse();
    $page = 'http://localhost/uz/games/'.$set->uuid;
    openFrom($this, '/uz/register', $page)->assertOk();

    signUpByEmail($this)->assertRedirect($page);
});

it('falls back to the dashboard for the page of a private set', function (): void {
    $set = returnSet();
    openFrom($this, '/uz/register', 'http://localhost/uz/games/'.$set->uuid)->assertOk();
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PRIVATE])->save();

    signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD);
});

it('keeps the guest gate refusing the page of a set', function (): void {
    $path = '/uz/games/'.returnSet()->uuid;

    $this->withHeader('Sec-Fetch-Site', 'same-origin')
        ->get('/uz/games/continue/register?path='.urlencode($path))
        ->assertRedirect('http://localhost/uz/register');

    expect(session()->has('url.intended'))->toBeFalse();
});

function returnBook(): LibraryBook
{
    $owner = User::factory()->create();
    $uuid = (string) Str::uuid();
    $asset = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'book.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 4096,
        'kind' => 'library-pdf',
    ]);

    return LibraryBook::query()->create([
        'public_id' => (string) Str::ulid(),
        'slug' => 'return-book',
        'active_slug' => 'return-book',
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Return book',
        'pdf_media_id' => $asset->getKey(),
        'pages_count' => 40,
        'is_active' => true,
        'created_by_id' => $owner->getKey(),
    ]);
}

it('returns to a book only while a guest could open that page', function (string $suffix, string $case, bool $returns): void {
    config()->set('edugames.library.enabled', true);
    config()->set('edugames.library.guest_preview.enabled', $case !== 'preview off');
    $book = returnBook();
    $page = 'http://localhost/uz/library/return-book'.$suffix;
    openFrom($this, '/uz/register', $page)->assertOk();

    if ($case === 'withdrawn') {
        $book->forceFill(['is_active' => false])->save();
    }

    signUpByEmail($this)->assertRedirect($returns ? $page : RETURN_DASHBOARD);
})->with([
    'book page' => ['', 'published', true],
    'reader' => ['/read', 'published', true],
    'withdrawn book page' => ['', 'withdrawn', false],
    'withdrawn reader' => ['/read', 'withdrawn', false],
    'reader without a guest preview' => ['/read', 'preview off', false],
]);

it('records a language switch on a sign-in page reached from the same page in another language', function (string $page): void {
    $this->withCookie('locale', 'uz')
        ->get('/ru/'.$page, ['Referer' => 'http://localhost/uz/'.$page])
        ->assertOk()
        ->assertCookie('locale', 'ru');
})->with(['login', 'register']);

it('matches a path without rebinding the route the running request holds', function (): void {
    $route = app('router')->getRoutes()->getByName('games.free.show');
    $route->bind(Request::create('/ru/games/colors'));

    $match = ReturnableGamePath::match('/uz/games/flags');

    expect($match['parameters'])->toBe(['locale' => 'uz', 'game' => 'flags'])
        ->and($route->parameters())->toBe(['locale' => 'ru', 'game' => 'colors']);
});

it('finishes the registration when the lookup of the game fails', function (string $way): void {
    $page = 'http://localhost/uz/games/tug-of-war/'.returnSet()->uuid;
    openFrom($this, '/uz/register', $page)->assertOk();
    Exceptions::fake();
    DB::listen(fn ($query) => str_contains($query->sql, 'content_sets') ? throw new RuntimeException('lookup failed') : null);

    match ($way) {
        'email' => signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD),
        'google' => signUpByGoogle($this, $page)->assertRedirectContains('/uz/dashboard'),
        'one tap' => expect(signUpByOneTap($this, $page)->json('redirect'))->toBe(RETURN_DASHBOARD),
    };

    Exceptions::assertReported(RuntimeException::class);
})->with(['email', 'google', 'one tap']);

it('looks nothing up when another destination already decides', function (): void {
    $page = 'http://localhost/uz/games/tug-of-war/'.returnSet()->uuid;
    openFrom($this, '/uz/register', $page)->assertOk();
    $this->get('/uz/checkout?plan=premium')->assertRedirect('/uz/login');
    $lookups = 0;
    DB::listen(function ($query) use (&$lookups): void {
        $lookups += str_contains($query->sql, 'content_sets') ? 1 : 0;
    });

    signUpByEmail($this)->assertRedirect('http://localhost/uz/checkout?plan=premium');

    expect($lookups)->toBe(0)
        ->and(session()->has('post_register.game_path'))->toBeFalse();
});

it('returns to a tug of war demo only when the demo exists', function (bool $exists): void {
    $slug = $exists ? app(TugOfWarDemoCatalog::class)->catalog('uz')[0]['slug'] : 'no-such-demo';
    $page = 'http://localhost/uz/games/tug-of-war/'.$slug;
    openFrom($this, '/uz/register', $page)->assertOk();

    signUpByEmail($this)->assertRedirect($exists ? $page : RETURN_DASHBOARD);
})->with(['a listed demo' => true, 'an unknown slug' => false]);

it('lets a paid plan chosen after the game page win', function (string $way): void {
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();
    $this->get('/uz/checkout?plan=premium')->assertRedirect('/uz/login');
    $plan = 'http://localhost/uz/checkout?plan=premium';

    match ($way) {
        'email' => signUpByEmail($this)->assertRedirect($plan),
        'google' => signUpByGoogle($this, 'http://localhost/uz/login')->assertRedirect($plan),
        'one tap' => expect(signUpByOneTap($this, 'http://localhost/uz/login')->json('redirect'))->toBe($plan),
    };
})->with(['email', 'google', 'one tap']);

it('lets the guest gate destination win on registration', function (): void {
    $this->withHeader('Sec-Fetch-Site', 'same-origin')
        ->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fcolors', ['Referer' => RETURN_GAME])
        ->assertRedirect('http://localhost/uz/register');
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();

    signUpByEmail($this)->assertRedirect('http://localhost/uz/games/colors');
});

it('lets an organization invitation link win', function (): void {
    config()->set('organizations.enabled', true);
    $invitation = '/uz/organizations/join/'.str_repeat('a', 40);
    $this->get($invitation)->assertRedirect('/uz/login');
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();

    signUpByEmail($this)->assertRedirect('http://localhost'.$invitation);
});

it('leaves a password sign-in of an existing account where it goes today', function (): void {
    $user = User::factory()->create(['locale' => 'uz', 'password' => 'secret123', 'email_verified_at' => now()]);
    openFrom($this, '/uz/login', RETURN_GAME)->assertOk();

    $this->post('/uz/login', ['username' => $user->email, 'password' => 'secret123'])->assertRedirect(RETURN_DASHBOARD);
    $this->assertAuthenticatedAs($user);
});

it('leaves an account restore where it goes today', function (): void {
    $this->seed(PlansSeeder::class);
    config([
        'edugames.account_deletion.enabled' => true,
        'edugames.account_deletion.window_days' => 30,
        'edugames.account_deletion.effective_from' => null,
        'edugames.account_deletion.fingerprint_secret' => 'account-fingerprint-test-secret',
        'edugames.account_deletion.fingerprint_key_version' => 1,
    ]);
    $user = User::factory()->create(['locale' => 'uz', 'password' => 'secret123', 'email_verified_at' => now()]);
    app(AccountDeletionService::class)->delete($user->fresh());
    openFrom($this, '/uz/login', RETURN_GAME)->assertOk();
    $this->post('/uz/login', ['username' => $user->email, 'password' => 'secret123'])->assertRedirect('/uz/account/restore');

    $this->post('/uz/account/restore', ['code' => $this->codes[$user->email]])->assertRedirect(RETURN_DASHBOARD);
    $this->assertAuthenticatedAs($user);
});

it('still sends the new account to an unpublished set it opened first, which refuses it', function (): void {
    $set = returnSet(['visibility' => GameContentService::VISIBILITY_PRIVATE]);
    $page = 'http://localhost/uz/games/tug-of-war/'.$set->uuid;
    $this->get($page)->assertNotFound();
    openFrom($this, '/uz/register', $page)->assertOk();

    signUpByEmail($this)->assertRedirect($page);
    $this->get($page)->assertNotFound();
});

it('returns the game in the language of the new account', function (string $way): void {
    openFrom($this, '/ru/register', 'http://localhost/ru/games/flags')->assertOk();
    $page = 'http://localhost/uz/games/flags';

    match ($way) {
        'email' => signUpByEmail($this)->assertRedirect($page),
        'google' => signUpByGoogle($this, 'http://localhost/uz/register')->assertRedirect($page),
        'one tap' => expect(signUpByOneTap($this, 'http://localhost/uz/register')->json('redirect'))->toBe($page),
    };

    expect($this->get($page)->assertOk()->getCookie('locale')?->getValue() ?? 'uz')->toBe('uz');
})->with(['email', 'google', 'one tap']);

it('leaves the address of a set as it was seen', function (string $route): void {
    $path = route($route, ['locale' => 'ru', 'contentSet' => returnSet()], false);
    openFrom($this, '/ru/register', 'http://localhost'.$path)->assertOk();

    signUpByEmail($this)->assertRedirect('http://localhost'.$path);
})->with(['games.show', 'games.tug-of-war.play']);

const RETURN_PLAY_ROUTES = [
    'games.tug-of-war.play' => GameContentService::GAME_TUG_OF_WAR,
    'games.baraban.play' => GameContentService::GAME_BARABAN,
    'games.match-pairs.play' => GameContentService::GAME_MATCH_PAIRS,
    'games.grouping.play' => GameContentService::GAME_GROUPING,
    'games.jeopardy.play' => GameContentService::GAME_JEOPARDY,
    'games.tickets.play' => GameContentService::GAME_TICKETS,
    'games.true-false.play' => GameContentService::GAME_TRUE_FALSE,
    'games.odd-one-out.play' => GameContentService::GAME_ODD_ONE_OUT,
];

it('returns to the play page of an open set of every game', function (string $route): void {
    $set = GameSetFactory::create(User::factory()->create(), RETURN_PLAY_ROUTES[$route], [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    auth()->logout();
    $page = route($route, ['locale' => 'uz', 'contentSet' => $set]);
    openFrom($this, '/uz/register', $page)->assertOk();

    signUpByEmail($this)->assertRedirect($page);
})->with(array_keys(RETURN_PLAY_ROUTES));

it('knows a game key for exactly those play routes', function (): void {
    expect((new ReflectionClass(RegistrationReturn::class))->getConstant('GAME_BY_PLAY_ROUTE'))->toBe(RETURN_PLAY_ROUTES);
});

it('treats a page it does not know as closed', function (): void {
    $open = new ReflectionMethod(RegistrationReturn::class, 'openToAnyone');

    expect($open->invoke(app(RegistrationReturn::class), [
        'path' => '/uz/games/chess',
        'route' => 'games.chess.hub',
        'parameters' => ['locale' => 'uz'],
    ]))->toBeFalse();
});

it('returns to no book while the library is off', function (string $suffix): void {
    config()->set('edugames.library.enabled', false);
    returnBook();
    openFrom($this, '/uz/register', 'http://localhost/uz/library/return-book'.$suffix)->assertOk();

    signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD);
})->with(['book page' => '', 'reader' => '/read']);

const RETURN_TOOLS = ['/uz/materials', '/uz/materials/crossword/create', '/uz/materials/worksheet/create', '/uz/materials/topic/create', '/uz/materials/math-crossword/create', '/uz/materials/presentation/create'];

function clickToolOnHome(Tests\TestCase $test, string $tool, string $gate): void
{
    $test->get('/uz/checkout?plan=premium')->assertRedirect('/uz/login');
    $test->get('/uz/games/continue/'.$gate.'?path='.rawurlencode($tool), [
        'Referer' => 'http://localhost/uz',
        'Sec-Fetch-Site' => 'same-origin',
    ])->assertRedirect('http://localhost/uz/'.$gate);
    openFrom($test, '/uz/'.$gate, 'http://localhost/uz')->assertOk();
}

it('lands a new account on the material tool it clicked', function (string $tool, string $way): void {
    clickToolOnHome($this, $tool, 'register');
    $page = 'http://localhost'.$tool;

    match ($way) {
        'email' => signUpByEmail($this)->assertRedirect($page),
        'google' => signUpByGoogle($this, 'http://localhost/uz/register')->assertRedirect($page),
        'one tap' => expect(signUpByOneTap($this, 'http://localhost/uz/register')->json('redirect'))->toBe($page),
    };

    $this->assertAuthenticated();
    $this->get($page)->assertOk();
    expect(session()->has('url.intended'))->toBeFalse();
})->with(RETURN_TOOLS)->with(['email', 'google', 'one tap']);

it('lands an existing account on the material tool it clicked', function (string $gate, string $way): void {
    User::factory()->create([
        'email' => $this->subject.'@example.com', 'locale' => 'uz', 'password' => 'secret123', 'email_verified_at' => now(),
    ]);
    clickToolOnHome($this, RETURN_TOOLS[1], $gate);
    openFrom($this, '/uz/login', 'http://localhost/uz/'.$gate)->assertOk();
    $page = 'http://localhost'.RETURN_TOOLS[1];

    match ($way) {
        'password' => $this->post('/uz/login', ['username' => $this->subject.'@example.com', 'password' => 'secret123'])->assertRedirect($page),
        'google' => signUpByGoogle($this, 'http://localhost/uz/login')->assertRedirect($page),
        'one tap' => expect(signUpByOneTap($this, 'http://localhost/uz/login')->json('redirect'))->toBe($page),
    };

    $this->assertAuthenticated();
    $this->get($page)->assertOk();
})->with(['register', 'login'])->with(['password', 'google', 'one tap']);

it('takes a page of the guest gate for no return of its own', function (string $page): void {
    openFrom($this, '/uz/register', RETURN_GAME)->assertOk();
    openFrom($this, '/uz/register', 'http://localhost'.$page)->assertOk();

    expect(session()->has('post_register.game_path'))->toBeFalse();
    signUpByEmail($this)->assertRedirect(RETURN_DASHBOARD);
})->with(['/uz/materials', '/uz/games/online', '/uz/blog/some-post']);
