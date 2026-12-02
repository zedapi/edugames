<?php

namespace App\Models;

use App\Support\Localization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $assigned_admin_id
 * @property int|null $closed_by_id
 * @property string $public_id
 * @property string $number
 * @property string|null $locale
 * @property string $source
 * @property string $category
 * @property string $subject
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $last_message_at
 * @property \Illuminate\Support\Carbon|null $last_user_message_at
 * @property \Illuminate\Support\Carbon|null $last_staff_message_at
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property-read User $user
 * @property-read User|null $assignedAdmin
 * @property-read User|null $closedBy
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SupportMessage> $messages
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SupportParticipant> $participants
 */
class SupportTicket extends Model
{
    use SoftDeletes;

    private const ENCRYPTION_PREFIX = 'enc:';

    public const STATUS_NEW = 'new';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_WAITING_USER = 'waiting_user';

    public const STATUS_ANSWERED = 'answered';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_REJECTED = 'rejected';

    public const CATEGORY_TECHNICAL = 'technical';

    public const CATEGORY_BILLING = 'billing';

    public const CATEGORY_ACCOUNT = 'account';

    public const CATEGORY_CONTENT = 'content';

    public const CATEGORY_SUGGESTION = 'suggestion';

    public const CATEGORY_OTHER = 'other';

    /**
     * System-assigned only. It is deliberately absent from `categories()` so the
     * generic support form can neither offer nor accept it: a refund thread may
     * exist only as the side effect of an eligibility-checked RefundRequest.
     */
    public const CATEGORY_REFUND = 'refund';

    protected $fillable = [
        'public_id',
        'number',
        'user_id',
        'assigned_admin_id',
        'locale',
        'source',
        'category',
        'category_key',
        'subject',
        'status',
        'status_key',
        'last_message_at',
        'last_user_message_at',
        'last_staff_message_at',
        'resolved_at',
        'closed_at',
        'closed_by_id',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'last_user_message_at' => 'datetime',
            'last_staff_message_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $ticket): void {
            if (! $ticket->public_id) {
                $ticket->public_id = (string) Str::ulid();
            }

            if (! $ticket->locale) {
                $ticket->locale = Localization::normalize(app()->getLocale()) ?? Localization::defaultLocale();
            }

            if (! $ticket->source) {
                $ticket->source = 'web';
            }
        });
    }

    protected function subject(): Attribute
    {
        return Attribute::make(
            get: fn ($value): string => $this->decryptValue($value),
            set: fn ($value): string => $this->encryptValue($value),
        );
    }

    protected function category(): Attribute
    {
        return Attribute::make(
            get: fn ($value): string => $this->decryptValue($value),
            set: fn ($value): array => [
                'category' => $this->encryptValue($value),
                'category_key' => self::categoryKey((string) $value),
            ],
        );
    }

    protected function status(): Attribute
    {
        return Attribute::make(
            get: fn ($value): string => $this->decryptValue($value),
            set: fn ($value): array => [
                'status' => $this->encryptValue($value),
                'status_key' => self::statusKey((string) $value),
            ],
        );
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_admin_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_id');
    }

    public function aiSession(): HasOne
    {
        return $this->hasOne(AiSupportSession::class, 'ticket_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'ticket_id');
    }

    public function visibleMessages(): HasMany
    {
        return $this->messages()
            ->where('type', SupportMessage::TYPE_MESSAGE);
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(SupportMessage::class, 'ticket_id')->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->where('type', SupportMessage::TYPE_MESSAGE),
        );
    }

    public function attachments(): HasManyThrough
    {
        return $this->hasManyThrough(SupportAttachment::class, SupportMessage::class, 'ticket_id', 'message_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(SupportParticipant::class, 'ticket_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SupportTicketEvent::class, 'ticket_id');
    }

    public function assignments(): HasMany
    {
        return $this->events()->where('kind', SupportTicketEvent::KIND_ASSIGNMENT);
    }

    public function statusEvents(): HasMany
    {
        return $this->events()->where('kind', SupportTicketEvent::KIND_STATUS);
    }

    public function feedback(): HasOne
    {
        return $this->hasOne(SupportFeedback::class, 'ticket_id');
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->getKey());
    }

    public static function statusKey(string $status): string
    {
        return self::blindIndex('status', $status);
    }

    public static function categoryKey(string $category): string
    {
        return self::blindIndex('category', $category);
    }

    public function canReceiveReplies(): bool
    {
        return ! in_array($this->status, [self::STATUS_CLOSED, self::STATUS_REJECTED], true);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, [self::STATUS_CLOSED, self::STATUS_REJECTED], true);
    }

    public static function statuses(): array
    {
        return [
            self::STATUS_NEW,
            self::STATUS_IN_REVIEW,
            self::STATUS_WAITING_USER,
            self::STATUS_ANSWERED,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
            self::STATUS_REJECTED,
        ];
    }

    public static function userStatuses(): array
    {
        return [
            self::STATUS_NEW,
            self::STATUS_IN_REVIEW,
            self::STATUS_WAITING_USER,
            self::STATUS_ANSWERED,
            self::STATUS_RESOLVED,
            self::STATUS_CLOSED,
            self::STATUS_REJECTED,
        ];
    }

    public static function categories(): array
    {
        return [
            self::CATEGORY_TECHNICAL,
            self::CATEGORY_BILLING,
            self::CATEGORY_ACCOUNT,
            self::CATEGORY_CONTENT,
            self::CATEGORY_SUGGESTION,
            self::CATEGORY_OTHER,
        ];
    }

    /**
     * Every category a stored ticket may carry, for label lookup and admin filters.
     * Never use it to validate user input; `categories()` is that list.
     */
    public static function allCategories(): array
    {
        return [...self::categories(), self::CATEGORY_REFUND];
    }

    private static function blindIndex(string $attribute, string $value): string
    {
        return hash_hmac('sha256', $attribute.'|'.$value, (string) config('app.key'));
    }

    private function encryptValue(mixed $value): string
    {
        $plainText = (string) $value;

        // An `ENC:` payload is stored as it is, decryptable or not: re-wrapping one that no longer
        // decrypts would bury the original ciphertext under a second envelope.
        if ($this->isEncryptedPayload($plainText)) {
            return $plainText;
        }

        return self::ENCRYPTION_PREFIX.Crypt::encryptString($plainText);
    }

    private function decryptValue(mixed $value): string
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
