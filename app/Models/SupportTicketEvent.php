<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $ticket_id
 * @property int|null $actor_id
 * @property string $kind
 * @property string|null $from_status
 * @property string|null $to_status
 * @property int|null $previous_admin_id
 * @property int|null $assigned_admin_id
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class SupportTicketEvent extends Model
{
    public const KIND_ASSIGNMENT = 'assignment';

    public const KIND_STATUS = 'status';

    public $timestamps = false;

    protected $fillable = [
        'ticket_id',
        'actor_id',
        'kind',
        'from_status',
        'to_status',
        'previous_admin_id',
        'assigned_admin_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function scopeAssignments(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_ASSIGNMENT);
    }

    public function scopeStatusChanges(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_STATUS);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function previousAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'previous_admin_id');
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_admin_id');
    }
}
