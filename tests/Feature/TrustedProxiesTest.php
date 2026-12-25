<?php

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

function invokeProductionSecurityGuard(array $overrides = [], string $environment = 'production'): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config()->set(array_merge([
        'app.debug' => false,
        'app.url' => 'https://edugames.example.test',
        'app.public_url' => null,
        'app.trusted_proxies' => '127.0.0.1',
        'edugames.payments.allow_fake_seeding' => false,
        'session.encrypt' => true,
        'session.secure' => true,
        'session.driver' => 'database',
        'session.connection' => null,
        'edugames.mail.http_verify' => true,
        'mail.default' => 'smtp',
        'edugames.openai.http_verify' => true,
        'edugames.media.cdn.enabled' => false,
        'reverb.apps.apps.0.allowed_origins' => ['https://edugames.example.test'],
        'edugames.game_online.token_secret' => str_repeat('a', 64),
        'edugames.game_online.internal_secret' => str_repeat('b', 64),
        'edugames.online_quiz.token_secret' => str_repeat('c', 64),
        // Off by default: the guard asserts a channel's credentials only when that
        // channel is enabled, and each case here must fail for its own reason
        // rather than for whatever the developer's .env happens to hold.
        'edugames.notifications.browser_push.enabled' => false,
        'edugames.notifications.browser_push.vapid.subject' => null,
        'edugames.notifications.browser_push.vapid.public_key' => null,
        'edugames.notifications.browser_push.vapid.private_key' => null,
        'edugames.notifications.telegram.enabled' => false,
        'edugames.notifications.telegram.bot_token' => null,
        'edugames.notifications.telegram.bot_username' => null,
        'edugames.notifications.telegram.webhook_secret' => null,
        'logging.default' => 'stack',
        'logging.channels.stack.channels' => ['daily'],
        'logging.channels.daily.level' => 'warning',
    ], $overrides));

    $method = new ReflectionMethod(AppServiceProvider::class, 'enforceProductionSecurityConfig');
    $method->invoke(new AppServiceProvider(app()));
}

afterEach(function (): void {
    TrustProxies::flushState();
    DB::prohibitDestructiveCommands(false);
    app()->detectEnvironment(fn (): string => 'testing');
});

/**
 * Regression: the proxy list used to be resolved with env() inside bootstrap/app.php,
 * which runs before LoadEnvironmentVariables. TRUSTED_PROXIES was therefore always
 * ignored and the app silently fell back to 127.0.0.1,::1 — breaking client IP
 * resolution (rate limits, webhook IP allowlists, login events) behind a real proxy.
 */
it('trusts the proxies configured in config and resolves the forwarded client ip', function (): void {
    config()->set('app.trusted_proxies', '10.10.0.5, 10.10.0.6');

    (new AppServiceProvider(app()))->configureTrustedProxies();

    $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => '10.10.0.5']);
    $request->headers->set('X-Forwarded-For', '203.0.113.7');

    $resolved = null;

    (new TrustProxies)->handle($request, function (Request $request) use (&$resolved) {
        $resolved = $request->ip();

        return response('');
    });

    expect($resolved)->toBe('203.0.113.7');
});

it('ignores forwarded headers from an untrusted proxy', function (): void {
    config()->set('app.trusted_proxies', '10.10.0.5');

    (new AppServiceProvider(app()))->configureTrustedProxies();

    $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => '198.51.100.9']);
    $request->headers->set('X-Forwarded-For', '203.0.113.7');

    $resolved = null;

    (new TrustProxies)->handle($request, function (Request $request) use (&$resolved) {
        $resolved = $request->ip();

        return response('');
    });

    expect($resolved)->toBe('198.51.100.9');
});

it('rejects a trusted proxy wildcard in production', function (): void {
    expect(fn () => invokeProductionSecurityGuard(['app.trusted_proxies' => '*']))
        ->toThrow(RuntimeException::class, 'TRUSTED_PROXIES wildcard is not allowed in production.');
});

it('rejects debug mode and non-https application urls in production', function (): void {
    expect(fn () => invokeProductionSecurityGuard(['app.debug' => true]))
        ->toThrow(RuntimeException::class, 'APP_DEBUG must be disabled in production.');

    expect(fn () => invokeProductionSecurityGuard(['app.url' => 'http://edugames.example.test']))
        ->toThrow(RuntimeException::class, 'APP_URL must be an absolute HTTPS URL in production.');

    expect(fn () => invokeProductionSecurityGuard(['app.public_url' => 'http://public.example.test']))
        ->toThrow(RuntimeException::class, 'PUBLIC_APP_URL must be an absolute HTTPS URL in production.');
});

it('rejects documented realtime placeholder secrets in production', function (): void {
    expect(fn () => invokeProductionSecurityGuard([
        'edugames.game_online.token_secret' => 'change-this-to-a-long-random-secret',
    ]))->toThrow(RuntimeException::class, 'GAME_ONLINE_TOKEN_SECRET must be configured');

    expect(fn () => invokeProductionSecurityGuard([
        'edugames.game_online.internal_secret' => '<generate-a-different-64-character-random-secret>',
    ]))->toThrow(RuntimeException::class, 'GAME_ONLINE_INTERNAL_SECRET must be configured');
});

it('requires database sessions in production for realtime revocation', function (): void {
    expect(fn () => invokeProductionSecurityGuard(['session.driver' => 'redis']))
        ->toThrow(RuntimeException::class, 'SESSION_DRIVER must be database in production');
});

it('refuses debug mode and weak session settings in every environment a visitor can reach', function (string $environment, array $overrides, string $message): void {
    expect(fn () => invokeProductionSecurityGuard($overrides, $environment))
        ->toThrow(RuntimeException::class, $message);
})->with(['production', 'staging'])->with([
    'debug mode' => [['app.debug' => true], 'APP_DEBUG must be disabled'],
    'readable sessions' => [['session.encrypt' => false], 'SESSION_ENCRYPT must be enabled'],
    'session cookie over http' => [['session.secure' => false], 'SESSION_SECURE_COOKIE must be enabled'],
    'sessions outside the database' => [['session.driver' => 'redis'], 'SESSION_DRIVER must be database'],
    'sessions on another connection' => [['session.connection' => 'elsewhere'], 'SESSION_CONNECTION must use the default'],
]);

it('boots a local or testing environment with debug mode and plain sessions', function (string $environment): void {
    invokeProductionSecurityGuard([
        'app.debug' => true,
        'session.encrypt' => false,
        'session.secure' => false,
        'session.driver' => 'array',
    ], $environment);
})->with(['local', 'testing'])->throwsNoExceptions();

it('requires certificate checks for browser push delivery once the channel is on', function (): void {
    $push = [
        'edugames.notifications.browser_push.vapid.subject' => 'mailto:push@edugames.example.test',
        'edugames.notifications.browser_push.vapid.public_key' => 'public',
        'edugames.notifications.browser_push.vapid.private_key' => 'private',
    ];

    expect(fn () => invokeProductionSecurityGuard([
        ...$push,
        'edugames.notifications.browser_push.enabled' => true,
        'edugames.notifications.browser_push.http_verify' => false,
    ]))->toThrow(RuntimeException::class, 'BROWSER_PUSH_HTTP_VERIFY must be enabled in production.');

    invokeProductionSecurityGuard([
        ...$push,
        'edugames.notifications.browser_push.enabled' => true,
        'edugames.notifications.browser_push.http_verify' => true,
    ]);
    invokeProductionSecurityGuard([
        ...$push,
        'edugames.notifications.browser_push.enabled' => false,
        'edugames.notifications.browser_push.http_verify' => false,
    ]);
});

it('asks for production-only settings in production alone', function (): void {
    expect(fn () => invokeProductionSecurityGuard(['app.url' => 'http://edugames.example.test']))
        ->toThrow(RuntimeException::class, 'APP_URL must be an absolute HTTPS URL');

    invokeProductionSecurityGuard(['app.url' => 'http://edugames.example.test'], 'staging');
});

/**
 * Regression: Telegram is toggled from Admin -> Settings, so an incomplete
 * configuration must disable the channel rather than throw out of boot(). A throw
 * here 500s every request and every artisan command, including the admin panel
 * needed to undo the toggle, leaving direct DB access as the only recovery.
 */
it('disables Telegram instead of aborting boot when its credentials are incomplete', function (): void {
    invokeProductionSecurityGuard([
        'edugames.notifications.telegram.enabled' => true,
    ]);

    expect(config('edugames.notifications.telegram.enabled'))->toBeFalse();

    invokeProductionSecurityGuard([
        'edugames.notifications.telegram.enabled' => true,
        'edugames.notifications.telegram.bot_token' => '123456:token',
        'edugames.notifications.telegram.bot_username' => '@EduGamesBot',
        'edugames.notifications.telegram.webhook_secret' => 'too-short',
    ]);

    expect(config('edugames.notifications.telegram.enabled'))->toBeFalse();

    // Fully configured: the channel stays on.
    invokeProductionSecurityGuard([
        'edugames.notifications.telegram.enabled' => true,
        'edugames.notifications.telegram.bot_token' => '123456:token',
        'edugames.notifications.telegram.bot_username' => '@EduGamesBot',
        'edugames.notifications.telegram.webhook_secret' => str_repeat('s', 32),
    ]);

    expect(config('edugames.notifications.telegram.enabled'))->toBeTrue();
});

it('warns about an incomplete Telegram configuration once per hour, not on every boot', function (): void {
    Log::spy();

    foreach (range(1, 5) as $boot) {
        invokeProductionSecurityGuard(['edugames.notifications.telegram.enabled' => true]);
    }

    expect(config('edugames.notifications.telegram.enabled'))->toBeFalse();
    Log::shouldHaveReceived('warning')->with('telegram.disabled_incomplete_configuration', Mockery::any())->once();

    $this->travel(61)->minutes();
    invokeProductionSecurityGuard(['edugames.notifications.telegram.enabled' => true]);

    Log::shouldHaveReceived('warning')->with('telegram.disabled_incomplete_configuration', Mockery::any())->twice();
});

it('refuses a short production internal-health token and accepts empty or 32+ character ones', function (): void {
    expect(fn () => invokeProductionSecurityGuard(['edugames.internal_health.token' => 'short-token']))
        ->toThrow(RuntimeException::class, 'INTERNAL_HEALTH_TOKEN');

    invokeProductionSecurityGuard(['edugames.internal_health.token' => '']);
    invokeProductionSecurityGuard(['edugames.internal_health.token' => str_repeat('d', 32)]);

    expect(true)->toBeTrue();
});

/**
 * `2026-09-25-audit.md` ARCH-01: the money paths log their partial refunds, unordered provider
 * states and rejected webhooks at `warning`; a production log level above it drops them without
 * a trace, so boot refuses it the way it refuses debug mode.
 */
it('rejects a production log level that would drop warnings', function (): void {
    expect(fn () => invokeProductionSecurityGuard(['logging.channels.daily.level' => 'error']))
        ->toThrow(RuntimeException::class, 'LOG_LEVEL must not be stricter than warning in production.');

    expect(fn () => invokeProductionSecurityGuard(['logging.default' => 'daily', 'logging.channels.daily.level' => 'critical']))
        ->toThrow(RuntimeException::class, 'LOG_LEVEL must not be stricter than warning in production.');

    invokeProductionSecurityGuard(['logging.channels.daily.level' => 'warning']);
    invokeProductionSecurityGuard(['logging.channels.daily.level' => 'info']);
    invokeProductionSecurityGuard(['logging.channels.stack.channels' => ['daily', 'slack'], 'logging.channels.slack.level' => 'critical']);

    expect(true)->toBeTrue();
});
