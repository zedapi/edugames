<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int $payment_id
 * @property int $user_id
 * @property string $locale
 * @property string $disk
 * @property string $path
 * @property array<string, mixed>|null $data
 * @property \Illuminate\Support\Carbon|null $generated_at
 * @property-read Payment $payment
 * @property-read User $user
 */
class PaymentReceipt extends Model
{
    protected $fillable = [
        'uuid',
        'payment_id',
        'user_id',
        'locale',
        'disk',
        'path',
        'data',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
