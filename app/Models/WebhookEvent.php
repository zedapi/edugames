<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $provider_id
 * @property string|null $external_event_id
 * @property string $status
 * @property array<string, mixed>|null $payload
 * @property \Illuminate\Support\Carbon|null $processed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read PaymentProvider $provider
 */
class WebhookEvent extends Model
{
    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_IGNORED = 'ignored';

    /**
     * A delivery this platform answered with a refusal, having applied nothing it carried.
     * Deliberately outside {@see self::SETTLED_STATUSES}: the triage surface must keep
     * counting it, and it must still be distinguishable from a handler that died.
     */
    public const STATUS_REFUSED = 'refused';

    /**
     * The statuses that mean the delivery is finished and needs no operator. `received`
     * and `refused` both stay outside it, for opposite reasons.
     */
    public const SETTLED_STATUSES = [self::STATUS_PROCESSED, self::STATUS_IGNORED];

    /**
     * The statuses a later record of the same event may not overwrite with anything but
     * `processed`: a redelivery's entry write would otherwise re-open an answered row.
     */
    public const ANSWERED_STATUSES = [self::STATUS_PROCESSED, self::STATUS_IGNORED, self::STATUS_REFUSED];

    protected $fillable = [
        'provider_id',
        'external_event_id',
        'status',
        'payload',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            // Provider payloads are already scrubbed before they reach this model. They
            // still contain operational evidence, so keep the evidence encrypted at rest
            // as well; the Filament resource and reconciliation code read the decrypted
            // value through this cast after authorization.
            'payload' => 'encrypted:array',
            'processed_at' => 'datetime',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(PaymentProvider::class, 'provider_id');
    }

    /**
     * Every writer builds the key as `<provider>:<event>:<reference…>`, so the event is
     * the second segment for all three rails. Click names its actions by number; the
     * payload is only consulted when the key is absent, which is the branch
     * {@see \App\Services\Billing\WebhookAuditService::record()} takes for a delivery
     * that carried no identifier of its own.
     */
    public function eventName(): string
    {
        $segments = explode(':', (string) $this->external_event_id);
        $event = trim($segments[1] ?? '');

        if ($event === '') {
            $event = trim((string) data_get($this->payload, 'meta.event_name'));
        }

        return $event !== '' ? $event : 'unknown';
    }

    /**
     * A delivery the handler never finished. Every rail writes `received` first and
     * replaces it with a settled status only on a path that answered the delivery, so a
     * row left here is a webhook that failed, was refused, or matched nothing. An
     * unrecognised status counts as unfinished: the permissive reading would hide the
     * delivery this surface exists to show.
     */
    public function isUnprocessed(): bool
    {
        return ! in_array($this->status, self::SETTLED_STATUSES, true);
    }

    /**
     * @param  Builder<WebhookEvent>  $query
     * @return Builder<WebhookEvent>
     */
    public function scopeUnprocessed(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::SETTLED_STATUSES);
    }
}
