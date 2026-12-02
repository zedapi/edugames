<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class UserAuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'actor_user_id',
        'action',
        'method',
        'route_name',
        'path',
        'status_code',
        'request_id',
        'ip_hash',
        'user_agent_hash',
        'metadata',
        'created_at',
    ];

    /**
     * Append-only (ASVS 16.4.2). Retention deletes through the query builder, which
     * fires no model event, so this refuses the edit a reader can reach and never the
     * scheduled sweep. Narrowing the database grant is the control this cannot be.
     */
    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new RuntimeException('user_audit_logs is append-only: an audit row cannot be modified.');
        });

        static::deleting(static function (): void {
            throw new RuntimeException('user_audit_logs is append-only: an audit row is removed only by the retention sweep.');
        });
    }

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id')->withTrashed();
    }
}
