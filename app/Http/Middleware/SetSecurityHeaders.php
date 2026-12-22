<?php

namespace App\Http\Middleware;

use App\Support\AdminSupport;
use App\Support\AdsVisibility;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SetSecurityHeaders
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = base64_encode(random_bytes(16));
        View::share('cspNonce', $nonce);
        Vite::useCspNonce($nonce);

        $response = $next($request);

        $permissionsPolicy = 'accelerometer=(), camera=(), geolocation=(), gyroscope=(), magnetometer=(), microphone=(), payment=(), usb=(), browsing-topics=()';

        if ($request->routeIs('games.online', 'games.online.watch')) {
            $permissionsPolicy = 'accelerometer=(), camera=(self), geolocation=(), gyroscope=(), magnetometer=(), microphone=(self), payment=(), usb=(), browsing-topics=()';
        }

        if ($this->speechEnabled() && $request->routeIs('games.speed-reading.play')) {
            $permissionsPolicy = 'accelerometer=(), camera=(), geolocation=(), gyroscope=(), magnetometer=(), microphone=(self), payment=(), usb=(), browsing-topics=()';
        }

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-XSS-Protection' => '0',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => $permissionsPolicy,
            'X-Permitted-Cross-Domain-Policies' => 'none',
            'X-Download-Options' => 'noopen',
            'Content-Security-Policy' => $this->isAdminPanelRequest($request)
                ? $this->adminPanelContentSecurityPolicy($nonce)
                : $this->contentSecurityPolicy($nonce),
        ];

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        $response->headers->remove('X-Powered-By');

        return $response;
    }

    private function isAdminPanelRequest(Request $request): bool
    {
        return AdminSupport::isPanelRequest($request);
    }

    /**
     * The panel runs the nonce policy. Filament v5 ships no nonce support, so the
     * three panel views that emit inline scripts are overridden under
     * resources/views/vendor/filament* purely to add nonce="{{ $cspNonce }}";
     * any new upstream inline script must be nonced there too or it will be blocked.
     * 'unsafe-eval' stays because Alpine's default evaluator, which Livewire uses to
     * run every @script block, cannot work without it.
     */
    private function adminPanelContentSecurityPolicy(string $nonce): string
    {
        return implode('; ', [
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
        ]);
    }

    private function contentSecurityPolicy(string $nonce): string
    {
        $localViteHttpSources = $this->localViteHttpSources();
        $assetOrigin = $this->assetOriginSources();
        $staticSources = [...$localViteHttpSources, ...$assetOrigin];

        return implode('; ', [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'self'",
            // The current frontend still relies on Alpine's standard evaluator and inline expressions
            // that are not compatible with Alpine's CSP build. Keep unsafe-eval until that migration lands.
            // Path-scoped to the one card-widget file the checkout loads
            // (edugames.payments.click.card_widget_script_url); without it the widget fails
            // to load and the payer is left on a pending intent.
            'script-src '.implode(' ', [
                "'self'",
                "'nonce-{$nonce}'",
                "'unsafe-eval'",
                'https://www.googletagmanager.com',
                'https://www.google-analytics.com',
                'https://accounts.google.com',
                'https://www.google.com/recaptcha/',
                'https://www.gstatic.com/recaptcha/',
                'https://mc.yandex.ru',
                'https://mc.yandex.com',
                'https://yastatic.net',
                'https://my.click.uz/pay/',
                ...$this->adsenseScriptSources(),
                ...$staticSources,
            ]),
            'style-src '.implode(' ', [
                "'self'",
                "'unsafe-inline'",
                'https://accounts.google.com',
                ...$staticSources,
            ]),
            'img-src '.implode(' ', [
                "'self'",
                'data:',
                'blob:',
                'https:',
                ...$staticSources,
            ]),
            'font-src '.implode(' ', [
                "'self'",
                'data:',
                ...$staticSources,
            ]),
            'connect-src '.$this->connectSrcDirective(),
            'media-src '.implode(' ', ["'self'", 'data:', 'blob:', ...$assetOrigin]),
            // checkout.js mounts the card form as an iframe on https://my.click.uz/pay/checkout.html
            // and talks to it over postMessage; the parent page itself opens no connection there.
            // The Metrika counter frames its own origin for cookie sync and Webvisor, so a
            // script-src and connect-src without a frame-src logs a violation on every page. The
            // host depends on the browser: its tag.js frames `mc.yandex.md` on Firefox 68+ and
            // Edge 79+ and `mc.yandex.ru` elsewhere, and `mc.yandex.com` for the match frame.
            'frame-src '.implode(' ', [
                "'self'",
                'https://accounts.google.com',
                'https://www.google.com/recaptcha/',
                'https://recaptcha.google.com/recaptcha/',
                'https://www.youtube.com',
                'https://www.youtube-nocookie.com',
                'https://my.click.uz',
                'https://mc.yandex.ru',
                'https://mc.yandex.com',
                'https://mc.yandex.md',
                ...$this->adsenseFrameSources(),
            ]),
            "worker-src 'self' blob:",
            // Only this store's own checkout origin: the vendor namespace serves every
            // other merchant's store from the same wildcard.
            'form-action '.implode(' ', array_filter([
                "'self'",
                'https://my.click.uz',
                'https://app.paynet.uz',
                $this->lemonSqueezyCheckoutOrigin(),
                // Leaving an impersonation session redirects the banner's POST to the panel host.
                AdminSupport::separatePanelOrigin(),
            ])),
        ]);
    }

    /**
     * Google publishes no AdSense allowlist and documents strict CSP as the only supported
     * option, so a host it adds later is blocked until named here (owner decision 2026-11-28:
     * keep the allowlist rather than weaken script-src site-wide).
     *
     * @return array<int, string>
     */
    private function adsenseScriptSources(): array
    {
        if (AdsVisibility::configuredClientId() === '') {
            return [];
        }

        return [
            'https://pagead2.googlesyndication.com',
            'https://tpc.googlesyndication.com',
            'https://partner.googleadservices.com',
            'https://www.googletagservices.com',
            'https://googleads.g.doubleclick.net',
            'https://adservice.google.com',
            'https://fundingchoicesmessages.google.com',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function adsenseFrameSources(): array
    {
        if (AdsVisibility::configuredClientId() === '') {
            return [];
        }

        return [
            'https://googleads.g.doubleclick.net',
            'https://tpc.googlesyndication.com',
            'https://pagead2.googlesyndication.com',
            'https://ep1.adtrafficquality.google',
            'https://ep2.adtrafficquality.google',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function adsenseConnectSources(): array
    {
        if (AdsVisibility::configuredClientId() === '') {
            return [];
        }

        return [
            'https://pagead2.googlesyndication.com',
            'https://googleads.g.doubleclick.net',
            'https://ep1.adtrafficquality.google',
            'https://ep2.adtrafficquality.google',
            'https://csi.gstatic.com',
        ];
    }

    private function lemonSqueezyCheckoutOrigin(): ?string
    {
        $domain = strtolower(trim((string) config('edugames.payments.lemon_squeezy.checkout_domain')));

        if ($domain === '' || preg_match('/^[a-z0-9.-]+$/', $domain) !== 1) {
            return null;
        }

        return 'https://'.$domain;
    }

    private function connectSrcDirective(): string
    {
        $sources = [
            "'self'",
            'https://cdn.edugames.uz',
            'https://www.google-analytics.com',
            'https://*.google-analytics.com',
            'https://analytics.google.com',
            'https://*.analytics.google.com',
            'https://stats.g.doubleclick.net',
            'https://www.googletagmanager.com',
            'https://mc.yandex.ru',
            'https://mc.yandex.com',
            // The Firefox/Edge host, which the counter also fetches `/cc` from.
            'https://mc.yandex.md',
            'wss://mc.yandex.ru',
            'wss://mc.yandex.com',
            'https://www.google.com/recaptcha/',
            'https://www.gstatic.com/recaptcha/',
            'https://accounts.google.com',
            ...$this->localRealtimeConnectSources(),
            ...$this->configuredRealtimeConnectSources(),
            ...$this->speechConnectSources(),
            ...$this->localViteConnectSources(),
            ...$this->assetOriginSources(),
            ...$this->adsenseConnectSources(),
        ];

        return implode(' ', array_values(array_unique($sources)));
    }

    /**
     * ASSET_URL moves public/build, public/assets and the other static directories to
     * another host. Every static directive has to name that origin or the browser
     * blocks the whole frontend the moment the variable is set.
     *
     * @return array<int, string>
     */
    private function assetOriginSources(): array
    {
        $configured = trim((string) config('app.asset_url', ''));

        if ($configured === '') {
            return [];
        }

        $parts = parse_url($configured);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return [];
        }

        $origin = strtolower((string) $parts['scheme']).'://'.strtolower((string) $parts['host']);

        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        return [$origin];
    }

    /**
     * Gated on the environment alone — never on runningUnitTests(), which no test can
     * turn off and which therefore hides a policy that leaked a localhost origin into
     * production.
     */
    private function localAssetOrigins(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    private function localViteHttpSources(): array
    {
        if (! $this->localAssetOrigins()) {
            return [];
        }

        return [
            'http://localhost:5173',
            'http://127.0.0.1:5173',
        ];
    }

    private function localViteConnectSources(): array
    {
        if (! $this->localAssetOrigins()) {
            return [];
        }

        return [
            'http://localhost:5173',
            'ws://localhost:5173',
            'http://127.0.0.1:5173',
            'ws://127.0.0.1:5173',
        ];
    }

    private function localRealtimeConnectSources(): array
    {
        if (! $this->localAssetOrigins()) {
            return [];
        }

        $pairs = [
            [
                'host' => strtolower(trim((string) config('broadcasting.connections.reverb.client.host', ''))),
                'port' => (int) config('broadcasting.connections.reverb.client.port', 0),
            ],
            [
                'host' => strtolower(trim((string) config('edugames.game_online.host', ''))),
                'port' => (int) config('edugames.game_online.port', 0),
            ],
            [
                'host' => strtolower(trim((string) config('edugames.online_quiz.host', ''))),
                'port' => (int) config('edugames.online_quiz.port', 0),
            ],
            ...($this->chessEnabled() ? [[
                'host' => strtolower(trim((string) config('chess.host', ''))),
                'port' => (int) config('chess.port', 0),
            ]] : []),
        ];

        $sources = [];
        $seen = [];

        foreach ($pairs as $pair) {
            $host = $pair['host'];
            $port = $pair['port'];

            if (! in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
                continue;
            }

            foreach (['localhost', '127.0.0.1'] as $alias) {
                $authority = $port > 0 ? $alias.':'.$port : $alias;

                foreach (['http', 'https', 'ws', 'wss'] as $scheme) {
                    $source = $scheme.'://'.$authority;

                    if (isset($seen[$source])) {
                        continue;
                    }

                    $seen[$source] = true;
                    $sources[] = $source;
                }
            }
        }

        return $sources;
    }

    /**
     * The realtime origins the page actually hands the client, read from the same config
     * that builds them (`OnlineGameService::socketUrl()`, `OnlineQuizService::socketUrl()`,
     * `partials/reverb-meta.blade.php`). This directive used to name a fixed hostname, which
     * drifts in one direction only: the policy keeps allowing an origin nobody uses while
     * blocking the configured one, and a CSP-blocked websocket is indistinguishable from a
     * dead Node process.
     *
     * Loopback hosts are skipped here on purpose. `localRealtimeConnectSources()` owns those
     * and is gated on the environment, so a local address can never reach a production policy.
     *
     * @return array<int, string>
     */
    private function configuredRealtimeConnectSources(): array
    {
        $endpoints = [
            [
                'url' => '',
                'host' => (string) config('broadcasting.connections.reverb.client.host', ''),
                'port' => (int) config('broadcasting.connections.reverb.client.port', 0),
                'scheme' => (string) config('broadcasting.connections.reverb.client.scheme', ''),
            ],
            [
                'url' => (string) config('edugames.game_online.socket_url', ''),
                'host' => (string) config('edugames.game_online.host', ''),
                'port' => (int) config('edugames.game_online.port', 0),
                'scheme' => (string) config('edugames.game_online.socket_scheme', ''),
            ],
            [
                'url' => (string) config('edugames.online_quiz.socket_url', ''),
                'host' => (string) config('edugames.online_quiz.host', ''),
                'port' => (int) config('edugames.online_quiz.port', 0),
                'scheme' => (string) config('edugames.online_quiz.socket_scheme', ''),
            ],
            ...($this->chessEnabled() ? [[
                'url' => (string) config('chess.socket_url', ''),
                'host' => (string) config('chess.host', ''),
                'port' => (int) config('chess.port', 0),
                'scheme' => (string) config('chess.socket_scheme', ''),
            ]] : []),
        ];

        $sources = [];

        foreach ($endpoints as $endpoint) {
            foreach ($this->realtimeOriginPair($endpoint) as $source) {
                $sources[] = $source;
            }
        }

        return array_values(array_unique($sources));
    }

    private function chessEnabled(): bool
    {
        return (bool) config('chess.enabled', false);
    }

    private function speechEnabled(): bool
    {
        return (bool) config('speech.enabled', false);
    }

    /**
     * The read-aloud socket is first-party, and `'self'` has not reliably covered a
     * `wss://` connection to the page's own origin, so the origin is named while the
     * feature is on and named nowhere while it is off.
     *
     * @return array<int, string>
     */
    private function speechConnectSources(): array
    {
        if (! $this->speechEnabled()) {
            return [];
        }

        $configured = trim((string) config('speech.socket_origin', ''));
        $parts = parse_url($configured !== '' ? $configured : (string) config('app.url'));

        if ($parts === false || ! isset($parts['host'])) {
            return [];
        }

        $host = strtolower((string) $parts['host']);
        $port = (int) ($parts['port'] ?? 0);
        $secure = strtolower((string) ($parts['scheme'] ?? 'https')) !== 'http';
        $authority = $port > 0 && $port !== ($secure ? 443 : 80) ? $host.':'.$port : $host;

        return [($secure ? 'wss://' : 'ws://').$authority];
    }

    /**
     * @param  array{url: string, host: string, port: int, scheme: string}  $endpoint
     * @return array<int, string>
     */
    private function realtimeOriginPair(array $endpoint): array
    {
        $url = trim($endpoint['url']);
        $host = strtolower(trim($endpoint['host']));
        $port = $endpoint['port'];
        $scheme = strtolower(trim($endpoint['scheme']));

        if ($url !== '') {
            $parts = parse_url($url);

            if ($parts === false || ! isset($parts['host'])) {
                return [];
            }

            $host = strtolower((string) $parts['host']);
            $port = (int) ($parts['port'] ?? 0);
            $scheme = strtolower((string) ($parts['scheme'] ?? $scheme));
        }

        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            return [];
        }

        if ($scheme === '') {
            $scheme = strtolower((string) parse_url((string) config('app.url'), PHP_URL_SCHEME)) ?: 'https';
        }

        $secure = in_array($scheme, ['https', 'wss'], true);
        $authority = $port > 0 && $port !== ($secure ? 443 : 80) ? $host.':'.$port : $host;

        return $secure
            ? ['https://'.$authority, 'wss://'.$authority]
            : ['http://'.$authority, 'ws://'.$authority];
    }
}
