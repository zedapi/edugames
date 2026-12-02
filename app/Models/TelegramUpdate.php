<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * @property int $id
 * @property string $update_id
 * @property string $state
 * @property string|null $result_code
 * @property array<string, mixed>|null $payload
 * @property int $dispatch_attempts
 * @property \Illuminate\Support\Carbon|null $queued_at
 * @property \Illuminate\Support\Carbon|null $processed_at
 */
class TelegramUpdate extends Model
{
    public const STATE_RECEIVED = 'received';

    public const STATE_QUEUED = 'queued';

    public const STATE_PROCESSED = 'processed';

    /** Dispatch ceiling reached: the update needs an operator, not another retry. */
    public const STATE_ABANDONED = 'abandoned';

    /**
     * Must stay well above the scheduler interval that runs recoverStale(), or a
     * job merely waiting in a backlogged queue is re-dispatched every tick and the
     * user receives the bot's reply more than once.
     */
    public const DISPATCH_LEASE_SECONDS = 1800;

    public const MAX_DISPATCH_ATTEMPTS = 5;

    protected $fillable = [
        'update_id',
        'state',
        'result_code',
        'payload',
        'queued_at',
        'dispatch_attempts',
        'processed_at',
    ];

    /** The cast decrypts on serialization, so serializing the row would emit the message body. */
    protected $hidden = [
        'payload',
    ];

    /**
     * Matches the `encrypted:array` cast so rows written through `insertOrIgnore`
     * stay readable by the model.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function encodePayload(array $payload): string
    {
        return Crypt::encryptString((string) json_encode($payload));
    }

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'dispatch_attempts' => 'integer',
            'queued_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
