<?php

use App\Models\User;
use App\Services\Auth\RememberCookieLifetime;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\HomeCardRun;

uses(RefreshDatabase::class);

const HOME_CARD_SESSION = 'homecardsessionhomecardsessionhomecardse';

beforeEach(function (): void {
    $this->cards = HomeCardRun::start($this)->at('2027-02-03 10:00:00');
    config()->set('session.driver', 'database');
    $this->member = User::factory()->create(['remember_token' => Str::random(60)]);
    config()->set('home.cards.layout', 'daily');
});

afterEach(function (): void {
    $this->cards->stop();
});

/**
 * @param  array<string, mixed>  $content
 */
function homeCardSession(array $content): void
{
    $store = app('session')->driver();
    $store->setId(HOME_CARD_SESSION);
    $store->replace(['_token' => 'token-before', 'status' => 'kept', ...$content]);
    $store->flash('status', 'kept');
    $store->save();
    app('session')->forgetDrivers();

    DB::table('sessions')->where('id', HOME_CARD_SESSION)->update([
        'user_id' => null,
        'ip_address' => '203.0.113.5',
        'user_agent' => 'before',
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);
}

/**
 * @param  array<string, mixed>|null  $marker
 * @return array<string, string>
 */
function homeCardRemembered(User $user, ?array $marker = [], ?string $token = null, ?string $password = null): array
{
    $guard = Auth::guard('web');
    $recaller = implode('|', [
        $user->getAuthIdentifier(),
        $token ?? $user->getRememberToken(),
        $guard->hashPasswordForCookie($password ?? $user->getAuthPassword()),
    ]);
    $lifetime = [
        'version' => 1,
        'user_id' => (string) $user->getAuthIdentifier(),
        'issued_at' => now()->subDay()->timestamp,
        'expires_at' => now()->addDay()->timestamp,
        'recaller_fingerprint' => hash_hmac('sha256', $recaller, (string) config('app.key')),
    ];

    return [
        $guard->getRecallerName() => $recaller,
        ...($marker === null ? [] : [app(RememberCookieLifetime::class)->markerName($guard) => json_encode([...$lifetime, ...$marker])]),
    ];
}

it('reads the session and the remembered member and writes neither', function (Closure $cookies, ?Closure $content, string $label): void {
    if ($content !== null) {
        homeCardSession($content($this->member));
        $this->withCookie((string) config('session.cookie'), HOME_CARD_SESSION);
    }

    $this->withCookies($cookies($this->member));
    Event::fake([Login::class]);
    $sessions = DB::table('sessions')->get()->toArray();
    $member = DB::table('users')->where('id', $this->member->id)->first();

    $answer = $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']])->assertOk();

    expect($this->cards->counted('20270203'))->toBe([
        'five_games_daily|'.$label.'|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1],
    ])
        ->and(DB::table('sessions')->get()->toArray())->toEqual($sessions)
        ->and(DB::table('users')->where('id', $this->member->id)->first())->toEqual($member)
        ->and($answer->headers->getCookies())->toBe([]);
    Event::assertNotDispatched(Login::class);
})->with([
    'a visitor without a session' => [fn () => [], null, 'soft'],
    'a visitor with a session' => [fn () => [], fn () => [], 'soft'],
    'a member with a session' => [fn () => [], fn (User $member) => [Auth::guard('web')->getName() => $member->id], 'member'],
    'a member with a session and a remember cookie' => [fn (User $member) => homeCardRemembered($member), fn (User $member) => [Auth::guard('web')->getName() => $member->id], 'member'],
    'a remembered member with a new session' => [fn (User $member) => homeCardRemembered($member), fn () => [], 'member'],
    'a remembered member without a session' => [fn (User $member) => homeCardRemembered($member), null, 'member'],
    'an expired lifetime marker' => [fn (User $member) => homeCardRemembered($member, ['expires_at' => now()->subSecond()->timestamp]), fn () => [], 'soft'],
    'no lifetime marker' => [fn (User $member) => homeCardRemembered($member, null), fn () => [], 'soft'],
    'the marker of another cookie' => [fn (User $member) => homeCardRemembered($member, ['recaller_fingerprint' => 'other']), fn () => [], 'soft'],
    'a wrong token' => [fn (User $member) => homeCardRemembered($member, token: 'other-token'), fn () => [], 'soft'],
    'a wrong password hash' => [fn (User $member) => homeCardRemembered($member, password: 'other-password'), fn () => [], 'soft'],
    'a cookie that is no recaller' => [fn () => [Auth::guard('web')->getRecallerName() => 'text'], fn () => [], 'soft'],
]);

it('classifies a member from a session stored under either encryption setting', function (bool $encrypt): void {
    config()->set('session.encrypt', $encrypt);
    app('session')->forgetDrivers();
    homeCardSession([Auth::guard('web')->getName() => $this->member->id]);
    $this->withCookie((string) config('session.cookie'), HOME_CARD_SESSION);
    $sessions = DB::table('sessions')->get()->toArray();

    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']])->assertOk();

    expect($this->cards->counted('20270203'))->toHaveKey('five_games_daily|member|ru')
        ->and(DB::table('sessions')->get()->toArray())->toEqual($sessions);
})->with(['encrypted' => true, 'plain' => false]);
