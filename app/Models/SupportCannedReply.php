<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportCannedReply extends Model
{
    public const TITLE_MAX_LENGTH = 120;

    public const BODY_MAX_LENGTH = 2000;

    protected $fillable = [
        'title',
        'body',
        'is_active',
        'created_by_id',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /**
     * @param  Builder<SupportCannedReply>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
