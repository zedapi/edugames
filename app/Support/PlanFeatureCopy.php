<?php

namespace App\Support;

use App\Models\PlanFeature;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameSetQuota;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonCatalog;
use Illuminate\Support\Facades\Lang;

final class PlanFeatureCopy
{
    public static function isAccess(PlanFeature $feature): bool
    {
        return in_array($feature->feature_key, (array) config('plans.access_features', []), true);
    }

    public static function isUnlimited(PlanFeature $feature): bool
    {
        return ! self::isAccess($feature) && (bool) $feature->unlimited;
    }

    public static function label(PlanFeature $feature, ?string $planCode): string
    {
        $key = $feature->feature_key;

        if ($feature->unlimited && ! self::isAccess($feature) && Lang::has('pricing.features_unlimited.'.$key)) {
            return (string) __('pricing.features_unlimited.'.$key);
        }

        $group = match (true) {
            $key === LessonAccess::FEATURE_KEY && app(LessonCatalog::class)->opensSection(app()->getLocale()) => 'features_open',
            self::isScoped($feature, $planCode) => 'features_scoped',
            $feature->period === 'monthly' && Lang::has('pricing.features_monthly.'.$key) => 'features_monthly',
            default => 'features',
        };

        return (string) __('pricing.'.$group.'.'.$key, [
            'count' => $feature->unlimited ? '∞' : number_format(max(0, (int) $feature->limit_value), 0, '.', ' '),
            'questions' => self::questionCeiling($planCode),
        ]);
    }

    public static function detail(PlanFeature $feature, ?string $planCode): ?string
    {
        if ($feature->feature_key !== GameSetQuota::FEATURE || self::isScoped($feature, $planCode)) {
            return null;
        }

        return (string) __('pricing.feature_details.game_set_questions', ['count' => self::questionCeiling($planCode)]);
    }

    private static function isScoped(PlanFeature $feature, ?string $planCode): bool
    {
        if ($planCode === null || $planCode === '' || self::isUnlimited($feature)) {
            return false;
        }

        return in_array($feature->feature_key, (array) config('plans.scoped_features.'.$planCode, []), true)
            && Lang::has('pricing.features_scoped.'.$feature->feature_key);
    }

    private static function questionCeiling(?string $planCode): int
    {
        return $planCode === null || $planCode === FreeSubscriptionService::PLAN_CODE
            ? (int) config('games.questions.free_max', 10)
            : (int) config('games.questions.paid_max', 60);
    }
}
