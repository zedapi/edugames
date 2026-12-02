<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $knowledge_version
 * @property array<string, string> $facts_hashes
 * @property string $content
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AiSupportKnowledgeSnapshot extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'knowledge_version',
        'facts_hashes',
        'content',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'facts_hashes' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
