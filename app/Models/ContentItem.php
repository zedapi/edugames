<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, mixed>|null $answer_payload
 */
class ContentItem extends Model
{
    protected $fillable = [
        'set_id',
        'media_id',
        'type',
        'prompt',
        'language',
        'answer_payload',
        'sort_order',
    ];

    protected function casts(): array
    {
        return ['answer_payload' => 'array'];
    }

    protected static function booted(): void
    {
        $forget = static fn (self $item) => MediaAsset::forgetQuestionImageReference(
            $item->getOriginal('media_id'),
            $item->media_id,
        );

        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * @return BelongsTo<ContentSet, $this>
     */
    public function set(): BelongsTo
    {
        return $this->belongsTo(ContentSet::class, 'set_id');
    }

    /**
     * @return HasMany<ContentItemOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(ContentItemOption::class, 'item_id');
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function media(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_id');
    }
}
