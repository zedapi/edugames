<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BarabanStudent extends Model
{
    protected $fillable = [
        'roster_id',
        'name',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    public function roster()
    {
        return $this->belongsTo(BarabanRoster::class, 'roster_id');
    }
}
