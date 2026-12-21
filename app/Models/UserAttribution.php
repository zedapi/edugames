<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $touch_count
 * @property-read User|null $user
 */
class UserAttribution extends Model
{
    public const SOURCE_DIRECT = '(direct)';

    public const MEDIUM_NONE = '(none)';

    public const NOT_SET = '(not set)';

    public const MEDIUM_REFERRAL = 'referral';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'first_source',
        'first_medium',
        'first_campaign',
        'first_campaign_id',
        'first_source_platform',
        'first_term',
        'first_content',
        'first_click_id_type',
        'first_click_id',
        'first_referrer_host',
        'first_landing_path',
        'first_touch_at',
        'last_source',
        'last_medium',
        'last_campaign',
        'last_campaign_id',
        'last_source_platform',
        'last_term',
        'last_content',
        'last_click_id_type',
        'last_click_id',
        'last_referrer_host',
        'last_landing_path',
        'last_touch_at',
        'touch_count',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'touch_count' => 'integer',
            'first_touch_at' => 'datetime',
            'last_touch_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
