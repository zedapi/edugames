<?php

namespace App\Models;

use App\Support\Localization;
use App\Support\TextEncoding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class VideoLesson extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'public_id',
        'translation_key',
        'creator_id',
        'locale',
        'title',
        'slug',
        'description',
        'youtube_url',
        'youtube_id',
        'oembed_title',
        'oembed_author_name',
        'oembed_thumbnail_url',
        'oembed_fetched_at',
        'sort_order',
        'is_published',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_published' => 'boolean',
            'published_at' => 'datetime',
            'oembed_fetched_at' => 'datetime',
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

    protected function oembedTitle(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    protected function oembedAuthorName(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => TextEncoding::normalize($value));
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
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
        return Localization::path('/videos/'.$this->slug, $this->locale);
    }

    public function embedUrl(bool $autoplay = false): string
    {
        $params = [
            'rel' => '0',
            'playsinline' => '1',
            'hl' => app()->getLocale(),
        ];

        if ($autoplay) {
            $params['autoplay'] = '1';
        }

        $origin = Localization::configuredOrigin();

        if ($origin === '') {
            $origin = request()?->getSchemeAndHttpHost() ?: '';
        }

        if (is_string($origin) && preg_match('/^https?:\/\//i', $origin)) {
            $params['origin'] = $origin;
        }

        return 'https://www.youtube-nocookie.com/embed/'.$this->youtube_id.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function watchUrl(): string
    {
        return 'https://www.youtube.com/watch?v='.$this->youtube_id;
    }

    public function thumbnailUrl(): string
    {
        if ($this->oembed_thumbnail_url) {
            return $this->oembed_thumbnail_url;
        }

        return 'https://img.youtube.com/vi/'.$this->youtube_id.'/hqdefault.jpg';
    }

    public static function extractYoutubeId(string $url): ?string
    {
        $url = trim($url);

        // youtu.be/ID
        if (preg_match('/youtu\.be\/([a-zA-Z0-9_\-]{11})/', $url, $m)) {
            return $m[1];
        }

        // youtube.com/watch?v=ID
        if (preg_match('/[?&]v=([a-zA-Z0-9_\-]{11})/', $url, $m)) {
            return $m[1];
        }

        // youtube.com/embed/ID
        if (preg_match('/\/embed\/([a-zA-Z0-9_\-]{11})/', $url, $m)) {
            return $m[1];
        }

        // youtube.com/shorts/ID
        if (preg_match('/\/shorts\/([a-zA-Z0-9_\-]{11})/', $url, $m)) {
            return $m[1];
        }

        // youtube.com/live/ID
        if (preg_match('/\/live\/([a-zA-Z0-9_\-]{11})/', $url, $m)) {
            return $m[1];
        }

        return null;
    }
}
