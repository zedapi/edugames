<?php

namespace App\Http\Controllers;

use App\Services\Auth\AdminImpersonationService;
use App\Support\AdminSupport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AdminImpersonationController extends Controller
{
    public function leave(Request $request, AdminImpersonationService $impersonation): RedirectResponse
    {
        if (! $impersonation->isActive($request)) {
            return redirect()->to(AdminSupport::panelUrl());
        }

        $redirectUrl = $impersonation->stop($request);

        return redirect()->to($redirectUrl)
            ->with('status', __('common.impersonation.stopped'));
    }

    /**
     * The panel hands the grant over on its own hostname; this is where it lands on the
     * application host. The token is the whole credential, so the service re-authorises
     * and consumes it — this method adds no check of its own and must add none.
     */
    public function enter(Request $request, string $token, AdminImpersonationService $impersonation): RedirectResponse
    {
        return redirect()->to($impersonation->redeem($request, $token));
    }
}
