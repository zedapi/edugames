<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EducationSubjectLevel extends Model
{
    protected $fillable = [
        'subject_id',
        'grade_id',
        'grade_number',
        'hours_per_week',
    ];

    public function subject()
    {
        return $this->belongsTo(EducationSubject::class, 'subject_id');
    }

    public function grade()
    {
        return $this->belongsTo(EducationGrade::class, 'grade_id');
    }
}
