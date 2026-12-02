<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $ticket_id
 * @property int|null $message_id
 * @property string $purpose
 * @property string $agent_version
 * @property string|null $answered_agent_version
 * @property string|null $knowledge_version
 * @property int $rollout_epoch
 * @property string $status
 * @property int $attempt_no
 * @property string|null $lease_token
 * @property \Illuminate\Support\Carbon|null $lease_expires_at
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property string|null $error_code
 * @property string|null $superseded_reason
 * @property int|null $snapshot_latest_message_id
 * @property string|null $snapshot_message_hash
 * @property int|null $output_message_id
 * @property int|null $adopted_by_message_id
 * @property string|null $action
 * @property string|null $intent
 * @property string|null $risk
 * @property array<string, int|string|null>|null $diagnostics
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read SupportTicket|null $ticket
 * @property-read SupportMessage|null $message
 */
class AiSupportAttempt extends Model
{
    public const PURPOSE_SHADOW = 'shadow_draft';

    public const PURPOSE_LIVE = 'live_answer';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'ticket_id',
        'message_id',
        'purpose',
        'agent_version',
        'answered_agent_version',
        'knowledge_version',
        'rollout_epoch',
        'status',
        'attempt_no',
        'lease_token',
        'lease_expires_at',
        'started_at',
        'finished_at',
        'error_code',
        'superseded_reason',
        'snapshot_latest_message_id',
        'snapshot_message_hash',
        'output_message_id',
        'adopted_by_message_id',
        'action',
        'intent',
        'risk',
        'diagnostics',
    ];

    protected function casts(): array
    {
        return [
            'rollout_epoch' => 'integer',
            'attempt_no' => 'integer',
            'lease_expires_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'diagnostics' => 'array',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(SupportMessage::class, 'message_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiSupportRun::class, 'attempt_id');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_SUPERSEDED, self::STATUS_FAILED], true);
    }
}
