<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $blocked_user_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property \App\Models\User|null $blocked
 */
class ChessBlock extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'blocked_user_id', 'created_at'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'blocked_user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function blocked(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_user_id');
    }
}
