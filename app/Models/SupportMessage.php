<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @property int $id
 * @property int $ticket_id
 * @property int|null $sender_id
 * @property int|null $reply_to_id
 * @property string $sender_role
 * @property string $type
 * @property string $message
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $edited_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read SupportTicket $ticket
 * @property-read User|null $sender
 * @property-read SupportMessage|null $replyTo
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SupportAttachment> $attachments
 */
class SupportMessage extends Model
{
    private const ENCRYPTION_PREFIX = 'enc:';

    public const TYPE_MESSAGE = 'message';

    public const TYPE_INTERNAL_NOTE = 'internal_note';

    public const TYPE_SYSTEM = 'system';

    public const ROLE_USER = 'user';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_OPERATOR = 'operator';

    public const ROLE_SYSTEM = 'system';

    public const ROLE_ASSISTANT = 'assistant';

    public const AUTHOR_USER = 'user';

    public const AUTHOR_STAFF = 'staff';

    public const AUTHOR_ASSISTANT = 'assistant';

    public const AUTHOR_SYSTEM = 'system';

    protected $fillable = [
        'ticket_id',
        'sender_id',
        'reply_to_id',
        'sender_role',
        'type',
        'message',
        'edited_at',
        'deleted_at',
        'deleted_by_id',
    ];

    protected function casts(): array
    {
        return [
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    protected function message(): Attribute
    {
        return Attribute::make(
            get: fn ($value): string => $this->decryptMessage($value),
            set: fn ($value): string => $this->encryptMessage($value),
        );
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    public static function authorKindFor(?string $role): string
    {
        return match ($role) {
            self::ROLE_USER => self::AUTHOR_USER,
            self::ROLE_ADMIN, self::ROLE_OPERATOR => self::AUTHOR_STAFF,
            self::ROLE_ASSISTANT => self::AUTHOR_ASSISTANT,
            default => self::AUTHOR_SYSTEM,
        };
    }

    public function authorKind(): string
    {
        return self::authorKindFor($this->sender_role);
    }

    public function isFromAssistant(): bool
    {
        return $this->sender_role === self::ROLE_ASSISTANT;
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(SupportAttachment::class, 'message_id');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_id');
    }

    public function isVisibleMessage(): bool
    {
        return $this->type === self::TYPE_MESSAGE && $this->deleted_at === null;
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
