<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string|null $auth_method
 * @property string|null $failure_reason
 * @property string|null $device_label
 * @property string|null $location_label
 * @property int|null $user_device_id
 * @property bool $successful
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class LoginEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'email',
        'login_identifier_hash',
        'ip_hash',
        'user_agent_hash',
        'device_label',
        'location_label',
        'successful',
        'auth_method',
        'user_device_id',
        'failure_reason',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'successful' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
