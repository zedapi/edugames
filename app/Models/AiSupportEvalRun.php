<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $agent_version
 * @property string $model
 * @property string|null $knowledge_version
 * @property string $manifest_hash
 * @property int $cases_total
 * @property bool $passed
 * @property array<string, mixed>|null $metrics
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AiSupportEvalRun extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'agent_version',
        'model',
        'knowledge_version',
        'manifest_hash',
        'cases_total',
        'passed',
        'metrics',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'cases_total' => 'integer',
            'passed' => 'boolean',
            'metrics' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
