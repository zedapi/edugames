<?php

namespace App\Models;

use App\Enums\OrganizationRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property string|null $email
 * @property string $token_hash
 * @property OrganizationRole $role
 * @property string $status
 * @property int|null $invited_by_user_id
 * @property int|null $accepted_by_user_id
 * @property \Illuminate\Support\Carbon|null $accepted_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Organization|null $organization
 */
class OrganizationInvite extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REVOKED = 'revoked';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'organization_id',
        'email',
        'token_hash',
        'role',
        'status',
        'invited_by_user_id',
        'accepted_by_user_id',
        'accepted_at',
        'expires_at',
        'mail_blocked_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'role' => OrganizationRole::class,
            'invited_by_user_id' => 'integer',
            'accepted_by_user_id' => 'integer',
            'accepted_at' => 'datetime',
            'expires_at' => 'datetime',
            'mail_blocked_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public function isRedeemable(): bool
    {
        return $this->status === self::STATUS_PENDING
            && $this->expires_at->greaterThan(now());
    }

    /**
     * The address is the identity check the token cannot make. It is the one writer of
     * that comparison, and an absent address is addressed to nobody rather than to
     * everyone: the column is nullable even though `InviteService::issue()` never
     * leaves it empty.
     */
    public function addressedTo(?User $user): bool
    {
        $address = trim((string) $this->email);

        return $address !== ''
            && $user instanceof User
            && strcasecmp($address, (string) $user->email) === 0;
    }
}
