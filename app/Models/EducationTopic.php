<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $user_id
 * @property int $subject_id
 * @property int|null $grade_id
 * @property bool $is_active
 */
class EducationTopic extends Model
{
    protected $fillable = [
        'source_uuid',
        'user_id',
        'subject_id',
        'grade_id',
        'grade_number',
        'quarter',
        'week',
        'name',
        'slug',
        'name_ru',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function scopeCatalog(Builder $query): Builder
    {
        return $query->whereNull('user_id');
    }

    public function scopeOwnedBy(Builder $query, int|string|null $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function subject()
    {
        return $this->belongsTo(EducationSubject::class, 'subject_id');
    }

    public function grade()
    {
        return $this->belongsTo(EducationGrade::class, 'grade_id');
    }
}
