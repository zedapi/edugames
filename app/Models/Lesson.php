<?php

namespace App\Models;

use App\Services\Lessons\LessonNotation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property string $source
 * @property string $slug
 * @property string $language
 * @property int $subject_id
 * @property int $grade_id
 * @property int|null $quarter
 * @property string $title
 * @property string $summary
 * @property int $minutes
 * @property int $slides_count
 * @property string|null $article
 * @property string|null $counterpart
 * @property string $status
 * @property int|null $position
 * @property array<string, mixed> $document
 * @property string $content_hash
 * @property Carbon|null $published_at
 */
class Lesson extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_WITHDRAWN = 'withdrawn';

    protected $fillable = [
        'uuid',
        'source',
        'slug',
        'language',
        'subject_id',
        'grade_id',
        'quarter',
        'title',
        'summary',
        'minutes',
        'slides_count',
        'article',
        'counterpart',
        'status',
        'position',
        'document',
        'content_hash',
        'published_at',
    ];

    protected $hidden = [
        'document',
    ];

    protected static function booted(): void
    {
        static::creating(function (Lesson $lesson): void {
            if (! $lesson->uuid) {
                $lesson->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'grade_id' => 'integer',
            'quarter' => 'integer',
            'minutes' => 'integer',
            'slides_count' => 'integer',
            'position' => 'integer',
            'document' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function counterpartKey(): ?string
    {
        return $this->language === LessonNotation::BASE ? $this->source : $this->counterpart;
    }

    public function shown(): self
    {
        $shown = clone $this;
        $shown->document = LessonNotation::of($this->language)->document($this->document);

        return $shown;
    }

    /**
     * @return BelongsTo<EducationSubject, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(EducationSubject::class, 'subject_id');
    }

    /**
     * @return BelongsTo<EducationGrade, $this>
     */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(EducationGrade::class, 'grade_id');
    }

    /**
     * @return HasMany<LessonRating, $this>
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(LessonRating::class);
    }

    /**
     * @param  Builder<Lesson>  $query
     * @return Builder<Lesson>
     */
    public function scopeForLanguage(Builder $query, string $language): Builder
    {
        return $query->where('language', $language);
    }

    /**
     * @param  Builder<Lesson>  $query
     * @return Builder<Lesson>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_PUBLISHED)
            ->whereNotNull('published_at');
    }
}
