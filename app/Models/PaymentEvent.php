<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * @property int $id
 * @property int|null $provider_id
 * @property int|null $payment_id
 * @property int|null $payment_intent_id
 * @property int|null $subscription_id
 * @property int|null $user_id
 * @property string $event
 * @property string $severity
 * @property int|null $amount_minor
 * @property string|null $external_id
 * @property string|null $request_id
 * @property array<string, mixed>|null $context
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read PaymentProvider|null $provider
 * @property-read Payment|null $payment
 */
class PaymentEvent extends Model
{
    public $timestamps = false;

    /**
     * Money the ledger cannot account for, or a decision that withholds it. Same rule
     * that put the seven keys of O-59 step A at `Log::error`, so the level beside every
     * recorder call matches the row it writes.
     */
    public const SEVERITY_ERROR = 'error';

    /**
     * A decision an operator has to see while the ledger stays whole.
     */
    public const SEVERITY_WARNING = 'warning';

    public const SEVERITIES = [self::SEVERITY_ERROR, self::SEVERITY_WARNING];

    public const REFUND_STALE_PROCESSING = 'billing.refund.stale_processing_detected';

    public const REFUND_PROVIDER_AMOUNT_TRUNCATED = 'billing.refund.provider_amount_truncated';

    public const REFUND_PERIOD_UNRESOLVED = 'billing.refund.period_unresolved';

    public const UPGRADE_CREDIT_WITHHELD = 'billing.checkout.upgrade_credit_withheld';

    public const RENEWAL_PAYMENT_METHOD_OWNER_MISMATCH = 'billing.renewal.payment_method_owner_mismatch';

    public const RENEWAL_STALE_CLAIM_WITH_OPEN_INTENT = 'billing.renewal.stale_claim_with_open_intent';

    public const RENEWAL_FROZEN_AMOUNT_MISSING = 'billing.renewal.frozen_amount_missing';

    public const CARD_CHARGE_UNCONFIRMED = 'billing.card_token.charge_unconfirmed';

    public const CARD_CHARGE_PENDING_STALE = 'billing.card_token.charge_pending_stale';

    public const CARD_CHARGE_NOT_FOUND = 'billing.card_token.charge_not_found';

    public const INVARIANT_VIOLATION = 'billing.invariant.violation';

    public const PRICE_BINDING_DRIFT = 'billing.lemon_squeezy.price_binding_drift';

    public const RENEWAL_CURRENCY_UNEXPECTED = 'billing.lemon_squeezy.renewal_currency_unexpected';

    public const STORE_CURRENCY_MISMATCH = 'billing.lemon_squeezy.store_currency_mismatch';

    public const RENEWAL_AMOUNT_DISCREPANCY = 'billing.lemon_squeezy.renewal_amount_discrepancy';

    public const REFUND_AMOUNT_CLAMPED = 'lemon_squeezy.refund_amount_clamped';

    public const REFUND_UNMATCHED = 'lemon_squeezy.refund_unmatched';

    public const ORDER_UNMATCHED = 'lemon_squeezy.order_unmatched';

    public const PROVIDER_STATE_UNORDERED = 'lemon_squeezy.provider_state_unordered';

    public const PROVIDER_CANCEL_FAILED = 'billing.lemon_squeezy.provider_cancel_failed';

    public const SECOND_RENEWING_SUBSCRIPTION = 'billing.lemon_squeezy.second_renewing_subscription';

    public const LOCAL_TIME_OVERWRITTEN = 'billing.lemon_squeezy.local_time_overwritten';

    public const PAYMENT_DISPUTE = 'lemon_squeezy.payment_dispute';

    public const CHARGE_FOR_CLOSED_ACCOUNT = 'billing.checkout.charge_for_closed_account';

    public const CHARGE_BESIDE_PROVIDER_RENEWAL = 'billing.checkout.charge_beside_provider_renewal';

    public const WEBHOOK_UNSETTLED = 'billing.lemon_squeezy.webhook_unsettled';

    public const DUPLICATE_SUBSCRIPTION_CHARGED = 'billing.lemon_squeezy.duplicate_subscription_charged';

    public const PROVIDER_CALL_FAILED = 'lemon_squeezy.api_call_failed';

    public const PROVIDER_CALL_UNREACHABLE = 'lemon_squeezy.api_call_unreachable';

    public const WEBHOOK_REFUSED_CLICK = 'click.webhook_refused';

    public const WEBHOOK_REFUSED_PAYNET = 'paynet.webhook_refused';

    public const WEBHOOK_REFUSED_LEMON_SQUEEZY = 'lemon_squeezy.webhook_refused';

    public const SUBSCRIPTION_QUEUE_REFLOWED = 'billing.subscription.queue_reflowed';

    public const RENEWAL_PERIOD_REANCHORED = 'billing.renewal.period_reanchored';

    public const PROVIDER_RENEWS_OVER_QUEUED_GRANT = 'lemon_squeezy.renewal_over_queued_grant';

    /**
     * The vocabulary the admin filter offers and the recorder accepts, in the order an
     * operator reads them: the ledger gaps first, then the refusals, then the rail's own
     * failures. Every value is the key of the `Log::` call beside the recorder call, so
     * an alert in `docs/production-operations.md` and a filter here name the same thing.
     */
    public const EVENTS = [
        self::REFUND_STALE_PROCESSING,
        self::REFUND_PROVIDER_AMOUNT_TRUNCATED,
        self::REFUND_AMOUNT_CLAMPED,
        self::REFUND_UNMATCHED,
        self::REFUND_PERIOD_UNRESOLVED,
        self::UPGRADE_CREDIT_WITHHELD,
        self::ORDER_UNMATCHED,
        self::PRICE_BINDING_DRIFT,
        self::RENEWAL_CURRENCY_UNEXPECTED,
        self::STORE_CURRENCY_MISMATCH,
        self::RENEWAL_AMOUNT_DISCREPANCY,
        self::RENEWAL_PAYMENT_METHOD_OWNER_MISMATCH,
        self::RENEWAL_STALE_CLAIM_WITH_OPEN_INTENT,
        self::RENEWAL_FROZEN_AMOUNT_MISSING,
        self::RENEWAL_PERIOD_REANCHORED,
        self::SUBSCRIPTION_QUEUE_REFLOWED,
        self::PROVIDER_RENEWS_OVER_QUEUED_GRANT,
        self::CARD_CHARGE_UNCONFIRMED,
        self::CARD_CHARGE_PENDING_STALE,
        self::CARD_CHARGE_NOT_FOUND,
        self::INVARIANT_VIOLATION,
        self::PROVIDER_STATE_UNORDERED,
        self::WEBHOOK_REFUSED_CLICK,
        self::WEBHOOK_REFUSED_PAYNET,
        self::WEBHOOK_REFUSED_LEMON_SQUEEZY,
        self::PROVIDER_CANCEL_FAILED,
        self::DUPLICATE_SUBSCRIPTION_CHARGED,
        self::PAYMENT_DISPUTE,
        self::SECOND_RENEWING_SUBSCRIPTION,
        self::LOCAL_TIME_OVERWRITTEN,
        self::CHARGE_FOR_CLOSED_ACCOUNT,
        self::CHARGE_BESIDE_PROVIDER_RENEWAL,
        self::WEBHOOK_UNSETTLED,
        self::PROVIDER_CALL_FAILED,
        self::PROVIDER_CALL_UNREACHABLE,
    ];

    protected $fillable = [
        'provider_id',
        'payment_id',
        'payment_intent_id',
        'subscription_id',
        'user_id',
        'event',
        'severity',
        'amount_minor',
        'external_id',
        'request_id',
        'context',
        'created_at',
    ];

    /**
     * Append-only, like `user_audit_logs`: a row is evidence in a money dispute and is
     * never corrected from the panel. Retention deletes through the query builder, which
     * fires no model event, so this refuses the edit a reader can reach and never the
     * scheduled sweep. Narrowing the database grant is the control this cannot be.
     */
    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new RuntimeException('payment_events is append-only: a recorded event cannot be modified.');
        });

        static::deleting(static function (): void {
            throw new RuntimeException('payment_events is append-only: a recorded event is removed only by the retention sweep.');
        });
    }

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'amount_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(PaymentProvider::class, 'provider_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class)->withTrashed();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * An unrecognised stored value reads as the loudest level, never the quietest: the
     * permissive reading would hide the row this table exists to show.
     */
    public function severityLevel(): string
    {
        return $this->severity === self::SEVERITY_WARNING ? self::SEVERITY_WARNING : self::SEVERITY_ERROR;
    }
}
