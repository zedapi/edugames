<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeatureCredit extends Model
{
    protected $fillable = ['user_id', 'feature_key', 'credits', 'consumed'];

    protected function casts(): array
    {
        return ['credits' => 'integer', 'consumed' => 'integer'];
    }

    public function remaining(): int
    {
        return max(0, $this->credits - $this->consumed);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
