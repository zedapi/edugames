<?php

namespace App\Http\Middleware;

use App\Services\Analytics\DailyAnalyticsService;
use App\Support\GuestBinding;
use App\Support\Localization;
use App\Support\SafeExternalFailure;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RecordVisitorAnalytics
{
    private const COOKIE_LIFETIME_MINUTES = 60 * 24 * 365;

    private const SKIPPED_PREFIXES = [
        'api/*',
        'internal/*',
        'webhooks/*',
        'livewire/*',
        'broadcasting/*',
        'build/*',
        'storage/*',
        'media/*',
        'assets/*',
        'fonts/*',
        'up',
    ];

    /**
     * `whatsapp/` and `viber/` carry the slash on purpose: those two messengers fetch a
     * shared link for its preview under a bare `<App>/<version>` agent, and no marker above
     * matches it. Every reader of this list counts humans, so a preview fetch that is not
     * refused here is counted as one, on every surface at once.
     */
    private const BOT_MARKERS = [
        'bot', 'crawl', 'spider', 'slurp', 'facebookexternalhit', 'preview',
        'monitor', 'headless', 'wget', 'curl', 'python-requests', 'httpclient',
        'whatsapp/', 'viber/',
        'google-inspectiontool', 'googleother', 'mediapartners-google',
    ];

    private bool $reported = false;

    public function __construct(
        private readonly DailyAnalyticsService $analytics,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->enabled() && $this->isCountable($request) && $request->hasSession()) {
            GuestBinding::ensureIssued($request->session(), self::COOKIE_LIFETIME_MINUTES);
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! $this->enabled() || ! $this->isCountable($request) || ! $this->isCountableResponse($response)) {
            return;
        }

        try {
            $this->analytics->recordPageView();
        } catch (Throwable $exception) {
            $this->warnOnce($exception);
        }
    }

    private function enabled(): bool
    {
        return (bool) config('edugames.analytics.visitor_cookie_enabled', false);
    }

    private function isCountable(Request $request): bool
    {
        return self::isCountableSurface($request);
    }

    /**
     * What this application counts as one human page view. Public because campaign
     * attribution answers the same question about the same request, and two surfaces with
     * two copies of this list would eventually disagree about what a visitor is.
     */
    public static function isCountableSurface(Request $request): bool
    {
        return $request->isMethod('GET')
            && ! $request->ajax()
            && ! $request->expectsJson()
            && ! Localization::isAdminRequest($request)
            && ! $request->is(...self::SKIPPED_PREFIXES)
            && ! self::isBotAgent($request->userAgent());
    }

    private function isCountableResponse(Response $response): bool
    {
        return $response->getStatusCode() === 200
            && str_contains(strtolower((string) $response->headers->get('content-type', '')), 'text/html');
    }

    public static function isBotAgent(?string $userAgent): bool
    {
        $agent = strtolower(trim((string) $userAgent));

        if ($agent === '') {
            return true;
        }

        foreach (self::BOT_MARKERS as $marker) {
            if (str_contains($agent, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function warnOnce(Throwable $exception): void
    {
        if ($this->reported) {
            return;
        }

        $this->reported = true;

        Log::warning('analytics.page_view_write_failed', [
            ...SafeExternalFailure::context($exception),
        ]);
    }
}
