<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Billing\PaymentSettlementCalculator;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Support\PaymentCountryInheritance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $plan_id
 * @property int|null $subscription_id
 * @property int|null $organization_subscription_id
 * @property int|null $seats
 * @property int|null $payment_intent_id
 * @property int|null $provider_id
 * @property string $public_id
 * @property PaymentStatus $status
 * @property int $amount_minor
 * @property string $currency
 * @property bool $is_synthetic
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon|null $refunded_at
 * @property \Illuminate\Support\Carbon|null $period_starts_at
 * @property \Illuminate\Support\Carbon|null $period_ends_at
 * @property string|null $external_transaction_id
 * @property string|null $note
 * @property string|null $client_ip
 * @property array<string, mixed>|null $geoip_context
 * @property string|null $country_code
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read User|null $user
 * @property-read Plan|null $plan
 * @property-read Subscription|null $subscription
 * @property-read PaymentIntent|null $intent
 * @property-read OrganizationSubscription|null $organizationSubscription
 * @property-read PaymentProvider|null $provider
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationLicenceEntry> $licenceEntries
 */
class Payment extends Model
{
    use SoftDeletes;

    /**
     * Withdrawals settle exclusively in UZS; the withdrawable balance is derived
     * only from payments in this currency so amounts are never summed across
     * currencies.
     */
    public const WITHDRAWAL_BALANCE_CURRENCY = 'UZS';

    /**
     * Opens the note of money our staff entered for a school's licence; the row of the
     * licence it pays for follows.
     */
    public const LICENCE_ENTRY_NOTE_PREFIX = 'organization-licence-entry:';

    /**
     * The same money entered before a licence had rows: the payment of the first period our
     * staff gave, named by the licence.
     */
    public const LICENCE_GRANT_NOTE_PREFIX = 'organization-grant:licence:';

    private const ENTERED_BY_HAND_NOTES = [self::LICENCE_ENTRY_NOTE_PREFIX, self::LICENCE_GRANT_NOTE_PREFIX];

    private const SETTLED_REFUNDS_SELECT = 'payment_id, SUM(amount_minor) as refunded_minor, SUM(CASE WHEN fee_returned = 1 THEN amount_minor ELSE 0 END) as fee_returned_minor';

    protected $fillable = [
        'public_id',
        'user_id',
        'plan_id',
        'subscription_id',
        'organization_subscription_id',
        'seats',
        'payment_intent_id',
        'provider_id',
        'amount_minor',
        'gross_minor',
        'tax_minor',
        'fee_minor',
        'net_minor',
        'settlement',
        'currency',
        'store_key',
        'status',
        'is_synthetic',
        'paid_at',
        'refunded_at',
        'period_starts_at',
        'period_ends_at',
        'external_transaction_id',
        'note',
        'client_ip',
        'geoip_context',
        'country_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount_minor' => 'integer',
            'gross_minor' => 'integer',
            'tax_minor' => 'integer',
            'fee_minor' => 'integer',
            'net_minor' => 'integer',
            'settlement' => 'array',
            'organization_subscription_id' => 'integer',
            'seats' => 'integer',
            'is_synthetic' => 'boolean',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
            'period_starts_at' => 'datetime',
            'period_ends_at' => 'datetime',
            'geoip_context' => 'array',
        ];
    }

    protected function countryCode(): Attribute
    {
        return Attribute::set(static fn (mixed $value): ?string => PaymentCountryInheritance::code($value));
    }

    protected static function booted(): void
    {
        static::creating(function (self $payment): void {
            if ($payment->country_code !== null) {
                return;
            }

            $payment->country_code = app(PaymentCountryInheritance::class)->inherit(
                $payment->payment_intent_id === null ? null : (int) $payment->payment_intent_id,
                (int) $payment->user_id,
                $payment->geoip_context,
                $payment->client_ip,
            );
        });

        static::saving(function (self $payment): void {
            if (in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::Refunded], true) && $payment->settlement === null) {
                $payment->forceFill(app(PaymentSettlementCalculator::class)->settlePayment($payment));
            }
        });

        static::saving(function (self $payment): void {
            if ($payment->paid_at !== null || $payment->status !== PaymentStatus::Paid) {
                return;
            }

            // An aged paid row saved for an unrelated reason must not be stamped with the
            // current instant: that reopens the seven-day refund window. Only the
            // transition to paid records it; the backfill covers rows that predate it.
            if ($payment->exists && ! $payment->isDirty('status')) {
                return;
            }

            // Backdated inserts (legacy import, admin grant) carry their own created_at;
            // a live transition to paid never does, so it stamps the current instant.
            $payment->paid_at = $payment->exists
                ? $payment->freshTimestamp()
                : ($payment->created_at ?? $payment->freshTimestamp());
        });
    }

    public function scopeWithdrawalBalanceEligible(Builder $query): Builder
    {
        return $query->where(function (Builder $builder): void {
            $builder->where('is_synthetic', false)
                ->orWhereNull('is_synthetic');
        });
    }

    public function scopeWithSettledRefunds(Builder $query): Builder
    {
        $settledRefunds = PaymentTransaction::query()
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::REFUNDED)
            ->groupBy('payment_id')
            ->selectRaw(self::SETTLED_REFUNDS_SELECT);

        return $query->leftJoinSub($settledRefunds, 'settled_refunds', 'settled_refunds.payment_id', '=', 'payments.id');
    }

    public function scopeCapturedForWithdrawalBalance(Builder $query): Builder
    {
        // Withdrawals settle in UZS only, so the balance must never sum
        // amount_minor across currencies (domain-rules: money invariant).
        return $this
            ->scopeWithdrawalBalanceEligible($query)
            ->where('currency', self::WITHDRAWAL_BALANCE_CURRENCY)
            ->where(fn (Builder $builder) => $builder->whereIn('status', ['paid', 'refunded']));
    }

    public function scopeRefundedForWithdrawalBalance(Builder $query): Builder
    {
        return $this
            ->scopeWithdrawalBalanceEligible($query)
            ->where('currency', self::WITHDRAWAL_BALANCE_CURRENCY)
            ->where('status', 'refunded');
    }

    /**
     * A school's captured payment no row of its licence knows, though rows existed by then.
     */
    public function scopePaidAfterFirstRow(Builder $query): Builder
    {
        return $query
            ->where('payments.status', PaymentStatus::Paid->value)
            ->whereDoesntHave('licenceEntries')
            ->whereExists(fn ($first) => $first
                ->selectRaw('1')
                ->from('organization_licence_entries')
                ->whereColumn('organization_licence_entries.organization_subscription_id', 'payments.organization_subscription_id')
                ->whereColumn('organization_licence_entries.created_at', '<', 'payments.paid_at'));
    }

    /**
     * Captured money of a school whose licence part failed and left no row for our staff
     * to decide on. A card order carries the refusal, a bank invoice the audit line of it.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeHeldWithoutRow(Builder $query): Builder
    {
        return $query
            ->where('payments.status', PaymentStatus::Paid->value)
            ->whereNotNull('payments.organization_subscription_id')
            ->whereDoesntHave('licenceEntries')
            ->licenceDeferralRecorded();
    }

    public function scopeLicenceDeferralRecorded(Builder $query): Builder
    {
        return $query->where(fn (Builder $held) => $held
            ->whereHas('intent', fn (Builder $order) => $order->whereNotNull('metadata->licence_activation_error'))
            ->orWhere(fn (Builder $transfer) => $transfer
                ->where('payments.note', 'like', OrganizationInvoiceService::PAYMENT_NOTE_PREFIX.'%')
                ->whereExists(fn ($invoice) => $invoice
                    ->selectRaw('1')
                    ->from('organization_invoices')
                    ->whereColumn('organization_invoices.organization_subscription_id', 'payments.organization_subscription_id')
                    ->whereRaw('organization_invoices.number = SUBSTR(payments.note, ?)', [strlen(OrganizationInvoiceService::PAYMENT_NOTE_PREFIX) + 1])
                    ->whereExists(fn ($audit) => $audit
                        ->selectRaw('1')
                        ->from('organization_audit_logs')
                        ->whereColumn('organization_audit_logs.organization_id', 'organization_invoices.organization_id')
                        ->where('organization_audit_logs.action', 'invoice.licence_activation_deferred')
                        ->whereColumn('organization_audit_logs.context->invoice_id', 'organization_invoices.id')))));
    }

    public function scopeVisibleToOwner(Builder $query): Builder
    {
        // Money entered by hand has no document for the payer, and the page would name a
        // person as the buyer of a school's licence.
        $query->where(fn (Builder $noted) => $noted
            ->whereNull('note')
            ->orWhere(function (Builder $others): void {
                foreach (self::ENTERED_BY_HAND_NOTES as $prefix) {
                    $others->where('note', 'not like', $prefix.'%');
                }
            }));

        return $query->where(fn (Builder $visible) => $visible
            ->where(fn (Builder $shown) => $shown
                ->whereIn('status', PaymentStatus::ownerHistoryValues())
                ->where(fn (Builder $open) => $open
                    ->where('status', '!=', PaymentStatus::Pending->value)
                    ->orWhereDoesntHave('intent', fn (Builder $intent) => $intent->where('expires_at', '<', now()))))
            ->orWhere(fn (Builder $held) => $held
                ->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Expired->value])
                ->whereExists(PaymentIntent::query()->unresolvedRenewal()->whereColumn('payment_intents.id', 'payments.payment_intent_id'))));
    }

    public function historyStatus(): string
    {
        if (in_array($this->status, [PaymentStatus::Pending, PaymentStatus::Expired], true)
            && in_array($this->intent?->status, ['pending', 'expired'], true)
            && data_get($this->intent->metadata, 'renewal_origin') === true) {
            return 'being_checked';
        }

        return $this->status === PaymentStatus::Pending && $this->intent?->expires_at?->isPast()
            ? PaymentStatus::Expired->value
            : $this->status->value;
    }

    public function isEnteredByHand(): bool
    {
        return Str::startsWith(Str::lower((string) $this->note), self::ENTERED_BY_HAND_NOTES);
    }

    public function isSynthetic(): bool
    {
        return (bool) $this->getAttribute('is_synthetic');
    }

    public static function isValidPaymentId(string $paymentId): bool
    {
        return (bool) preg_match('/^PAY-\d{8}-[A-Z0-9]{6,12}$/', $paymentId);
    }

    public static function formatDisplayReference(mixed $date, ?string $publicId, int|string|null $fallback = null): string
    {
        $resolvedDate = $date ? Carbon::parse($date)->timezone(config('app.timezone')) : now()->timezone(config('app.timezone'));
        $rawId = Str::upper(trim((string) $publicId));
        $normalizedId = Str::upper((string) preg_replace('/[^a-z0-9]/i', '', $rawId));

        if (self::isValidPaymentId($rawId)) {
            return $rawId;
        }

        $suffix = self::displayReferenceSuffix($normalizedId, $fallback);

        return 'PAY-'.$resolvedDate->format('Ymd').'-'.$suffix;
    }

    public function displayReference(): string
    {
        return self::formatDisplayReference(
            $this->created_at ?: $this->updated_at,
            $this->public_id,
            $this->getKey(),
        );
    }

    public function receiptFilename(): string
    {
        return 'edugames-receipt-'.$this->displayReference().'.pdf';
    }

    private static function displayReferenceSuffix(string $normalizedId, int|string|null $fallback = null): string
    {
        $seedSource = $normalizedId !== '' ? $normalizedId : (string) ($fallback ?? Str::uuid());
        $seed = substr(hash('sha1', $seedSource), 0, 12);
        $encoded = Str::upper(base_convert($seed, 16, 36));

        return str_pad(substr($encoded, -8), 8, '0', STR_PAD_LEFT);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function organizationSubscription(): BelongsTo
    {
        return $this->belongsTo(OrganizationSubscription::class, 'organization_subscription_id');
    }

    public function licenceEntries(): HasMany
    {
        return $this->hasMany(OrganizationLicenceEntry::class);
    }

    public function intent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class, 'payment_intent_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(PaymentProvider::class, 'provider_id');
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(PaymentReceipt::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(PaymentReceipt::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function feeRetainedMinor(): ?int
    {
        return $this->fee_minor === null ? null : (int) $this->fee_minor - $this->returnedFeeMinor();
    }

    private function returnedFeeMinor(): int
    {
        if ((int) $this->amount_minor <= 0 || (int) ($this->fee_minor ?? 0) === 0) {
            return 0;
        }

        $feeReturnedMinor = (int) ($this->relationLoaded('transactions') ? $this->transactions : $this->transactions()->get())
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::REFUNDED)
            ->where('fee_returned', true)
            ->sum('amount_minor');

        return (int) round($feeReturnedMinor * (int) $this->fee_minor / (int) $this->amount_minor);
    }

    public function netRetainedMinor(): ?int
    {
        if ($this->net_minor === null) {
            return null;
        }

        $refundedMinor = $this->status === PaymentStatus::Refunded
            ? (int) $this->amount_minor
            : ($this->relationLoaded('transactions')
                ? (int) $this->transactions
                    ->where('type', 'refund')
                    ->where('status', RefundGatewayResult::REFUNDED)
                    ->sum('amount_minor')
                : $this->settledRefundMinor());

        if ($refundedMinor <= 0 || (int) $this->amount_minor <= 0) {
            return (int) $this->net_minor;
        }

        $refundable = (int) ($this->gross_minor ?? $this->amount_minor) - (int) ($this->tax_minor ?? 0);

        return (int) $this->net_minor
            - (int) round($refundedMinor * $refundable / (int) $this->amount_minor)
            + $this->returnedFeeMinor();
    }

    /**
     * What the provider has already returned on this charge. A part-refunded charge stays `paid`
     * at its full `amount_minor`, so every reader of the money kept nets this out (SEC-03).
     */
    public function settledRefundMinor(): int
    {
        return (int) $this->transactions()
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::REFUNDED)
            ->sum('amount_minor');
    }

    /**
     * The settled part refunds on charges still counted as captured: a fully refunded charge
     * leaves the balance through its `refunded` status, a part-refunded one only through this.
     *
     * @param  Builder<Payment>|null  $payments
     */
    public static function settledPartialRefundMinor(?Builder $payments = null): int
    {
        $paid = ($payments ? clone $payments : static::query())
            ->capturedForWithdrawalBalance()
            ->where('payments.status', PaymentStatus::Paid->value)
            ->select('payments.id');

        return (int) PaymentTransaction::query()
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::REFUNDED)
            ->whereIn('payment_id', $paid)
            ->sum('amount_minor');
    }

    /**
     * What customers paid less settled refunds, for the readers that aggregate paid rows
     * (O-145, O-178). The query must apply withSettledRefunds().
     */
    public static function retainedAmountSql(): string
    {
        return self::grossRetainedSql();
    }

    public static function netRetainedSql(): string
    {
        return '(COALESCE(payments.net_minor, 0) - '.self::refundCostSql('COALESCE(settled_refunds.refunded_minor, 0)', 'COALESCE(settled_refunds.fee_returned_minor, 0)').')';
    }

    public static function grossRetainedSql(): string
    {
        return self::retainedShareSql('COALESCE(payments.gross_minor, payments.amount_minor)');
    }

    public static function taxRetainedSql(): string
    {
        return self::retainedShareSql('COALESCE(payments.tax_minor, 0)');
    }

    public static function feeRetainedSql(): string
    {
        return '(COALESCE(payments.fee_minor, 0) - '.self::returnedFeeSql('COALESCE(settled_refunds.fee_returned_minor, 0)').')';
    }

    public static function unsettledGrossRetainedSql(): string
    {
        return '(CASE WHEN payments.net_minor IS NULL THEN '.self::grossRetainedSql().' ELSE 0 END)';
    }

    private static function retainedShareSql(string $figure): string
    {
        return '('.$figure.' - ROUND(COALESCE(settled_refunds.refunded_minor, 0) * 1.0 * '.$figure
            .' / CASE WHEN payments.amount_minor > 0 THEN payments.amount_minor ELSE 1 END))';
    }

    public static function fullRefundCostSql(): string
    {
        return '(CASE WHEN payments.net_minor IS NULL THEN 0 ELSE COALESCE(payments.gross_minor, payments.amount_minor) - COALESCE(payments.tax_minor, 0) - '
            .self::returnedFeeSql('COALESCE(settled_refunds.fee_returned_minor, 0)').' END)';
    }

    private static function refundableSql(): string
    {
        return '(CASE WHEN payments.net_minor IS NULL THEN 0 ELSE COALESCE(payments.gross_minor, payments.amount_minor) - COALESCE(payments.tax_minor, 0) END)';
    }

    private static function returnedFeeSql(string $feeReturnedMinorExpression): string
    {
        return 'ROUND('.$feeReturnedMinorExpression.' * 1.0 * COALESCE(payments.fee_minor, 0)'
            .' / CASE WHEN payments.amount_minor > 0 THEN payments.amount_minor ELSE 1 END)';
    }

    public static function netCapturedBalanceMinor(): int
    {
        return max(
            0,
            (int) static::query()->capturedForWithdrawalBalance()->sum(DB::raw('COALESCE(net_minor, 0)'))
            - (int) static::query()->refundedForWithdrawalBalance()->withSettledRefunds()->sum(DB::raw(self::fullRefundCostSql()))
            - self::settledPartialRefundCostMinor(),
        );
    }

    public static function refundCostSql(string $refundedMinorExpression, string $feeReturnedMinorExpression): string
    {
        return '(ROUND('.$refundedMinorExpression.' * 1.0 * '.self::refundableSql()
            .' / CASE WHEN payments.amount_minor > 0 THEN payments.amount_minor ELSE 1 END)'
            .' - (CASE WHEN payments.net_minor IS NULL THEN 0 ELSE '.self::returnedFeeSql($feeReturnedMinorExpression).' END))';
    }

    /**
     * @param  Builder<Payment>|null  $payments
     */
    public static function settledPartialRefundCostMinor(?Builder $payments = null): int
    {
        $settledRefunds = PaymentTransaction::query()
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::REFUNDED)
            ->groupBy('payment_id')
            ->selectRaw(self::SETTLED_REFUNDS_SELECT);

        return (int) ($payments ? clone $payments : static::query())
            ->capturedForWithdrawalBalance()
            ->where('payments.status', PaymentStatus::Paid->value)
            ->joinSub($settledRefunds, 'settled_refunds', 'settled_refunds.payment_id', '=', 'payments.id')
            ->sum(DB::raw(self::refundCostSql('settled_refunds.refunded_minor', 'settled_refunds.fee_returned_minor')));
    }

    public function retainedAmountMinor(): int
    {
        return max(0, (int) $this->amount_minor - $this->settledRefundMinor());
    }

    public function refundRequest(): HasOne
    {
        return $this->hasOne(RefundRequest::class);
    }
}
