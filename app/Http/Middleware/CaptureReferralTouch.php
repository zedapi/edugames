<?php

namespace App\Http\Middleware;

use App\Services\Referrals\ReferralService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CaptureReferralTouch
{
    private bool $reported = false;

    public function __construct(
        private readonly ReferralService $referrals,
    ) {}

    /**
     * A `?ref=` on any page counts, not only the short link: the owner's invite text will be
     * pasted with the query string intact as often as it is clicked through `/r/`.
     *
     * Gated on the referral flag alone. Reusing `isCountableSurface()`, as the attribution
     * middleware does, would inherit its bot, ajax, admin and skipped-prefix exclusions and
     * silently drop an invite a real teacher followed.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->referrals->enabled()) {
            try {
                $this->referrals->captureFromQuery($request);
            } catch (Throwable $exception) {
                $this->warnOnce($exception);
            }
        }

        return $next($request);
    }

    private function warnOnce(Throwable $exception): void
    {
        if ($this->reported) {
            return;
        }

        $this->reported = true;

        Log::warning('referral.capture_failed', [
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }
}
