<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GameBuilderDraft extends Model
{
    protected $fillable = [
        'user_id',
        'content_set_id',
        'game_key',
        'draft_key',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function contentSet()
    {
        return $this->belongsTo(ContentSet::class, 'content_set_id');
    }
}
