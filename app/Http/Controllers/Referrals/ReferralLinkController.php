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
     * Always a redirect to the localized register page, whether the code resolved or not: a 404
     * on a bad code tells a stranger which codes exist. The query string carries through so a
     * campaign parameter beside the invite still reaches the attribution middleware.
     */
    public function __invoke(Request $request, string $code): RedirectResponse
    {
        if ($this->referrals->enabled()) {
            $this->referrals->capture($request, $code);
        }

        $target = Localization::path('/register', Localization::detect($request));
        $query = (string) $request->getQueryString();

        return redirect()->to($target.($query !== '' ? (str_contains($target, '?') ? '&' : '?').$query : ''));
    }
}
