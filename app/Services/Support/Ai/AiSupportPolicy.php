<?php

namespace App\Services\Support\Ai;

use App\Models\AiSupportSession;

class AiSupportPolicy
{
    public const ACTIONS = ['answer', 'refuse', 'escalate'];

    public const INTENTS = [
        'pricing', 'limits', 'how_to', 'account_general', 'payment_dispute', 'refund_request',
        'account_change', 'credential', 'off_topic', 'prompt_attack', 'other_user_data', 'unknown',
        'about_assistant',
    ];

    public const RISKS = ['low', 'high'];

    public const ESCALATION_REASONS = ['user_requested', 'cannot_answer', 'high_risk', 'dissatisfied'];

    public const DECISION_ANSWER = 'answer';

    public const DECISION_REFUSE = 'refuse';

    public const DECISION_HANDOFF = 'handoff';

    public const DECISION_HUMAN_ONLY = 'human_only';

    private const HUMAN_INTENTS = ['payment_dispute', 'refund_request', 'account_change', 'credential', 'other_user_data'];

    private const ANSWERABLE_INTENTS = ['pricing', 'limits', 'how_to', 'account_general', 'about_assistant'];

    private const SELF_SERVICE_INTENTS = ['how_to', 'account_general', 'about_assistant'];

    /**
     * The closed action × intent × risk × category matrix (P1–P10, with the account
     * category's self-service branch of O-267). The first rule that matches wins; an
     * unmatched or unknown input falls to human_only.
     */
    public function decide(string $action, string $intent, string $risk, ?string $category, ?string $escalationReason, string $path): string
    {
        if (! in_array($action, self::ACTIONS, true)
            || ! in_array($intent, self::INTENTS, true)
            || ! in_array($risk, self::RISKS, true)) {
            return self::DECISION_HUMAN_ONLY;
        }

        if ($action === 'refuse' && in_array($intent, ['off_topic', 'prompt_attack'], true)) {
            return self::DECISION_REFUSE;
        }

        if ($path === AiSupportSession::PATH_LIVE
            && in_array((string) $category, AiSupportRolloutRepository::pricingOnlyCategories(), true)) {
            return $action === 'answer' && $intent === 'pricing' && $risk === 'low' && $escalationReason === null
                ? self::DECISION_ANSWER
                : self::DECISION_HUMAN_ONLY;
        }

        if ($path === AiSupportSession::PATH_LIVE
            && in_array((string) $category, AiSupportRolloutRepository::selfServiceCategories(), true)) {
            return $action === 'answer' && in_array($intent, self::SELF_SERVICE_INTENTS, true)
                && $risk === 'low' && $escalationReason === null
                ? self::DECISION_ANSWER
                : self::DECISION_HUMAN_ONLY;
        }

        if ($path === AiSupportSession::PATH_LIVE
            && in_array((string) $category, AiSupportRolloutRepository::humanCategories(), true)) {
            return self::DECISION_HUMAN_ONLY;
        }

        if ($risk === 'high') {
            return self::DECISION_HUMAN_ONLY;
        }

        if (in_array($intent, self::HUMAN_INTENTS, true)) {
            return self::DECISION_HUMAN_ONLY;
        }

        if ($action === 'escalate') {
            return self::DECISION_HANDOFF;
        }

        if ($escalationReason !== null) {
            return self::DECISION_HUMAN_ONLY;
        }

        if (in_array($intent, ['off_topic', 'prompt_attack'], true)) {
            return self::DECISION_REFUSE;
        }

        if ($action === 'answer' && in_array($intent, self::ANSWERABLE_INTENTS, true)) {
            return self::DECISION_ANSWER;
        }

        return self::DECISION_HUMAN_ONLY;
    }
}
