<?php

namespace App\Services\Billing\Webhooks;

use App\Enums\PaymentStatus;
use App\Exceptions\Billing\AccountClosedException;
use App\Exceptions\Billing\PromoLimitReachedException;
use App\Exceptions\Billing\UpgradeCreditChangedException;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\WebhookEvent;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentEventRecorder;
use App\Services\Billing\WebhookAuditService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use WeakMap;

class PaynetWebhookService
{
    use DetectsConcurrencyErrors;

    /**
     * The methods that only read. A refusal from one of them is a payer typing the wrong
     * reference at a terminal, not a disagreement about money, so it settles quietly;
     * every other method's refusal is an operator's problem.
     */
    private const LOOKUP_METHODS = ['GetInformation', 'GetStatement', 'ChangePassword'];

    private const STATEMENT_ROW_LIMIT = 5000;

    /**
     * The answers whose delivery the handler already recorded as applied, so the seam that
     * classifies a refusal from the response body skips them.
     *
     * @var WeakMap<JsonResponse, true>
     */
    private WeakMap $applied;

    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly LegacyAmountNormalizer $amounts,
        private readonly LegacyReferenceResolver $resolver,
        private readonly WebhookAuditService $audit,
        private readonly PaymentEventRecorder $events,
        private readonly WebhookSourceGate $source,
    ) {
        $this->applied = new WeakMap;
    }

    public function handle(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->error(null, -32300, 'Only HTTP POST is allowed');
        }

        if (! $this->basicAuthIsValid($request)) {
            // Logged and not recorded: an audit row before authentication would let
            // unauthenticated traffic grow the table. `error` because a rejected
            // credential on a live rail means a rotated secret or a forged caller.
            Log::error('paynet.webhook_rejected', ['reason' => 'basic_auth_failed']);

            return response()
                ->json(['error' => 'Unauthorized'], 401)
                ->header('WWW-Authenticate', 'Basic realm="Paynet"');
        }

        if ($this->source->refuses('paynet', $request->ip())) {
            // The network is the payload: this line is the only detector of a wrong allowlist
            // (checklist step 20), and Paynet's range is derived rather than published (O-130).
            Log::warning('paynet.webhook_rejected', [
                'reason' => 'ip_not_allowed',
                'ip_prefix' => $this->source->network($request->ip()),
            ]);

            return $this->error(null, -32600, 'Invalid Request');
        }

        $rpc = $request->json()->all();
        $id = $rpc['id'] ?? null;
        $auditId = sprintf(
            'paynet:%s:%s',
            strtolower(trim((string) ($rpc['method'] ?? 'unknown'))) ?: 'unknown',
            trim((string) (data_get($rpc, 'params.transactionId') ?? $rpc['id'] ?? '')) ?: 'missing-reference',
        );

        // Recorded before the envelope is judged: a malformed body this rail authenticated
        // is a refusal an operator has to see, and an answer sent above this write leaves
        // no row at all. Only the pre-authentication rejections above stay unrecorded.
        $this->audit->record('paynet', $auditId, $rpc, 'received');

        if (($rpc['jsonrpc'] ?? null) !== '2.0' || ! is_string($rpc['method'] ?? null)) {
            return $this->settle($auditId, $rpc, $this->error($id, -32600, 'Invalid Request'), 'InvalidRequest');
        }

        $params = is_array($rpc['params'] ?? null) ? $rpc['params'] : [];
        if ($serviceError = $this->validateServiceId($id, $params)) {
            return $this->settle($auditId, $rpc, $serviceError, 'ServiceId');
        }

        $response = match ($rpc['method']) {
            'GetInformation' => $this->getInformation($id, $params),
            'PerformTransaction' => $this->performTransaction($id, $params, $request->ip(), $auditId, $rpc),
            'CheckTransaction' => $this->checkTransaction($id, $params),
            'CancelTransaction' => $this->cancelTransaction($id, $params, $auditId, $rpc),
            'GetStatement' => $this->getStatement($id, $params),
            'ChangePassword' => $this->result($id, ['changed' => true]),
            default => $this->error($id, -32601, 'Method not found'),
        };

        return $this->settle($auditId, $rpc, $response, (string) $rpc['method']);
    }

    /**
     * The single seam that classifies what this rail answered. A refusal used to be
     * written as `processed` here whatever the response said, so a delivery this platform
     * declined was stored as one it had applied; the two money-bearing methods wrote
     * nothing at all and left the row at `received`, indistinguishable from a handler
     * that died. Anything the methods already settled themselves keeps that status —
     * {@see WebhookAuditService::record()} refuses to re-open an answered row.
     *
     * @param  array<string, mixed>  $rpc
     */
    private function settle(string $auditId, array $rpc, JsonResponse $response, string $method): JsonResponse
    {
        if (isset($this->applied[$response])) {
            return $response;
        }

        $code = $this->refusalCode($response);

        if ($code === null) {
            if (! in_array($method, ['PerformTransaction', 'CancelTransaction'], true)) {
                $this->audit->record('paynet', $auditId, $rpc, 'processed');
            }

            return $response;
        }

        // A duplicate the protocol expects, and a read-only method's miss, settle quietly.
        if ($code === 201 || in_array($method, self::LOOKUP_METHODS, true)) {
            $this->audit->record('paynet', $auditId, $rpc, WebhookEvent::STATUS_IGNORED);

            return $response;
        }

        $key = $this->audit->eventKey('paynet', $auditId);

        Log::error('paynet.webhook_refused', [
            'reason' => $method,
            'error' => $code,
            'audit_id' => $key,
        ]);

        $this->audit->record('paynet', $auditId, $rpc, WebhookEvent::STATUS_REFUSED);
        $this->events->record(
            PaymentEvent::WEBHOOK_REFUSED_PAYNET,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: 'paynet',
            externalId: $key,
            context: ['reason' => $method, 'error' => $code],
        );

        return $response;
    }

    private function refusalCode(JsonResponse $response): ?int
    {
        $body = $response->getData(true);

        return is_array($body) && isset($body['error']['code']) ? (int) $body['error']['code'] : null;
    }

    /**
     * @param  array<string, mixed>  $rpc
     */
    private function applied(string $auditId, array $rpc, JsonResponse $response): JsonResponse
    {
        $this->audit->record('paynet', $auditId, $rpc, 'processed');
        $this->applied[$response] = true;

        return $response;
    }

    private function getInformation(mixed $id, array $params): JsonResponse
    {
        $rawFields = $this->rawFields($id, $params);
        if ($rawFields instanceof JsonResponse) {
            return $rawFields;
        }

        $resolved = $this->resolver->resolvePaynetInformation($rawFields);
        $fields = $resolved['fields'];
        $user = $resolved['user'];

        if (! $user || $this->checkout->refusesPaynetPayer($user)) {
            return $this->error($id, 302, 'Client not found');
        }

        $amountMajor = 0;
        $tariff = strtolower(trim((string) ($fields['tariff'] ?? '')));
        if ($tariff !== '') {
            $plan = Plan::query()
                ->where('code', $tariff)
                ->where('is_active', true)
                ->where('is_public', true)
                ->first();

            if (! $plan instanceof Plan) {
                return $this->error($id, -32602, 'Invalid params', 'tariff');
            }

            // The amount this rail collects is the tariff button Paynet offers, not the list
            // price: the terminal takes nothing else, and answering the list price here would
            // name a figure the buyer can neither press nor be charged (O-287). A plan with no
            // button is refused rather than quoted at an unpayable price.
            $tariffMinor = $this->checkout->paynetTariffs()->amountMinorFor($plan);

            if ($tariffMinor === null) {
                return $this->error($id, -32602, 'Invalid params', 'tariff');
            }

            $amountMajor = (int) round($tariffMinor / 100);
        }

        $subscription = $user->subscriptions()
            ->grantingAt(now())
            ->outranksFreeAt(now())
            ->orderByDesc('ends_at')
            ->orderByDesc('id')
            ->first();

        return $this->result($id, [
            'status' => '0',
            'timestamp' => now()->toDateTimeString(),
            'fields' => array_merge($fields, [
                'name' => $this->maskedName((string) $user->name),
                // Echo the login only back to a caller that supplied it. Resolved from a
                // payment-intent public id instead, it would disclose whose account it is
                // and defeat the masking on the line above.
                'username' => $resolved['intent'] === null ? (string) $user->username : '',
                'amount' => $amountMajor,
                'subscription_start' => $subscription?->current_period_starts_at?->format('Y-m-d') ?: '',
                'subscription_end' => $subscription?->current_period_ends_at?->format('Y-m-d') ?: '',
            ]),
        ]);
    }

    private function performTransaction(
        mixed $id,
        array $params,
        ?string $ipAddress,
        string $auditId,
        array $rpc,
    ): JsonResponse {
        $transactionId = trim((string) ($params['transactionId'] ?? ''));
        if ($transactionId === '' || ! ctype_digit($transactionId)) {
            return $this->error($id, -32602, 'Invalid params', 'transactionId');
        }

        $amountMinor = $this->amounts->parsePaynetMinor($params['amount'] ?? null);
        if ($amountMinor === null) {
            return $this->error($id, -32602, 'Invalid params', 'amount');
        }

        $rawFields = $this->rawFields($id, $params);
        if ($rawFields instanceof JsonResponse) {
            return $rawFields;
        }

        // One delivery per transaction id at a time: two concurrent deliveries would both pass
        // the check below and each resolve an order before the unique key refused one (SEC-02).
        try {
            return Cache::lock('paynet:perform:'.$transactionId, 30)
                ->block(5, fn (): JsonResponse => $this->performClaimedTransaction($id, $params, $ipAddress, $auditId, $rpc, $transactionId, $amountMinor, $rawFields));
        } catch (LockTimeoutException) {
            return $this->error($id, -32603, 'Internal error');
        } catch (PDOException $exception) {
            if (! $this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            Log::warning('paynet.perform.concurrency_conflict', ['transaction_id' => $transactionId]);

            return $this->error($id, -32603, 'Internal error');
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $rpc
     * @param  array<string, mixed>  $rawFields
     */
    private function performClaimedTransaction(
        mixed $id,
        array $params,
        ?string $ipAddress,
        string $auditId,
        array $rpc,
        string $transactionId,
        int $amountMinor,
        array $rawFields,
    ): JsonResponse {
        // The cache lease can expire while this delivery still waits on a row lock, so the
        // durable claim is the delivery's own audit row, held until the perform commits (QA-01).
        // The provider row is read before the transaction so no snapshot predates that wait.
        $providerId = $this->checkout->resolveProviderRow('paynet')->getKey();

        return DB::transaction(function () use ($id, $params, $ipAddress, $auditId, $rpc, $transactionId, $amountMinor, $rawFields, $providerId): JsonResponse {
            $claimed = WebhookEvent::query()
                ->where('provider_id', $providerId)
                ->where('external_event_id', $this->audit->eventKey('paynet', $auditId))
                ->lockForUpdate()
                ->value('id');

            if ($claimed === null) {
                return $this->error($id, -32603, 'Internal error');
            }

            return $this->performResolvedTransaction($id, $params, $ipAddress, $auditId, $rpc, $transactionId, $amountMinor, $rawFields);
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $rpc
     * @param  array<string, mixed>  $rawFields
     */
    private function performResolvedTransaction(
        mixed $id,
        array $params,
        ?string $ipAddress,
        string $auditId,
        array $rpc,
        string $transactionId,
        int $amountMinor,
        array $rawFields,
    ): JsonResponse {
        // Answered before the order is resolved: the username path creates an intent and a
        // payment, so a replayed id would leave one orphaned pair per delivery (ARCH-03).
        $performed = PaymentTransaction::query()
            ->where('provider_id', $this->checkout->resolveProviderRow('paynet')->getKey())
            ->where('external_id', $transactionId)
            ->lockForUpdate()
            ->exists();

        if ($performed) {
            return $this->error($id, 201, 'Transaction already exists');
        }

        $fields = $this->resolver->normalizePaynetFields($rawFields);
        $intent = $this->resolver->resolvePaynetTransactionIntent($rawFields, $amountMinor, $ipAddress);
        if (! $intent instanceof PaymentIntent || ! $intent->payment) {
            return $this->error($id, 302, 'Client not found');
        }

        if (! $this->checkout->intentMatchesProviderBinding($intent, 'paynet', $this->resolver->paynetBinding($fields))) {
            return $this->error($id, 302, 'Client not found');
        }

        if ((int) $intent->amount_minor !== $amountMinor) {
            return $this->error($id, 413, 'Incorrect amount');
        }

        return DB::transaction(function () use ($id, $transactionId, $intent, $params, $fields, $auditId, $rpc): JsonResponse {
            $provider = $this->checkout->resolveProviderRow('paynet');
            $lockedIntent = PaymentIntent::query()
                ->with(['payment', 'provider'])
                ->whereKey($intent->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $payment = $lockedIntent->payment
                ? Payment::query()->whereKey($lockedIntent->payment->getKey())->lockForUpdate()->firstOrFail()
                : null;
            $existing = PaymentTransaction::query()
                ->where('provider_id', $provider->getKey())
                ->where('external_id', $transactionId)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof PaymentTransaction) {
                return $this->error($id, 201, 'Transaction already exists');
            }

            // The order is settled by a different Paynet transaction: performing this one
            // would file a second paid charge row against one entitlement, so the provider
            // captures money the platform neither grants nor refunds.
            if ($lockedIntent->status === 'paid' || $payment?->status === PaymentStatus::Paid) {
                return $this->error($id, 201, 'Transaction already exists');
            }

            try {
                $confirmedIntent = $this->checkout->confirmPaid($lockedIntent, $transactionId, $this->checkout->safeProviderPayload($params));
            } catch (PromoLimitReachedException|UpgradeCreditChangedException|AccountClosedException) {
                // The promo or upgrade credit on this intent stopped standing between quote
                // time and this confirmation. Refuse to perform the transaction; the order
                // is no longer payable.
                $payment?->forceFill(['status' => PaymentStatus::Cancelled])->save();
                $lockedIntent->forceFill(['status' => 'cancelled'])->save();

                return $this->applied($auditId, $rpc, $this->error($id, 302, 'Client not found'));
            }

            $this->checkout->syncProviderTransaction(
                $confirmedIntent->fresh(['payment', 'provider']),
                'paynet',
                $transactionId,
                'paid',
                $params,
            );
            $this->audit->record('paynet', $auditId, $rpc, 'processed');

            return $this->result($id, [
                'providerTrnId' => $confirmedIntent->payment?->id,
                'timestamp' => now()->toDateTimeString(),
                'fields' => array_merge($fields, [
                    'username' => $fields['username'] ?: (string) $confirmedIntent->user->username,
                ]),
            ]);
        });
    }

    private function checkTransaction(mixed $id, array $params): JsonResponse
    {
        if ($timeError = $this->validateTransactionTime($id, $params)) {
            return $timeError;
        }

        $transaction = $this->transaction($id, $params);
        if ($transaction instanceof JsonResponse) {
            return $transaction;
        }

        $updatedAt = $transaction->updated_at ?: $transaction->created_at;

        return $this->result($id, [
            'transactionState' => $this->transactionState($transaction),
            'timestamp' => optional($updatedAt)->toDateTimeString(),
            'providerTrnId' => $transaction->payment_id,
        ]);
    }

    /**
     * Only a settled charge reports state 1. A reversed payment and any charge row
     * that never reached `paid` both read as not performed, so a reconciliation
     * pass can never see money the platform has already given back as live.
     */
    private function transactionState(PaymentTransaction $transaction): int
    {
        if ($transaction->status === 'cancelled') {
            return 2;
        }

        $paymentStatus = $transaction->payment?->status;
        if ($paymentStatus === PaymentStatus::Refunded || $paymentStatus === PaymentStatus::Cancelled) {
            return 2;
        }

        return $transaction->status === 'paid' ? 1 : 3;
    }

    private function cancelTransaction(mixed $id, array $params, string $auditId, array $rpc): JsonResponse
    {
        $transactionId = trim((string) ($params['transactionId'] ?? ''));
        if ($transactionId === '' || ! ctype_digit($transactionId)) {
            return $this->error($id, -32602, 'Invalid params', 'transactionId');
        }

        if ($timeError = $this->validateTransactionTime($id, $params)) {
            return $timeError;
        }

        return DB::transaction(function () use ($id, $transactionId, $auditId, $rpc): JsonResponse {
            $provider = $this->checkout->resolveProviderRow('paynet');
            $reference = PaymentTransaction::query()
                ->with(['payment.intent'])
                ->where('provider_id', $provider->getKey())
                ->where('external_id', $transactionId)
                ->first();

            if (! $reference instanceof PaymentTransaction) {
                return $this->error($id, 203, 'Transaction not found');
            }

            // Perform's lock order — intent, payment, transaction — so a concurrent Perform
            // retry of this transaction cannot deadlock with its Cancel.
            $intent = $reference->payment?->intent
                ? PaymentIntent::query()->whereKey($reference->payment->payment_intent_id)->lockForUpdate()->firstOrFail()
                : null;
            $payment = $reference->payment
                ? Payment::query()->whereKey($reference->payment->getKey())->lockForUpdate()->firstOrFail()
                : null;
            $transaction = PaymentTransaction::query()
                ->whereKey($reference->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($transaction->status === 'cancelled') {
                $this->audit->record('paynet', $auditId, $rpc, 'processed');

                return $this->result($id, [
                    'providerTrnId' => $transaction->payment_id,
                    'timestamp' => now()->toDateTimeString(),
                    'transactionState' => 2,
                ]);
            }

            if ($payment?->status === PaymentStatus::Refunded) {
                $transaction->forceFill(['status' => 'cancelled'])->save();
                $this->audit->record('paynet', $auditId, $rpc, 'processed');

                return $this->result($id, [
                    'providerTrnId' => $transaction->payment_id,
                    'timestamp' => now()->toDateTimeString(),
                    'transactionState' => 2,
                ]);
            }

            // Nothing is applied here and nothing is reversed: the provider is asking to
            // take back money this platform has already granted access for, which is a
            // disagreement the operator must see, so it settles as a refusal (owner call,
            // 2026-09-11) exactly as the Click rail records its own.
            if ($transaction->status === 'paid' || $payment?->status === PaymentStatus::Paid || $intent?->status === 'paid') {
                return $this->error($id, 501, 'Transactions are forbidden for this payer');
            }

            $transaction->forceFill(['status' => 'cancelled'])->save();
            $payment?->forceFill(['status' => PaymentStatus::Cancelled])->save();
            $intent?->forceFill(['status' => 'cancelled'])->save();
            $this->audit->record('paynet', $auditId, $rpc, 'processed');

            return $this->result($id, [
                'providerTrnId' => $transaction->payment_id,
                'timestamp' => now()->toDateTimeString(),
                'transactionState' => 2,
            ]);
        }, 3);
    }

    private function getStatement(mixed $id, array $params): JsonResponse
    {
        $from = $params['dateFrom'] ?? null;
        $to = $params['dateTo'] ?? null;
        if (! $from || ! $to) {
            return $this->error($id, -32602, 'Invalid params', 'dateFrom/dateTo');
        }

        try {
            $from = Carbon::parse($from)->startOfDay()->toDateTimeString();
            $to = Carbon::parse($to)->endOfDay()->toDateTimeString();
        } catch (\Throwable) {
            return $this->error($id, -32602, 'Invalid params', 'dateFrom/dateTo');
        }

        $provider = $this->checkout->resolveProviderRow('paynet');
        $rows = PaymentTransaction::query()
            ->where('provider_id', $provider->getKey())
            ->where('type', 'charge')
            ->where('status', 'paid')
            // A reversed payment must leave the reconciliation statement whichever path
            // reversed it: the provider deducts a cancelled operation from settlement, so
            // a charge row still reported as performed makes the totals disagree.
            ->whereDoesntHave('payment', function ($query): void {
                $query->whereIn('status', [PaymentStatus::Refunded->value, PaymentStatus::Cancelled->value]);
            })
            ->whereBetween('created_at', [$from, $to])
            ->orderBy('id')
            ->limit(self::STATEMENT_ROW_LIMIT)
            ->get();

        if ($rows->count() === self::STATEMENT_ROW_LIMIT) {
            Log::warning('paynet.statement_row_limit_reached', [
                'from' => $from,
                'to' => $to,
                'limit' => self::STATEMENT_ROW_LIMIT,
            ]);
        }

        return $this->result($id, [
            'statements' => $rows->map(fn (PaymentTransaction $row): array => [
                'amount' => (int) $row->amount_minor,
                'providerTrnId' => $row->payment_id,
                'transactionId' => ctype_digit((string) $row->external_id) ? (int) $row->external_id : $row->external_id,
                'timestamp' => optional($row->created_at)->toDateTimeString(),
            ])->all(),
        ]);
    }

    private function basicAuthIsValid(Request $request): bool
    {
        $username = trim((string) config('edugames.payments.paynet.basic_auth_username'));
        $password = trim((string) config('edugames.payments.paynet.basic_auth_password'));

        if ($username === '' || $password === '') {
            return false;
        }

        return hash_equals($username, (string) $request->getUser())
            && hash_equals($password, (string) $request->getPassword());
    }

    private function validateServiceId(mixed $id, array $params): ?JsonResponse
    {
        $serviceId = trim((string) config('edugames.payments.paynet.service_id'));

        // Fail closed: without a configured merchant service in production the
        // request cannot be bound to this merchant at all.
        if ($serviceId === '') {
            return app()->isProduction() ? $this->error($id, 305, 'Service not found') : null;
        }

        $provided = $params['serviceId'] ?? null;
        if (! is_scalar($provided) || ! hash_equals($serviceId, trim((string) $provided))) {
            return $this->error($id, 305, 'Service not found');
        }

        return null;
    }

    /**
     * The specification names this key `transactionTime` while its own examples send
     * `timestamp`, in three mutually inconsistent formats — one of which carries the
     * `UZT` abbreviation that PHP cannot resolve. Presence is therefore not required and
     * an unresolvable abbreviation is stripped before the second attempt: refusing a
     * cancellation the provider documents would cost money. Only a value that stays
     * unreadable is answered with the date-format code.
     *
     * @param  array<string, mixed>  $params
     */
    private function validateTransactionTime(mixed $id, array $params): ?JsonResponse
    {
        $raw = $params['transactionTime'] ?? $params['timestamp'] ?? null;

        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }

        if (! is_scalar($raw)) {
            return $this->error($id, 414, 'Invalid date format', 'transactionTime');
        }

        foreach ([(string) $raw, trim((string) preg_replace('/\b[A-Z]{3,5}\b/', ' ', (string) $raw))] as $candidate) {
            try {
                Carbon::parse($candidate);

                return null;
            } catch (\Throwable) {
                continue;
            }
        }

        return $this->error($id, 414, 'Invalid date format', 'transactionTime');
    }

    /**
     * First name plus the initial of the rest: enough for the payer to recognise the account
     * at a terminal, not enough for a stranger typing references to learn who holds it.
     */
    private function maskedName(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = array_shift($words);

        if ($first === null) {
            return '';
        }

        return $words === [] ? $first : $first.' '.mb_substr(implode(' ', $words), 0, 1).'.';
    }

    private function rawFields(mixed $id, array $params): array|JsonResponse
    {
        if (! is_array($params['fields'] ?? null)) {
            return $this->error($id, -32602, 'Invalid params', 'fields is required');
        }

        return $params['fields'];
    }

    private function transaction(mixed $id, array $params): PaymentTransaction|JsonResponse
    {
        $transactionId = trim((string) ($params['transactionId'] ?? ''));
        if ($transactionId === '' || ! ctype_digit($transactionId)) {
            return $this->error($id, -32602, 'Invalid params', 'transactionId');
        }

        $transaction = PaymentTransaction::query()
            ->with(['payment.intent'])
            ->where('provider_id', $this->checkout->resolveProviderRow('paynet')->getKey())
            ->where('external_id', $transactionId)
            ->first();

        return $transaction ?: $this->error($id, 203, 'Transaction not found');
    }

    private function result(mixed $id, array $result): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error(mixed $id, int $code, string $message, mixed $data = null): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }

        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error]);
    }
}
