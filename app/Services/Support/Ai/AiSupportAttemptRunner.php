<?php

namespace App\Services\Support\Ai;

use App\Models\AiSupportAttempt;
use App\Models\AiSupportEvalRun;
use App\Models\AiSupportRun;
use App\Models\AiSupportSession;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AiSupportAttemptRunner
{
    private const RETRY_FLOOR_SECONDS = 10;

    public function __construct(
        private readonly AiSupportRolloutRepository $rollout,
        private readonly AiSupportOrchestrator $orchestrator,
        private readonly AiSupportKnowledge $knowledge,
        private readonly AiSupportProviderClient $client,
        private readonly AiSupportResponseValidator $validator,
        private readonly AiSupportPolicy $policy,
        private readonly AiSupportPlanQuery $tools,
        private readonly AiSupportRedactor $redactor,
        private readonly AiSupportBudget $budget,
        private readonly AiSupportPrompt $prompt,
        private readonly SupportTicketService $tickets,
    ) {}

    public function run(int $attemptId): void
    {
        $token = (string) Str::uuid();

        if (! $this->claim($attemptId, $token)) {
            return;
        }

        $deadline = microtime(true) + AiSupportConfig::deadlineSeconds();

        try {
            $this->execute($attemptId, $token, $deadline);
        } catch (Throwable $exception) {
            Log::error('ai_support.attempt_error', ['attempt_id' => $attemptId, 'error' => $exception::class]);
            $this->fail($attemptId, $token, 'internal_error');
        }
    }

    /**
     * Laravel's failed() hook: a dead-lettered attempt that never reached a terminal
     * state is handed to staff now instead of waiting for the sweeper.
     */
    public function failedJob(int $attemptId): void
    {
        $this->terminate($attemptId, null, AiSupportAttempt::STATUS_FAILED, 'job_failed', true);
    }

    public function timedOut(int $attemptId): void
    {
        $this->terminate($attemptId, null, AiSupportAttempt::STATUS_FAILED, 'timeout_sweeper', true);
    }

    private function claim(int $attemptId, string $token): bool
    {
        $now = now();

        return DB::table('ai_support_attempts')
            ->where('id', $attemptId)
            ->where(fn ($query) => $query
                ->where('status', AiSupportAttempt::STATUS_QUEUED)
                ->orWhere(fn ($expired) => $expired
                    ->where('status', AiSupportAttempt::STATUS_RUNNING)
                    ->where('lease_expires_at', '<', $now)))
            ->update([
                'status' => AiSupportAttempt::STATUS_RUNNING,
                'attempt_no' => DB::raw('attempt_no + 1'),
                'lease_token' => $token,
                'lease_expires_at' => $now->copy()->addSeconds(AiSupportConfig::leaseSeconds()),
                'started_at' => $now,
                'updated_at' => $now,
            ]) === 1;
    }

    private function execute(int $attemptId, string $token, float $deadline): void
    {
        $attempt = AiSupportAttempt::query()->findOrFail($attemptId);
        $live = $attempt->purpose === AiSupportAttempt::PURPOSE_LIVE;
        $ticket = SupportTicket::withTrashed()->with('user')->find($attempt->ticket_id);
        $session = $ticket === null ? null : AiSupportSession::query()->where('ticket_id', $ticket->getKey())->first();
        $state = $this->rollout->current();

        if (! $ticket instanceof SupportTicket || $ticket->trashed() || $ticket->isClosed()) {
            $this->supersede($attemptId, $token, 'ticket_closed');

            return;
        }

        if (! $session instanceof AiSupportSession || ! $session->isAiActive()) {
            $this->supersede($attemptId, $token, 'staff_activity');

            return;
        }

        $latest = $this->orchestrator->latestUserMessage($ticket);

        if (! $latest instanceof SupportMessage || (int) $latest->getKey() !== (int) $attempt->message_id) {
            $this->supersede($attemptId, $token, 'new_user_message');

            return;
        }

        if (! $state->atLeast($live ? 'live' : 'shadow') || ! $state->admits((int) $ticket->user_id)) {
            $this->supersede($attemptId, $token, 'mode_off');

            return;
        }

        if ($attempt->rollout_epoch !== $state->epoch) {
            $this->supersede($attemptId, $token, 'epoch_changed');

            return;
        }

        if (! AiSupportConfig::timingChainIsValid() || AiSupportConfig::apiKey() === null
            || ! AiSupportPriceTable::knows(AiSupportConfig::primaryModel())) {
            $this->fail($attemptId, $token, 'config_invalid');

            return;
        }

        if ($this->budget->isOpen()) {
            $this->fail($attemptId, $token, 'circuit_breaker');
            $this->alertBreakerOnce();

            return;
        }

        $conversation = $this->conversation($ticket, (int) $attempt->message_id);

        if (is_string($conversation)) {
            $this->fail($attemptId, $token, $conversation);

            return;
        }

        $snapshotHash = $this->textHash($latest);

        if (! $this->fenced($attemptId, $token, [
            'snapshot_latest_message_id' => $latest->getKey(),
            'snapshot_message_hash' => $snapshotHash,
        ])) {
            return;
        }

        $view = $this->knowledge->current((string) $ticket->locale);

        if (! $this->fenced($attemptId, $token, ['knowledge_version' => $view->version])) {
            return;
        }

        $owner = $ticket->user ?? User::withTrashed()->find($ticket->user_id);

        if (! $owner instanceof User) {
            $this->fail($attemptId, $token, 'owner_missing');

            return;
        }

        $outcome = $this->converse($attempt, $token, $deadline, $view, $conversation, $owner, $state);

        if ($outcome === null) {
            return;
        }

        [$result, $model] = $outcome;

        $decision = $result->isValid()
            ? $this->policy->decide($result->action, $result->intent, $result->risk, (string) $ticket->category, $result->escalationReason, $session->path)
            : AiSupportPolicy::DECISION_HUMAN_ONLY;

        $this->finalWrite($attemptId, $token, (int) $latest->getKey(), $snapshotHash, $result, $decision, $model, $state);
    }

    /**
     * @param  list<array<string, mixed>>  $conversation
     * @return array{0: ValidatedAiResult, 1: string}|null
     */
    private function converse(AiSupportAttempt $attempt, string $token, float $deadline, AiSupportKnowledgeView $view, array $conversation, User $user, AiSupportRolloutState $state): ?array
    {
        $model = AiSupportConfig::primaryModel();
        $registry = $view->registry;
        $retried = false;
        $toolRounds = 0;
        $contactEmail = (string) __('legal.contact_email');

        while (true) {
            $remaining = (int) floor($deadline - microtime(true));

            if ($remaining < 3) {
                $this->fail((int) $attempt->getKey(), $token, 'deadline_exceeded');

                return null;
            }

            $result = $this->client->send($model, $view->text, $conversation, min(AiSupportConfig::callTimeoutSeconds(), $remaining));
            $run = $this->recordRun($attempt, $view->version, $result, $conversation);

            if ($result->failed()) {
                if ($result->retryable() && ! $retried && ($deadline - microtime(true)) >= self::RETRY_FLOOR_SECONDS) {
                    $retried = true;
                    usleep(random_int(200_000, 800_000));
                    $model = $this->fallbackAllowed($state) ? AiSupportConfig::fallbackModel() : $model;

                    continue;
                }

                if ($result->errorCode === ProviderResult::ERROR_4XX) {
                    Log::error('ai_support.provider_4xx', ['attempt_id' => (int) $attempt->getKey(), 'status' => $result->httpStatus, 'model' => $model]);
                }

                $this->fail((int) $attempt->getKey(), $token, (string) $result->errorCode);

                return null;
            }

            if ($result->stopReason === 'refusal') {
                $this->fail((int) $attempt->getKey(), $token, 'refusal');

                return null;
            }

            if ($result->stopReason === 'tool_use') {
                if ($toolRounds >= AiSupportConfig::maxToolRounds()) {
                    $this->fail((int) $attempt->getKey(), $token, 'max_tool_rounds');

                    return null;
                }

                $toolRounds++;
                $toolLog = [];
                $conversation[] = ['role' => 'assistant', 'content' => $result->content];
                $conversation[] = ['role' => 'user', 'content' => $this->toolResults($result->content, $user, $registry, $toolLog)];
                $this->logToolResults($run, $toolLog);

                continue;
            }

            if ($result->stopReason !== 'end_turn') {
                $this->fail((int) $attempt->getKey(), $token, $result->stopReason === 'max_tokens' ? 'max_tokens' : AiSupportResponseValidator::MALFORMED);

                return null;
            }

            return [$this->validator->validate($result->content, $registry, $contactEmail), $model];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $content
     * @param  array<string, list<string>>  $registry
     * @param  list<array<string, mixed>>  $log
     * @return list<array<string, mixed>>
     */
    private function toolResults(array $content, User $user, array &$registry, array &$log): array
    {
        $results = [];

        foreach ($content as $block) {
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }

            $name = (string) ($block['name'] ?? '');
            $input = is_array($block['input'] ?? null) ? $block['input'] : [];
            $output = $this->tools->run($name, $input, $user);
            $log[] = ['tool' => $name, 'input' => $input, 'output' => $output];

            foreach ($this->flatten('tool.'.$name, $output) as $sourceId => $value) {
                $registry[$sourceId] = AiSupportKnowledge::numbersIn($value);
            }

            $results[] = [
                'type' => 'tool_result',
                'tool_use_id' => (string) ($block['id'] ?? ''),
                'content' => json_encode(AiSupportKnowledge::toolResultPayload($name, $output), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ];
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function flatten(string $prefix, array $data): array
    {
        $flat = [];

        foreach ($data as $key => $value) {
            $id = $prefix.'.'.$key;

            if (is_array($value)) {
                $flat += $this->flatten($id, $value);
            } elseif (is_scalar($value)) {
                $flat[$id] = (string) $value;
            }
        }

        return $flat;
    }

    /**
     * The owner's visible thread up to the attempt's message, redacted. An error code
     * instead when any user text holds a secret: then not one byte reaches the provider.
     *
     * @return list<array{role: string, content: string}>|string
     */
    private function conversation(SupportTicket $ticket, int $upToMessageId): array|string
    {
        $messages = SupportMessage::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('type', SupportMessage::TYPE_MESSAGE)
            ->whereNull('deleted_at')
            ->whereIn('sender_role', [SupportMessage::ROLE_USER, SupportMessage::ROLE_ASSISTANT])
            ->where('id', '<=', $upToMessageId)
            ->orderBy('id')
            ->get();

        $turns = [];
        $first = true;

        foreach ($messages as $message) {
            $role = $message->sender_role === SupportMessage::ROLE_USER ? 'user' : 'assistant';
            $text = (string) $message->message;

            if ($role === 'user') {
                $redaction = $this->redactor->inspect($first ? $ticket->subject."\n".$text : $text);

                if ($redaction->blocked) {
                    return (string) $redaction->reason;
                }

                $text = $first
                    ? 'Ticket language: '.$ticket->locale.'. Category chosen by the user: '.$ticket->category.".\nSubject and message:\n".$redaction->text
                    : $redaction->text;
                $first = false;
            }

            if ($turns !== [] && $turns[count($turns) - 1]['role'] === $role) {
                $turns[count($turns) - 1]['content'] .= "\n\n".$text;

                continue;
            }

            $turns[] = ['role' => $role, 'content' => $text];
        }

        if ($turns === [] || $turns[0]['role'] !== 'user' || $turns[count($turns) - 1]['role'] !== 'user') {
            return 'conversation_invalid';
        }

        return $turns;
    }

    private function finalWrite(int $attemptId, string $token, int $messageId, string $snapshotHash, ValidatedAiResult $result, string $decision, string $model, AiSupportRolloutState $state): void
    {
        DB::transaction(function () use ($attemptId, $token, $messageId, $snapshotHash, $result, $decision, $model): void {
            $attempt = AiSupportAttempt::query()->findOrFail($attemptId);
            $ticket = SupportTicket::withTrashed()->lockForUpdate()->find($attempt->ticket_id);

            if (! $ticket instanceof SupportTicket) {
                $this->fenced($attemptId, $token, ['status' => AiSupportAttempt::STATUS_SUPERSEDED, 'superseded_reason' => 'ticket_deleted', 'finished_at' => now()]);

                return;
            }

            $session = $this->orchestrator->lockedSession($ticket);
            $live = $attempt->purpose === AiSupportAttempt::PURPOSE_LIVE;

            $fields = [
                'status' => AiSupportAttempt::STATUS_COMPLETED,
                'finished_at' => now(),
                'answered_agent_version' => $this->prompt->agentVersion($model),
                'action' => $result->isValid() ? $result->action : null,
                'intent' => $result->isValid() ? $result->intent : null,
                'risk' => $result->isValid() ? $result->risk : null,
                'error_code' => $result->errorCode,
                'diagnostics' => json_encode(['decision' => $decision, ...$result->diagnostics], JSON_THROW_ON_ERROR),
            ];

            if (! $this->fenced($attemptId, $token, $fields)) {
                return;
            }

            $reason = $this->recheck($ticket, $session, $messageId, $snapshotHash, $live, $attempt->rollout_epoch);

            if ($reason !== null) {
                DB::table('ai_support_attempts')->where('id', $attemptId)->update([
                    'status' => AiSupportAttempt::STATUS_SUPERSEDED,
                    'superseded_reason' => $reason,
                ]);

                if ($live && in_array($reason, ['mode_off', 'epoch_changed'], true) && $session instanceof AiSupportSession) {
                    $this->orchestrator->handoffLocked($ticket, $session, $reason, null);
                }

                return;
            }

            if (! $session instanceof AiSupportSession) {
                return;
            }

            if (! $live) {
                $note = $this->tickets->appendAssistantMessage($ticket, $this->shadowNote($result, $decision), SupportMessage::TYPE_INTERNAL_NOTE);
                DB::table('ai_support_attempts')->where('id', $attemptId)->update(['output_message_id' => $note->getKey()]);

                return;
            }

            if (! in_array($decision, [AiSupportPolicy::DECISION_ANSWER, AiSupportPolicy::DECISION_REFUSE], true)) {
                $reason = $result->errorCode ?? ($decision === AiSupportPolicy::DECISION_HANDOFF ? 'model_escalated' : 'policy_human_only');
                DB::table('ai_support_attempts')->where('id', $attemptId)->update(['error_code' => $reason]);
                $this->orchestrator->handoffLocked($ticket, $session, $reason, null);

                return;
            }

            $body = $decision === AiSupportPolicy::DECISION_ANSWER
                ? $this->answerBody($result, (string) $ticket->locale)
                : (string) __('support.ai.refuse', [], (string) $ticket->locale);

            if ($session->ai_disclosed_at === null) {
                $this->tickets->appendSystemNotice($ticket, (string) __('support.ai.disclosure', [], (string) $ticket->locale));
            }

            $message = $this->tickets->appendAssistantMessage($ticket, $body);

            $session->forceFill([
                'last_ai_message_at' => now(),
                'ai_disclosed_at' => $session->ai_disclosed_at ?? now(),
                'awaiting_ai_since' => null,
            ])->save();

            DB::table('ai_support_attempts')->where('id', $attemptId)->update(['output_message_id' => $message->getKey()]);
        });
    }

    private function recheck(SupportTicket $ticket, ?AiSupportSession $session, int $messageId, string $snapshotHash, bool $live, int $epoch): ?string
    {
        if ($ticket->trashed()) {
            return 'ticket_deleted';
        }

        if ($ticket->isClosed()) {
            return 'ticket_closed';
        }

        if (! $session instanceof AiSupportSession || ! $session->isAiActive()) {
            return 'staff_activity';
        }

        $latest = $this->orchestrator->latestUserMessage($ticket);

        if (! $latest instanceof SupportMessage || (int) $latest->getKey() !== $messageId) {
            return 'new_user_message';
        }

        if (! hash_equals($snapshotHash, $this->textHash($latest))) {
            return 'message_changed';
        }

        $answeredAfter = SupportMessage::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('type', SupportMessage::TYPE_MESSAGE)
            ->where('sender_role', SupportMessage::ROLE_ASSISTANT)
            ->where('id', '>', $messageId)
            ->exists();

        if ($live && $answeredAfter) {
            return 'already_answered';
        }

        $state = $this->rollout->current();

        if (! $state->atLeast($live ? 'live' : 'shadow')) {
            return 'mode_off';
        }

        if ($state->epoch !== $epoch) {
            return 'epoch_changed';
        }

        return null;
    }

    private function supersede(int $attemptId, string $token, string $reason): void
    {
        $handoff = in_array($reason, ['mode_off', 'epoch_changed'], true);
        $this->terminate($attemptId, $token, AiSupportAttempt::STATUS_SUPERSEDED, $reason, $handoff);
    }

    private function fail(int $attemptId, string $token, string $errorCode): void
    {
        $this->terminate($attemptId, $token, AiSupportAttempt::STATUS_FAILED, $errorCode, true);
    }

    /**
     * Ticket, then session, then the attempt row: the lock order every writer follows.
     * The attempt update is fenced on the lease token (or, for the failed() hook, on a
     * non-terminal status), and the live handoff happens only when that update won.
     */
    private function terminate(int $attemptId, ?string $token, string $status, string $code, bool $handoffLive): void
    {
        DB::transaction(function () use ($attemptId, $token, $status, $code, $handoffLive): void {
            $attempt = AiSupportAttempt::query()->find($attemptId);

            if (! $attempt instanceof AiSupportAttempt) {
                return;
            }

            $ticket = $attempt->ticket_id === null ? null : SupportTicket::withTrashed()->lockForUpdate()->find($attempt->ticket_id);
            $session = $ticket === null ? null : $this->orchestrator->lockedSession($ticket);

            $query = DB::table('ai_support_attempts')->where('id', $attemptId);
            $query = $token === null
                ? $query->whereIn('status', [AiSupportAttempt::STATUS_QUEUED, AiSupportAttempt::STATUS_RUNNING])
                : $query->where('status', AiSupportAttempt::STATUS_RUNNING)->where('lease_token', $token);

            $won = $query->update([
                'status' => $status,
                $status === AiSupportAttempt::STATUS_SUPERSEDED ? 'superseded_reason' : 'error_code' => mb_substr($code, 0, 48),
                'finished_at' => now(),
                'updated_at' => now(),
            ]) === 1;

            if ($won && $handoffLive && $attempt->purpose === AiSupportAttempt::PURPOSE_LIVE
                && $ticket instanceof SupportTicket && $session instanceof AiSupportSession) {
                $this->orchestrator->handoffLocked($ticket, $session, $code, null);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function fenced(int $attemptId, string $token, array $fields): bool
    {
        return DB::table('ai_support_attempts')
            ->where('id', $attemptId)
            ->where('status', AiSupportAttempt::STATUS_RUNNING)
            ->where('lease_token', $token)
            ->update([...$fields, 'updated_at' => now()]) === 1;
    }

    /**
     * @param  list<array<string, mixed>>  $conversation
     */
    private function recordRun(AiSupportAttempt $attempt, string $knowledgeVersion, ProviderResult $result, array $conversation): AiSupportRun
    {
        $usage = $result->usage ?? ProviderUsage::conservativeEstimate(
            (int) ceil(strlen((string) json_encode($conversation)) / 3) + 30_000,
            AiSupportConfig::maxTokens(),
        );
        $cost = AiSupportPriceTable::knows($result->model) ? AiSupportPriceTable::costMicros($result->model, $usage) : 0;

        $run = DB::transaction(function () use ($attempt, $knowledgeVersion, $result, $usage, $cost): AiSupportRun {
            $run = AiSupportRun::query()->create([
                'attempt_id' => $attempt->getKey(),
                'model' => $result->model,
                'agent_version' => $this->prompt->agentVersion($result->model),
                'knowledge_version' => $knowledgeVersion,
                'http_status' => $result->httpStatus,
                'stop_reason' => $result->stopReason === null ? null : mb_substr($result->stopReason, 0, 32),
                'refusal_category' => $result->refusalCategory,
                'error_code' => $result->errorCode,
                'latency_ms' => $result->latencyMs,
                'input_tokens' => $usage->inputTokens,
                'output_tokens' => $usage->outputTokens,
                'cache_read_input_tokens' => $usage->cacheReadTokens,
                'cache_creation_5m_tokens' => $usage->cacheWrite5mTokens,
                'cache_creation_1h_tokens' => $usage->cacheWrite1hTokens,
                'usage_estimated' => $usage->estimated,
                'cost_usd_micros' => $cost,
                'price_table_version' => AiSupportPriceTable::VERSION,
                'output_log' => $this->outputLog($result),
                'created_at' => now(),
            ]);

            $this->budget->record($cost);

            return $run;
        }, 3);

        Log::info('ai_support.run', [
            'attempt_id' => (int) $attempt->getKey(),
            'model' => $result->model,
            'knowledge_version' => $knowledgeVersion,
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'cache_read_tokens' => $usage->cacheReadTokens,
            'cost_usd_micros' => $cost,
            'error_code' => $result->errorCode,
        ]);

        return $run;
    }

    /**
     * Reasoning is never kept; every string goes through the span log masker.
     *
     * @return array<string, mixed>|null
     */
    private function outputLog(ProviderResult $result): ?array
    {
        if ($result->content === []) {
            return null;
        }

        $blocks = [];

        foreach ($result->content as $block) {
            $type = (string) ($block['type'] ?? '');

            $blocks[] = match ($type) {
                'text' => ['type' => 'text', ...$this->loggedText((string) ($block['text'] ?? ''))],
                'tool_use' => [
                    'type' => 'tool_use',
                    'name' => mb_substr((string) ($block['name'] ?? ''), 0, 64),
                    'input' => $this->redactedTree(is_array($block['input'] ?? null) ? $block['input'] : []),
                ],
                'thinking', 'redacted_thinking' => ['type' => 'reasoning'],
                default => ['type' => mb_substr($type, 0, 32)],
            };
        }

        return ['blocks' => $blocks];
    }

    /**
     * @return array<string, mixed>
     */
    private function loggedText(string $text): array
    {
        try {
            $data = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }

        if (! is_array($data)) {
            return ['raw' => $this->redactedText($text)];
        }

        return ['json' => $this->redactedTree($data)];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function redactedTree(array $data): array
    {
        array_walk_recursive($data, function (mixed &$value): void {
            if (is_string($value)) {
                $value = $this->redactedText($value);
            }
        });

        return $data;
    }

    private function redactedText(string $text): string
    {
        return $this->redactor->maskForLog($text);
    }

    /**
     * @param  list<array<string, mixed>>  $toolLog
     */
    private function logToolResults(AiSupportRun $run, array $toolLog): void
    {
        $log = $run->output_log ?? [];
        $log['tool_results'] = $this->redactedTree($toolLog);
        $run->forceFill(['output_log' => $log])->save();
    }

    private function fallbackAllowed(AiSupportRolloutState $state): bool
    {
        $fallback = AiSupportConfig::fallbackModel();

        return $state->fallbackEnabled
            && AiSupportPriceTable::knows($fallback)
            && AiSupportConfig::keyFor($fallback) !== null
            && AiSupportEvalRun::query()
                ->where('agent_version', $this->prompt->agentVersion($fallback))
                ->where('passed', true)
                ->exists();
    }

    private function alertBreakerOnce(): void
    {
        if ($this->budget->claimAlert()) {
            Log::warning('ai_support.circuit_breaker_open', ['budget_usd_micros' => AiSupportConfig::dailyBudgetMicros()]);
        }
    }

    private function answerBody(ValidatedAiResult $result, string $locale): string
    {
        $lines = [$result->answer];

        foreach ($result->links as $link) {
            $lines[] = __('support.ai.links.'.$link, [], $locale).': '.AiSupportLinkCatalog::url($link, $locale);
        }

        return implode("\n", count($lines) > 1 ? [$lines[0], '', ...array_slice($lines, 1)] : $lines);
    }

    private function shadowNote(ValidatedAiResult $result, string $decision): string
    {
        $header = '[AI draft] decision: '.$decision
            .($result->errorCode !== null ? '; flagged: '.$result->errorCode : '')
            .($result->isValid() ? '; intent: '.$result->intent.'; risk: '.$result->risk : '');

        $parts = [$header];

        if ($result->isValid() && $result->answer !== '') {
            $parts[] = $result->answer;
        }

        if ($result->staffSummary !== null && $result->staffSummary !== '') {
            $parts[] = 'Summary: '.$result->staffSummary;
        }

        return implode("\n\n", $parts);
    }

    private function textHash(SupportMessage $message): string
    {
        return hash('sha256', (string) $message->message);
    }
}
