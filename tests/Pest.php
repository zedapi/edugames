<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

pest()->beforeEach(function (): void {
    config()->set('app.locale', 'uz');
    app()->setLocale('uz');
    Cache::store((string) config('cache.limiter', config('cache.default', 'array')))->flush();
})->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function fixAdminPanelSignInCode(string $code = '246810'): string
{
    \Filament\Facades\Filament::getPanel(config('admin.panel.id'))
        ->getMultiFactorAuthenticationProviders()['email_code']
        ->generateCodesUsing(fn (): string => $code);

    return $code;
}

/**
 * Act as a user whose session also carries a fresh proof of identity, which the
 * `auth.recent` middleware requires for takeover-sensitive actions.
 */
function actingAsRecently(object $test, \App\Models\User $user): object
{
    return $test->actingAs($user)->withSession([
        \App\Support\RecentAuthentication::SESSION_KEY => now()->timestamp,
    ]);
}

/**
 * The session an administrator holds while inside another account.
 *
 * @return array<string, int|string|null>
 */
function impersonationSession(\App\Models\User $administrator, \App\Models\User $target, array $overrides = []): array
{
    config()->set('admin.impersonation.administrator_actor_id', 9_999_999);

    if (! $administrator->isSuperAdmin()) {
        test()->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $administrator->assignRole(config('admin.roles.superadmin'));
    }

    return array_merge([
        'admin.impersonator_id' => $administrator->getKey(),
        'admin.impersonator_name' => $administrator->name,
        'admin.impersonation_target_id' => $target->getKey(),
        'admin.impersonation_started_at' => now()->timestamp,
        'admin.impersonation_epoch' => hash_hmac(
            'sha256',
            $administrator->getAuthPassword().'|'.$administrator->getRememberToken(),
            (string) config('app.key'),
        ),
    ], $overrides);
}

function fakeAnalyticsRedis(): object
{
    $redis = new class
    {
        /** @var list<array<int, mixed>> */
        public array $writes = [];

        public int $failures = 0;

        /** @var array<int, mixed> */
        public array $replies = [];

        public function plays(): int
        {
            return count(array_filter($this->writes, fn (array $write): bool => $write[0] === 'hIncrBy' && str_starts_with((string) $write[1], 'analytics:daily-game:')));
        }

        public function events(string $event): int
        {
            return count(array_filter($this->writes, fn (array $write): bool => $write[0] === 'hIncrBy' && str_starts_with((string) $write[1], 'analytics:user-activity:') && str_contains((string) $write[2], '|'.$event.'|')));
        }
    };

    Redis::shouldReceive('pipeline')->andReturnUsing(function (Closure $commands) use ($redis): array {
        if ($redis->failures > 0) {
            $redis->failures--;

            throw new RedisException('LOADING Redis is loading the dataset in memory');
        }

        $commands(new class($redis)
        {
            public function __construct(private readonly object $redis) {}

            /**
             * @param  array<int, mixed>  $arguments
             */
            public function __call(string $method, array $arguments): static
            {
                $this->redis->writes[] = [$method, ...$arguments];

                return $this;
            }
        });

        return $redis->replies;
    });
    Redis::getFacadeRoot()->shouldIgnoreMissing();

    return $redis;
}

function keepBrowserSession(object $test, ?string $sessionId = null): object
{
    return $test->withCredentials()->withCookie(
        (string) config('session.cookie'),
        $sessionId ?? \Illuminate\Support\Str::random(40),
    );
}

/**
 * The two generating routes answer 202 and the material arrives at the status endpoint once
 * the job has paid for it. Takes the accepted response, returns the completed attempt.
 */
function completedAttempt(
    \App\Models\User $user,
    \Illuminate\Testing\TestResponse $accepted,
): \Illuminate\Testing\TestResponse {
    $accepted->assertStatus(202);

    return test()->actingAs($user)->getJson((string) $accepted->json('poll_url'));
}

function trustedBrowserContextHeaders(array $overrides = []): array
{
    return array_merge([
        'User-Agent' => 'Pest Test Browser',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/profile',
        'Sec-Fetch-Site' => 'same-origin',
    ], $overrides);
}

function trustedBrowserApiHeaders(array $overrides = []): array
{
    return array_merge(trustedBrowserContextHeaders(), [
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
    ], $overrides);
}

function trustedBrowserUploadHeaders(array $overrides = []): array
{
    return trustedBrowserApiHeaders(array_merge([
        'Content-Type' => 'multipart/form-data; boundary=----PestBoundary',
    ], $overrides));
}

function browserApiHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/profile',
    ];
}

/**
 * The archive rows a consent act seals itself against. Publishing runs before any account reaches
 * the form (G-27), so a test that takes consent holds the rows production holds by then; a test
 * proving the refusal leaves the document out.
 *
 * @param  array<int, string>|null  $documents  null publishes every configured document
 */
function publishLegalArchive(?array $documents = null): void
{
    $renderer = app(\App\Services\Legal\LegalDocumentRenderer::class);

    foreach (\App\Support\LegalDocuments::versions() as $document => $version) {
        if ($documents !== null && ! in_array($document, $documents, true)) {
            continue;
        }

        $content = $renderer->renderAllLocales($document);

        \App\Models\LegalDocumentVersion::query()->updateOrCreate(
            ['document' => $document, 'version' => $version],
            [
                'effective_at' => \Illuminate\Support\Carbon::parse($version),
                'published_at' => \Illuminate\Support\Carbon::parse($version),
                'material_change' => false,
                'requires_reacceptance' => false,
                'change_summary' => null,
                'content' => $content,
                'content_hash' => $renderer->hash($content),
            ],
        );
    }
}

/**
 * The three local rails as every real database holds them. Availability fails closed — an
 * absent `payment_providers` row is not an activation — so a test that expects to reach a
 * local checkout has to hold the row production has held for years.
 *
 * @param  array<int, string>  $codes
 */
function activeLocalPaymentProviders(array $codes = ['paynet', 'click', 'click_card']): void
{
    $names = ['paynet' => 'Paynet', 'click' => 'Click', 'click_card' => 'Click Card'];

    // The row is only half the gate: `CheckoutService::hasProviderConfig()` reads credentials
    // that live in .env, so on a checkout without one every rail these rows open still refuses.
    // Only an empty key is filled, so a case that pins its own value, or blanks one to prove a
    // refusal, keeps it.
    $credentials = [
        'paynet' => [
            'edugames.payments.paynet.service_id' => 'test-paynet-service',
            'edugames.payments.paynet.merchant_code' => 'test-paynet-merchant',
            'edugames.payments.paynet.basic_auth_username' => 'test-paynet-user',
            'edugames.payments.paynet.basic_auth_password' => 'test-paynet-pass',
        ],
        'click' => [
            'edugames.payments.click.service_id' => 'test-click-service',
            'edugames.payments.click.merchant_id' => 'test-click-merchant',
            'edugames.payments.click.secret_key' => 'test-click-secret',
        ],
        'click_card' => [
            'edugames.payments.click.service_id' => 'test-click-service',
            'edugames.payments.click.merchant_id' => 'test-click-merchant',
            'edugames.payments.click.secret_key' => 'test-click-secret',
            'edugames.payments.click.merchant_user_id' => 'test-click-merchant-user',
        ],
    ];

    foreach ($codes as $code) {
        foreach ($credentials[$code] ?? [] as $key => $value) {
            if (trim((string) config($key)) === '') {
                config()->set($key, $value);
            }
        }

        PaymentProvider::query()->updateOrCreate(
            ['code' => $code],
            ['name' => $names[$code] ?? $code, 'is_active' => true],
        );
    }
}

function idempotencyBoundIntent(string $providerCode, array $binding, string $publicId, string $planCode = 'premium'): array
{
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'webhook_'.Str::lower(Str::random(8)),
    ]);
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => $providerCode,
        'name' => strtoupper($providerCode),
        'is_active' => true,
    ]);

    $intent = PaymentIntent::query()->create([
        'public_id' => $publicId,
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [
            'merchant_reference' => $publicId,
            'provider_binding' => $binding,
            'amount_after_minor' => (int) $plan->price_minor,
            'amount_before_minor' => (int) $plan->price_minor,
            'discount_amount_minor' => 0,
        ],
        'expires_at' => now()->addHour(),
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    return [$user, $plan, $provider, $intent->fresh(['payment', 'provider']), $payment];
}

function signClickWebhook(array $payload, string $secret, bool $complete = false): string
{
    $base = (string) $payload['click_trans_id']
        .(string) $payload['service_id']
        .$secret
        .(string) $payload['merchant_trans_id'];

    if ($complete) {
        $base .= (string) $payload['merchant_prepare_id'];
    }

    $base .= (string) $payload['amount']
        .(string) $payload['action']
        .(string) $payload['sign_time'];

    return md5($base);
}

function clickAnswer(int|string|null $paymentId = null, ?int $paymentStatus = null, int $errorCode = 0, string $errorNote = 'Success'): Closure
{
    return function (Illuminate\Http\Client\Request $request) use ($paymentId, $paymentStatus, $errorCode, $errorNote) {
        $answer = ['error_code' => $errorCode, 'error_note' => $errorNote];

        if ($paymentId === null) {
            return Illuminate\Support\Facades\Http::response($answer);
        }

        if (preg_match('#/payment/status_by_mti/[^/]+/([^/]+)/#', $request->url(), $match) === 1) {
            return Illuminate\Support\Facades\Http::response($answer + ['payment_id' => $paymentId, 'merchant_trans_id' => rawurldecode($match[1])]);
        }

        return Illuminate\Support\Facades\Http::response($answer + ['payment_id' => $paymentId, 'payment_status' => $paymentStatus]);
    };
}

/*
|--------------------------------------------------------------------------
| Guest round quota
|--------------------------------------------------------------------------
|
| Shared by the quota, the return path and the gate page suites: Pest loads every
| test file into one process, but a helper declared in one file does not exist when
| another file runs alone.
|
*/

function guestQuotaConfig(array $overrides = []): void
{
    config(array_merge([
        // Production carries the durable binding on every HTML page view, and the quota
        // reads that identity rather than minting one of its own.
        'edugames.analytics.visitor_cookie_enabled' => true,
        'edugames.guest_round_quota.counting_enabled' => true,
        'edugames.guest_round_quota.gate_enabled' => true,
        'edugames.guest_round_quota.limit' => 3,
        'edugames.guest_round_quota.unbound_behaviour' => 'allow',
        'edugames.guest_round_quota.soft_reshow_every' => 6,
        'edugames.guest_round_quota.soft_max_shows_per_day' => 3,
        'edugames.guest_round_quota.experiment.id' => 'test-exp',
        'edugames.guest_round_quota.experiment.salt' => 'test-salt',
        'edugames.guest_round_quota.experiment.shares' => ['soft' => 0, 'hard' => 10000],
    ], $overrides));
}

function guestQuotaHeaders(string $csrf): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'X-Requested-With' => 'XMLHttpRequest',
        'X-CSRF-TOKEN' => $csrf,
    ];
}

/**
 * One arcade round start. The page load mints the durable binding on this rail, so the
 * quota reads the same identity a real browser would carry.
 */
function guestQuotaStartArcadeRound(Tests\TestCase $t, string $game = 'flags'): Illuminate\Testing\TestResponse
{
    $page = $t->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/'.$game)->assertOk();
    $playToken = (string) $page->viewData('playToken');

    return $t->withHeaders(guestQuotaHeaders((string) session()->token()))
        ->postJson('/uz/api/free-games/'.$game.'/rounds', [
            'username' => 'Quota Player',
            'level' => 20,
            'play_token' => $playToken,
        ]);
}

function guestQuotaTrustedHeaders(): array
{
    return [
        'X-Requested-With' => 'XMLHttpRequest',
        'User-Agent' => 'Mozilla/5.0 Quota Test',
        'Origin' => 'http://localhost',
        'Sec-Fetch-Site' => 'same-origin',
    ];
}

/**
 * @return array<string, mixed>
 */
function guestQuotaPlayBoot(Tests\TestCase $t, string $uuid, string $path): array
{
    $response = $t->withHeader('User-Agent', 'Mozilla/5.0 Quota Test')->get('/uz/games/'.$path.'/'.$uuid)->assertOk();

    preg_match('/<script type="application\\/json" data-game-play-record>(.*?)<\\/script>/s', (string) $response->getContent(), $matches);

    return (array) json_decode((string) ($matches[1] ?? '[]'), true);
}

/**
 * One isolated browser: its own session store carrying its own durable binding, on a
 * caller-chosen address. The HTTP test client keeps one session store for the whole
 * test, so a second browser can only be modelled here.
 */
function guestQuotaBrowser(string $binding, string $ip = '213.230.86.32'): Illuminate\Http\Request
{
    $store = new Illuminate\Session\Store(
        'guest-quota-test',
        new Illuminate\Session\ArraySessionHandler(120),
        Illuminate\Support\Str::random(40),
    );

    $store->put('free_games.session_binding', $binding);

    $request = Illuminate\Http\Request::create(
        '/uz/api/free-games/flags/rounds',
        'POST',
        server: ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'Mozilla/5.0 Quota Test'],
    );

    $request->setLaravelSession($store);

    return $request;
}

function guestQuotaBindingHash(): string
{
    return (string) \App\Support\GuestBinding::existingHash(session()->driver());
}

function guestQuotaCounterFor(string $hash): int
{
    return (int) \Illuminate\Support\Facades\RateLimiter::attempts(
        'guest-round-quota:'.config('edugames.guest_round_quota.experiment.id').':'.now()->format('Ymd').':'.$hash
    );
}
