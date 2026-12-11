<?php

namespace App\Http\Middleware;

use App\Support\GuestBinding;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reproduces what `auth` answered on the reader route and the open endpoint before the
 * guest preview took `auth` off them.
 *
 * It has to be middleware, and it has to sit where `auth` sat. `AuthenticatesRequests` is
 * a member of Laravel's middleware priority list, so it is hoisted above
 * `ThrottleRequests`, `SubstituteBindings` and every non-priority middleware including
 * `browser.api`. A controller statement runs after all three, and with the preview flag
 * off that would change production in three ways: an unknown book id would answer 404
 * instead of 401, a POST without the browser headers would answer 403/406/415 instead of
 * 401, and a guest would spend the per-IP `library.read`/`library.open` buckets that
 * signed-in readers on the same address share.
 *
 * Throwing `AuthenticationException` rather than redirecting by hand is deliberate: the
 * framework already owns the `/{locale}/login` path, the admin-host branch of
 * `redirectGuestsTo`, and the JSON 401.
 *
 * The flag-off decision never looks at the book. `previewPages()` is also null for a
 * paid, unpublished or page-less title, and those must stay 404/403 — not a login wall.
 */
class EnsureLibraryPreviewViewer
{
    /**
     * 365 days, the same lifetime `RecordVisitorAnalytics` issues. Never `hash()`, which
     * mints a 400-day cookie on every call.
     */
    private const BINDING_LIFETIME_MINUTES = 365 * 24 * 60;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null) {
            return $next($request);
        }

        if (! (bool) config('edugames.library.guest_preview.enabled', false)) {
            throw new AuthenticationException;
        }

        // The durable binding the daily cap reads is issued here, by this feature's own
        // flag. `RecordVisitorAnalytics` issues one too, but only while the analytics
        // cookie flag is on — and it never runs on this route today, because `auth`
        // refuses first. Leaving the dependency would let an unrelated analytics flag
        // refuse every guest preview (`unbound_behaviour` defaults to refuse).
        if ($this->shouldIssueBinding($request)) {
            GuestBinding::ensureIssued($request->session(), self::BINDING_LIFETIME_MINUTES);
        }

        return $next($request);
    }

    private function shouldIssueBinding(Request $request): bool
    {
        return $request->isMethod('GET')
            && ! $request->ajax()
            && ! $request->expectsJson()
            && $request->hasSession()
            && ! RecordVisitorAnalytics::isBotAgent($request->userAgent());
    }
}
