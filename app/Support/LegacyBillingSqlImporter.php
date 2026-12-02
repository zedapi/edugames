<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Withdrawal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class LegacyBillingSqlImporter
{
    private const PAYMENT_COLUMNS = [
        'id',
        'user_id',
        'created_by',
        'updated_by',
        'plan_id',
        'amount',
        'method',
        'status',
        'note',
        'created_at',
        'updated_at',
        'provider',
        'external_transaction_id',
    ];

    private const PAYMENT_INTENT_COLUMNS = [
        'id',
        'token',
        'user_id',
        'plan_id',
        'promo_id',
        'promo_code',
        'amount_original',
        'discount_percent',
        'discount_amount',
        'amount_final',
        'status',
        'created_at',
        'expires_at',
        'confirmed_at',
        'payment_id',
    ];

    private const CLICK_COLUMNS = [
        'id',
        'click_trans_id',
        'click_paydoc_id',
        'attempt_trans_id',
        'service_id',
        'merchant_trans_id',
        'merchant_prepare_id',
        'merchant_confirm_id',
        'amount',
        'sign_time',
        'state',
        'created_at',
        'updated_at',
    ];

    private const PAYNET_COLUMNS = [
        'id',
        'service_id',
        'paynet_transaction_id',
        'provider_payment_id',
        'user_id',
        'amount',
        'tariff',
        'state',
        'created_at',
        'updated_at',
    ];

    private const GLOBAL_PAY_COLUMNS = [
        'id',
        'user_id',
        'plan_id',
        'payment_intent_id',
        'payment_record_id',
        'payment_id',
        'payment_uuid',
        'payment_url',
        'amount',
        'currency',
        'provider_status',
        'local_status',
        'status_checked_at',
        'paid_at',
        'webhook_payload',
        'status_payload',
        'note',
        'created_at',
        'updated_at',
    ];

    private const WITHDRAWAL_COLUMNS = [
        'id',
        'amount',
        'description',
        'created_at',
    ];

    private const LEGACY_PLAN_CODES = [
        2 => 'plus',
        3 => 'premium',
        4 => 'vip',
        5 => 'gift',
        6 => 'free',
    ];

    private const PROVIDER_NAMES = [
        'admin_grant' => 'Admin grant',
        'click' => 'Click',
        'paynet' => 'Paynet',
        'global_pay' => 'Global Pay',
        'import_card' => 'Card',
        'import_cash' => 'Cash',
        'import_payme' => 'Payme',
        'import_transfer' => 'Transfer',
        'import_other' => 'Other',
    ];

    private CarbonImmutable $capturedAt;

    private LegacySqlDumpReader $reader;

    public function __construct(
        private readonly string $sqlPath,
        ?CarbonImmutable $capturedAt = null,
    ) {
        $this->capturedAt = $capturedAt ?? CarbonImmutable::now((string) config('app.timezone'));
        $this->reader = new LegacySqlDumpReader($sqlPath);
    }

    public static function make(?string $sqlPath = null): self
    {
        return new self(LegacySqlDumpReader::resolvePath($sqlPath));
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        return $this->analyse()['report'];
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();
        $this->assertApplyReady($analysis['report']);

        return DB::transaction(function () use ($analysis): array {
            $planIds = $this->resolveTargetPlanIds();
            $providerIds = $this->ensureProviders($analysis);
            $intentIds = $this->persistPaymentIntents($analysis['payment_intents'], $planIds, $providerIds);
            $paymentIds = $this->persistPayments($analysis['payments'], $planIds, $providerIds, $intentIds);

            $this->persistTransactions($analysis['payment_transactions'], $providerIds, $paymentIds);
            $this->persistWithdrawals($analysis['withdrawals']);

            return $analysis['report'];
        }, 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyMissing(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();
        $this->assertApplyReady($analysis['report']);

        return DB::transaction(function () use ($analysis): array {
            $planIds = $this->resolveTargetPlanIds();
            $providerIds = $this->ensureProviders($analysis);
            [$intentIds, $intentCounts] = $this->persistPaymentIntents($analysis['payment_intents'], $planIds, $providerIds, true);
            [$paymentIds, $paymentCounts] = $this->persistPayments($analysis['payments'], $planIds, $providerIds, $intentIds, true);
            $transactionCounts = $this->persistTransactions($analysis['payment_transactions'], $providerIds, $paymentIds, true);
            $withdrawalCounts = $this->persistWithdrawals($analysis['withdrawals'], true);

            $report = $analysis['report'];
            $report['payment_intents'] = array_merge($report['payment_intents'], $intentCounts);
            $report['payments'] = array_merge($report['payments'], $paymentCounts);
            $report['payment_transactions'] = array_merge($report['payment_transactions'], $transactionCounts);
            $report['withdrawals'] = array_merge($report['withdrawals'], $withdrawalCounts);

            return $report;
        }, 1);
    }

    /**
     * @return array{
     *     report: array<string, mixed>,
     *     payments: list<array<string, mixed>>,
     *     payment_intents: list<array<string, mixed>>,
     *     payment_transactions: list<array<string, mixed>>,
     *     withdrawals: list<array<string, mixed>>
     * }
     */
    private function analyse(): array
    {
        $this->reader->assertReadable('Legacy billing SQL dump');

        $targetUsers = DB::table('users')->pluck('id')->mapWithKeys(
            fn (mixed $id): array => [(int) $id => true],
        )->all();
        $targetPlans = $this->resolveTargetPlanIds();

        $report = [
            'payments' => [
                'total' => 0,
                'synthetic_paid' => 0,
                'importable' => 0,
            ],
            'payment_intents' => [
                'total' => 0,
                'importable' => 0,
            ],
            'payment_transactions' => [
                'total' => 0,
                'linked_to_payments' => 0,
            ],
            'withdrawals' => [
                'total' => 0,
            ],
            'integrity' => [
                'missing_payment_users' => 0,
                'missing_intent_users' => 0,
            ],
        ];

        $paymentsByLegacyId = [];

        foreach ($this->reader->rows('payments', self::PAYMENT_COLUMNS) as $row) {
            $legacyId = $this->positiveInt($row['id'] ?? null, 'payment ID');
            $userId = $this->positiveInt($row['user_id'] ?? null, 'payment user ID');
            $planCode = $this->resolveLegacyPlanCode($row['plan_id'] ?? null, 'payment');
            $providerCode = $this->providerCodeForPayment(
                (string) ($row['method'] ?? ''),
                (string) ($row['status'] ?? ''),
            );
            $isSynthetic = strtolower(trim((string) ($row['status'] ?? ''))) === 'free';

            $importable = isset($targetUsers[$userId]);

            $report['payments']['total']++;
            $report['payments']['synthetic_paid'] += $isSynthetic ? 1 : 0;
            $report['payments']['importable'] += $importable ? 1 : 0;
            $report['integrity']['missing_payment_users'] += $importable ? 0 : 1;

            $paymentsByLegacyId[$legacyId] = [
                'legacy_id' => $legacyId,
                'public_id' => $this->legacyPublicId('LPAY', $legacyId),
                'user_id' => $userId,
                'plan_code' => $planCode !== 'free' ? $planCode : null,
                'provider_code' => $providerCode,
                'amount_minor' => $isSynthetic ? 0 : $this->toMinor($row['amount'] ?? 0),
                'status' => $this->normalizePaymentStatus((string) ($row['status'] ?? '')),
                'is_synthetic' => $isSynthetic,
                'external_transaction_id' => $this->nullableString($row['external_transaction_id'] ?? null),
                'note' => $this->sanitizeText($row['note'] ?? null),
                'client_ip' => null,
                'geoip_context' => null,
                'refunded_at' => strtolower((string) ($row['status'] ?? '')) === 'refunded'
                    ? $this->nullableDateTime($row['updated_at'] ?? null)
                    : null,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
                'intent_legacy_id' => null,
                'importable' => $importable,
            ];
        }

        if ($paymentsByLegacyId === []) {
            throw new RuntimeException('Legacy SQL dump does not contain payments data.');
        }

        $paymentIntents = [];
        $intentByLegacyPaymentId = [];

        foreach ($this->reader->rows('payment_intents', self::PAYMENT_INTENT_COLUMNS) as $row) {
            $legacyId = $this->positiveInt($row['id'] ?? null, 'payment intent ID');
            $userId = $this->positiveInt($row['user_id'] ?? null, 'payment intent user ID');
            $planCode = $this->resolveLegacyPlanCode($row['plan_id'] ?? null, 'payment intent');
            $linkedPaymentId = $this->nullableInt($row['payment_id'] ?? null);
            $importable = isset($targetUsers[$userId]) && ($planCode === null || isset($targetPlans[$planCode]));

            $report['payment_intents']['total']++;
            $report['payment_intents']['importable'] += $importable ? 1 : 0;
            $report['integrity']['missing_intent_users'] += isset($targetUsers[$userId]) ? 0 : 1;

            if ($linkedPaymentId !== null && isset($paymentsByLegacyId[$linkedPaymentId])) {
                $intentByLegacyPaymentId[$linkedPaymentId] = $legacyId;
            }

            $paymentIntents[] = [
                'legacy_id' => $legacyId,
                'public_id' => $this->legacyPublicId('LINT', $legacyId),
                'user_id' => $userId,
                'plan_code' => $planCode,
                'provider_code' => null,
                'amount_minor' => $this->toMinor($row['amount_final'] ?? 0),
                'status' => $this->normalizeIntentStatus((string) ($row['status'] ?? '')),
                'metadata' => [
                    'source_id' => $legacyId,
                    'source_token' => $this->nullableString($row['token'] ?? null),
                    'promo_id' => $this->nullableInt($row['promo_id'] ?? null),
                    'promo_code' => $this->nullableString($row['promo_code'] ?? null),
                    'amount_original_minor' => $this->toMinor($row['amount_original'] ?? 0),
                    'discount_percent' => max(0, (int) ($row['discount_percent'] ?? 0)),
                    'discount_amount_minor' => $this->toMinor($row['discount_amount'] ?? 0),
                    'source_payment_id' => $linkedPaymentId,
                ],
                'expires_at' => $this->nullableDateTime($row['expires_at'] ?? null),
                'confirmed_at' => $this->nullableDateTime($row['confirmed_at'] ?? null),
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['confirmed_at'] ?? $row['created_at'] ?? null),
                'importable' => $importable,
            ];
        }

        foreach ($intentByLegacyPaymentId as $legacyPaymentId => $legacyIntentId) {
            if (isset($paymentsByLegacyId[$legacyPaymentId])) {
                $paymentsByLegacyId[$legacyPaymentId]['intent_legacy_id'] = $legacyIntentId;
            }
        }

        $paymentTransactions = [];

        foreach ($this->reader->rows('click_shop_transactions', self::CLICK_COLUMNS) as $row) {
            $legacyPaymentId = $this->reliableClickPaymentId($row, $paymentsByLegacyId);
            $report['payment_transactions']['total']++;
            $report['payment_transactions']['linked_to_payments'] += $legacyPaymentId !== null ? 1 : 0;

            $paymentTransactions[] = [
                'provider_code' => 'click',
                'payment_legacy_id' => $legacyPaymentId,
                'external_id' => (string) $this->positiveInt($row['click_trans_id'] ?? null, 'Click transaction ID'),
                'type' => 'charge',
                'status' => $this->normalizeTransactionStatus('click', (string) ($row['state'] ?? '')),
                'amount_minor' => $this->toMinor($row['amount'] ?? 0),
                'idempotency_key' => 'import-click-'.$this->positiveInt($row['id'] ?? null, 'Click legacy row ID'),
                'payload' => [
                    'source_id' => $this->positiveInt($row['id'] ?? null, 'Click legacy row ID'),
                    'click_paydoc_id' => $this->nullableInt($row['click_paydoc_id'] ?? null),
                    'merchant_trans_id' => $this->nullableString($row['merchant_trans_id'] ?? null),
                    'merchant_prepare_id' => $this->nullableInt($row['merchant_prepare_id'] ?? null),
                    'merchant_confirm_id' => $this->nullableInt($row['merchant_confirm_id'] ?? null),
                    'service_id' => $this->nullableInt($row['service_id'] ?? null),
                ],
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ];

            if ($legacyPaymentId !== null && empty($paymentsByLegacyId[$legacyPaymentId]['external_transaction_id'])) {
                $paymentsByLegacyId[$legacyPaymentId]['external_transaction_id'] = (string) $row['click_trans_id'];
            }
        }

        foreach ($this->reader->rows('paynet_transactions', self::PAYNET_COLUMNS) as $row) {
            $legacyPaymentId = $this->reliableExactPaymentId(
                $this->nullableInt($row['provider_payment_id'] ?? null),
                $paymentsByLegacyId,
                'paynet',
            );
            $report['payment_transactions']['total']++;
            $report['payment_transactions']['linked_to_payments'] += $legacyPaymentId !== null ? 1 : 0;

            $paymentTransactions[] = [
                'provider_code' => 'paynet',
                'payment_legacy_id' => $legacyPaymentId,
                'external_id' => (string) $this->positiveInt($row['paynet_transaction_id'] ?? null, 'Paynet transaction ID'),
                'type' => 'charge',
                'status' => $this->normalizeTransactionStatus('paynet', (string) ($row['state'] ?? '')),
                'amount_minor' => $this->toMinor($row['amount'] ?? 0),
                'idempotency_key' => 'import-paynet-'.$this->positiveInt($row['id'] ?? null, 'Paynet legacy row ID'),
                'payload' => [
                    'source_id' => $this->positiveInt($row['id'] ?? null, 'Paynet legacy row ID'),
                    'user_id' => $this->positiveInt($row['user_id'] ?? null, 'Paynet user ID'),
                    'service_id' => $this->nullableInt($row['service_id'] ?? null),
                    'tariff' => $this->nullableString($row['tariff'] ?? null),
                    'provider_payment_id' => $this->nullableInt($row['provider_payment_id'] ?? null),
                ],
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ];
        }

        foreach ($this->reader->rows('global_pay_transactions', self::GLOBAL_PAY_COLUMNS) as $row) {
            $legacyPaymentId = $this->reliableExactPaymentId(
                $this->nullableInt($row['payment_record_id'] ?? null),
                $paymentsByLegacyId,
                'global_pay',
            );
            $externalId = $this->nullableString($row['payment_uuid'] ?? null)
                ?? (string) $this->positiveInt($row['payment_id'] ?? null, 'Global Pay payment ID');

            $report['payment_transactions']['total']++;
            $report['payment_transactions']['linked_to_payments'] += $legacyPaymentId !== null ? 1 : 0;

            $paymentTransactions[] = [
                'provider_code' => 'global_pay',
                'payment_legacy_id' => $legacyPaymentId,
                'external_id' => $externalId,
                'type' => 'charge',
                'status' => $this->normalizeTransactionStatus('global_pay', (string) ($row['local_status'] ?? '')),
                'amount_minor' => $this->toMinor($row['amount'] ?? 0),
                'idempotency_key' => 'import-global-pay-'.$this->positiveInt($row['id'] ?? null, 'Global Pay legacy row ID'),
                'payload' => [
                    'source_id' => $this->positiveInt($row['id'] ?? null, 'Global Pay legacy row ID'),
                    'source_payment_id' => $this->positiveInt($row['payment_id'] ?? null, 'Global Pay payment ID'),
                    'payment_intent_id' => $this->nullableInt($row['payment_intent_id'] ?? null),
                    'payment_record_id' => $this->nullableInt($row['payment_record_id'] ?? null),
                    'payment_url' => $this->nullableString($row['payment_url'] ?? null),
                    'provider_status' => $this->nullableString($row['provider_status'] ?? null),
                    'webhook_payload' => $this->decodeJsonPayload($row['webhook_payload'] ?? null),
                    'status_payload' => $this->decodeJsonPayload($row['status_payload'] ?? null),
                    'note' => $this->sanitizeText($row['note'] ?? null),
                ],
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['updated_at'] ?? null),
            ];
        }

        $withdrawals = [];

        foreach ($this->reader->rows('withdrawals', self::WITHDRAWAL_COLUMNS) as $row) {
            $legacyId = $this->positiveInt($row['id'] ?? null, 'withdrawal ID');
            $report['withdrawals']['total']++;

            $withdrawals[] = [
                'legacy_id' => $legacyId,
                'public_id' => $this->legacyPublicId('LWDR', $legacyId),
                'amount_minor' => $this->toMinor($row['amount'] ?? 0),
                'currency' => 'UZS',
                'status' => Withdrawal::STATUS_PAID,
                'requires_review' => false,
                'destination_type' => Withdrawal::DESTINATION_OTHER,
                'destination_label' => 'Withdrawal',
                'reference' => 'import-withdrawal-'.$legacyId,
                'note' => $this->sanitizeText($row['description'] ?? null),
                'requested_by_id' => null,
                'reviewed_by_id' => null,
                'processed_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'deleted_by_id' => null,
                'deleted_reason' => null,
                'created_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
                'updated_at' => $this->dateTimeOrCaptured($row['created_at'] ?? null),
            ];
        }

        return [
            'report' => $report,
            'payments' => array_values($paymentsByLegacyId),
            'payment_intents' => $paymentIntents,
            'payment_transactions' => $paymentTransactions,
            'withdrawals' => $withdrawals,
        ];
    }

    private function assertSchemaReady(): void
    {
        $contracts = [
            'users' => ['id'],
            'plans' => ['id', 'code'],
            'payment_providers' => ['id', 'code', 'name', 'is_active', 'config'],
            'payment_intents' => [
                'public_id',
                'user_id',
                'plan_id',
                'provider_id',
                'amount_minor',
                'currency',
                'status',
                'metadata',
                'expires_at',
                'confirmed_at',
            ],
            'payments' => [
                'public_id',
                'user_id',
                'plan_id',
                'payment_intent_id',
                'provider_id',
                'amount_minor',
                'currency',
                'status',
                'is_synthetic',
                'refunded_at',
                'external_transaction_id',
                'note',
            ],
            'payment_transactions' => [
                'payment_id',
                'provider_id',
                'external_id',
                'type',
                'idempotency_key',
                'status',
                'amount_minor',
                'payload',
            ],
            'withdrawals' => [
                'public_id',
                'amount_minor',
                'currency',
                'status',
                'requires_review',
                'destination_type',
                'destination_label',
                'reference',
                'note',
                'processed_at',
            ],
        ];

        foreach ($contracts as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new RuntimeException("Target table {$table} is missing its required import contract.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function assertApplyReady(array $report): void
    {
        // Payments are money records: a missing user would silently drop one, so block the apply.
        // Intents are ephemeral checkout attempts; orphaned ones are already skipped by
        // persistPaymentIntents(), so their count is reported but never blocks the import.
        if (($report['integrity']['missing_payment_users'] ?? 0) > 0) {
            throw new RuntimeException('Cannot apply legacy billing import while payment users are missing in the target database.');
        }
    }

    /**
     * @param  array<string, mixed>  $analysis
     * @return array<string, int>
     */
    private function ensureProviders(array $analysis): array
    {
        $codes = [];

        foreach ([$analysis['payments'], $analysis['payment_transactions'], $analysis['payment_intents']] as $rows) {
            foreach ($rows as $row) {
                $code = $row['provider_code'] ?? null;

                if (is_string($code) && $code !== '') {
                    $codes[$code] = true;
                }
            }
        }

        $ids = [];

        foreach (array_keys($codes) as $code) {
            $provider = PaymentProvider::query()->firstOrNew(['code' => $code]);

            // An import names the rails the legacy ledger used; only an operator's
            // `is_active` flip may open one, so an existing row keeps the state the
            // operator left it in and a new one is created closed.
            if (! $provider->exists) {
                $provider->forceFill(['is_active' => false]);
            }

            $provider->forceFill([
                'name' => self::PROVIDER_NAMES[$code] ?? ucwords(str_replace('_', ' ', $code)),
                'config' => ['source' => 'import'],
            ])->save();

            $ids[$code] = (int) $provider->getKey();
        }

        return $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $planIds
     * @param  array<string, int>  $providerIds
     * @return ($onlyMissing is true ? array{0: array<int, int>, 1: array{existing: int, inserted: int}} : array<int, int>)
     */
    private function persistPaymentIntents(array $rows, array $planIds, array $providerIds, bool $onlyMissing = false): array
    {
        $ids = [];
        $counts = ['existing' => 0, 'inserted' => 0];

        foreach ($rows as $row) {
            if (! ($row['importable'] ?? false)) {
                continue;
            }

            $intent = PaymentIntent::query()->firstOrNew([
                'public_id' => (string) $row['public_id'],
            ]);

            if ($onlyMissing && $intent->exists) {
                $ids[(int) $row['legacy_id']] = (int) $intent->getKey();
                $counts['existing']++;

                continue;
            }

            $intent->forceFill([
                'user_id' => (int) $row['user_id'],
                'plan_id' => $this->targetPlanId($planIds, $row['plan_code'] ?? null),
                'subscription_id' => null,
                'provider_id' => $this->targetProviderId($providerIds, $row['provider_code'] ?? null),
                'amount_minor' => (int) $row['amount_minor'],
                'currency' => 'UZS',
                'status' => (string) $row['status'],
                'metadata' => $row['metadata'],
                'expires_at' => $row['expires_at'],
                'confirmed_at' => $row['confirmed_at'],
                'client_ip' => null,
                'geoip_context' => null,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ])->save();

            $ids[(int) $row['legacy_id']] = (int) $intent->getKey();
            $counts['inserted']++;
        }

        return $onlyMissing ? [$ids, $counts] : $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $planIds
     * @param  array<string, int>  $providerIds
     * @param  array<int, int>  $intentIds
     * @return ($onlyMissing is true ? array{0: array<int, int>, 1: array{existing: int, inserted: int}} : array<int, int>)
     */
    private function persistPayments(array $rows, array $planIds, array $providerIds, array $intentIds, bool $onlyMissing = false): array
    {
        $ids = [];
        $counts = ['existing' => 0, 'inserted' => 0];

        foreach ($rows as $row) {
            if (! ($row['importable'] ?? false)) {
                continue;
            }

            $payment = Payment::withTrashed()->firstOrNew([
                'public_id' => (string) $row['public_id'],
            ]);

            if ($onlyMissing && $payment->exists) {
                $ids[(int) $row['legacy_id']] = (int) $payment->getKey();
                $counts['existing']++;

                continue;
            }

            $payment->forceFill([
                'user_id' => (int) $row['user_id'],
                'plan_id' => $this->targetPlanId($planIds, $row['plan_code'] ?? null),
                'subscription_id' => null,
                'payment_intent_id' => $this->targetLegacyId($intentIds, $row['intent_legacy_id'] ?? null),
                'provider_id' => $this->targetProviderId($providerIds, $row['provider_code'] ?? null),
                'amount_minor' => (int) $row['amount_minor'],
                'currency' => 'UZS',
                'status' => (string) $row['status'],
                'is_synthetic' => (bool) $row['is_synthetic'],
                'refunded_at' => $row['refunded_at'],
                'external_transaction_id' => $row['external_transaction_id'],
                'note' => $row['note'],
                'client_ip' => null,
                'geoip_context' => null,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'deleted_at' => null,
            ])->save();

            $ids[(int) $row['legacy_id']] = (int) $payment->getKey();
            $counts['inserted']++;
        }

        return $onlyMissing ? [$ids, $counts] : $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $providerIds
     * @param  array<int, int>  $paymentIds
     */
    private function persistTransactions(array $rows, array $providerIds, array $paymentIds, bool $onlyMissing = false): array
    {
        $counts = ['existing' => 0, 'inserted' => 0];

        foreach ($rows as $row) {
            $providerId = $this->targetProviderId($providerIds, $row['provider_code'] ?? null);

            if ($providerId === null) {
                continue;
            }

            $match = $row['external_id'] !== null
                ? ['provider_id' => $providerId, 'external_id' => (string) $row['external_id']]
                : ['idempotency_key' => (string) $row['idempotency_key']];

            $transaction = PaymentTransaction::query()->firstOrNew($match);

            if ($onlyMissing && $transaction->exists) {
                $counts['existing']++;

                continue;
            }

            $transaction->forceFill([
                'payment_id' => $this->targetLegacyId($paymentIds, $row['payment_legacy_id'] ?? null),
                'provider_id' => $providerId,
                'external_id' => $row['external_id'],
                'type' => (string) $row['type'],
                'idempotency_key' => (string) $row['idempotency_key'],
                'status' => (string) $row['status'],
                'amount_minor' => (int) $row['amount_minor'],
                'payload' => $row['payload'],
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ])->save();
            $counts['inserted']++;
        }

        return $counts;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function persistWithdrawals(array $rows, bool $onlyMissing = false): array
    {
        $counts = ['existing' => 0, 'inserted' => 0];

        foreach ($rows as $row) {
            $withdrawal = Withdrawal::withTrashed()->firstOrNew([
                'public_id' => (string) $row['public_id'],
            ]);

            if ($onlyMissing && $withdrawal->exists) {
                $counts['existing']++;

                continue;
            }

            $withdrawal->forceFill([
                'amount_minor' => (int) $row['amount_minor'],
                'currency' => (string) $row['currency'],
                'status' => (string) $row['status'],
                'requires_review' => (bool) $row['requires_review'],
                'destination_type' => (string) $row['destination_type'],
                'destination_label' => (string) $row['destination_label'],
                'reference' => $row['reference'],
                'note' => $row['note'],
                'requested_by_id' => null,
                'reviewed_by_id' => null,
                'processed_at' => $row['processed_at'],
                'deleted_by_id' => null,
                'deleted_reason' => null,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'deleted_at' => null,
            ])->save();
            $counts['inserted']++;
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    private function resolveTargetPlanIds(): array
    {
        $planIds = DB::table('plans')
            ->whereIn('code', array_values(array_unique(self::LEGACY_PLAN_CODES)))
            ->pluck('id', 'code')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        foreach (array_values(array_unique(self::LEGACY_PLAN_CODES)) as $code) {
            if (! isset($planIds[$code])) {
                throw new RuntimeException("Target plan [{$code}] is missing.");
            }
        }

        return $planIds;
    }

    private function resolveLegacyPlanCode(mixed $value, string $context): ?string
    {
        $legacyPlanId = $this->nullableInt($value);

        if ($legacyPlanId === null) {
            return null;
        }

        if (! isset(self::LEGACY_PLAN_CODES[$legacyPlanId])) {
            throw new RuntimeException("Legacy {$context} contains an unsupported plan ID.");
        }

        return self::LEGACY_PLAN_CODES[$legacyPlanId];
    }

    /**
     * @param  array<int, array<string, mixed>>  $paymentsByLegacyId
     */
    private function reliableClickPaymentId(array $row, array $paymentsByLegacyId): ?int
    {
        $legacyPaymentId = $this->nullableInt($row['merchant_confirm_id'] ?? null);

        if ($legacyPaymentId === null || ! isset($paymentsByLegacyId[$legacyPaymentId])) {
            return null;
        }

        $payment = $paymentsByLegacyId[$legacyPaymentId];

        return ($payment['provider_code'] ?? null) === 'click' && ($payment['importable'] ?? false)
            ? $legacyPaymentId
            : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $paymentsByLegacyId
     */
    private function reliableExactPaymentId(?int $legacyPaymentId, array $paymentsByLegacyId, string $providerCode): ?int
    {
        if ($legacyPaymentId === null || ! isset($paymentsByLegacyId[$legacyPaymentId])) {
            return null;
        }

        $payment = $paymentsByLegacyId[$legacyPaymentId];

        return ($payment['provider_code'] ?? null) === $providerCode && ($payment['importable'] ?? false)
            ? $legacyPaymentId
            : null;
    }

    private function providerCodeForPayment(string $method, string $status): string
    {
        $method = strtolower(trim($method));
        $status = strtolower(trim($status));

        if ($status === 'free' || $method === 'admin') {
            return 'admin_grant';
        }

        return match ($method) {
            'click' => 'click',
            'paynet' => 'paynet',
            'global_pay' => 'global_pay',
            'card' => 'import_card',
            'cash' => 'import_cash',
            'payme' => 'import_payme',
            'transfer' => 'import_transfer',
            default => 'import_other',
        };
    }

    private function normalizePaymentStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            'paid', 'free' => 'paid',
            'pending' => 'pending',
            'failed' => 'failed',
            'refunded' => 'refunded',
            'canceled', 'cancelled' => 'cancelled',
            default => throw new RuntimeException('Legacy payment contains an unsupported status.'),
        };
    }

    private function normalizeIntentStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            'confirmed' => 'paid',
            'pending' => 'pending',
            'expired' => 'expired',
            'cancelled', 'canceled' => 'cancelled',
            default => throw new RuntimeException('Legacy payment intent contains an unsupported status.'),
        };
    }

    private function normalizeTransactionStatus(string $provider, string $status): string
    {
        $provider = strtolower(trim($provider));
        $status = strtolower(trim($status));

        return match ($provider) {
            'click' => match ($status) {
                'confirmed' => 'paid',
                'prepared' => 'pending',
                'cancelled', 'canceled' => 'cancelled',
                'failed' => 'failed',
                default => throw new RuntimeException('Legacy Click transaction contains an unsupported status.'),
            },
            'paynet' => match ($status) {
                'performed' => 'paid',
                'canceled', 'cancelled' => 'cancelled',
                default => throw new RuntimeException('Legacy Paynet transaction contains an unsupported status.'),
            },
            'global_pay' => match ($status) {
                'paid' => 'paid',
                'pending' => 'pending',
                'failed' => 'failed',
                'cancelled', 'canceled' => 'cancelled',
                'expired' => 'expired',
                default => throw new RuntimeException('Legacy Global Pay transaction contains an unsupported status.'),
            },
            default => throw new RuntimeException('Legacy transaction contains an unsupported provider.'),
        };
    }

    private function decodeJsonPayload(mixed $value): mixed
    {
        $payload = $this->nullableString($value);

        if ($payload === null) {
            return null;
        }

        try {
            return json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['raw' => $this->sanitizeText($payload)];
        }
    }

    private function sanitizeText(mixed $value): ?string
    {
        $text = $this->nullableString($value);

        if ($text === null) {
            return null;
        }

        return preg_replace('/\b\d{12,19}\b/', '[redacted]', $text) ?: null;
    }

    private function toMinor(mixed $value): int
    {
        if ($value === null || trim((string) $value) === '') {
            return 0;
        }

        return (int) round((float) $value * 100);
    }

    private function positiveInt(mixed $value, string $label): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if ($integer === false || $integer < 1) {
            throw new RuntimeException("Legacy {$label} is invalid.");
        }

        return $integer;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return $this->positiveInt($value, 'numeric value');
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function nullableDateTime(mixed $value): ?string
    {
        $value = $this->nullableString($value);

        return $value === null
            ? null
            : CarbonImmutable::parse($value, (string) config('app.timezone'))->toDateTimeString();
    }

    private function dateTimeOrCaptured(mixed $value): string
    {
        return $this->nullableDateTime($value) ?? $this->capturedAt->toDateTimeString();
    }

    private function legacyPublicId(string $prefix, int $legacyId): string
    {
        return $prefix.str_pad((string) $legacyId, 22, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, int>  $planIds
     */
    private function targetPlanId(array $planIds, mixed $legacyPlanCode): ?int
    {
        if (! is_string($legacyPlanCode) || $legacyPlanCode === '') {
            return null;
        }

        return $planIds[$legacyPlanCode] ?? null;
    }

    /**
     * @param  array<string, int>  $providerIds
     */
    private function targetProviderId(array $providerIds, mixed $providerCode): ?int
    {
        if (! is_string($providerCode) || $providerCode === '') {
            return null;
        }

        return $providerIds[$providerCode] ?? null;
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function targetLegacyId(array $ids, mixed $legacyId): ?int
    {
        if (! is_int($legacyId) && ! ctype_digit((string) $legacyId)) {
            return null;
        }

        return $ids[(int) $legacyId] ?? null;
    }
}
