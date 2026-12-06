<?php

namespace App\Models;

use App\Enums\LibraryAccessLevel;
use App\Enums\LibraryBookType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $public_id
 * @property string $slug
 * @property string|null $active_slug
 * @property string $book_type
 * @property string $access_level
 * @property string $language
 * @property int|null $subject_id
 * @property int|null $topic_id
 * @property string $title
 * @property string|null $description
 * @property array<int, string>|null $authors
 * @property string|null $publisher
 * @property int|null $publish_year
 * @property string|null $isbn
 * @property string|null $source_url
 * @property string|null $rights_note
 * @property int|null $pdf_media_id
 * @property int|null $cover_media_id
 * @property int|null $pages_count
 * @property int $views_count
 * @property int $downloads_count
 * @property bool $is_active
 * @property int $sort_order
 * @property string|null $takedown_outcome
 * @property \Illuminate\Support\Carbon|null $takedown_attempted_at
 * @property string|null $import_reference
 * @property int|null $created_by_id
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read EducationSubject|null $subject
 * @property-read MediaAsset|null $pdfMedia
 * @property-read MediaAsset|null $coverMedia
 * @property-read \Illuminate\Database\Eloquent\Collection<int, LibraryBookGrade> $grades
 */
class LibraryBook extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'public_id',
        'slug',
        'active_slug',
        'book_type',
        'access_level',
        'language',
        'subject_id',
        'topic_id',
        'title',
        'description',
        'authors',
        'publisher',
        'publish_year',
        'isbn',
        'source_url',
        'rights_note',
        'pdf_media_id',
        'cover_media_id',
        'pages_count',
        'is_active',
        'sort_order',
        'takedown_outcome',
        'takedown_attempted_at',
        'import_reference',
        'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'authors' => 'array',
            'publish_year' => 'integer',
            'pages_count' => 'integer',
            'views_count' => 'integer',
            'downloads_count' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'takedown_attempted_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(EducationSubject::class, 'subject_id');
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(EducationTopic::class, 'topic_id');
    }

    public function pdfMedia(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'pdf_media_id');
    }

    public function coverMedia(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'cover_media_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function grades(): HasMany
    {
        return $this->hasMany(LibraryBookGrade::class, 'book_id');
    }

    public function type(): LibraryBookType
    {
        return LibraryBookType::tryNormalize($this->book_type) ?? LibraryBookType::Textbook;
    }

    /**
     * Never `$this->access_level` directly: an unreadable value must resolve to the
     * restrictive level, and only the enum knows that.
     */
    public function accessLevel(): LibraryAccessLevel
    {
        return LibraryAccessLevel::normalize($this->access_level);
    }

    /**
     * Listable at all: active, not withdrawn, and still holding the file it promises.
     * A book whose asset was force-deleted keeps a null handle and must not be offered.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->whereNotNull('pdf_media_id')
            ->whereNotNull('pages_count');
    }

    /**
     * The same three conditions as `scopePublished()` in memory, for the row a route has
     * already resolved. Kept adjacent so the pair is read and changed together.
     */
    public function isPublished(): bool
    {
        return $this->is_active === true
            && $this->pdf_media_id !== null
            && $this->pages_count !== null
            && $this->deleted_at === null;
    }
}
