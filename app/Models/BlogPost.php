<?php

namespace App\Models;

use App\Support\Localization;
use App\Support\MediaAssetUrl;
use App\Support\TextEncoding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BlogPost extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'public_id',
        'translation_key',
        'author_id',
        'category_id',
        'locale',
        'title',
        'slug',
        'excerpt',
        'content',
        'cover_image_media_id',
        'views_count',
        'is_featured',
        'is_published',
        'published_at',
        'meta_title',
        'meta_description',
        'reading_time_minutes',
    ];

    protected function casts(): array
    {
        return [
            'views_count' => 'integer',
            'is_featured' => 'boolean',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'reading_time_minutes' => 'integer',
        ];
    }

    protected function title(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    protected function excerpt(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    protected function content(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    protected function metaTitle(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    protected function metaDescription(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function category()
    {
        return $this->belongsTo(BlogCategory::class, 'category_id');
    }

    public function coverImage()
    {
        return $this->belongsTo(MediaAsset::class, 'cover_image_media_id');
    }

    public function views()
    {
        return $this->hasMany(BlogPostView::class);
    }

    public function scopeForLocale(Builder $query, string $locale): Builder
    {
        return $query->where('locale', Localization::normalize($locale) ?? Localization::defaultLocale());
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('is_published', true)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    public function publicUrl(): string
    {
        return Localization::path('/blog/'.$this->slug, $this->locale);
    }

    public function publicationState(): string
    {
        if (! $this->is_published || ! $this->published_at) {
            return 'draft';
        }

        return $this->published_at->isFuture() ? 'scheduled' : 'published';
    }

    public function getCoverUrlAttribute(): ?string
    {
        if (! $this->relationLoaded('coverImage')) {
            $this->load('coverImage');
        }

        return MediaAssetUrl::image($this->coverImage, $this->locale);
    }
}
