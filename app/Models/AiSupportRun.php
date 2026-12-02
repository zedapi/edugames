<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $attempt_id
 * @property string $model
 * @property string $agent_version
 * @property string|null $knowledge_version
 * @property int|null $http_status
 * @property string|null $stop_reason
 * @property string|null $refusal_category
 * @property string|null $error_code
 * @property int|null $latency_ms
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_input_tokens
 * @property int $cache_creation_5m_tokens
 * @property int $cache_creation_1h_tokens
 * @property bool $usage_estimated
 * @property int $cost_usd_micros
 * @property string $price_table_version
 * @property array<string, mixed>|null $output_log
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AiSupportRun extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'attempt_id',
        'model',
        'agent_version',
        'knowledge_version',
        'http_status',
        'stop_reason',
        'refusal_category',
        'error_code',
        'latency_ms',
        'input_tokens',
        'output_tokens',
        'cache_read_input_tokens',
        'cache_creation_5m_tokens',
        'cache_creation_1h_tokens',
        'usage_estimated',
        'cost_usd_micros',
        'price_table_version',
        'output_log',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'usage_estimated' => 'boolean',
            'cost_usd_micros' => 'integer',
            'output_log' => 'encrypted:array',
            'created_at' => 'datetime',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AiSupportAttempt::class, 'attempt_id');
    }
}
