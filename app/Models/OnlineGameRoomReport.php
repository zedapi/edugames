<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnlineGameRoomReport extends Model
{
    public const UPDATED_AT = null;

    public const REASON_INAPPROPRIATE_NAME = 'inappropriate_name';

    public const REASON_INAPPROPRIATE_BEHAVIOUR = 'inappropriate_behaviour';

    public const REASON_HARASSMENT = 'harassment';

    public const REASON_GRIEFING = 'griefing';

    public const REASON_OTHER = 'other';

    /** @var list<string> */
    public const REASON_CODES = [
        self::REASON_INAPPROPRIATE_NAME,
        self::REASON_INAPPROPRIATE_BEHAVIOUR,
        self::REASON_HARASSMENT,
        self::REASON_GRIEFING,
        self::REASON_OTHER,
    ];

    /**
     * @return list<string>
     */
    public static function reasonCodes(): array
    {
        return self::REASON_CODES;
    }

    public static function isValidReasonCode(string $code): bool
    {
        return in_array(strtolower(trim($code)), self::REASON_CODES, true);
    }

    protected $fillable = [
        'reporter_user_id',
        'reported_user_id',
        'room_code',
        'reason_code',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'reporter_user_id' => 'integer',
            'reported_user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function reported(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }
}
