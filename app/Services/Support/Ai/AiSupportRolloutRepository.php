<?php

namespace App\Services\Support\Ai;

use App\Models\AiSupportRollout;
use App\Models\SupportTicket;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiSupportRolloutRepository
{
    /**
     * Effective state: the deploy-time env ceiling first, so a disabled install never
     * reads the row; then the row itself, uncached. Any read failure is `off`.
     */
    public function current(): AiSupportRolloutState
    {
        if (! AiSupportConfig::enabled()) {
            return AiSupportRolloutState::off();
        }

        try {
            $row = AiSupportRollout::query()->find(1);
        } catch (Throwable $exception) {
            Log::warning('ai_support.rollout_read_failed', ['error' => $exception::class]);

            return AiSupportRolloutState::off();
        }

        if (! $row instanceof AiSupportRollout || ! in_array($row->mode, AiSupportRollout::modes(), true)) {
            return AiSupportRolloutState::off();
        }

        // D-08: before counsel's written approval production serves only the allowlisted
        // test accounts (O-191); with no allowlist it stays off.
        $allowlistOnly = $row->counsel_approved_at === null && app()->environment('production');

        if ($allowlistOnly && AiSupportConfig::qaUserIds() === []) {
            return AiSupportRolloutState::off();
        }

        $categories = array_values(array_filter(
            (array) ($row->categories_live ?? []),
            fn (mixed $category): bool => in_array($category, self::liveCategories(), true),
        ));

        return new AiSupportRolloutState(
            mode: $row->mode,
            percentage: max(0, min(100, (int) $row->percentage)),
            categoriesLive: $categories,
            epoch: (int) $row->rollout_epoch,
            fallbackEnabled: (bool) $row->fallback_enabled,
            counselApproved: $row->counsel_approved_at !== null,
            allowlistOnly: $allowlistOnly,
        );
    }

    /**
     * Categories the live path may ever serve; refund stays with staff, billing only
     * for pricing and account only for the steps a user carries out themselves.
     *
     * @return list<string>
     */
    public static function liveCategories(): array
    {
        return array_values(array_diff(
            SupportTicket::categories(),
            [SupportTicket::CATEGORY_REFUND],
        ));
    }

    /**
     * @return list<string>
     */
    public static function pricingOnlyCategories(): array
    {
        return [SupportTicket::CATEGORY_BILLING];
    }

    /**
     * Categories where only a how-to answer is allowed: the assistant explains the
     * steps the user performs on their own pages and hands every change over.
     *
     * @return list<string>
     */
    public static function selfServiceCategories(): array
    {
        return [SupportTicket::CATEGORY_ACCOUNT];
    }

    /**
     * @return list<string>
     */
    public static function humanCategories(): array
    {
        return [SupportTicket::CATEGORY_BILLING, SupportTicket::CATEGORY_REFUND];
    }
}
