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
