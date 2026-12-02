<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromoCodeRedemption extends Model
{
    protected $fillable = [
        'promo_code_id',
        'user_id',
        'plan_id',
        'payment_intent_id',
        'payment_id',
        'code',
        'amount_before_minor',
        'discount_amount_minor',
        'amount_after_minor',
        'redeemed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_before_minor' => 'integer',
            'discount_amount_minor' => 'integer',
            'amount_after_minor' => 'integer',
            'redeemed_at' => 'datetime',
        ];
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
