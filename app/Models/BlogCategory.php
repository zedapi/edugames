<?php

namespace App\Models;

use App\Support\Localization;
use App\Support\MediaAssetUrl;
use App\Support\TextEncoding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BlogCategory extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'public_id',
        'translation_key',
        'created_by_id',
        'locale',
        'title',
        'slug',
        'description',
        'image_media_id',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected function title(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    protected function description(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function image()
    {
        return $this->belongsTo(MediaAsset::class, 'image_media_id');
    }

    /**
     * @return HasMany<BlogPost, $this>
     */
    public function posts(): HasMany
    {
        return $this->hasMany(BlogPost::class, 'category_id');
    }

    public function scopeForLocale(Builder $query, string $locale): Builder
    {
        return $query->where('locale', Localization::normalize($locale) ?? Localization::defaultLocale());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function publicUrl(): string
    {
        return Localization::path('/blog/category/'.$this->slug, $this->locale);
    }

    public function getImageUrlAttribute(): ?string
    {
        if (! $this->relationLoaded('image')) {
            $this->load('image');
        }

        return MediaAssetUrl::image($this->image, $this->locale);
    }
}
