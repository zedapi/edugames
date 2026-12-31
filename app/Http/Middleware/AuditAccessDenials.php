<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuditAccessDenials
{
    private const ACTIONS = [
        403 => 'security.authorization.denied',
        429 => 'security.rate_limit.exceeded',
    ];

    private const MAX_PER_HOUR = 20;

    public function __construct(private readonly UserAuditLogService $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $status = $request->attributes->get('access.denied') === true ? 403 : $response->getStatusCode();
        $action = self::ACTIONS[$status] ?? null;
        $user = $request->user();

        if ($action === null || ! $user instanceof User || ! $this->claim($user, $request, $action)) {
            return;
        }

        $this->audit->recordAction($user, $action, $request, ['result' => 'denied'], $status);
    }

    /**
     * Two limits, because a denial can repeat without a human repeating anything: a
     * banned account is refused on every request it makes, so one row per account per
     * action per route per hour, and at most 20 distinct rows an hour for the account.
     * The first denials of a burst are the ones kept. A cache failure records instead
     * of dropping: a lost authorization denial is the security loss, an extra row is not.
     */
    private function claim(User $user, Request $request, string $action): bool
    {
        $window = now()->format('YmdH');
        $target = $request->route()?->getName() ?? $request->path();
        $seen = 'audit:denials:'.$user->getKey().':'.sha1($action.'|'.$target).':'.$window;
        $ceiling = 'audit:denials:'.$user->getKey().':'.$window;

        try {
            if (! Cache::add($seen, true, now()->addHour())) {
                return false;
            }

            Cache::add($ceiling, 0, now()->addHour());

            return (int) Cache::increment($ceiling) <= self::MAX_PER_HOUR;
        } catch (Throwable) {
            return true;
        }
    }
}
