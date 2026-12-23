<?php

namespace App\Services\Support\Ai;

use App\Models\AiSupportAttempt;
use App\Models\AiSupportSession;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Support\SupportTicketCreateOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiSupportGate
{
    public const REASON_ENV_OFF = 'env_off';

    public const REASON_MODE_OFF = 'mode_off';

    public const REASON_CONFIG_INVALID = 'config_invalid';

    public const REASON_IMPERSONATION = 'impersonation';

    public const REASON_REFUND = 'refund_category';

    public const REASON_ATTACHMENT = 'attachment';

    public const REASON_PREFILTER = 'prefilter_human_only';

    public const REASON_DAILY_LIMIT = 'daily_limit';

    public const REASON_BREAKER = 'circuit_breaker';

    public const REASON_PERCENTAGE = 'percentage';

    public const REASON_CATEGORY = 'category';

    public const REASON_ERROR = 'gate_error';

    public function __construct(
        private readonly AiSupportRolloutRepository $rollout,
        private readonly AiSupportRedactor $redactor,
        private readonly AiSupportIntentPrefilter $prefilter,
        private readonly AiSupportBudget $budget,
        private readonly AdminImpersonationService $impersonation,
    ) {}

    /**
     * First refusal wins. With the env flag off nothing past the config read runs,
     * so a disabled install costs no query.
     *
     * @param  array<string, mixed>  $data
     */
    public function forCreate(Request $request, User $user, array $data): SupportTicketCreateOptions
    {
        if (! AiSupportConfig::enabled()) {
            return SupportTicketCreateOptions::defaults();
        }

        try {
            return $this->decideCreate($request, $user, $data);
        } catch (Throwable $exception) {
            Log::warning('ai_support.gate_error', ['error' => $exception::class]);

            return SupportTicketCreateOptions::humanOnly(reason: self::REASON_ERROR);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function replyContext(Request $request, User $user, SupportTicket $ticket, array $data): AiReplyContext
    {
        if (! AiSupportConfig::enabled()) {
            return AiReplyContext::ineligible(self::REASON_ENV_OFF);
        }

        try {
            return $this->decideReply($request, $user, $ticket, $data);
        } catch (Throwable $exception) {
            Log::warning('ai_support.gate_error', ['error' => $exception::class]);

            return AiReplyContext::ineligible(self::REASON_ERROR);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function decideCreate(Request $request, User $user, array $data): SupportTicketCreateOptions
    {
        $state = $this->rollout->current();

        if (! $state->atLeast('shadow') || ! $state->admits((int) $user->getKey())) {
            return SupportTicketCreateOptions::defaults();
        }

        $category = (string) ($data['category'] ?? '');
        $text = trim((string) ($data['subject'] ?? '')."\n".(string) ($data['message'] ?? ''));

        $reason = $this->commonRefusal($request, $user, $text, $data['attachments'] ?? [])
            ?? ($category === SupportTicket::CATEGORY_REFUND ? self::REASON_REFUND : null)
            ?? ($this->inPercentage($user, $state) ? null : self::REASON_PERCENTAGE);

        if ($reason !== null) {
            return SupportTicketCreateOptions::humanOnly(reason: $reason);
        }

        if ($state->mode === 'live' && in_array($category, $state->categoriesLive, true)) {
            return new SupportTicketCreateOptions(
                notifyStaff: false,
                aiMode: SupportTicketCreateOptions::AI_MODE_LIVE,
            );
        }

        return new SupportTicketCreateOptions(aiMode: SupportTicketCreateOptions::AI_MODE_SHADOW);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function decideReply(Request $request, User $user, SupportTicket $ticket, array $data): AiReplyContext
    {
        $state = $this->rollout->current();
        $session = AiSupportSession::query()->where('ticket_id', $ticket->getKey())->first();

        if (! $session instanceof AiSupportSession) {
            return AiReplyContext::ineligible(self::REASON_MODE_OFF);
        }

        $required = $session->path === AiSupportSession::PATH_LIVE ? 'live' : 'shadow';

        if (! $state->atLeast($required) || ! $state->admits((int) $user->getKey())) {
            return AiReplyContext::ineligible(self::REASON_MODE_OFF);
        }

        $reason = $this->commonRefusal($request, $user, (string) ($data['message'] ?? ''), $data['attachments'] ?? []);

        if ($reason === null && $session->opened_epoch < $state->epoch) {
            if (! $this->inPercentage($user, $state)) {
                $reason = self::REASON_PERCENTAGE;
            } elseif ($session->path === AiSupportSession::PATH_LIVE
                && ! in_array((string) $ticket->category, $state->categoriesLive, true)) {
                $reason = self::REASON_CATEGORY;
            }
        }

        return $reason === null ? AiReplyContext::eligible() : AiReplyContext::ineligible($reason);
    }

    private function commonRefusal(Request $request, User $user, string $text, mixed $attachments): ?string
    {
        if (! AiSupportConfig::timingChainIsValid() || AiSupportConfig::apiKey() === null
            || ! AiSupportPriceTable::knows(AiSupportConfig::primaryModel())) {
            return self::REASON_CONFIG_INVALID;
        }

        if ($this->impersonation->isActive($request)) {
            return self::REASON_IMPERSONATION;
        }

        if (is_array($attachments) && array_filter($attachments) !== []) {
            return self::REASON_ATTACHMENT;
        }

        $redaction = $this->redactor->inspect($text);

        if ($redaction->blocked) {
            return (string) $redaction->reason;
        }

        if ($this->prefilter->requiresHuman($text)) {
            return self::REASON_PREFILTER;
        }

        if ($this->dailyCount($user) >= AiSupportConfig::dailyUserLimit()) {
            return self::REASON_DAILY_LIMIT;
        }

        if ($this->budget->isOpen()) {
            return self::REASON_BREAKER;
        }

        return null;
    }

    private function dailyCount(User $user): int
    {
        $start = Carbon::now(AiSupportConfig::timezone())->startOfDay()->setTimezone((string) config('app.timezone'));

        return AiSupportAttempt::query()
            ->whereIn('ticket_id', SupportTicket::withTrashed()->select('id')->where('user_id', $user->getKey()))
            ->where('created_at', '>=', $start)
            ->count();
    }

    private function inPercentage(User $user, AiSupportRolloutState $state): bool
    {
        if (in_array((int) $user->getKey(), AiSupportConfig::qaUserIds(), true)) {
            return true;
        }

        $bucket = crc32($user->getKey().'|'.(string) config('ai_support.percentage_salt', 'ai-support')) % 100;

        return $bucket < $state->percentage;
    }
}
