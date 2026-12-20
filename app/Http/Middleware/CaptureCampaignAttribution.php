<?php

namespace App\Http\Middleware;

use App\Services\Analytics\CampaignAttributionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CaptureCampaignAttribution
{
    private bool $reported = false;

    public function __construct(
        private readonly CampaignAttributionService $attribution,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->attribution->enabled() && RecordVisitorAnalytics::isCountableSurface($request)) {
            try {
                $this->attribution->capture($request);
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

        Log::warning('attribution.capture_failed', [
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }
}
