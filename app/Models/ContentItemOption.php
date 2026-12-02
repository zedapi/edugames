<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentItemOption extends Model
{
    protected $fillable = ['item_id', 'media_id', 'text', 'is_correct', 'sort_order'];

    protected function casts(): array
    {
        return ['is_correct' => 'boolean'];
    }

    protected static function booted(): void
    {
        $forget = static fn (self $option) => MediaAsset::forgetQuestionImageReference(
            $option->getOriginal('media_id'),
            $option->media_id,
        );

        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function media(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_id');
    }

    /**
     * @return BelongsTo<ContentItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ContentItem::class, 'item_id');
    }
}
