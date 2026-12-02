<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BarabanRoster extends Model
{
    protected $fillable = [
        'uuid',
        'user_id',
        'name',
        'student_count',
    ];

    protected function casts(): array
    {
        return [
            'student_count' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function students()
    {
        return $this->hasMany(BarabanStudent::class, 'roster_id');
    }
}
