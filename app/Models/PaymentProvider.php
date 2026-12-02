<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 * @property array<string, mixed>|null $config
 */
class PaymentProvider extends Model
{
    protected $fillable = ['code', 'name', 'is_active', 'config'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'config' => 'array',
        ];
    }

    public function paymentIntents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class, 'provider_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'provider_id');
    }

    public function displayName(?string $locale = null): string
    {
        $key = 'billing.providers.'.$this->code.'.title';
        $title = __($key, [], $locale);

        if (is_string($title) && $title !== $key) {
            return $title;
        }

        return filled($this->name) ? (string) $this->name : (string) __('billing.unknown_provider', [], $locale);
    }
}
