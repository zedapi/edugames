<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $email
 * @property string $message
 * @property string $locale
 * @property \Illuminate\Support\Carbon|null $mail_delivered_at
 * @property \Illuminate\Support\Carbon|null $handled_at
 * @property int|null $handled_by_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read User|null $handledBy
 */
class ContactMessage extends Model
{
    private const ENCRYPTION_PREFIX = 'enc:';

    protected $fillable = [
        'uuid',
        'name',
        'email',
        'message',
        'locale',
        'mail_delivered_at',
        'handled_at',
        'handled_by_id',
    ];

    protected function casts(): array
    {
        return [
            'mail_delivered_at' => 'datetime',
            'handled_at' => 'datetime',
        ];
    }

    protected function message(): Attribute
    {
        return Attribute::make(
            get: fn ($value): string => $this->decryptMessage($value),
            set: fn ($value): string => $this->encryptMessage($value),
        );
    }

    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_id')->withTrashed();
    }

    public function isHandled(): bool
    {
        return $this->handled_at !== null;
    }

    private function encryptMessage(mixed $value): string
    {
        $plainText = (string) $value;

        // An `ENC:` payload is stored as it is, decryptable or not: re-wrapping one that no longer
        // decrypts would bury the original ciphertext under a second envelope.
        if ($this->isEncryptedPayload($plainText)) {
            return $plainText;
        }

        return self::ENCRYPTION_PREFIX.Crypt::encryptString($plainText);
    }

    private function decryptMessage(mixed $value): string
    {
        $payload = (string) $value;

        if (! $this->isEncryptedPayload($payload)) {
            return $payload;
        }

        try {
            return Crypt::decryptString(substr($payload, strlen(self::ENCRYPTION_PREFIX)));
        } catch (Throwable $exception) {
            Log::error('support.decrypt_failed', [
                'model' => static::class,
                'id' => $this->getKey(),
                'exception' => $exception::class,
            ]);

            return '';
        }
    }

    private function isEncryptedPayload(string $value): bool
    {
        if (! str_starts_with($value, self::ENCRYPTION_PREFIX)) {
            return false;
        }

        $envelope = json_decode((string) base64_decode(substr($value, strlen(self::ENCRYPTION_PREFIX)), true), true);

        return is_array($envelope) && isset($envelope['iv'], $envelope['value']);
    }
}
