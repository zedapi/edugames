<?php

namespace App\Models;

use App\Support\Localization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $type
 * @property array<string, string>|null $title
 * @property array<string, string>|null $body
 * @property string|null $link_url
 * @property array<string, string>|null $link_label
 * @property bool $is_active
 * @property bool $is_dismissible
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property int|null $created_by
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, AnnouncementDismissal> $dismissals
 * @property-read User|null $author
 */
class Announcement extends Model
{
    public const TYPES = ['info', 'success', 'warning', 'danger'];

    protected $fillable = [
        'type',
        'title',
        'body',
        'link_url',
        'link_label',
        'is_active',
        'is_dismissible',
        'starts_at',
        'ends_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'body' => 'array',
            'link_label' => 'array',
            'is_active' => 'boolean',
            'is_dismissible' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function dismissals(): HasMany
    {
        return $this->hasMany(AnnouncementDismissal::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $inner) => $inner->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $inner) => $inner->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    public function isPublished(): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->lessThanOrEqualTo(now()))
            && ($this->ends_at === null || $this->ends_at->greaterThan(now()));
    }

    public function translate(string $attribute, ?string $locale = null): string
    {
        $values = $this->getAttribute($attribute);

        if (! is_array($values)) {
            return '';
        }

        $candidates = array_filter([
            $locale ?: app()->getLocale(),
            config('app.fallback_locale'),
            Localization::defaultLocale(),
        ]);

        foreach ($candidates as $candidate) {
            $value = trim((string) ($values[$candidate] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        foreach ($values as $value) {
            $value = trim((string) $value);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }
}
