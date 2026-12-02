<?php

use App\Models\LoginEvent;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Js;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

const IDENTITY_MISMATCH_LITERALS = [
    'en' => 'This email is linked to a different Google account. Contact support.',
    'uz' => "Bu email boshqa Google akkauntga bog'langan. Qo'llab-quvvatlash xizmatiga murojaat qiling.",
    'ru' => 'Этот email привязан к другому аккаунту Google. Обратитесь в поддержку.',
    'de' => 'Diese E-Mail-Adresse ist mit einem anderen Google-Konto verknüpft. Wenden Sie sich an den Support.',
    'es' => 'Este correo electrónico está vinculado a otra cuenta de Google. Contacte con soporte.',
];

const IDENTITY_MISMATCH_CONTACT_LITERALS = [
    'en' => 'Contact support',
    'uz' => "Qo'llab-quvvatlash xizmatiga murojaat qiling",
    'ru' => 'Обратитесь в поддержку',
    'de' => 'Wenden Sie sich an den Support',
    'es' => 'Contacte con soporte',
];

function identityMismatchGoogleAnswers(string $providerId, string $email): void
{
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('edugames.google.client_secret', 'google-client-secret');
    config()->set('edugames.google.redirect_uri', 'http://localhost/auth/google/callback');

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => $providerId,
            'email' => $email,
            'email_verified' => true,
            'name' => 'Google Holder',
        ]),
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => $providerId,
            'email' => $email,
            'email_verified' => 'true',
            'name' => 'Google Holder',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
    ]);
}

function identityMismatchLinkedAccount(array $attributes = [], string $providerId = 'google-original-sub'): User
{
    $user = User::factory()->create(array_merge([
        'email' => 'teacher@school.example',
        'registered_via' => 'google',
        'email_verified_at' => now()->subYear(),
        'password' => Hash::make('owner-password'),
        'password_changed_at' => now()->subMonth(),
        'remember_token' => 'owner-remember-token',
    ], $attributes));

    SocialAccount::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'google',
        'provider_id' => $providerId,
        'email' => $user->email,
        'profile' => [],
    ]);

    UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'owner-session',
        'device_name' => 'Owner browser',
        'signed_in_at' => now()->subDay(),
        'last_used_at' => now()->subHour(),
    ]);

    $writes = new ArrayObject;
    test()->accountWrites = $writes;

    DB::listen(function (QueryExecuted $query) use ($writes): void {
        if (preg_match('/^\s*(insert\s+into|update|delete\s+from)\s+"?(users|user_devices|social_accounts|sessions)"?\s/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    return $user->fresh();
}

function identityMismatchCallback(object $test): Illuminate\Testing\TestResponse
{
    return $test->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code');
}

function identityMismatchOneTap(object $test): Illuminate\Testing\TestResponse
{
    return $test->withSession([
        'auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp],
    ])->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', [
            'credential' => 'google-one-tap-id-token',
            'locale' => 'uz',
        ]);
}

function identityMismatchAssertUntouched(User $user): void
{
    $fresh = $user->fresh();

    expect(test()->accountWrites->getArrayCopy())->toBe([])
        ->and(SocialAccount::query()->count())->toBe(1)
        ->and(SocialAccount::query()->where('provider_id', 'google-intruder-sub')->exists())->toBeFalse()
        ->and(Hash::check('owner-password', (string) $fresh->password))->toBeTrue()
        ->and($fresh->password_changed_at?->toIso8601String())->toBe($user->password_changed_at?->toIso8601String())
        ->and($fresh->remember_token)->toBe('owner-remember-token')
        ->and($fresh->registered_via)->toBe($user->registered_via)
        ->and($fresh->email_verified_at?->toIso8601String())->toBe($user->email_verified_at?->toIso8601String())
        ->and(UserDevice::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->count())->toBe(1);

    test()->assertGuest();

    $event = LoginEvent::query()->sole();

    expect($event->failure_reason)->toBe('google_identity_mismatch')
        ->and($event->successful)->toBeFalse()
        ->and((int) $event->user_id)->toBe((int) $user->getKey());
}

function identityMismatchAssertLogged(User $user): void
{
    Log::shouldHaveReceived('warning')
        ->once()
        ->with('auth.google_identity_mismatch', [
            'user_id' => $user->getKey(),
            'provider_id_hash' => hash('sha256', 'google-intruder-sub'),
            'email_hash' => hash('sha256', 'teacher@school.example'),
        ]);

    Log::swap(new LogManager(app()));
}

dataset('linked account states', [
    'a verified account' => [[]],
    'an unverified e-mail row that holds a google link' => [['email_verified_at' => null, 'registered_via' => 'email']],
]);

it('refuses a different google identity on the oauth callback without touching the account', function (array $state): void {
    $user = identityMismatchLinkedAccount($state);
    Log::spy();
    identityMismatchGoogleAnswers('google-intruder-sub', 'teacher@school.example');

    identityMismatchCallback($this)->assertRedirect('/uz/login');

    identityMismatchAssertFlashed();
    identityMismatchAssertUntouched($user);
    identityMismatchAssertLogged($user);
    identityMismatchAssertLoginPage($this);
})->with('linked account states');

it('answers one tap with a 403 the sign-in script follows and flashes the message for the login page', function (array $state): void {
    $user = identityMismatchLinkedAccount($state);
    Log::spy();
    identityMismatchGoogleAnswers('google-intruder-sub', 'teacher@school.example');

    $response = identityMismatchOneTap($this)
        ->assertForbidden()
        ->assertExactJson([
            'code' => 'google_identity_mismatch',
            'message' => IDENTITY_MISMATCH_LITERALS['uz'],
            'redirect' => '/uz/login',
        ]);

    identityMismatchAssertUntouched($user);
    identityMismatchAssertLogged($user);

    identityMismatchAssertFlashed();

    $page = identityMismatchAssertLoginPage($this);

    expect(identityMismatchRunOneTapScript((string) $page->getContent(), 403, $response->json()))->toBe('/uz/login');
})->with('linked account states');

it('refuses a different google identity when one tap registration completes', function (): void {
    config()->set('edugames.google.one_tap_registration', true);
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    $user = identityMismatchLinkedAccount();
    Log::spy();

    $this->withSession([
        'auth.one_tap_claim' => [
            'id' => str_repeat('c', 64),
            'expires_at' => now()->addMinutes(5)->timestamp,
            'profile' => [
                'sub' => 'google-intruder-sub',
                'email' => 'teacher@school.example',
                'email_verified' => true,
                'name' => 'Google Holder',
            ],
        ],
    ])->withCookie('locale', 'uz')
        ->post('/uz/register/google-one-tap', ['claim' => str_repeat('c', 64)])
        ->assertRedirect('/uz/login');

    identityMismatchAssertFlashed();
    identityMismatchAssertUntouched($user);
    identityMismatchAssertLogged($user);
    identityMismatchAssertLoginPage($this);
});

it('keeps signing the same google identity in', function (): void {
    $user = identityMismatchLinkedAccount(providerId: 'google-original-sub');
    identityMismatchGoogleAnswers('google-original-sub', 'teacher@school.example');

    identityMismatchCallback($this)->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($user->fresh());

    expect(SocialAccount::query()->count())->toBe(1);
});

it('still links google to an e-mail account that has no google link', function (array $otherLinks): void {
    $user = User::factory()->create([
        'email' => 'teacher@school.example',
        'registered_via' => 'email',
        'email_verified_at' => now()->subYear(),
    ]);

    foreach ($otherLinks as $provider) {
        SocialAccount::query()->create([
            'user_id' => $user->getKey(),
            'provider' => $provider,
            'provider_id' => $provider.'-subject',
            'email' => $user->email,
            'profile' => [],
        ]);
    }

    identityMismatchGoogleAnswers('google-first-sub', 'teacher@school.example');

    identityMismatchCallback($this)->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($user->fresh());

    expect(SocialAccount::query()->where('provider', 'google')->where('user_id', $user->getKey())->pluck('provider_id')->all())
        ->toBe(['google-first-sub']);
})->with([
    'no other link' => [[]],
    'a link from another provider' => [['telegram']],
]);

it('carries the refusal message and its support link in all five locales', function (): void {
    foreach (IDENTITY_MISMATCH_LITERALS as $locale => $literal) {
        expect(trans('auth.messages.google_identity_mismatch', [], $locale))->toBe($literal)
            ->and(trans('auth.messages.google_identity_mismatch_contact', [], $locale))->toBe(IDENTITY_MISMATCH_CONTACT_LITERALS[$locale])
            ->and($literal)->toContain(IDENTITY_MISMATCH_CONTACT_LITERALS[$locale]);
    }
});

it('signs in when a concurrent request linked the same google identity after the first lookup', function (): void {
    $user = User::factory()->create([
        'email' => 'teacher@school.example',
        'registered_via' => 'email',
        'email_verified_at' => now()->subYear(),
    ]);
    Log::spy();
    identityMismatchGoogleAnswers('google-first-sub', 'teacher@school.example');

    $linked = false;
    DB::listen(function (QueryExecuted $query) use (&$linked, $user): void {
        if ($linked || ! str_contains($query->sql, 'from "social_accounts" where "provider" = ? and "provider_id" = ?')) {
            return;
        }

        $linked = true;
        DB::table('social_accounts')->insert([
            'user_id' => $user->getKey(),
            'provider' => 'google',
            'provider_id' => 'google-first-sub',
            'email' => $user->email,
            'profile' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    identityMismatchCallback($this)->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($user->fresh());

    Log::shouldNotHaveReceived('warning', ['auth.google_identity_mismatch', Mockery::any()]);
    Log::swap(new LogManager(app()));

    expect($linked)->toBeTrue()
        ->and(SocialAccount::query()->where('user_id', $user->getKey())->pluck('provider_id')->all())->toBe(['google-first-sub'])
        ->and(LoginEvent::query()->where('successful', false)->count())->toBe(0);
});

it('lets google one tap prompt on a sign-in page that follows no refusal', function (): void {
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    $this->get('/uz/login')
        ->assertOk()
        ->assertSee('data-auto_prompt="true"', false)
        ->assertDontSee('data-auto_prompt="false"', false);
});

it('keeps a flashed error that follows no google refusal in the toast', function (): void {
    $page = $this->withSession([
        'error' => 'A different flashed error.',
        'error_action' => ['label' => 'flashed error', 'url' => '/uz/pricing'],
    ])->get('/uz/login')
        ->assertOk()
        ->assertSee(Js::from('A different flashed error.')->toHtml(), false)
        ->assertSee(Js::from(['label' => 'flashed error', 'url' => '/uz/pricing'])->toHtml(), false);

    expect(identityMismatchSignInState((string) $page->getContent()))->toBe(['alerts' => [], 'autofocus' => true]);
});

function identityMismatchAssertFlashed(): void
{
    expect(session('error'))->toBe(IDENTITY_MISMATCH_LITERALS['uz'])
        ->and(session('error_action'))->toBe([
            'label' => IDENTITY_MISMATCH_CONTACT_LITERALS['uz'],
            'url' => '/uz/contact',
        ])
        ->and(session('google_one_tap_paused'))->toBeTrue();
}

function identityMismatchAssertLoginPage(object $test): Illuminate\Testing\TestResponse
{
    $page = $test->get('/uz/login')
        ->assertOk()
        ->assertDontSee(Js::from(IDENTITY_MISMATCH_LITERALS['uz'])->toHtml(), false)
        ->assertSee('data-auto_prompt="false"', false)
        ->assertDontSee('data-auto_prompt="true"', false);

    expect(identityMismatchSignInState((string) $page->getContent()))->toBe([
        'alerts' => [[
            'role' => 'alert',
            'text' => IDENTITY_MISMATCH_LITERALS['uz'],
            'links' => [['href' => '/uz/contact', 'text' => IDENTITY_MISMATCH_CONTACT_LITERALS['uz']]],
        ]],
        'autofocus' => false,
    ]);

    $next = $test->get('/uz/login')
        ->assertOk()
        ->assertDontSee(Js::from(IDENTITY_MISMATCH_LITERALS['uz'])->toHtml(), false)
        ->assertSee('data-auto_prompt="true"', false);

    expect(identityMismatchSignInState((string) $next->getContent()))->toBe(['alerts' => [], 'autofocus' => true]);

    $test->assertGuest();
    $test->get('/uz/contact')->assertOk();

    return $page;
}

function identityMismatchSignInState(string $html): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);

    $alerts = [];

    foreach ($xpath->query('//form[@action="/uz/login"]/preceding::*[@data-google-identity-refusal]') as $alert) {
        $paragraph = $xpath->query('.//p', $alert)->item(0);
        $links = [];

        foreach ($xpath->query('.//a', $alert) as $link) {
            $links[] = ['href' => $link->getAttribute('href'), 'text' => $link->textContent];
        }

        $alerts[] = [
            'role' => $alert->getAttribute('role'),
            'text' => $paragraph?->textContent,
            'links' => $links,
        ];
    }

    return [
        'alerts' => $alerts,
        'autofocus' => $xpath->query('//input[@id="username"]')->item(0)->hasAttribute('autofocus'),
    ];
}

function identityMismatchRunOneTapScript(string $html, int $status, array $payload): ?string
{
    preg_match_all('/<script nonce="[^"]*">(.*?)<\/script>/s', $html, $matches);
    $script = collect($matches[1])->first(fn (string $body): bool => str_contains($body, 'handleGoogleOneTapCredential'));

    expect($script)->toBeString();

    $harness = <<<'JS'
const vm = require('node:vm');
let input = '';
process.stdin.on('data', (chunk) => { input += chunk; });
process.stdin.on('end', async () => {
    const { script, status, payload } = JSON.parse(input);
    let assigned = null;
    const window = { location: { assign: (url) => { assigned = url; } } };
    const document = { querySelector: () => ({ getAttribute: () => 'csrf-token' }) };
    const fetch = async () => ({ ok: status >= 200 && status < 300, status, json: async () => payload });
    vm.runInNewContext(script, { window, document, fetch, JSON });
    window.handleGoogleOneTapCredential({ credential: 'google-one-tap-id-token' });
    await new Promise((resolve) => setTimeout(resolve, 20));
    process.stdout.write(JSON.stringify({ assigned }));
});
JS;

    $process = new Process(['node', '-e', $harness]);
    $process->setInput(json_encode(['script' => $script, 'status' => $status, 'payload' => $payload], JSON_THROW_ON_ERROR));
    $process->mustRun();

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['assigned'];
}
