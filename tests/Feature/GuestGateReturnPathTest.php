<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    keepBrowserSession($this);
    $this->withHeader('Sec-Fetch-Site', 'same-origin');
});

dataset('gate destinations', [
    'google' => ['google', 'http://localhost/auth/google/redirect'],
    'register' => ['register', 'http://localhost/uz/register'],
    'login' => ['login', 'http://localhost/uz/login'],
]);

it('remembers an in-scope play page and sends the guest on', function (string $destination, string $target) {
    $this->get('/uz/games/continue/'.$destination.'?path=%2Fuz%2Fgames%2Ftug-of-war%2Fchemistry')
        ->assertRedirect($target);

    expect(session('url.intended'))->toBe('http://localhost/uz/games/tug-of-war/chemistry');
})->with('gate destinations');

it('still sends the guest on when there is nowhere safe to return to', function (string $candidate) {
    $this->get('/uz/games/continue/register?path='.urlencode($candidate))
        ->assertRedirect('http://localhost/uz/register');

    expect(session()->has('url.intended'))->toBeFalse();
})->with([
    'an absolute url' => ['https://evil.example/uz/games/tug-of-war/chemistry'],
    'a protocol-relative url' => ['//evil.example/uz/games/tug-of-war/chemistry'],
    'a backslash path' => ['/\\evil.example/uz/games/tug-of-war/chemistry'],
    'a scheme inside the path' => ['/uz/games/tug-of-war/chemistry?next=https://evil.example'],
    'an out-of-scope page' => ['/uz/dashboard'],
    'the gate itself' => ['/uz/games/continue/register'],
    'an unknown path' => ['/uz/no-such-page-at-all'],
    'nothing at all' => [''],
]);

it('writes no return path for a navigation another site started', function () {
    $this->withHeader('Sec-Fetch-Site', 'cross-site')
        ->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')
        ->assertRedirect('http://localhost/uz/register');

    expect(session()->has('url.intended'))->toBeFalse();

    $this->withHeader('Sec-Fetch-Site', 'same-origin')
        ->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')
        ->assertRedirect('http://localhost/uz/register');

    expect(session('url.intended'))->toBe('http://localhost/uz/games/flags');
});

it('writes no return path when the fetch-site signal is absent', function () {
    $this->withoutHeader('Sec-Fetch-Site')
        ->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')
        ->assertRedirect('http://localhost/uz/register');

    expect(session()->has('url.intended'))->toBeFalse();
});

it('remembers the matched path alone, never its query string or an oversized candidate', function () {
    // Long enough to matter only because the query is stripped after the cap: without the
    // cap this candidate resolves to a returnable path.
    $this->get('/uz/games/continue/register?path='.urlencode('/uz/games/flags?next='.str_repeat('a', 600)))
        ->assertRedirect('http://localhost/uz/register');

    expect(session()->has('url.intended'))->toBeFalse();

    $this->get('/uz/games/continue/register?path='.urlencode('/uz/games/flags?next=%2Fuz%2Fdashboard'))
        ->assertRedirect('http://localhost/uz/register');

    expect(session('url.intended'))->toBe('http://localhost/uz/games/flags');
});

it('returns the guest to the game once the account signs in', function () {
    $user = App\Models\User::factory()->create([
        'email' => 'quota.player@example.test',
        'password' => Illuminate\Support\Facades\Hash::make('secret123'),
        'email_verified_at' => now(),
    ]);

    $this->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')
        ->assertRedirect('http://localhost/uz/register');

    expect(session('url.intended'))->toBe('http://localhost/uz/games/flags');

    $this->post('/uz/login', [
        'username' => $user->email,
        'password' => 'secret123',
    ])->assertRedirect('http://localhost/uz/games/flags');
});

it('keeps the gate as the one owner of the return path when the sign-in page also wrote one', function () {
    $owner = App\Models\User::factory()->create();
    $set = Tests\Support\GameSetFactory::create($owner, App\Services\Games\GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => App\Services\Games\GameContentService::VISIBILITY_PRIVATE,
    ]);

    Illuminate\Support\Facades\Auth::logout();

    // The unpublished-set page is this surface's other writer of the return path.
    $this->get('/uz/games/tug-of-war/'.$set->uuid)->assertStatus(403);

    expect(session('url.intended'))->toContain($set->uuid);

    $this->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')
        ->assertRedirect('http://localhost/uz/register');

    expect(session('url.intended'))->toBe('http://localhost/uz/games/flags');
});

function guestGateClickField(string $variant): string
{
    return 'test-exp|'.$variant.'|gate_clicks_register';
}

it('still redirects and remembers the path for the library gate but records no click', function () {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(App\Services\Games\GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    Illuminate\Support\Facades\Redis::spy();

    $this->get('/uz/games/continue/register?source=library&path=%2Fuz%2Flibrary%2Fsome-book%2Fread')
        ->assertRedirect('http://localhost/uz/register');

    expect(session('url.intended'))->toBe('http://localhost/uz/library/some-book/read');

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived(
        'hIncrBy',
        ['guest-exp:'.now()->format('Ymd'), guestGateClickField($variant), 1]
    );
});

it('records no click for a library path whatever the source says', function (string $query) {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(App\Services\Games\GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    Illuminate\Support\Facades\Redis::spy();

    $this->get('/uz/games/continue/register?'.$query.'path=%2Fuz%2Flibrary%2Fsome-book%2Fread')
        ->assertRedirect('http://localhost/uz/register');

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived(
        'hIncrBy',
        ['guest-exp:'.now()->format('Ymd'), guestGateClickField($variant), 1]
    );
})->with([
    'no source' => [''],
    'source game' => ['source=game&'],
]);

it('records the click for a game path even when the source claims the library', function () {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(App\Services\Games\GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    Illuminate\Support\Facades\Redis::spy();

    $this->get('/uz/games/continue/register?source=library&path=%2Fuz%2Fgames%2Fflags')
        ->assertRedirect('http://localhost/uz/register');

    Illuminate\Support\Facades\Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), guestGateClickField($variant), 1)
        ->once();
});

it('records no click for an unrecognised source when there is no path to derive the surface from', function (string $query) {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(App\Services\Games\GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    Illuminate\Support\Facades\Redis::spy();

    $this->get('/uz/games/continue/register?'.$query)
        ->assertRedirect('http://localhost/uz/register');

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived(
        'hIncrBy',
        ['guest-exp:'.now()->format('Ymd'), guestGateClickField($variant), 1]
    );
})->with([
    'unrecognised source' => ['source=somewhere'],
    'array source' => ['source[]=game'],
]);

it('records a click for a request with no path and no source', function () {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(App\Services\Games\GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    Illuminate\Support\Facades\Redis::spy();

    $this->get('/uz/games/continue/register')->assertRedirect('http://localhost/uz/register');

    Illuminate\Support\Facades\Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), guestGateClickField($variant), 1)
        ->once();
});

it('moves no counter for a cross-site navigation and still counts same-origin and none', function () {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(App\Services\Games\GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    Illuminate\Support\Facades\Redis::spy();

    $this->withHeader('Sec-Fetch-Site', 'cross-site')
        ->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')
        ->assertRedirect('http://localhost/uz/register');

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived(
        'hIncrBy',
        ['guest-exp:'.now()->format('Ymd'), guestGateClickField($variant), 1]
    );

    foreach (['same-origin', 'none'] as $site) {
        $this->withHeader('Sec-Fetch-Site', $site)
            ->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')
            ->assertRedirect('http://localhost/uz/register');
    }

    Illuminate\Support\Facades\Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), guestGateClickField($variant), 1)
        ->twice();
});

it('still records the click for the quota gate with no source and with source=game', function (string $query) {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $variant = app(App\Services\Games\GuestPlayExperiment::class)->variantFor(guestQuotaBindingHash());

    Illuminate\Support\Facades\Redis::spy();

    $this->get('/uz/games/continue/register?'.$query.'path=%2Fuz%2Fgames%2Fflags')
        ->assertRedirect('http://localhost/uz/register');

    Illuminate\Support\Facades\Redis::shouldHaveReceived('hIncrBy')
        ->with('guest-exp:'.now()->format('Ymd'), guestGateClickField($variant), 1)
        ->once();
})->with([
    'no source' => [''],
    'source game' => ['source=game&'],
    'source game, upper case with spaces' => ['source=+GAME+&'],
]);

dataset('gate pages', [
    'materials' => ['/uz/materials'],
    'crossword builder' => ['/uz/materials/crossword/create'],
    'worksheet builder' => ['/uz/materials/worksheet/create'],
    'topic builder' => ['/uz/materials/topic/create'],
    'math crossword builder' => ['/uz/materials/math-crossword/create'],
    'presentation builder' => ['/uz/materials/presentation/create'],
    'online game' => ['/uz/games/online'],
    'online game setup' => ['/uz/games/online/new'],
    'online game room' => ['/uz/games/online/627248'],
    'quiz' => ['/uz/games/online-quiz/live'],
    'reading catalogue' => ['/uz/games/speed-reading'],
    'reading passage' => ['/uz/games/speed-reading/0b0f5a52-3c1e-4f0c-9a55-0d6b7f3c2a11'],
    'blog post' => ['/uz/blog/some-post'],
]);

it('remembers a clicked page over an older destination and counts no quota click', function (string $path) {
    guestQuotaConfig();

    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();
    $this->get('/uz/checkout?plan=premium')->assertRedirect('/uz/login');

    expect(session('url.intended'))->toContain('/uz/checkout');

    $experiment = Mockery::mock(app(App\Services\Games\GuestPlayExperiment::class))->makePartial();
    $experiment->shouldNotReceive('record');
    app()->instance(App\Services\Games\GuestPlayExperiment::class, $experiment);

    foreach (['register', 'login', 'google'] as $destination) {
        session()->put('url.intended', 'http://localhost/uz/checkout?plan=premium');
        session()->save();

        $this->get('/uz/games/continue/'.$destination.'?path='.urlencode($path.'?invite=secret'))->assertRedirect();

        expect(session('url.intended'))->toBe('http://localhost'.$path);
    }
})->with('gate pages');

it('keeps an older destination when another site or no known page asks', function (string $site, string $candidate) {
    session()->put('url.intended', 'http://localhost/uz/checkout?plan=premium');
    session()->save();

    $this->withHeader('Sec-Fetch-Site', $site)
        ->get('/uz/games/continue/register?path='.urlencode($candidate))
        ->assertRedirect('http://localhost/uz/register');

    expect(session('url.intended'))->toBe('http://localhost/uz/checkout?plan=premium');
})->with([
    'another site' => ['cross-site', '/uz/materials'],
    'a sibling host' => ['same-site', '/uz/materials'],
    'a foreign address' => ['same-origin', 'https://evil.example/uz/materials'],
    'a protocol-relative address' => ['same-origin', '//evil.example/uz/materials'],
    'a saved material' => ['same-origin', '/uz/materials/saved'],
    'the reading history' => ['same-origin', '/uz/games/speed-reading/history'],
    'a watched room' => ['same-origin', '/uz/games/online/watch'],
    'a one-time invitation' => ['same-origin', '/uz/games/online/invite/abcdef123456'],
    'the blog index' => ['same-origin', '/uz/blog'],
]);

it('keeps a stored invitation or payment page when a page control opens the gate', function (string $stored) {
    config()->set('organizations.enabled', true);
    $this->get($stored)->assertRedirect('/uz/login');

    $this->get('/uz/games/continue/register?path=%2Fuz%2Fmaterials')->assertRedirect('http://localhost/uz/register');

    expect(session('url.intended'))->toBe('http://localhost'.$stored);

    $this->get('/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags')->assertRedirect('http://localhost/uz/register');

    expect(session('url.intended'))->toBe('http://localhost/uz/games/flags');
})->with([
    'an organization invitation' => ['/uz/organizations/join/'.str_repeat('a', 48)],
    'a payment result' => ['/uz/payments/return/click?intent=01abc'],
]);

it('sends a signed-in visitor of a stale page straight to the clicked page', function (string $destination, string $target) {
    guestQuotaConfig();
    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();
    $this->actingAs(App\Models\User::factory()->create());
    Illuminate\Support\Facades\Redis::spy();

    foreach (['/uz/materials/crossword/create', '/uz/games/flags'] as $page) {
        $this->get('/uz/games/continue/'.$destination.'?path='.urlencode($page))
            ->assertRedirect('http://localhost'.$page)
            ->assertCookieMissing('locale');

        expect(session()->has('url.intended'))->toBeFalse();
    }

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived('hIncrBy');

    $this->get('/uz/games/continue/'.$destination.'?path=%2Fuz%2Fdashboard')->assertRedirect($target);
})->with('gate destinations');

it('writes nothing for a page the browser only prefetches', function (string $header, string $value) {
    guestQuotaConfig();
    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();
    Illuminate\Support\Facades\Redis::spy();

    foreach (['%2Fuz%2Fmaterials', '%2Fuz%2Fgames%2Fflags'] as $path) {
        $this->get('/uz/games/continue/register?path='.$path, [$header => $value])
            ->assertRedirect('http://localhost/uz/register');

        expect(session()->has('url.intended'))->toBeFalse();
    }

    Illuminate\Support\Facades\Redis::shouldNotHaveReceived('hIncrBy');
})->with([
    'current header' => ['Sec-Purpose', 'prefetch;prerender'],
    'older header' => ['Purpose', 'Prefetch'],
]);

it('sends a crowded address on to the plain page instead of a refusal', function (string $destination) {
    $gate = '/ru/games/continue/'.$destination;
    $target = 'http://localhost/ru/'.$destination;

    for ($click = 1; $click < 60; $click++) {
        $this->get($gate)->assertRedirect($target);
    }

    $this->get($gate.'?path=%2Fru%2Fmaterials')->assertRedirect($target);
    expect(session()->pull('url.intended'))->toBe('http://localhost/ru/materials');
    session()->save();

    $this->get($gate.'?path=%2Fru%2Fmaterials')->assertRedirect($target);
    expect(session()->has('url.intended'))->toBeFalse();

    $this->get($target)->assertOk();
})->with(['register', 'login']);

it('still refuses a crowded address at the Google gate', function () {
    for ($click = 1; $click <= 60; $click++) {
        $this->get('/uz/games/continue/google')->assertRedirect();
    }

    $this->get('/uz/games/continue/google')->assertStatus(429);
});

it('brings a visitor back to the online address after signing in, keeping no token', function (string $address) {
    $user = App\Models\User::factory()->create([
        'password' => Illuminate\Support\Facades\Hash::make('secret123'),
        'email_verified_at' => now(),
    ]);

    $gate = $address === '/uz/games/online/new'
        ? (string) $this->get($address.'?opponent=bot')->assertStatus(302)->headers->get('Location')
        : '/uz/games/continue/login?path='.urlencode($address);

    expect(urldecode($gate))->toContain('/uz/games/continue/login?path='.$address)->not->toContain('opponent');

    $this->get($gate)->assertRedirect('http://localhost/uz/login');

    expect(session('url.intended'))->toBe('http://localhost'.$address);

    $this->post('/uz/login', ['username' => $user->email, 'password' => 'secret123'])
        ->assertRedirect('http://localhost'.$address);
})->with([
    'the setup' => ['/uz/games/online/new'],
    'a room' => ['/uz/games/online/627248'],
]);
