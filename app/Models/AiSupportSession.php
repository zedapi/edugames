<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $ticket_id
 * @property string $path
 * @property string $state
 * @property int $turns
 * @property int $opened_epoch
 * @property string|null $terminal_reason
 * @property \Illuminate\Support\Carbon|null $last_ai_message_at
 * @property \Illuminate\Support\Carbon|null $staff_notified_at
 * @property \Illuminate\Support\Carbon|null $awaiting_ai_since
 * @property \Illuminate\Support\Carbon|null $handoff_at
 * @property \Illuminate\Support\Carbon|null $human_owned_notice_at
 * @property \Illuminate\Support\Carbon|null $ai_disclosed_at
 * @property-read SupportTicket $ticket
 */
class AiSupportSession extends Model
{
    public const PATH_HUMAN_ONLY = 'human-only';

    public const PATH_SHADOW = 'shadow';

    public const PATH_LIVE = 'live-eligible';

    public const STATE_AI_ACTIVE = 'ai_active';

    public const STATE_RESOLVED_BY_AI = 'resolved_by_ai';

    public const STATE_HUMAN_OWNED = 'human_owned';

    public const STATE_CLOSED = 'closed';

    protected $fillable = [
        'ticket_id',
        'path',
        'state',
        'turns',
        'opened_epoch',
        'terminal_reason',
        'last_ai_message_at',
        'staff_notified_at',
        'awaiting_ai_since',
        'handoff_at',
        'human_owned_notice_at',
        'ai_disclosed_at',
    ];

    protected function casts(): array
    {
        return [
            'turns' => 'integer',
            'opened_epoch' => 'integer',
            'last_ai_message_at' => 'datetime',
            'staff_notified_at' => 'datetime',
            'awaiting_ai_since' => 'datetime',
            'handoff_at' => 'datetime',
            'human_owned_notice_at' => 'datetime',
            'ai_disclosed_at' => 'datetime',
        ];
    }

    /**
     * @return list<string>
     */
    public static function paths(): array
    {
        return [self::PATH_HUMAN_ONLY, self::PATH_SHADOW, self::PATH_LIVE];
    }

    /**
     * @return list<string>
     */
    public static function states(): array
    {
        return [self::STATE_AI_ACTIVE, self::STATE_RESOLVED_BY_AI, self::STATE_HUMAN_OWNED, self::STATE_CLOSED];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    public function isAiActive(): bool
    {
        return $this->state === self::STATE_AI_ACTIVE;
    }
}
