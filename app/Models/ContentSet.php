<?php

namespace App\Models;

use App\Models\Concerns\PubliclyVisible;
use App\Models\Concerns\ShowsAuthorLine;
use App\Services\Games\GameContentService;
use App\Support\GradeBadge;
use App\Support\Localization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * @property array<string, mixed>|null $config
 * @property int $items_count
 * @property int $plays_count
 */
class ContentSet extends Model
{
    use PubliclyVisible;
    use ShowsAuthorLine;
    use SoftDeletes;

    /** Meta descriptions past this length are cut by search engines anyway. */
    public const SEO_SUMMARY_LIMIT = 160;

    public const DUPLICATE_TITLES_CACHE_KEY = 'content_sets.duplicate_public_titles';

    /**
     * In-memory cache of the whole education grades table, keyed by id.
     * Populated once per request so rendering a hub full of cards does not
     * trigger an N+1 lookup for every card's grade badge.
     *
     * @var array<int, array{name: string, number: int|null}>|null
     */
    private static ?array $gradeCache = null;

    protected $fillable = [
        'public_id',
        'uuid',
        'owner_id',
        'grade_id',
        'subject_id',
        'topic_id',
        'type',
        'title',
        'slug',
        'description',
        'cover_media_id',
        'language',
        'visibility',
        'status',
        'config',
        'items_count',
        'plays_count',
    ];

    protected static function booted(): void
    {
        static::created(static function (ContentSet $set): void {
            if ($set->isPubliclyListed()) {
                Cache::forget(self::DUPLICATE_TITLES_CACHE_KEY);
            }
        });
        static::updated(static function (ContentSet $set): void {
            if ($set->wasChanged(['title', 'type', 'status', 'visibility'])) {
                Cache::forget(self::DUPLICATE_TITLES_CACHE_KEY);
            }
        });
        static::deleted(static fn () => Cache::forget(self::DUPLICATE_TITLES_CACHE_KEY));
        static::restored(static fn () => Cache::forget(self::DUPLICATE_TITLES_CACHE_KEY));
    }

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'items_count' => 'integer',
            'plays_count' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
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
     * @return BelongsTo<EducationTopic, $this>
     */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(EducationTopic::class, 'topic_id');
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function coverMedia(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'cover_media_id');
    }

    /**
     * @return HasMany<ContentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ContentItem::class, 'set_id');
    }

    /**
     * @return HasMany<DailyGameStat, $this>
     */
    public function dailyStats(): HasMany
    {
        return $this->hasMany(DailyGameStat::class, 'content_set_id')
            ->where('game_context', 'content_set');
    }

    public function getCoverUrlAttribute(): ?string
    {
        if (! $this->cover_media_id) {
            return null;
        }

        // The set language is not a UI locale (a set may be authored in any
        // ISO 639-1 language), and the route's {locale} prefix only accepts
        // enabled locales — an unlisted one would silently build a 404 URL.
        $language = Localization::normalize($this->language);
        $locale = Localization::isEnabled($language)
            ? $language
            : (app()->getLocale() ?: Localization::defaultLocale());

        try {
            return route('games.cover-image', [
                'locale' => $locale,
                'contentSet' => $this,
            ], false);
        } catch (\Throwable) {
            return null;
        }
    }

    public function getGameCardImageUrlAttribute(): string
    {
        if ($this->cover_url) {
            return $this->cover_url.'?size=card';
        }

        $gameKey = data_get($this->config, 'game_key', config('games.default_game', 'tug_of_war'));
        $fallback = (string) data_get(
            config('games.supported_games.'.$gameKey, []),
            'image',
            'images/games/b12d909c-863c-54ce-8bbb-5a06231abc40.webp',
        );

        return asset($fallback);
    }

    /**
     * All grade ids selected for this set. Prefers the full selection stored
     * in config['grade_ids'] and falls back to the primary grade_id column.
     *
     * @return array<int, int>
     */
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

    /**
     * Comma-joined names of every selected grade, ordered by grade number
     * ascending (e.g. "3-sinf, 4-sinf, 7-sinf"). Returns '' when the set has
     * no resolvable grades.
     */
    public function gradeLabel(): string
    {
        $freeLabel = $this->gradeOtherLabel();

        if ($freeLabel !== null) {
            return $freeLabel;
        }

        $grades = self::gradeCache();

        return collect($this->selectedGradeIds())
            ->map(fn (int $gradeId): ?array => $grades[$gradeId] ?? null)
            ->filter()
            ->sortBy('number')
            ->pluck('name')
            ->map(fn ($name): string => (string) $name)
            ->filter(fn (string $name): bool => $name !== '')
            ->implode(', ');
    }

    public function gradeBadge(?string $locale = null): ?string
    {
        $freeLabel = $this->gradeOtherLabel();

        if ($freeLabel !== null) {
            return $freeLabel;
        }

        $grades = self::gradeCache();

        return GradeBadge::format(
            array_map(fn (int $gradeId): ?int => $grades[$gradeId]['number'] ?? null, $this->selectedGradeIds()),
            $locale,
        );
    }

    /**
     * The free level the grade picker's Other chip stored (O-366). It is the
     * author's own text in the set's language, so it is only ever printed, never
     * matched against the grade catalogue.
     */
    public function gradeOtherLabel(): ?string
    {
        if ($this->selectedGradeIds() !== []) {
            return null;
        }

        $label = trim((string) data_get($this->config, 'grade_other', ''));

        return $label !== '' ? $label : null;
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

    /**
     * Subject badge text: the chosen subject, or the builder's explicit "other"
     * marker. Every show view derived this the same way; one reader keeps them
     * from drifting apart.
     */
    public function subjectLabel(): ?string
    {
        $name = $this->subject?->localizedName();

        if (is_string($name) && trim($name) !== '') {
            return $name;
        }

        return data_get($this->config, 'subject_fallback') === 'other'
            ? __('games.other_subject')
            : null;
    }

    /**
     * Author line beside a published set. A soft-deleted owner resolves the
     * relation to null, so the account's own name never survives its deletion
     * on a public surface; four card partials read this one writer rather than
     * each deciding what an absent owner means.
     */
    public function authorLabel(): string
    {
        $owner = $this->owner;

        if ($owner === null) {
            return __('games.deleted_author');
        }

        $name = trim((string) ($owner->profile?->display_name ?: $owner->name));

        return $name !== '' ? $name : __('games.unknown_author');
    }

    /**
     * Localized name of the game this set was built for.
     */
    public function gameLabel(): string
    {
        $gameKey = (string) data_get($this->config, 'game_key');
        $label = $gameKey === '' ? null : config('games.supported_games.'.$gameKey.'.label');

        return __(is_string($label) && $label !== '' ? $label : 'games.tug_of_war_hub_title');
    }

    /**
     * Facts the set can state about itself. An absent fact is dropped rather
     * than filled in: the builder stores `other` for "no subject chosen", so
     * that marker is absence and must never be described as a subject.
     *
     * @return list<string>
     */
    private function summaryFacts(): array
    {
        $facts = [];

        // Lazy loading is prevented app-wide, and this summary is also reachable
        // from contexts that never join the subject. An unloaded relation is
        // absence here, not a fact to go fetch.
        $subject = $this->relationLoaded('subject') ? $this->subject?->localizedName() : null;

        if (is_string($subject) && trim($subject) !== '') {
            $facts[] = $subject;
        }

        // A free level is the author's text in the set's language, and this
        // sentence is built in the interface locale, so only a catalogue badge
        // joins it (O-310); the chip row prints the level, language-marked.
        $grades = $this->gradeOtherLabel() === null ? $this->gradeBadge() : null;

        if ($grades !== null) {
            $facts[] = $grades;
        }

        if ($this->items_count > 0) {
            $facts[] = trans_choice('games.set_summary.questions', $this->items_count, ['count' => $this->items_count]);
        }

        return $facts;
    }

    /**
     * Meta description for this set's page. The owner's own words win; otherwise the
     * sentence states the set's facts without restating the title the page already
     * carries, because the platform sentence it replaced was byte-identical on every
     * indexable set page.
     */
    public function seoSummary(): string
    {
        $own = $this->ownerDescription();

        if ($own !== null) {
            return Str::limit(self::oneLine($own), self::SEO_SUMMARY_LIMIT);
        }

        $restatesTitle = $this->seoTitle() !== null && count($this->summaryFacts()) > 1;

        return $this->withSampleQuestions(Str::limit(
            $restatesTitle ? $this->pageSummary() : $this->composedSummary(),
            self::SEO_SUMMARY_LIMIT,
        ));
    }

    public function ownerDescription(): ?string
    {
        $own = (string) $this->description;

        return preg_match_all('/\p{L}/u', $own) >= 3 ? $own : null;
    }

    private function withSampleQuestions(string $summary): string
    {
        $text = $summary;
        $samples = [];

        foreach ($this->sampleQuestions() as $sample) {
            $samples[] = $sample;
            $candidate = (string) preg_replace('/(?<=[?!:])\.$/', '', $summary.__('games.set_summary.samples', ['samples' => implode('; ', $samples)]));

            if (mb_strlen($candidate) > self::SEO_SUMMARY_LIMIT) {
                break;
            }

            $text = $candidate;
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    private function sampleQuestions(): array
    {
        if (! $this->relationLoaded('items')) {
            return [];
        }

        $items = $this->items
            ->where('type', GameContentService::ITEM_TEST)
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']]);
        $samples = [];

        foreach ($items as $item) {
            $prompt = self::oneLine((string) $item->prompt);
            $length = mb_strlen($prompt);

            if ($length < 2 || $length > 60 || preg_match('/[`\\\\$]/', $prompt) === 1) {
                continue;
            }

            $sample = (string) preg_replace('/(?:[=._ ]|(?<=[=_\s])\?)+$/u', '', $prompt);

            if ($sample === '' || in_array($sample, $samples, true)) {
                continue;
            }

            $samples[] = $sample;

            if (count($samples) === 3) {
                break;
            }
        }

        return $samples;
    }

    public function composedSummary(): string
    {
        $facts = $this->summaryFacts();
        $replacements = ['title' => (string) $this->title, 'game' => $this->gameLabel()];

        return $facts === []
            ? __('games.set_summary.meta_plain', $replacements)
            : __('games.set_summary.meta', $replacements + ['facts' => implode(', ', $facts)]);
    }

    public function seoTitle(): ?string
    {
        if (! $this->isPubliclyListed() || ! $this->hasGenericTitle()) {
            return null;
        }

        $details = $this->gameLabel();
        $grades = $this->titleGrades();

        if ($grades !== '') {
            $details = __('games.set_title.with_grades', ['game' => $details, 'grades' => $grades]);
        }

        $replacements = [
            'title' => self::oneLine((string) $this->title),
            'details' => $details,
            'site' => __('seo.site_name'),
        ];

        return $this->items_count > 0
            ? __('games.set_title.full', $replacements + [
                'questions' => trans_choice('games.set_title.questions', $this->items_count, ['count' => $this->items_count]),
            ])
            : __('games.set_title.plain', $replacements);
    }

    /**
     * @return array<string, true>
     */
    public static function duplicatePublicTitles(): array
    {
        return Cache::remember(self::DUPLICATE_TITLES_CACHE_KEY, now()->addMinutes(30), static function (): array {
            $counts = [];

            self::query()
                ->where('type', GameContentService::SET_TYPE)
                ->where('status', 'published')
                ->where('visibility', GameContentService::VISIBILITY_PUBLIC)
                ->toBase()
                ->pluck('title')
                ->each(function (mixed $title) use (&$counts): void {
                    $key = self::titleKey((string) $title);

                    if ($key !== '') {
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                    }
                });

            return array_fill_keys(array_keys(array_filter($counts, static fn (int $count): bool => $count > 1)), true);
        });
    }

    protected function publicOwnerColumn(): string
    {
        return 'owner_id';
    }

    private function isPubliclyListed(): bool
    {
        return $this->type === GameContentService::SET_TYPE
            && $this->status === 'published'
            && $this->visibility === GameContentService::VISIBILITY_PUBLIC;
    }

    private function hasGenericTitle(): bool
    {
        $title = self::titleKey((string) $this->title);

        if ($title === '') {
            return false;
        }

        $subject = $this->relationLoaded('subject') ? $this->subject?->name : null;

        if (is_string($subject) && self::titleKey($subject) === $title) {
            return true;
        }

        return isset(self::duplicatePublicTitles()[$title]);
    }

    private function titleGrades(): string
    {
        $grades = self::gradeCache();
        $numbers = collect($this->selectedGradeIds())
            ->filter(fn (int $gradeId): bool => isset($grades[$gradeId]))
            ->map(fn (int $gradeId): int => (int) $grades[$gradeId]['number'])
            ->unique()
            ->sort()
            ->values();

        if ($numbers->isEmpty()) {
            return '';
        }

        if ($numbers->contains(fn (int $number): bool => $number < 1)) {
            return $this->gradeLabel();
        }

        return trans_choice('games.set_title.grades', $numbers->count(), ['list' => $numbers->implode(', ')]);
    }

    private static function titleKey(string $title): string
    {
        return mb_strtolower(self::oneLine($title));
    }

    /**
     * On-page sentence shown when the owner wrote no description. It restates
     * neither the title above it nor the badges beside it.
     */
    public function pageSummary(): string
    {
        $facts = $this->summaryFacts();

        return $facts === []
            ? __('games.set_summary.page_plain', ['game' => $this->gameLabel()])
            : __('games.set_summary.page', ['game' => $this->gameLabel(), 'facts' => implode(', ', $facts)]);
    }

    /**
     * A meta description is a single attribute value, so an owner description
     * written across several lines is folded before it goes into one.
     */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
