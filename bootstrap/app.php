<?php

use App\Http\Middleware\RestrictAdminDomain;
use App\Models\LegacyRedirect;
use App\Services\Auth\AuthenticatedSessionService;
use App\Support\AdminSupport;
use App\Support\ApiResponse;
use App\Support\Localization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('api')->group(base_path('routes/internal.php'));
        },
    )
    ->withSchedule(function (Schedule $schedule): void {
        // In-process, like every other scheduled task: as a queued job this was the only
        // entry that silently stopped flushing when the worker was down, and the Redis
        // hashes expire after 8 days, so that loss is permanent.
        $schedule
            ->command('analytics:flush-daily')
            ->dailyAt('00:10')
            ->withoutOverlapping(120);

        $schedule
            ->command('billing:expire-pending')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        $schedule
            ->command('auth:send-verification-reminders')
            ->hourly()
            ->withoutOverlapping(30);

        $schedule
            ->command('billing:send-subscription-reminders')
            ->cron('0 9-20 * * *')
            ->withoutOverlapping(60);

        $schedule
            ->command('notifications:dispatch-pending-deliveries')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // Auto-charge saved cards for subscriptions due to renew. No-ops unless
        // CLICK_RECURRING_ENABLED is set and card_token credentials are configured.
        $schedule
            ->command('billing:charge-renewals')
            ->dailyAt('08:00')
            ->withoutOverlapping(120);

        $schedule
            ->command('billing:reconcile-card-charges')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // A card whose SMS step was abandoned appears on no page, so nothing else would ever
        // remove its token here or at Click.
        $schedule
            ->command('billing:sweep-pending-cards')
            ->hourly()
            ->withoutOverlapping(60);

        $schedule
            ->command('billing:settle-deferred-webhooks')
            ->everyTenMinutes()
            ->withoutOverlapping(20);

        $schedule
            ->command('billing:retry-provider-cancellations')
            ->hourly()
            ->withoutOverlapping(60);

        // Refunds stuck in `processing` (crash between provider call and local
        // finalize) must become visible quickly: alert + manual-review state.
        $schedule
            ->command('billing:reconcile-stale-refunds')
            ->hourly()
            ->withoutOverlapping(60);

        // The adapter's local refusal is the fail-closed control; this probe is how a
        // store configured in one currency while its key points at another becomes visible
        // before a buyer meets it. It opens and closes no rail, and is kept out of the
        // release gate — but it does write: the observed currency and, on a contradiction,
        // a payment event the adapter then refuses that store's checkout on.
        $schedule
            ->command('billing:open-rail --check')
            ->hourly()
            ->withoutOverlapping(60);

        $schedule
            ->command('billing:check-invariants')
            ->everyTenMinutes()
            ->withoutOverlapping(20);

        $schedule
            ->command('organizations:maintain')
            ->hourly()
            ->withoutOverlapping(60);

        $schedule
            ->command('organizations:metrics')
            ->dailyAt('06:15')
            ->withoutOverlapping(120);

        // Verdicts must stay fresh without a lookup on any request path: every dead
        // domain hourly, and the ok domains that were mailed in the last 30 days.
        $schedule
            ->command('mail:sweep-email-domains')
            ->hourly()
            ->withoutOverlapping(60);

        $schedule
            ->command('media:prune-temporary')
            ->hourly()
            ->withoutOverlapping(60);

        $schedule
            ->command('media:reconcile-cdn-state --apply')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        $schedule
            ->command('games:prune-drafts')
            ->dailyAt('03:15')
            ->withoutOverlapping(120);

        // Guest ranking rows belong to a browser, so no account lifecycle ever removes them.
        $schedule
            ->command('free-games:prune-rankings --apply')
            ->dailyAt('03:45')
            ->withoutOverlapping(120);

        // Ships disabled: the realtime server writes these two tables and nothing reads
        // them yet, so the owner decides expose-or-stop before any row is deleted. The
        // flag is resolved by the filter, so a disabled sweep runs no query at all.
        $schedule
            ->command('games:prune-online-history --apply')
            ->dailyAt('03:55')
            ->when(fn (): bool => (bool) config('games.online_history.prune_enabled', false))
            ->withoutOverlapping(120);

        $schedule
            ->command('games:prune-quiz-subject-deletions')
            ->dailyAt('03:50')
            ->withoutOverlapping(120);

        $schedule
            ->command('ai-support:sweep')
            ->everyMinute()
            ->withoutOverlapping(5);

        $schedule
            ->command('chess:finalize-arenas')
            ->everyMinute()
            ->withoutOverlapping(5);

        $schedule
            ->command('live:reconcile')
            ->everyMinute()
            ->withoutOverlapping(5);

        $schedule
            ->command('ai-materials:sweep')
            ->everyMinute()
            ->withoutOverlapping(5);

        $schedule
            ->command('ai-materials:prune --apply')
            ->dailyAt('04:15')
            ->withoutOverlapping(120);

        $schedule
            ->command('ai-support:prune --apply')
            ->dailyAt('04:10')
            ->withoutOverlapping(120);

        // Never gated by speech.enabled: a feature switched off must still finish
        // deleting what it wrote.
        $schedule
            ->command('reading:prune-probe-transcripts --apply')
            ->dailyAt('04:35')
            ->withoutOverlapping(120);

        $schedule
            ->command('billing:prune-premium-offers --apply')
            ->dailyAt('04:20')
            ->withoutOverlapping(120);

        $schedule
            ->command('auth:prune-verification-codes')
            ->daily()
            ->withoutOverlapping(120);

        // Retention for the security audit trail. The flag is resolved by the filter,
        // so a disabled sweep runs no query at all.
        $schedule
            ->command('audit:prune-user-logs --apply')
            ->dailyAt('04:05')
            ->when(fn (): bool => (bool) config('edugames.security.audit_log_prune_enabled', false))
            ->withoutOverlapping(120);

        $schedule
            ->command('auth:prune-login-events --apply')
            ->dailyAt('04:15')
            ->when(fn (): bool => (bool) config('edugames.security.login_event_prune_enabled', false))
            ->withoutOverlapping(120);

        // Retention for the payment-event store, under the financial audit policy. The
        // flag is resolved by the filter, so a disabled sweep runs no query at all.
        $schedule
            ->command('billing:prune-payment-events --apply')
            ->dailyAt('04:20')
            ->when(fn (): bool => (bool) config('edugames.payments.events.prune_enabled', false))
            ->withoutOverlapping(120);

        // Retention only. The consent row is the acceptance evidence and is never
        // removed; this ages out the two network identifiers stored with it.
        $schedule
            ->command('legal:scrub-consent-identifiers')
            ->dailyAt('04:10')
            ->withoutOverlapping(120);

        $schedule
            ->command('contact:prune-messages --apply')
            ->dailyAt('04:30')
            ->when(fn (): bool => (bool) config('edugames.contact.prune_enabled', false))
            ->withoutOverlapping(120);

        // Read-only. The seal on a consent row is the whole of its evidentiary value and nothing
        // else ever reads it, so a row that stops agreeing with the archive would be discovered
        // in a dispute rather than on the day it happened.
        $schedule
            ->command('legal:verify-consents')
            ->weeklyOn(1, '04:40')
            ->withoutOverlapping(120);

        // Retention for the hashed suppression list. Preference rows have no
        // window of their own: they are account settings and go with the account.
        $schedule
            ->command('notifications:prune-email-suppressions')
            ->dailyAt('04:25')
            ->withoutOverlapping(120);

        // O-134: the restore window ends and the identity goes. Idempotent, and a no-op while
        // the flag is off, so the schedule ships with the code rather than after it.
        $schedule
            ->command('profile:erase-closed-accounts --apply')
            ->dailyAt('04:45')
            ->withoutOverlapping(120);

        // Library reading events age out on their own window; the table grows with every
        // book opened, so the sweep ships with the table rather than after it.
        $schedule
            ->command('library:prune-events')
            ->dailyAt('04:35')
            ->withoutOverlapping(120);

        $schedule
            ->command('analytics:prune-user-country-stats --apply')
            ->dailyAt('04:55')
            ->withoutOverlapping(120);

        $schedule
            ->command('avatars:prune-cleanup-ledgers --apply')
            ->dailyAt('05:00')
            ->withoutOverlapping(120);

        $schedule
            ->command('queue:prune-failed --hours=720')
            ->dailyAt('04:50')
            ->withoutOverlapping(120);

        $schedule
            ->command('geoip:update')
            ->weeklyOn(3, '04:45')
            // MaxMind needs both halves of the credential; a key without an account id
            // makes the download fail every week instead of skipping cleanly.
            ->when(fn (): bool => trim((string) config('geoip.update.license_key')) !== ''
                && trim((string) config('geoip.update.account_id')) !== '')
            ->withoutOverlapping(120);

        $schedule
            ->command('search:refresh-published')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // Safety-net full rebuild of the denormalized search index. Incremental
        // per-model jobs keep it fresh on edits; this reconciles any drift.
        $schedule
            ->command('search:rebuild')
            ->dailyAt('03:30')
            ->when(fn (): bool => (bool) config('search.scheduled_rebuild_enabled', false))
            ->withoutOverlapping(120)
            ->onFailure(fn () => app(\App\Services\Search\SearchRebuildFailureNotifier::class)->notify());
    })
    // Registered here rather than through withRouting(channels:), which gives
    // /broadcasting/auth the `web` group alone. It is the one endpoint that runs
    // a channel callback -- a policy and a query for the ticket channel -- and
    // Broadcast::routes() exempts it from CSRF verification, so the only thing
    // bounding how often a tab or an address may ask is the limiter. The
    // client's own retry is the measured driver: see scheduleRealtimeReconnect
    // in resources/js/app.js.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['web', 'throttle:broadcasting']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Proxy IPs come from config('app.trusted_proxies') and are applied in
        // AppServiceProvider: this closure runs before the environment is loaded.
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );

        $middleware->trustHosts(at: static fn (): array => \App\Support\TrustedHosts::patterns(), subdomains: false);

        // Ahead of the framework stack and registered nowhere else: refusals raised outside a route
        // group need the policy too, and a second run would announce a second nonce.
        $middleware->prepend(\App\Http\Middleware\SetSecurityHeaders::class);

        // Global, not per group: an authorization denial raised before a route group
        // runs still has to reach the audit trail (ASVS 16.3.2).
        $middleware->append(\App\Http\Middleware\AuditAccessDenials::class);

        $middleware->redirectGuestsTo(fn (Request $request) => RestrictAdminDomain::isPanelHost($request)
            ? AdminSupport::panelUrl('login')
            : Localization::path('/login', Localization::detect($request)));
        $middleware->redirectUsersTo(fn (Request $request) => Localization::path('/dashboard', Localization::detect($request)));
        $middleware->validateCsrfTokens(except: [
            'payments/click/webhook',
            'click_webhook.php',
            'payments/click/advanced_shop.php',
            'payments/click/advenced_shop.php',
            'payments/paynet/webhook',
            'paynet_webhook.php',
            'payments/lemon-squeezy/webhook',
            'webhooks/telegram',
            'webhooks/email-events',
            'webhooks/cdn-media',
            // RFC 8058 one-click unsubscribe: mailbox providers post here with
            // no session. The URL signature authorises the write instead.
            'email/unsubscribe/*',
        ]);

        $middleware->alias([
            'auth.recent' => \App\Http\Middleware\RequireRecentAuthentication::class,
            'blog.ready' => \App\Http\Middleware\EnsureBlogTablesExist::class,
            'browser.api' => \App\Http\Middleware\EnsureTrustedBrowserApiRequest::class,
            'games.refusals' => \App\Http\Middleware\LogGameRoundRefusals::class,
            'organizations.enabled' => \App\Http\Middleware\EnsureOrganizationsEnabled::class,
            'chess.enabled' => \App\Http\Middleware\EnsureChessEnabled::class,
            'library.enabled' => \App\Http\Middleware\EnsureLibraryEnabled::class,
            'library.preview' => \App\Http\Middleware\EnsureLibraryPreviewViewer::class,
            'registration.open' => \App\Http\Middleware\EnsureRegistrationIsOpen::class,
            'speech.enabled' => \App\Http\Middleware\EnsureSpeechEnabled::class,
            'subscription.active' => \App\Http\Middleware\RequireActiveSubscription::class,
            'support.headers' => \App\Http\Middleware\ValidateSupportRequestHeaders::class,
            'impersonation.critical' => \App\Http\Middleware\RejectCriticalActionsDuringImpersonation::class,
            'checkout.account' => \App\Http\Middleware\EnsureCheckoutAccountMatches::class,
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\RestrictAdminDomain::class,
            \App\Http\Middleware\EnforceRememberCookieLifetime::class,
            \App\Http\Middleware\SetLocale::class,
            \App\Http\Middleware\EnsureUserIsNotBanned::class,
            \App\Http\Middleware\SetRobotsHeader::class,
            \App\Http\Middleware\SyncAuthenticatedDevice::class,
            \App\Http\Middleware\RequireCurrentLegalConsent::class,
            \App\Http\Middleware\RecordVisitorAnalytics::class,
            \App\Http\Middleware\CaptureCampaignAttribution::class,
            \App\Http\Middleware\CaptureReferralTouch::class,
        ]);

        $middleware->prependToPriorityList(
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\ReadOnlyImageSession::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\EnforceRememberCookieLifetime::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\RecallUserReadOnly::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\EnsureLibraryEnabled::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\EnsureChessEnabled::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\EnsureLessonRatingEnabled::class,
        );
        // Where `auth` sat on the reader route and the open endpoint. Anywhere later —
        // including the controller — runs after `ThrottleRequests`, `SubstituteBindings`
        // and `browser.api`, which turns the flag-off refusal from 401 into 404, 403 or a
        // spent rate-limit bucket.
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\EnsureLibraryPreviewViewer::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            return ApiResponse::validation($exception);
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            return ApiResponse::error('unauthenticated', 'auth.messages.unauthenticated', 401);
        });

        $exceptions->render(function (AuthorizationException $exception, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            return ApiResponse::error('forbidden', 'auth.messages.forbidden', 403);
        });

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            return ApiResponse::error('not_found', 'common.not_found', 404);
        });

        // The legacy site's indexed URLs reach a 404 two different ways — the catch-all's
        // own abort and the router's miss on an excluded prefix. Rendering from the
        // exception covers both with one lookup and adds no route of its own.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (
                ! config('edugames.seo.legacy_redirects', true)
                || ! in_array($request->method(), ['GET', 'HEAD'], true)
                || $request->expectsJson()
                || $request->is('api/*', 'internal/*', 'webhooks/*')
                || Localization::isAdminRequest($request)
            ) {
                return null;
            }

            $redirect = LegacyRedirect::resolve($request->path());

            if ($redirect === null) {
                return null;
            }

            // Campaign parameters on an inbound legacy link are the only attribution
            // those visits carry, so they survive the hop.
            $query = (string) $request->getQueryString();
            $target = $redirect->targetFor($request);
            // A target may already carry its own query string, so the separator is
            // chosen rather than assumed: two `?` in one URL drops the campaign.
            $separator = str_contains($target, '?') ? '&' : '?';

            $response = redirect()->to(
                $target.($query !== '' ? $separator.$query : ''),
                $redirect->status_code,
            );

            // Without an explicit lifetime a browser keeps a 301 forever, so a remapped target never reaches it.
            $response->headers->set('Cache-Control', 'private, max-age=86400');

            if ($redirect->isLocaleNeutral()) {
                $response->headers->set('Vary', 'Accept-Language');
            }

            return $response;
        });

        // A signed e-mail link that has expired or been altered would otherwise render the
        // framework's untranslated refusal, with no way back for a recipient who is not
        // logged in. Scoped to the e-mail routes so no other signed URL changes behaviour.
        $exceptions->render(function (InvalidSignatureException $exception, Request $request) {
            if ($request->expectsJson() || ! $request->routeIs('email.*')) {
                return null;
            }

            return response()->view('pages.email.link-expired', ['seo' => ['error_page' => true]], 403);
        });

        $exceptions->render(function (PostTooLargeException $exception, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            $maxKb = (int) config('games.questions.image_max_kb', 10240);
            $message = __('validation.max.file', [
                'attribute' => __('games.fields.question_image'),
                'max' => $maxKb,
            ]);

            return ApiResponse::error(
                'payload_too_large',
                'validation.max.file',
                413,
                [
                    'image' => [
                        [
                            'code' => 'max',
                            'message_key' => 'validation.max.file',
                            'message' => $message,
                        ],
                    ],
                ],
                replace: [
                    'attribute' => __('games.fields.question_image'),
                    'max' => $maxKb,
                ],
            );
        });

        // A stale CSRF token must never leave a browser on the framework's 419 page:
        // that page is the POST endpoint itself, so reloading it re-posts the dead
        // token forever. JSON callers keep the 419 and recover client-side.
        $exceptions->render(function (HttpException $exception, Request $request) {
            if (
                $request->expectsJson()
                || $exception->getStatusCode() !== 419
                || ! ($exception->getPrevious() instanceof TokenMismatchException)
            ) {
                return null;
            }

            $locale = Localization::detect($request);

            // A dead session is not a sign-out: the remember cookie re-authenticates the
            // next request, so the outcome must be produced before it is reported.
            if ($request->routeIs('logout')) {
                app(AuthenticatedSessionService::class)->signOut($request);

                return redirect()
                    ->to(Localization::path('/login', $locale))
                    ->with('status', __('auth.messages.logged_out', [], $locale));
            }

            if (! $request->user()) {
                return redirect()
                    ->to(Localization::path('/login', $locale))
                    ->with('warning', __('auth.messages.session_expired', [], $locale));
            }

            $referer = (string) $request->headers->get('referer', '');
            $sameOrigin = $referer !== '' && str_starts_with($referer, $request->getSchemeAndHttpHost().'/');

            return redirect()
                ->to($sameOrigin ? $referer : Localization::path('/', $locale))
                ->with('warning', __('auth.messages.session_expired', [], $locale));
        });
    })->create();
