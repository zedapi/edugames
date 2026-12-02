<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property int|null $actor_user_id
 * @property int|null $target_user_id
 * @property string $action
 * @property array<string, mixed>|null $context
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read Organization|null $organization
 * @property-read User|null $actor
 * @property-read User|null $target
 */
class OrganizationAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'organization_id',
        'actor_user_id',
        'target_user_id',
        'action',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'actor_user_id' => 'integer',
            'target_user_id' => 'integer',
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }
}
