<?php

namespace App\Models;

use App\Models\Concerns\PubliclyVisible;
use App\Support\GradeBadge;
use App\Support\Localization;
use App\Support\MediaAssetUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, mixed>|null $config
 * @property bool $is_active
 */
class OnlineQuizSubject extends Model
{
    use PubliclyVisible;

    /**
     * In-memory cache of the whole education grades table, keyed by id.
     * Populated once per request so rendering a grid of subject cards does
     * not trigger an N+1 lookup for every card's grade badge.
     *
     * @var array<int, array{name: string, number: int|null}>|null
     */
    private static ?array $gradeCache = null;

    protected $table = 'online_quiz_subjects';

    protected $fillable = [
        'user_id',
        'name',
        'slug',
        'description',
        'grade_id',
        'subject_id',
        'cover_media_id',
        'language',
        'visibility',
        'config',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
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

    /**
     * @return BelongsTo<EducationSubject, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(EducationSubject::class, 'subject_id');
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function coverMedia(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'cover_media_id');
    }

    /**
     * @return HasMany<OnlineQuizQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(OnlineQuizQuestion::class, 'subject_id');
    }

    public function getCoverUrlAttribute(): ?string
    {
        return $this->coverImageUrl(null);
    }

    public function getCardCoverUrlAttribute(): ?string
    {
        return $this->coverImageUrl('medium');
    }

    private function coverImageUrl(?string $variant): ?string
    {
        if (! $this->cover_media_id) {
            return null;
        }

        $locale = Localization::contentLocaleFor($this->language);
        $media = $this->coverMedia;

        return $variant === null
            ? MediaAssetUrl::image($media, $locale)
            : MediaAssetUrl::imageVariant($media, $variant, $locale);
    }

    public function selectedGradeIds(): array
    {
        $gradeIds = collect((array) data_get($this->config, 'grade_ids', []))
            ->map(fn ($gradeId): int => (int) $gradeId)
            ->filter(fn (int $gradeId): bool => $gradeId > 0)
            ->unique()
            ->values()
            ->all();

        if ($gradeIds !== []) {
            return $gradeIds;
        }

        return $this->grade_id ? [(int) $this->grade_id] : [];
    }

    public function selectedSubjectId(): ?string
    {
        $subjectId = data_get($this->config, 'subject_selection');

        if (is_string($subjectId) && trim($subjectId) !== '') {
            return trim($subjectId);
        }

        return $this->subject_id ? (string) $this->subject_id : null;
    }

    public function gradeBadge(?string $locale = null): ?string
    {
        $grades = self::gradeCache();

        return GradeBadge::format(
            array_map(fn (int $gradeId): ?int => $grades[$gradeId]['number'] ?? null, $this->selectedGradeIds()),
            $locale,
        );
    }

    /**
     * Whole grades table (id => name/number), loaded once and cached in memory.
     *
     * @return array<int, array{name: string, number: int|null}>
     */
    private static function gradeCache(): array
    {
        if (self::$gradeCache === null) {
            self::$gradeCache = EducationGrade::query()
                ->get(['id', 'name', 'number'])
                ->mapWithKeys(fn (EducationGrade $grade): array => [
                    (int) $grade->getKey() => [
                        'name' => (string) $grade->name,
                        'number' => $grade->number === null ? null : (int) $grade->number,
                    ],
                ])
                ->all();
        }

        return self::$gradeCache;
    }
}
