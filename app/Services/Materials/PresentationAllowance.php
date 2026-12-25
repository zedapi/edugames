<?php

namespace App\Services\Materials;

use App\Models\User;
use App\Support\Localization;

/**
 * The presentation allowance and the one place its numbers turn into copy. Every
 * surface that states a presentation limit — the create-page meter, the refusal,
 * the page gate — renders it from the enforcing value read here.
 */
class PresentationAllowance
{
    public const FEATURE = 'presentation';

    public function __construct(private readonly MaterialUsageService $usage) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(User $user): array
    {
        return $this->usage->snapshot($user, self::FEATURE);
    }

    /**
     * Null while the teacher may still build a deck. The page gate and the refusal
     * both read this, so they can never state different numbers.
     *
     * @return array{reason: string, title: string, message: string, renewal: string|null, action: array{label: string, url: string, icon: string}}|null
     */
    public function refusal(User $user): ?array
    {
        $snapshot = $this->snapshot($user);

        if ($snapshot['allowed']) {
            return null;
        }

        $peek = $this->usage->peek($user, self::FEATURE) ?? [];
        $period = $peek['period'] ?? null;
        $limit = (int) ($snapshot['limit'] ?? 0);
        $monthly = $period === 'monthly' && isset($peek['subscription']);
        $renewsAt = $monthly ? $this->usage->nextMonthlyWindowAt($peek['subscription']) : null;

        $reason = $period === 'monthly' ? 'monthly_exhausted' : 'plan_exhausted';

        if ($period === 'lifetime') {
            $reason = 'free_trial_used';
        }

        return [
            'reason' => $reason,
            'title' => (string) __('materials.presentation_gate.title.'.$reason),
            'message' => (string) __('materials.presentation_gate.reason.'.$reason, ['count' => $limit]),
            'renewal' => match (true) {
                ! $monthly => null,
                $renewsAt === null => (string) __('materials.presentation_gate.renews_with_plan'),
                default => (string) __('materials.presentation_gate.renews_on', ['date' => $renewsAt->format('d.m.Y')]),
            },
            'action' => [
                'label' => (string) __('materials.presentation_gate.see_plans'),
                'url' => Localization::path('/pricing'),
                'icon' => 'crown',
            ],
        ];
    }
}
