<?php

namespace App\Models;

use App\Support\GradeBadge;
use Illuminate\Database\Eloquent\Model;

class EducationGrade extends Model
{
    protected $fillable = [
        'source_uuid',
        'number',
        'code',
        'name',
        'name_ru',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function localizedName(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        if ($locale === 'ru' && is_string($this->name_ru) && trim($this->name_ru) !== '') {
            return $this->name_ru;
        }

        if (in_array($locale, ['en', 'de', 'es'], true) && $this->number !== null) {
            return GradeBadge::format([(int) $this->number], $locale) ?? (string) $this->name;
        }

        return (string) $this->name;
    }

    public function subjects()
    {
        return $this->belongsToMany(EducationSubject::class, 'education_subject_levels', 'grade_id', 'subject_id')
            ->withPivot(['grade_number', 'hours_per_week'])
            ->withTimestamps();
    }

    public function topics()
    {
        return $this->hasMany(EducationTopic::class, 'grade_id');
    }
}
