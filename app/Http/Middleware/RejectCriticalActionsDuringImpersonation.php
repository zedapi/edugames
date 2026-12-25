<?php

namespace App\Http\Middleware;

use App\Services\Admin\AdminAuditLogService;
use App\Services\Auth\AdminImpersonationService;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectCriticalActionsDuringImpersonation
{
    public function __construct(
        private readonly AdminImpersonationService $impersonation,
        private readonly AdminAuditLogService $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->impersonation->isActive($request)) {
            return $next($request);
        }

        $this->audit->record(
            $this->impersonation->impersonator($request),
            $request->user(),
            'user.impersonation_critical_action_blocked',
            __('admin.audit.summaries.impersonation_critical_action_blocked'),
            context: [
                'route' => $request->route()?->getName(),
                'method' => $request->method(),
            ],
        );

        // The block itself is the security boundary and never softens; only the way
        // it is reported changes, so a browser lands back on the page it came from
        // with the reason instead of an unbranded framework 403. The key is the one
        // the impersonation banner reads: an error bag no layout renders made a
        // blocked action indistinguishable from a successful one.
        if ($request->expectsJson()) {
            return ApiResponse::error('impersonation_blocked', 'common.impersonation.blocked', 403);
        }

        return back()->with('impersonation_blocked', __('common.impersonation.blocked'));
    }
}
