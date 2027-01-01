<?php

namespace App\Http\Controllers;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Models\FeatureUsage;
use App\Models\OnlineQuizSubject;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\User;
use App\Services\Announcements\AnnouncementService;
use App\Services\Auth\IpLocationService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\SubscriptionQueue;
use App\Services\Games\GameSetQuota;
use App\Services\Materials\MaterialUsageService;
use App\Services\Profile\CountryCatalogService;
use App\Support\OrganizationSupport;
use App\Support\PlanFeatureCopy;
use App\Support\UserProfileData;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly CountryCatalogService $countries,
        private readonly IpLocationService $locations,
        private readonly AnnouncementService $announcements,
    ) {}

    public function show(Request $request): View
    {
        $user = $request->user()->loadMissing('activeSubscription.plan.features');
        $profile = $user->profile()->firstOrCreate(
            [],
            ['display_name' => $user->name],
        );

        $profile->loadMissing('country');
        $user->setRelation('profile', $profile);

        $countryOptions = $this->countries->all();
        $showCountryPrompt = (bool) config('profile.country_prompt.enabled', true)
            && $profile->country_id === null
            && $countryOptions !== [];
        $suggestedCountryId = $showCountryPrompt
            ? $this->suggestedCountryId($request, $countryOptions)
            : null;

        return view('pages.dashboard.ecommerce', [
            'title' => __('navigation.dashboard'),
            ...$this->dashboardViewData($user),
            'dashboardAnnouncement' => $this->announcements->activeFor($user),
            'dashboardCountryPrompt' => $showCountryPrompt ? [
                'open' => true,
                'required' => (bool) config('profile.country_prompt.required', false),
                'currentUserId' => (int) $user->getKey(),
                'selectedCountryId' => $suggestedCountryId,
                'suggestedCountryId' => $suggestedCountryId,
                'countries' => $countryOptions,
                'popularCountryCodes' => ['UZ', 'RU', 'US', 'KZ', 'TR'],
                'saveUrl' => route('api.me.profile.country.update'),
                'labels' => [
                    'title' => __('dashboard.country_prompt_title'),
                    'subtitle' => __('dashboard.country_prompt_subtitle'),
                    'helpTitle' => __('dashboard.country_prompt_helper_title'),
                    'helper' => __('dashboard.country_prompt_helper'),
                    'searchPlaceholder' => __('dashboard.country_prompt_search_placeholder'),
                    'selectedLabel' => __('dashboard.country_prompt_selected_label'),
                    'suggested' => __('dashboard.country_prompt_geoip_suggested'),
                    'emptyTitle' => __('dashboard.country_prompt_empty_title'),
                    'emptyHint' => __('dashboard.country_prompt_empty_hint'),
                    'popularTitle' => __('dashboard.country_prompt_popular'),
                    'allTitle' => __('dashboard.country_prompt_all'),
                    'save' => __('dashboard.country_prompt_save'),
                    'saving' => __('dashboard.country_prompt_saving'),
                    'saveFailed' => __('dashboard.country_prompt_save_failed'),
                    'saved' => __('dashboard.country_prompt_saved'),
                    'unavailable' => __('dashboard.country_prompt_unavailable'),
                    'close' => __('dashboard.country_prompt_close'),
                ],
                'profile' => UserProfileData::toArray($user),
            ] : null,
        ]);
    }

    private function suggestedCountryId(Request $request, array $countryOptions): ?int
    {
        $location = $this->locations->details((string) $request->ip());

        if (($location['is_public'] ?? false) !== true) {
            return null;
        }

        $countryCode = strtoupper(trim((string) ($location['country_code'] ?? '')));

        if (! preg_match('/^[A-Z]{2}$/', $countryCode)) {
            return null;
        }

        foreach ($countryOptions as $country) {
            if (strtoupper((string) ($country['code'] ?? '')) === $countryCode) {
                return (int) $country['id'];
            }
        }

        return null;
    }

    private function dashboardViewData(User $user): array
    {
        $subscription = $user->activeSubscription;
        $plan = $subscription?->plan;
        $periodStart = $subscription?->current_period_starts_at;
        // O-140: the free grant never expires, so its stored period end is not a countdown.
        $openEnded = $plan?->code === FreeSubscriptionService::PLAN_CODE;
        $periodEnd = $openEnded ? null : $subscription?->effectivePeriodEndsAt();
        $chainRows = $subscription ? SubscriptionQueue::displayRows((int) $user->getKey()) : collect();
        $queued = $subscription ? SubscriptionQueue::shownBehind($subscription, $chainRows) : collect();
        $nextPeriod = $queued->first();
        $coverageEnd = $periodEnd ? SubscriptionQueue::coverageEnd($subscription, $chainRows) : null;
        $daysLeft = $coverageEnd
            ? max(0, (int) now()->startOfDay()->diffInDays($coverageEnd->startOfDay(), false))
            : null;
        $periodTotalDays = $periodStart && $periodEnd
            ? max(1, (int) $periodStart->copy()->startOfDay()->diffInDays($periodEnd->copy()->startOfDay(), false))
            : null;
        $periodUsedDays = $periodStart
            ? max(0, (int) $periodStart->copy()->startOfDay()->diffInDays(now()->startOfDay(), false))
            : 0;
        $periodProgress = $periodTotalDays
            ? min(100, max(0, ($periodUsedDays / $periodTotalDays) * 100))
            : 0;
        $features = $plan?->catalogFeatures() ?? collect();
        $currentPeriodStart = $subscription?->current_period_starts_at;
        $subscriptionStart = $subscription?->starts_at;
        $usageRows = $subscription
            ? FeatureUsage::query()
                ->where('subscription_id', $subscription->getKey())
                ->get()
                ->groupBy('feature_key')
            : collect();

        $scopedFeatures = $plan === null
            ? []
            : (array) config('plans.scoped_features.'.$plan->code, []);
        $scopeCount = count(app(GameSetQuota::class)->surfaces());

        $usedByFeature = [];
        $limitByFeature = [];
        foreach ($features as $feature) {
            $anchor = $feature->period === 'lifetime'
                ? ($subscriptionStart ?? $currentPeriodStart)
                : ($subscription ? app(MaterialUsageService::class)->anchorFor($subscription, $feature) : $currentPeriodStart);

            // A scoped feature keeps one row per surface under the same anchor, so
            // the panel sums them; an unscoped one has a single row and the sum
            // equals it. Reading just the first row would under-report by seven.
            $usedByFeature[$feature->feature_key] = (int) ($usageRows->get($feature->feature_key) ?? collect())
                ->filter(fn ($usage): bool => $anchor === null
                    ? $usage->period_starts_at === null
                    : ($usage->period_starts_at !== null && $usage->period_starts_at->equalTo($anchor)))
                ->sum('used_count');

            $limitByFeature[$feature->feature_key] = $feature->unlimited
                ? null
                : max(0, (int) $feature->limit_value)
                    * (in_array($feature->feature_key, $scopedFeatures, true) ? $scopeCount : 1);
        }

        $gamesCount = $user->contentSets()->count();
        $materialsCount = SavedItem::where('user_id', $user->getKey())->count();
        $quizSubjectsCount = OnlineQuizSubject::where('user_id', $user->getKey())->count();
        $totalContentCount = $gamesCount + $materialsCount + $quizSubjectsCount;

        $userName = $user->name ?: $user->username ?: $user->email;
        $hour = now()->timezone('Asia/Tashkent')->hour;
        $greetingKey = match (true) {
            $hour >= 5 && $hour < 11 => 'greeting_morning',
            $hour >= 11 && $hour < 18 => 'greeting_day',
            $hour >= 18 && $hour < 22 => 'greeting_evening',
            default => 'greeting_night',
        };

        // The flag before the query, matching `$joinPending` below and `MenuHelper`: the seat
        // lookup used to run on every authenticated dashboard render while the whole feature
        // was switched off.
        $seat = OrganizationSupport::isEnabled()
            ? OrganizationMember::query()
                ->with('organization:id,uuid,name')
                ->where('held_seat_user_id', $user->getKey())
                ->first()
            : null;

        $joinPending = $seat === null
            && OrganizationSupport::isEnabled()
            && OrganizationJoinRequest::query()
                ->where('user_id', $user->getKey())
                ->where('status', OrganizationJoinRequest::STATUS_PENDING)
                ->exists();

        // The UI half of guard G5: a teacher the school already pays for never sees a
        // personal upgrade CTA, which is the main defence against paying twice.
        $upgradePlan = $seat === null
            ? Plan::query()
                ->where('is_active', true)
                ->where('is_public', true)
                ->where('is_team', false)
                ->where('price_minor', '>', (int) ($plan->price_minor ?? 0))
                ->orderBy('price_minor')
                ->orderBy('sort_order')
                ->first()
            : null;

        return [
            'dashboardUserName' => $userName,
            'dashboardGreeting' => __("dashboard.{$greetingKey}", ['name' => $userName]),
            'dashboardUpgradePlanName' => $upgradePlan?->name,
            'dashboardUpgradePlanCode' => $upgradePlan?->code,
            'dashboardOrganizationSeat' => $seat === null ? null : [
                'id' => (int) $seat->getKey(),
                'name' => (string) ($seat->organization->name ?? ''),
                'organization' => (string) ($seat->organization->uuid ?? ''),
                'status' => $seat->seat_status->value,
                'reserved_until' => $seat->seat_status === SeatStatus::PendingPersonalExpiry
                    ? $periodEnd?->format('d.m.Y')
                    : null,
                'can_leave' => $seat->role !== OrganizationRole::Owner,
            ],
            // Offered to a teacher who holds no seat and no console access anywhere: the
            // join code is how a school without teacher e-mail addresses fills its
            // places. A released membership row must not close this off — the console is
            // already hidden from it, so leaving it here too strands the teacher.
            'dashboardOrganizationJoinOpen' => $seat === null
                && OrganizationSupport::isEnabled()
                && ! $user->holdsOrganizationConsoleSeat()
                && ! $joinPending,
            // Sending the request creates the membership row, which hides the form
            // above; without this the teacher is left with no sign it was ever sent.
            'dashboardOrganizationJoinPending' => $joinPending,
            'dashboardOverviewCards' => [
                [
                    'icon' => 'shield-check',
                    // A seated teacher must read where the plan comes from, or the
                    // hidden upgrade CTA looks like a bug rather than a school benefit.
                    'label' => $seat?->hasLiveSeat() === true
                        ? __('organization.teacher.plan_note')
                        : __('dashboard.current_plan'),
                    'value' => $plan?->name ?: __('dashboard.no_plan'),
                    'tone' => 'text-brand-600 bg-brand-50 ring-brand-100 dark:text-brand-300 dark:bg-brand-500/10 dark:ring-brand-500/20',
                ],
                [
                    'icon' => 'calendar',
                    'label' => $coverageEnd && $coverageEnd->greaterThan($periodEnd) ? __('dashboard.access_left') : __('dashboard.days_left'),
                    'value' => match (true) {
                        $openEnded => __('dashboard.no_expiry'),
                        $daysLeft !== null => __('dashboard.days_count', ['count' => $daysLeft]),
                        default => '—',
                    },
                    'tone' => 'text-success-600 bg-success-50 ring-success-100 dark:text-success-300 dark:bg-success-500/10 dark:ring-success-500/20',
                ],
                [
                    'icon' => 'game',
                    'label' => __('dashboard.games_created'),
                    'value' => number_format($gamesCount, 0, '.', ' '),
                    'href' => route('games.mine', ['locale' => app()->getLocale()]),
                    'tone' => 'text-blue-light-600 bg-blue-light-50 ring-blue-light-100 dark:text-blue-light-300 dark:bg-blue-light-500/10 dark:ring-blue-light-500/20',
                ],
                [
                    'icon' => 'sparkles',
                    'label' => __('dashboard.materials_created'),
                    'value' => number_format($materialsCount, 0, '.', ' '),
                    'tone' => 'text-warning-600 bg-warning-50 ring-warning-100 dark:text-warning-300 dark:bg-warning-500/10 dark:ring-warning-500/20',
                ],
                [
                    'icon' => 'play-circle',
                    'label' => __('dashboard.quiz_subjects'),
                    'value' => number_format($quizSubjectsCount, 0, '.', ' '),
                    'href' => route('games.mine', ['locale' => app()->getLocale(), 'tab' => MyGamesController::TAB_QUIZ]),
                    'tone' => 'text-orange-600 bg-orange-50 ring-orange-100 dark:text-orange-300 dark:bg-orange-500/10 dark:ring-orange-500/20',
                ],
                [
                    'icon' => 'layout-grid',
                    'label' => __('dashboard.total_content'),
                    'value' => number_format($totalContentCount, 0, '.', ' '),
                    'tone' => 'text-brand-600 bg-brand-50 ring-brand-100 dark:text-brand-300 dark:bg-brand-500/10 dark:ring-brand-500/20',
                ],
            ],
            'dashboardSubscriptionCard' => [
                'hasActive' => $periodEnd !== null,
                'validUntilText' => match (true) {
                    $openEnded => __('dashboard.no_expiry'),
                    $periodEnd !== null => __('dashboard.valid_until', ['date' => $periodEnd->format('d.m.Y')]),
                    default => __('dashboard.no_active_subscription'),
                },
                'periodStartText' => $periodStart?->format('d.m.Y'),
                'periodEndText' => $periodEnd?->format('d.m.Y'),
                'periodProgress' => $periodProgress,
                'nextPeriodText' => $nextPeriod ? __($queued->count() > 1 ? 'dashboard.next_period_chain' : 'dashboard.next_period', [
                    'plan' => $nextPeriod->plan?->name ?: __('dashboard.no_plan'),
                    'start' => $nextPeriod->current_period_starts_at?->format('d.m.Y'),
                    'end' => $nextPeriod->effectivePeriodEndsAt()?->format('d.m.Y'),
                    'until' => $coverageEnd?->format('d.m.Y'),
                ]) : null,
            ],
            'dashboardFeatureCards' => $features->map(function ($feature) use ($usedByFeature, $limitByFeature, $plan): array {
                $featureIcons = [
                    'worksheet' => 'article',
                    'math_crossword' => 'calculator',
                    'crossword' => 'dashboard',
                    'topic' => 'book-open',
                    'game_set' => 'layout-grid',
                    'game_free' => 'game',
                    'support' => 'support',
                ];
                $access = PlanFeatureCopy::isAccess($feature);
                $limit = $feature->unlimited
                    ? null
                    : (int) ($limitByFeature[$feature->feature_key] ?? max(0, (int) $feature->limit_value));
                $used = (int) ($usedByFeature[$feature->feature_key] ?? 0);
                $remaining = $limit !== null ? max(0, $limit - $used) : null;
                $usedPercent = $limit ? min(100, ($used / max(1, $limit)) * 100) : 0;
                $remainingPercent = $limit ? max(0, 100 - $usedPercent) : 100;
                $tier = $limit === null
                    ? 'unlimited'
                    : ($remainingPercent <= 10 ? 'critical' : ($remainingPercent <= 30 ? 'warn' : 'ok'));

                return [
                    'icon' => $featureIcons[$feature->feature_key] ?? 'check',
                    'title' => PlanFeatureCopy::label($feature, $plan?->code),
                    'detail' => PlanFeatureCopy::detail($feature, $plan?->code),
                    'unlimited' => $limit === null,
                    'access' => $access,
                    'used' => number_format($used, 0, '.', ' '),
                    'limit' => $limit === null ? null : number_format($limit, 0, '.', ' '),
                    'unlimitedLabel' => __('dashboard.unlimited'),
                    'accessLabel' => __('dashboard.access_included'),
                    'statusLabel' => match (true) {
                        $limit === null => __('dashboard.unlimited'),
                        $remaining === 0 => __('dashboard.status_exhausted'),
                        $tier === 'critical' => __('dashboard.status_critical'),
                        $tier === 'warn' => __('dashboard.status_low'),
                        default => __('dashboard.status_sufficient'),
                    },
                    'statusClass' => match ($tier) {
                        'critical' => 'bg-error-50 text-error-700 dark:bg-error-500/10 dark:text-error-300',
                        'warn' => 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-300',
                        default => 'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-300',
                    },
                    'barPercent' => $remainingPercent,
                    'progressClass' => match ($tier) {
                        'critical' => 'bg-error-500',
                        'warn' => 'bg-warning-500',
                        default => 'bg-success-500',
                    },
                ];
            })->all(),
        ];
    }
}
