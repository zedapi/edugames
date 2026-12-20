<?php

namespace App\Http\Controllers\Referrals;

use App\Http\Controllers\Controller;
use App\Services\Referrals\ReferralService;
use App\Support\Localization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReferralLinkController extends Controller
{
    public function __construct(
        private readonly ReferralService $referrals,
    ) {}

    /**
     * Always a redirect to the localized home page, whether the code resolved or not: a 404 on
     * a bad code tells a stranger which codes exist, and one that renders a page would have to
     * be a second home page to maintain.
     */
    public function __invoke(Request $request, string $code): RedirectResponse
    {
        if ($this->referrals->enabled()) {
            $this->referrals->capture($request, $code);
        }

        return redirect()->to(Localization::path('/', Localization::detect($request)));
    }
}
