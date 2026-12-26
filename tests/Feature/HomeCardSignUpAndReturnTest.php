<?php

use App\Enums\MailSendResult;
use App\Models\User;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\IpLocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\Support\HomeCardRun;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.google.redirect_uri', 'https://edugames.test/auth/google/callback');
    config()->set('edugames.google.one_tap_registration', true);
    config()->set('edugames.analytics.visitor_cookie_enabled', true);
    $this->cards = HomeCardRun::start($this)->at('2027-02-03 10:00:00');
    $this->codes = new ArrayObject;
    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->andReturnUsing(function (string $email, string $name, string $purpose, string $code): MailSendResult {
            $this->codes[$email] = $code;

            return MailSendResult::Sent;
        });
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => fn () => Http::response([
            'sub' => $this->subject, 'email' => $this->subject.'@example.com', 'email_verified' => true, 'name' => 'Card Visitor',
        ]),
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([]),
        'https://oauth2.googleapis.com/tokeninfo*' => fn () => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => $this->subject, 'email' => $this->subject.'@example.com', 'email_verified' => 'true', 'name' => 'Card Visitor',
            'nonce' => 'home-card-nonce',
            'exp' => time() + 300,
            'iat' => time() - 60,
        ]),
    ]);
    config()->set('home.cards.layout', 'daily');
});

afterEach(function (): void {
    $this->cards->stop();
});

dataset('sign-up ways', ['email', 'google', 'one tap']);

function homeCardSignUp(Tests\TestCase $test, string $way, string $subject): void
{
    $test->subject = $subject;
    $browser = $test->cards->browse('one');

    match ($way) {
        'email' => (function () use ($browser, $test, $subject): void {
            $browser->post('/uz/register', [
                'name' => 'Card Visitor',
                'username' => str_replace('-', '_', $subject),
                'email' => $subject.'@example.com',
                'password' => 'secret123',
                'password2' => 'secret123',
            ])->assertRedirect('/uz/register/verify');
            $browser->post('/uz/register/verify', ['code' => $test->codes[$subject.'@example.com']])->assertRedirect();
        })(),
        'google' => $browser->withSession(['auth.google_state' => 'home-card-state'])
            ->get('/auth/google/callback?state=home-card-state&code=google-code')->assertRedirect(),
        'one tap' => $browser->withSession(['auth.google_one_tap_nonces' => ['home-card-nonce' => time() + 600]])
            ->postJson('/auth/google/one-tap', ['credential' => 'google-one-tap-id-token', 'locale' => 'uz'])->assertOk(),
    };

    expect(User::query()->where('email', $subject.'@example.com')->whereNotNull('email_verified_at')->count())->toBe(1)
        ->and(auth()->user()?->email)->toBe($subject.'@example.com');
}

function homeCardSignOut(): void
{
    auth()->logout();
    session()->flush();
    session()->save();
    app('auth')->forgetGuards();
}

function homeCardSee(Tests\TestCase $test, string $day = '20270203'): void
{
    $test->cards->send('one', $test->cards->context('one', $day), [['event' => 'exposed']])->assertOk();
}

it('counts a sign-up once, under the first label and day, until the last second of the window', function (string $way, string $moment): void {
    homeCardSee($this);
    config()->set('edugames.guest_round_quota.experiment.shares', ['soft' => 0, 'hard' => 10000]);
    $this->cards->at($moment);
    homeCardSignUp($this, $way, 'first-account');

    expect($this->cards->counted('20270203'))->toBe([
        'five_games_daily|soft|ru' => ['exposed|' => 1, 'registered|' => 1],
        '||' => ['events_accepted|' => 1],
    ]);

    homeCardSignOut();
    homeCardSignUp($this, $way, 'second-account');

    expect($this->cards->counted('20270203')['five_games_daily|soft|ru'])->toBe(['exposed|' => 1, 'registered|' => 1]);
})->with('sign-up ways')->with(['the same day' => '2027-02-03 23:59:59', 'six days later' => '2027-02-09 23:59:59']);

it('counts a sign-up after play as well', function (string $way): void {
    homeCardSee($this);
    $this->cards->send('one', null, [['event' => 'finished', 'game' => 'colors', 'round' => str_repeat('b2', 16)]])->assertOk();
    homeCardSignUp($this, $way, 'player-account');

    expect($this->cards->counted('20270203')['five_games_daily|soft|ru']['registered|'])->toBe(1);
})->with('sign-up ways');

it('counts no sign-up after the window', function (string $way): void {
    homeCardSee($this);
    $this->cards->at('2027-02-10 00:00:00');
    homeCardSignUp($this, $way, 'late-account');

    expect($this->cards->counted('20270203'))->toBe([
        'five_games_daily|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1],
    ]);
})->with('sign-up ways');

it('counts no sign-up of a browser first seen as a member', function (string $way): void {
    $this->actingAs(User::factory()->create());
    homeCardSee($this);
    homeCardSignOut();
    homeCardSignUp($this, $way, 'other-account');

    expect($this->cards->counted('20270203'))->toBe([
        'five_games_daily|member|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1],
    ]);
})->with('sign-up ways');

it('counts no sign-up of a visitor who had not seen the cards yet', function (string $way): void {
    homeCardSignUp($this, $way, 'early-account');

    expect($this->cards->keys('home-cards:*'))->toBe([]);

    homeCardSee($this);

    expect($this->cards->counted('20270203'))->toBe([
        'five_games_daily|member|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1],
    ]);
})->with('sign-up ways');

it('counts no sign-up when a known account signs in', function (string $way): void {
    homeCardSignUp($this, $way, 'known-account');
    homeCardSignOut();
    homeCardSee($this);
    $this->cards->browse('one')->withSession([
        'auth.google_state' => 'home-card-state',
        'auth.google_one_tap_nonces' => ['home-card-nonce' => time() + 600],
    ]);
    $way === 'google'
        ? $this->get('/auth/google/callback?state=home-card-state&code=google-code')->assertRedirect()
        : $this->postJson('/auth/google/one-tap', ['credential' => 'google-one-tap-id-token', 'locale' => 'uz'])->assertOk();

    expect(auth()->user()?->email)->toBe('known-account@example.com')
        ->and($this->cards->counted('20270203')['five_games_daily|soft|ru'])->toBe(['exposed|' => 1]);
})->with(['google', 'one tap']);

it('signs up without the counter when it cannot or must not count', function (string $way, string $state): void {
    homeCardSee($this);

    match ($state) {
        'switched off' => config()->set('home.cards.enabled', false),
        'a script error' => Redis::set($this->cards->key('count:20270203'), 'broken'),
        'Redis away' => $this->cards->breakRedis(),
    };

    homeCardSignUp($this, $way, 'plain-account');
    $this->cards->repairRedis();

    $state === 'a script error'
        ? expect(Redis::get($this->cards->key('count:20270203')))->toBe('broken')
        : expect($this->cards->counted('20270203')['five_games_daily|soft|ru'])->toBe(['exposed|' => 1]);
})->with('sign-up ways')->with(['switched off', 'a script error', 'Redis away']);

it('counts the exposure with a sign-up whose own exposed was never counted', function (): void {
    Redis::set($this->cards->key('count:20270203'), 'broken');
    $this->cards->send('one', $this->cards->context('one', '20270203'), [['event' => 'exposed']])->assertStatus(503);
    Redis::del($this->cards->key('count:20270203'));
    homeCardSignUp($this, 'google', 'repaired-account');

    expect($this->cards->counted('20270203'))->toBe(['five_games_daily|soft|ru' => ['exposed|' => 1, 'registered|' => 1, 'repaired_exposed|' => 1]]);
});

it('counts a return through any page once, on the next day only', function (string $path): void {
    $this->cards->at('2027-02-03 10:00:00');
    homeCardSee($this);
    $this->cards->at('2027-02-03 23:59:59');
    $this->cards->browse('one')->get($path)->assertOk();

    expect($this->cards->counted('20270203')['five_games_daily|soft|ru'])->toBe(['exposed|' => 1]);

    $this->cards->at('2027-02-04 00:00:00');
    $this->cards->browse('one')->get($path)->assertOk();
    $this->cards->browse('one')->get($path)->assertOk();
    $this->cards->at('2027-02-05 00:00:00');
    $this->cards->browse('one')->get($path)->assertOk();

    expect($this->cards->counted('20270203')['five_games_daily|soft|ru'])->toBe(['exposed|' => 1, 'returned|' => 1]);
})->with(['/uz', '/ru/pricing', '/uz/games/colors', '/en/games']);

it('counts no return on the second day after, of a bot, of a page that is no visit, or without a cohort', function (string $moment, string $browser, string $path, array $headers): void {
    homeCardSee($this);
    $this->cards->at($moment);
    $this->cards->browse($browser)->get($path, $headers);

    expect($this->cards->counted('20270203'))->toBe([
        'five_games_daily|soft|ru' => ['exposed|' => 1],
        '||' => ['events_accepted|' => 1],
    ])->and($this->cards->keys('home-cards:*:count:*'))->toHaveCount(1);
})->with([
    'the second day after' => ['2027-02-05 10:00:00', 'one', '/uz/pricing', []],
    'a bot' => ['2027-02-04 10:00:00', 'one', '/uz/pricing', ['User-Agent' => 'Googlebot/2.1']],
    'a page not found' => ['2027-02-04 10:00:00', 'one', '/uz/no-such-page', []],
    'another browser' => ['2027-02-04 10:00:00', 'two', '/uz/pricing', []],
]);

it('counts no return with the switch off or from an excluded network', function (string $state): void {
    homeCardSee($this);
    $this->cards->at('2027-02-04 10:00:00');

    if ($state === 'switched off') {
        config()->set('home.cards.enabled', false);
    } else {
        config()->set('edugames.analytics.guest_excluded_asns', [64496]);
        $this->mock(IpLocationService::class, fn ($mock) => $mock->shouldReceive('asn')->andReturn(64496)->shouldReceive('details')->andReturn([]));
    }

    $this->cards->browse('one')->get('/uz/pricing')->assertOk();

    expect($this->cards->counted('20270203')['five_games_daily|soft|ru'])->toBe(['exposed|' => 1]);
})->with(['switched off', 'an excluded network']);
