<?php

namespace App\Http\Controllers\Referrals;

use App\Http\Controllers\Controller;
use App\Models\FeatureCredit;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Services\Referrals\ReferralService;
use App\Support\Localization;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ReferralDashboardController extends Controller
{
    public function __construct(
        private readonly ReferralService $referrals,
    ) {}

    public function __invoke(Request $request, string $locale): View
    {
        if (! $this->referrals->enabled()) {
            throw new NotFoundHttpException;
        }

        $user = $request->user();
        $interval = max(1, (int) config('edugames.referral.plus_interval', 5));

        $referrals = Referral::query()
            ->where('referrer_user_id', $user->getKey())
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $qualified = $referrals->where('status', Referral::STATUS_QUALIFIED)->count();

        return view('pages.referrals.invite', [
            'locale' => Localization::normalize($locale) ?? app()->getLocale(),
            'code' => $this->referrals->codeFor($user),
            'inviteUrl' => url('/r/'.$this->referrals->codeFor($user)),
            'referrals' => $referrals,
            'qualifiedCount' => $qualified,
            'pendingCount' => $referrals->where('status', Referral::STATUS_PENDING)->count(),
            'toNextMilestone' => $interval - ($qualified % $interval),
            'plusDays' => max(0, (int) config('edugames.referral.plus_days', 30)),
            'milestoneInterval' => $interval,
            'windowDays' => max(1, (int) config('edugames.referral.window_days', 30)),
            'creditRates' => $this->referrals->creditRates(),
            'credits' => FeatureCredit::query()
                ->where('user_id', $user->getKey())
                ->get()
                ->mapWithKeys(fn (FeatureCredit $row): array => [
                    $row->feature_key => ['earned' => (int) $row->credits, 'remaining' => $row->remaining()],
                ])
                ->all(),
            'rewards' => ReferralReward::query()
                ->where('user_id', $user->getKey())
                ->orderByDesc('granted_at')
                ->limit(50)
                ->get(),
        ]);
    }
}
