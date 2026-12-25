<?php

use App\Http\Middleware\SetSecurityHeaders;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

it('serves the current runtime script policy required by the frontend shell', function () {
    $response = $this->get('/uz/login');

    $response->assertOk();

    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain("script-src 'self' 'nonce-")
        ->toContain("'unsafe-eval'")
        ->toContain('https://www.google.com/recaptcha/');
});

it('allows the click card widget script the checkout loads', function () {
    $csp = (string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy');

    $scriptSrc = collect(explode('; ', $csp))->first(fn (string $part): bool => str_starts_with($part, 'script-src '));

    expect($scriptSrc)->toContain(parse_url((string) config('edugames.payments.click.card_widget_script_url'), PHP_URL_SCHEME).'://'.parse_url((string) config('edugames.payments.click.card_widget_script_url'), PHP_URL_HOST));
});

/**
 * Regression: script-src alone only loads checkout.js. The script then mounts the card form
 * as an iframe on the widget origin, so a frame-src without it leaves the payer on a blank
 * modal and a pending intent.
 */
it('allows the click card widget iframe the checkout script mounts', function () {
    $directives = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['frame-src'])
        ->toContain(parse_url((string) config('edugames.payments.click.card_widget_url'), PHP_URL_SCHEME).'://'.parse_url((string) config('edugames.payments.click.card_widget_url'), PHP_URL_HOST));
});

/**
 * Regression: the Metrika counter frames its own origin for cookie sync and Webvisor. With the
 * origin in script-src and connect-src but not frame-src, the counter loads, the frame is
 * refused, and every page logs a CSP violation the operator cannot act on.
 */
it('allows the metrika iframe wherever the counter script is allowed to run', function () {
    $directives = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));
    $sources = fn (string $name): array => explode(' ', $directives[$name]);

    // Whole sources, not substrings: `https://mc.yandex.ru.evil.test` must not satisfy this.
    $framed = collect(['https://mc.yandex.ru', 'https://mc.yandex.com', 'https://mc.yandex.md'])
        ->reject(fn (string $origin): bool => in_array($origin, $sources('frame-src'), true))
        ->values()
        ->all();

    expect($sources('script-src'))->toContain('https://mc.yandex.ru')
        ->and($framed)->toBe([]);
});

it('allows the google one tap stylesheet the sign-in page loads', function () {
    $csp = (string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy');

    expect($csp)->toContain("style-src 'self' 'unsafe-inline' https://accounts.google.com");
});

it('allows every hosted payment origin the checkout can hand the buyer to', function () {
    $directives = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['form-action'])
        ->toContain("'self'")
        ->toContain('https://my.click.uz')
        ->toContain('https://app.paynet.uz')
        // The store's own checkout origin only: the vendor wildcard is every other
        // merchant's store, and its accepted-until-activation term expires at the flip.
        ->toContain('https://pay.edugames.uz')
        ->not->toContain('*.lemonsqueezy.com');
});

it('lets the impersonation banner post redirect to a panel on its own hostname', function () {
    config([
        'admin.panel.domain' => 'admin.edugames.test',
        'app.url' => 'https://edugames.test',
        'app.public_url' => 'https://edugames.test',
    ]);

    $directives = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['form-action'])->toContain('https://admin.edugames.test');
});

it('adds no panel origin to form-action on a single-host layout', function () {
    config(['admin.panel.domain' => null, 'admin.panel.path' => 'admin']);

    $directives = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['form-action'])->not->toContain('admin.');
});

it('allows local vite dev assets and hot reload connections', function () {
    $csp = (string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy');

    $scriptSrc = collect(explode('; ', $csp))->first(fn (string $part): bool => str_starts_with($part, 'script-src '));
    $styleSrc = collect(explode('; ', $csp))->first(fn (string $part): bool => str_starts_with($part, 'style-src '));
    $imgSrc = collect(explode('; ', $csp))->first(fn (string $part): bool => str_starts_with($part, 'img-src '));
    $fontSrc = collect(explode('; ', $csp))->first(fn (string $part): bool => str_starts_with($part, 'font-src '));
    $connectSrc = collect(explode('; ', $csp))->first(fn (string $part): bool => str_starts_with($part, 'connect-src '));

    expect($scriptSrc)
        ->toContain('http://127.0.0.1:5173')
        ->toContain('http://localhost:5173');

    expect($styleSrc)
        ->toContain('http://127.0.0.1:5173')
        ->toContain('http://localhost:5173');

    expect($imgSrc)
        ->toContain('http://127.0.0.1:5173')
        ->toContain('http://localhost:5173');

    expect($fontSrc)
        ->toContain('http://127.0.0.1:5173')
        ->toContain('http://localhost:5173');

    expect($connectSrc)
        ->toContain('http://127.0.0.1:5173')
        ->toContain('ws://127.0.0.1:5173')
        ->toContain('http://localhost:5173')
        ->toContain('ws://localhost:5173');
});

it('allows local websocket connections when reverb is configured for a local host', function () {
    config()->set('broadcasting.connections.reverb.client.host', '127.0.0.1');
    config()->set('broadcasting.connections.reverb.client.port', 8080);

    $response = $this->get('/uz/login');

    $response->assertOk();

    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain('ws://127.0.0.1:8080')
        ->toContain('wss://127.0.0.1:8080')
        ->toContain('ws://localhost:8080')
        ->toContain('wss://localhost:8080');
});

it('allows local realtime http and websocket connections for game and quiz servers', function () {
    config()->set('edugames.game_online.host', '127.0.0.1');
    config()->set('edugames.game_online.port', 3100);
    config()->set('edugames.online_quiz.host', '127.0.0.1');
    config()->set('edugames.online_quiz.port', 3200);

    $response = $this->get('/uz/login');

    $response->assertOk();

    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain('http://127.0.0.1:3100')
        ->toContain('ws://127.0.0.1:3100')
        ->toContain('http://localhost:3100')
        ->toContain('ws://localhost:3100')
        ->toContain('http://127.0.0.1:3200')
        ->toContain('ws://127.0.0.1:3200')
        ->toContain('http://localhost:3200')
        ->toContain('ws://localhost:3200');
});

it('does not allow local websocket connections for non-local reverb hosts', function () {
    config()->set('broadcasting.connections.reverb.client.host', 'realtime.edugames.uz');
    config()->set('broadcasting.connections.reverb.client.port', 443);
    config()->set('edugames.game_online.host', 'realtime.edugames.uz');
    config()->set('edugames.game_online.port', 443);
    config()->set('edugames.online_quiz.host', 'realtime.edugames.uz');
    config()->set('edugames.online_quiz.port', 443);

    $response = $this->get('/uz/login');

    $response->assertOk();

    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)
        ->not->toContain('ws://127.0.0.1:443')
        ->not->toContain('wss://127.0.0.1:443')
        ->not->toContain('ws://localhost:443')
        ->not->toContain('wss://localhost:443');
});

it('keeps every local development origin out of a production policy', function () {
    // Local hosts are configured on purpose: the environment gate is the only thing
    // that may keep them out, and the suite otherwise always runs with them allowed.
    config()->set('broadcasting.connections.reverb.client.host', '127.0.0.1');
    config()->set('broadcasting.connections.reverb.client.port', 8080);
    config()->set('edugames.game_online.host', 'localhost');
    config()->set('edugames.game_online.port', 3100);
    config()->set('edugames.online_quiz.host', '127.0.0.1');
    config()->set('edugames.online_quiz.port', 3200);

    app()->detectEnvironment(fn (): string => 'production');

    $response = app(\App\Http\Middleware\SetSecurityHeaders::class)->handle(
        \Illuminate\Http\Request::create('/uz/login'),
        fn (): \Illuminate\Http\Response => new \Illuminate\Http\Response,
    );

    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)
        ->not->toContain('127.0.0.1')
        ->not->toContain('localhost')
        ->and($csp)->toContain("default-src 'self'");
});

/**
 * Regression: connect-src used to name a fixed `realtime.edugames.uz`, a host that does not
 * exist, while `localRealtimeConnectSources()` covers local environments only. A production
 * policy therefore allowed an origin nobody uses and blocked whatever was configured — and a
 * CSP-blocked websocket looks exactly like a dead Node process.
 */
it('derives the production realtime origins from config', function () {
    config()->set('broadcasting.connections.reverb.client.host', 'rt.edugames.test');
    config()->set('broadcasting.connections.reverb.client.port', 443);
    config()->set('broadcasting.connections.reverb.client.scheme', 'https');
    config()->set('edugames.game_online.socket_url', 'https://rt.edugames.test:3100');
    config()->set('edugames.online_quiz.socket_url', '');
    config()->set('edugames.online_quiz.host', 'quiz.edugames.test');
    config()->set('edugames.online_quiz.port', 3200);
    config()->set('edugames.online_quiz.socket_scheme', 'https');

    app()->detectEnvironment(fn (): string => 'production');

    $response = app(\App\Http\Middleware\SetSecurityHeaders::class)->handle(
        \Illuminate\Http\Request::create('/uz/login'),
        fn (): \Illuminate\Http\Response => new \Illuminate\Http\Response,
    );

    $connectSrc = cspDirectives((string) $response->headers->get('Content-Security-Policy'))['connect-src'];
    $sources = explode(' ', $connectSrc);

    expect($sources)
        ->toContain('https://rt.edugames.test')
        ->toContain('wss://rt.edugames.test')
        ->toContain('https://rt.edugames.test:3100')
        ->toContain('wss://rt.edugames.test:3100')
        ->toContain('https://quiz.edugames.test:3200')
        ->toContain('wss://quiz.edugames.test:3200');
});

it('allows the client reverb origin, not the loopback publish target', function () {
    config()->set('broadcasting.connections.reverb.options.host', '127.0.0.1');
    config()->set('broadcasting.connections.reverb.options.port', 8080);
    config()->set('broadcasting.connections.reverb.options.scheme', 'http');
    config()->set('broadcasting.connections.reverb.client.host', 'rt.edugames.test');
    config()->set('broadcasting.connections.reverb.client.port', 443);
    config()->set('broadcasting.connections.reverb.client.scheme', 'https');

    app()->detectEnvironment(fn (): string => 'production');

    $response = app(\App\Http\Middleware\SetSecurityHeaders::class)->handle(
        \Illuminate\Http\Request::create('/uz/login'),
        fn (): \Illuminate\Http\Response => new \Illuminate\Http\Response,
    );

    $sources = explode(' ', cspDirectives((string) $response->headers->get('Content-Security-Policy'))['connect-src']);

    expect($sources)
        ->toContain('wss://rt.edugames.test')
        ->not->toContain('http://127.0.0.1:8080')
        ->not->toContain('ws://127.0.0.1:8080');
});

it('hands the browser the client reverb endpoint', function () {
    config()->set('broadcasting.connections.reverb.key', 'test-key');
    config()->set('broadcasting.connections.reverb.options.host', '127.0.0.1');
    config()->set('broadcasting.connections.reverb.options.port', 8080);
    config()->set('broadcasting.connections.reverb.client.host', 'rt.edugames.test');
    config()->set('broadcasting.connections.reverb.client.port', 443);
    config()->set('broadcasting.connections.reverb.client.scheme', 'https');

    $html = view('partials.reverb-meta')->render();

    expect($html)
        ->toContain('<meta name="reverb-host" content="rt.edugames.test">')
        ->toContain('<meta name="reverb-port" content="443">')
        ->toContain('<meta name="reverb-scheme" content="https">')
        ->not->toContain('127.0.0.1');
});

it('names no hardcoded realtime hostname', function () {
    $csp = (string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy');

    expect($csp)->not->toContain('realtime.edugames.uz');
});

it('normalizes ipv6 loopback reverb hosts to valid local websocket CSP sources', function () {
    config()->set('broadcasting.connections.reverb.client.host', '::1');
    config()->set('broadcasting.connections.reverb.client.port', 8080);

    $response = $this->get('/uz/login');

    $response->assertOk();

    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain('ws://127.0.0.1:8080')
        ->toContain('wss://127.0.0.1:8080')
        ->toContain('ws://localhost:8080')
        ->toContain('wss://localhost:8080')
        ->not->toContain('[::1]');
});

it('covers the filament admin panel with the centralized security headers', function () {
    $response = $this->get('/admin/login');

    $response->assertOk();

    expect((string) $response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect((string) $response->headers->get('X-Frame-Options'))->toBe('SAMEORIGIN');
    expect((string) $response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin');
    expect((string) $response->headers->get('X-Permitted-Cross-Domain-Policies'))->toBe('none');
    expect((string) $response->headers->get('Permissions-Policy'))->toContain('microphone=()');
    expect($response->headers->has('X-Powered-By'))->toBeFalse();
});

it('serves the panel a self-scoped nonce policy without unsafe-inline scripts', function () {
    $response = $this->get('/admin/login');

    $csp = (string) $response->assertOk()->headers->get('Content-Security-Policy');

    expect($csp)->toMatch("/script-src 'self' 'nonce-[A-Za-z0-9+\/]+={0,2}' 'unsafe-eval'/");

    preg_match("/'nonce-([^']+)'/", $csp, $matches);
    $nonce = $matches[1];

    expect($csp)->toBe(implode('; ', [
        "default-src 'self'",
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'self'",
        "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data: blob: https:",
        "font-src 'self' data:",
        "connect-src 'self'",
        "media-src 'self' data: blob:",
        "frame-src 'self'",
        "worker-src 'self' blob:",
        "form-action 'self'",
    ]));
});

it('nonces every inline script the panel renders', function () {
    $response = $this->get('/admin/login')->assertOk();

    preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy'), $nonceMatch);
    $nonce = $nonceMatch[1];

    preg_match_all('#<script\b([^>]*)>(.*?)</script>#si', (string) $response->getContent(), $matches, PREG_SET_ORDER);

    $inlineAttributes = array_values(array_map(
        fn (array $match): string => $match[1],
        array_filter($matches, fn (array $match): bool => trim($match[2]) !== ''),
    ));

    expect($inlineAttributes)->not->toBeEmpty();

    $unnonced = array_values(array_filter(
        $inlineAttributes,
        fn (string $attributes): bool => ! str_contains($attributes, 'nonce="'.$nonce.'"'),
    ));

    expect($unnonced)->toBe([]);
});

it('keeps the nonce-only filament view overrides in sync with the installed package views', function () {
    $overrides = [
        'resources/views/vendor/filament/assets.blade.php' => 'vendor/filament/support/resources/views/assets.blade.php',
        'resources/views/vendor/filament-panels/components/layout/base.blade.php' => 'vendor/filament/filament/resources/views/components/layout/base.blade.php',
        'resources/views/vendor/filament-panels/livewire/sidebar.blade.php' => 'vendor/filament/filament/resources/views/livewire/sidebar.blade.php',
    ];

    $normalize = fn (string $path): string => str_replace("\r\n", "\n", (string) file_get_contents(base_path($path)));

    foreach ($overrides as $override => $vendor) {
        expect(file_exists(base_path($override)))->toBeTrue("Missing panel view override {$override}.");
        expect(file_exists(base_path($vendor)))->toBeTrue("Missing packaged view {$vendor}.");

        $stripped = str_replace(' nonce="{{ $cspNonce ?? \'\' }}"', '', $normalize($override));

        expect($stripped)->toBe(
            $normalize($vendor),
            "{$override} has drifted from {$vendor}. Re-copy the packaged view and re-add nonce=\"{{ \$cspNonce ?? '' }}\" to every inline <script>, otherwise the panel CSP will block it.",
        );
    }
});

it('keeps the public site policy distinct from the panel policy', function () {
    $publicCsp = (string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy');
    $panelCsp = (string) $this->get('/admin/login')->assertOk()->headers->get('Content-Security-Policy');

    expect($publicCsp)->toContain("script-src 'self' 'nonce-");
    expect($panelCsp)->toContain("script-src 'self' 'nonce-");
    expect($panelCsp)
        ->not->toContain('https://www.googletagmanager.com')
        ->not->toContain('https://my.click.uz')
        ->not->toBe($publicCsp);
});

it('names the configured asset origin in every directive that loads a static file', function () {
    config(['app.asset_url' => 'https://static.edugames.test/']);

    $directives = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));

    foreach (['script-src', 'style-src', 'img-src', 'font-src', 'media-src', 'connect-src'] as $directive) {
        expect($directives[$directive])->toContain('https://static.edugames.test');
    }
});

it('leaves the policy untouched for an unset or hostless asset url', function (?string $assetUrl) {
    config(['app.asset_url' => $assetUrl]);

    $directives = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['media-src'])->toBe("media-src 'self' data: blob:");
})->with([null, '', '   ', '/build']);

/**
 * @return array<string, string>
 */
function cspDirectives(string $csp): array
{
    $directives = [];

    foreach (explode('; ', $csp) as $part) {
        $directives[explode(' ', $part, 2)[0]] = $part;
    }

    return $directives;
}

function panelCspNonce(string $csp): string
{
    expect($csp)->toMatch("/script-src 'self' 'nonce-[A-Za-z0-9+\/]+={0,2}' 'unsafe-eval'/");

    preg_match("/'nonce-([^']+)'/", $csp, $matches);

    return $matches[1];
}

it('allows every endpoint the consented GA4 and Yandex Metrika tags report to', function () {
    $csp = (string) $this->get('/uz/login')->headers->get('Content-Security-Policy');
    $directive = fn (string $name): array => explode(' ', (string) collect(explode('; ', $csp))
        ->first(fn (string $part): bool => str_starts_with($part, $name.' ')));

    expect($directive('script-src'))
        ->toContain('https://www.googletagmanager.com')
        ->toContain('https://mc.yandex.ru')
        ->toContain('https://mc.yandex.com');

    expect($directive('connect-src'))
        ->toContain('https://www.google-analytics.com')
        ->toContain('https://*.google-analytics.com')
        ->toContain('https://*.analytics.google.com')
        ->toContain('https://stats.g.doubleclick.net')
        ->toContain('https://mc.yandex.ru')
        ->toContain('https://mc.yandex.com');
});

it('allows the Yandex Metrika live socket the consented tag opens', function () {
    $csp = (string) $this->get('/uz/login')->headers->get('Content-Security-Policy');
    $directive = fn (string $name): array => explode(' ', (string) collect(explode('; ', $csp))
        ->first(fn (string $part): bool => str_starts_with($part, $name.' ')));

    expect($directive('connect-src'))
        ->toContain('wss://mc.yandex.ru')
        ->toContain('wss://mc.yandex.com');
});

/**
 * Regression: the loader is only the first request. It fetches the ad, frames it and reports
 * to the traffic-quality endpoints, so script-src alone leaves an empty slot and a console
 * violation the operator reads as a dead AdSense account.
 */
it('allows every origin the adsense loader fetches, frames and reports to', function () {
    config([
        'edugames.ads.adsense.enabled' => true,
        'edugames.ads.adsense.client_id' => 'ca-pub-8304047016133499',
    ]);

    $directives = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));
    $sources = fn (string $name): array => explode(' ', $directives[$name]);

    expect($sources('script-src'))
        ->toContain('https://pagead2.googlesyndication.com')
        ->toContain('https://googleads.g.doubleclick.net')
        ->toContain('https://tpc.googlesyndication.com');

    expect($sources('frame-src'))
        ->toContain('https://googleads.g.doubleclick.net')
        ->toContain('https://tpc.googlesyndication.com')
        ->toContain('https://ep2.adtrafficquality.google');

    expect($sources('connect-src'))
        ->toContain('https://pagead2.googlesyndication.com')
        ->toContain('https://ep1.adtrafficquality.google')
        ->toContain('https://ep2.adtrafficquality.google');
});

/**
 * The rollback is one env flag, so the policy has to follow it: an ad origin left in the
 * header while no loader ships is a permission the site no longer uses.
 */
it('names no ad origin once adsense is turned off', function (array $overrides) {
    config($overrides);

    $csp = (string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy');

    expect($csp)
        ->not->toContain('googlesyndication.com')
        ->not->toContain('adtrafficquality.google')
        ->not->toContain('googleads.g.doubleclick.net');
})->with([
    [['edugames.ads.adsense.enabled' => false]],
    [['edugames.ads.adsense.enabled' => true, 'edugames.ads.adsense.client_id' => '']],
    [['edugames.ads.adsense.enabled' => true, 'edugames.ads.adsense.client_id' => 'pub-8304047016133499']],
]);

it('keeps the ad origins out of the admin panel policy', function () {
    config([
        'edugames.ads.adsense.enabled' => true,
        'edugames.ads.adsense.client_id' => 'ca-pub-8304047016133499',
    ]);

    $csp = (string) $this->get('/admin/login')->assertOk()->headers->get('Content-Security-Policy');

    expect($csp)->not->toContain('googlesyndication.com');
});

it('names the read-aloud socket origin only while the feature is on', function () {
    config()->set('speech.socket_origin', 'https://speech.test-origin.uz');
    config()->set('speech.enabled', false);

    $off = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));

    expect($off['connect-src'] ?? '')->not->toContain('wss://speech.test-origin.uz');

    config()->set('speech.enabled', true);

    $on = cspDirectives((string) $this->get('/uz/login')->assertOk()->headers->get('Content-Security-Policy'));

    expect($on['connect-src'] ?? '')->toContain('wss://speech.test-origin.uz');
});

it('keeps the microphone closed on every route the reading board is not', function () {
    config()->set('speech.enabled', true);

    expect((string) $this->get('/uz/login')->assertOk()->headers->get('Permissions-Policy'))
        ->toContain('microphone=()');
});

function expectOneCentralPolicy(TestResponse $response): void
{
    $policies = $response->headers->all('Content-Security-Policy');

    expect($policies)->toHaveCount(1)
        ->and($response->headers->all('X-Content-Type-Options'))->toBe(['nosniff'])
        ->and($response->headers->all('X-Frame-Options'))->toBe(['SAMEORIGIN'])
        ->and($response->headers->all('Referrer-Policy'))->toBe(['strict-origin-when-cross-origin'])
        ->and($response->headers->all('Permissions-Policy'))->toHaveCount(1);

    preg_match_all("/'nonce-([^']+)'/", $policies[0], $announced);
    preg_match_all('/ nonce="([^"]*)"/', (string) $response->getContent(), $rendered);

    expect($announced[1])->toHaveCount(1)
        ->and(array_values(array_diff(array_unique($rendered[1]), $announced[1])))->toBe([]);
}

it('sends one policy with one nonce on answers given outside the web group', function (string $method, string $uri, int $status): void {
    $response = $this->call($method, $uri);

    expect($response->getStatusCode())->toBe($status);
    expectOneCentralPolicy($response);
})->with([
    'page' => ['GET', '/uz/login', 200],
    'panel page' => ['GET', '/admin/login', 200],
    'unknown page' => ['GET', '/uz/no-such-page', 404],
    'unknown path no route claims' => ['GET', '/internal/no-such-path', 404],
    'method the route does not accept' => ['DELETE', '/uz/login', 405],
    'health check' => ['GET', '/up', 200],
]);

it('sends one policy when the request token has expired', function (): void {
    app()->detectEnvironment(fn (): string => 'local');

    try {
        $page = $this->post('/uz/login');
        $json = $this->postJson('/uz/login');
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }

    $page->assertRedirect();
    expectOneCentralPolicy($page);
    $json->assertStatus(419);
    expectOneCentralPolicy($json);
});

it('sends one policy with one nonce on the maintenance page', function (): void {
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    app()->maintenanceMode()->activate(['status' => 503]);

    try {
        $response = $this->get('/uz/login');
    } finally {
        app()->maintenanceMode()->deactivate();
    }

    $response->assertStatus(503);
    expectOneCentralPolicy($response);
});

it('sends one policy on json, downloads, streams and refusals', function (): void {
    Route::middleware('api')->post('/header-probe/json', fn () => response()->json(['ok' => true]));
    Route::middleware('web')->post('/header-probe/file', fn () => response()->download(public_path('robots.txt')));
    Route::middleware('web')->post('/header-probe/stream', fn () => response()->stream(function (): void {
        echo 'ok';
    }));
    Route::middleware(['web', 'throttle:1,1'])->post('/header-probe/throttled', fn () => response('ok'));

    foreach (['json', 'file', 'stream', 'throttled'] as $kind) {
        expectOneCentralPolicy($this->post('/header-probe/'.$kind)->assertOk());
    }

    expectOneCentralPolicy($this->post('/header-probe/throttled')->assertStatus(429));
});

it('registers the header middleware once, for every request', function (): void {
    $registered = app(Kernel::class)->getGlobalMiddleware();
    $router = app('router');

    $repeated = collect($router->getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => in_array(SetSecurityHeaders::class, $router->gatherRouteMiddleware($route), true))
        ->map(fn (RoutingRoute $route): string => $route->uri())
        ->values()
        ->all();

    expect(array_keys($registered, SetSecurityHeaders::class, true))->toHaveCount(1)
        ->and($repeated)->toBe([]);
});
