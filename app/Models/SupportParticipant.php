<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $ticket_id
 * @property int $user_id
 * @property string $role
 * @property int|null $last_read_message_id
 * @property \Illuminate\Support\Carbon|null $last_read_at
 * @property \Illuminate\Support\Carbon|null $last_seen_at
 * @property \Illuminate\Support\Carbon|null $last_typing_at
 * @property-read SupportTicket|null $ticket
 * @property-read User|null $user
 * @property-read SupportMessage|null $lastReadMessage
 */
class SupportParticipant extends Model
{
    protected $fillable = [
        'ticket_id',
        'user_id',
        'role',
        'last_read_message_id',
        'last_read_at',
        'last_seen_at',
        'last_typing_at',
    ];

    protected function casts(): array
    {
        return [
            'last_read_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_typing_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lastReadMessage(): BelongsTo
    {
        return $this->belongsTo(SupportMessage::class, 'last_read_message_id');
    }
}
