<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $grade_id
 * @property string $slug
 * @property string|null $label
 * @property int|null $sort_order
 * @property-read \Illuminate\Database\Eloquent\Collection<int, EducationGrade> $grades
 */
class EducationSubject extends Model
{
    protected $fillable = [
        'source_uuid',
        'grade_id',
        'code',
        'category',
        'name',
        'slug',
        'name_ru',
        'name_en',
        'name_de',
        'name_es',
        'description_uz',
        'description_ru',
        'icon',
        'color',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function localizedName(?string $locale = null): string
    {
        $candidates = match ($locale ?? app()->getLocale()) {
            'ru' => [$this->name_ru],
            'en' => [$this->name_en],
            'de' => [$this->name_de, $this->name_en],
            'es' => [$this->name_es, $this->name_en],
            default => [],
        };

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return (string) $this->name;
    }

    public function grades(): BelongsToMany
    {
        return $this->belongsToMany(EducationGrade::class, 'education_subject_levels', 'subject_id', 'grade_id')
            ->withPivot(['grade_number', 'hours_per_week'])
            ->withTimestamps();
    }

    public function topics(): HasMany
    {
        return $this->hasMany(EducationTopic::class, 'subject_id');
    }
}
