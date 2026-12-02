<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailVerificationReminder extends Model
{
    public const STAGE_FIRST = 1;

    public const STAGE_SECOND = 2;

    public const OUTCOME_SENT = 'sent';

    public const OUTCOME_REFUSED = 'refused';

    protected $fillable = [
        'user_id',
        'stage',
        'outcome',
    ];

    protected function casts(): array
    {
        return [
            'stage' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
