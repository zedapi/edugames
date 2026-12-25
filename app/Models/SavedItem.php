<?php

namespace App\Models;

use App\Models\Concerns\PubliclyVisible;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property array<string, mixed>|null $payload
 * @property array<string, mixed>|null $metadata
 * @property array<int, string>|null $tags
 * @property int $views_count
 */
class SavedItem extends Model
{
    use PubliclyVisible;
    use SoftDeletes;

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITY_PUBLIC = 'public';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'uuid',
        'user_id',
        'item_type',
        'visibility',
        'status',
        'folder',
        'tags',
        'title',
        'payload',
        'metadata',
        'subject_name',
        'grade_label',
        'language',
        'views_count',
        'last_opened_at',
        'published_at',
        'archived_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (SavedItem $item): void {
            if (! $item->uuid) {
                $item->uuid = (string) Str::uuid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shareLinks()
    {
        return $this->hasMany(SavedItemShareLink::class);
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'metadata' => 'array',
            'tags' => 'array',
            'views_count' => 'integer',
            'last_opened_at' => 'datetime',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }
}
