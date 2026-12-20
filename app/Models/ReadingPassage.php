<?php

namespace App\Models;

use App\Services\Reading\ReadingPassageText;
use App\Support\GradeBadge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $public_id
 * @property int|null $user_id
 * @property string $title
 * @property string $language
 * @property string|null $grade_label
 * @property int|null $grade_id
 * @property string $body
 * @property bool $syllable_split
 * @property int $word_count
 * @property string $visibility
 * @property string $source
 * @property int|null $cover_media_id
 * @property int|null $ai_material_attempt_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read User|null $owner
 * @property-read MediaAsset|null $coverMedia
 * @property-read EducationGrade|null $grade
 */
class ReadingPassage extends Model
{
    use SoftDeletes;

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITY_PUBLIC = 'public';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_AI = 'ai';

    protected $fillable = [
        'public_id',
        'user_id',
        'title',
        'language',
        'grade_label',
        'grade_id',
        'body',
        'syllable_split',
        'word_count',
        'visibility',
        'source',
        'cover_media_id',
        'ai_material_attempt_id',
    ];

    protected function casts(): array
    {
        return [
            'syllable_split' => 'boolean',
            'word_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<EducationGrade, $this>
     */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(EducationGrade::class, 'grade_id');
    }

    public function gradeBadge(?string $locale = null): ?string
    {
        $number = $this->grade?->number;

        return $number === null ? null : GradeBadge::format([(int) $number], $locale);
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function coverMedia(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'cover_media_id');
    }

    /**
     * @return HasMany<ReadingProbe, $this>
     */
    public function probes(): HasMany
    {
        return $this->hasMany(ReadingProbe::class, 'reading_passage_id');
    }

    /**
     * @param  Builder<ReadingPassage>  $query
     * @return Builder<ReadingPassage>
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('visibility', self::VISIBILITY_PUBLIC);
    }

    public function isPublic(): bool
    {
        return $this->visibility === self::VISIBILITY_PUBLIC;
    }

    public function authorLabel(): string
    {
        $owner = $this->owner;

        if ($owner === null) {
            return (string) __('games.deleted_author');
        }

        $name = trim((string) ($owner->profile?->display_name ?: $owner->name));

        return $name !== '' ? $name : (string) __('games.unknown_author');
    }

    public function isReadableBy(?User $user): bool
    {
        if ($this->isPublic()) {
            return true;
        }

        return $user instanceof User && (int) $this->user_id === (int) $user->getKey();
    }

    public function isEditableBy(?User $user): bool
    {
        return $user instanceof User
            && $this->user_id !== null
            && (int) $this->user_id === (int) $user->getKey();
    }

    /**
     * @return list<string>
     */
    public function words(): array
    {
        return ReadingPassageText::words($this->body);
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
