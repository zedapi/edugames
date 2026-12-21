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

        $counts = Referral::query()
            ->where('referrer_user_id', $user->getKey())
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $qualified = (int) $counts->get(Referral::STATUS_QUALIFIED, 0);
        $code = $this->referrals->codeFor($user);
        $creditRates = $this->referrals->creditRates();

        return view('pages.referrals.invite', [
            'locale' => Localization::normalize($locale) ?? app()->getLocale(),
            'code' => $code,
            'inviteUrl' => url('/r/'.$code),
            'referrals' => $referrals,
            'qualifiedCount' => $qualified,
            'pendingCount' => (int) $counts->get(Referral::STATUS_PENDING, 0),
            'toNextMilestone' => $interval - ($qualified % $interval),
            'plusDays' => max(0, (int) config('edugames.referral.plus_days', 30)),
            'milestoneInterval' => $interval,
            'windowDays' => max(1, (int) config('edugames.referral.window_days', 30)),
            'capPerDay' => max(0, (int) config('edugames.referral.max_qualified_per_day', 10)),
            'capTotal' => max(0, (int) config('edugames.referral.max_qualified_total', 100)),
            'creditRates' => $creditRates,
            'creditFeatures' => implode(
                ', ',
                array_map(fn (string $feature): string => (string) __('referral.feature.'.$feature), array_keys($creditRates)),
            ),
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
