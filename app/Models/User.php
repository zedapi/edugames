<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\AdminSupport;
use App\Support\Localization;
use App\Support\PlaceholderEmail;
use Filament\Auth\MultiFactor\Email\Contracts\HasEmailAuthentication;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string|null $username
 * @property string $email
 * @property string|null $locale
 * @property string|null $registered_via
 * @property bool $is_ban
 * @property bool $is_verified
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property \Illuminate\Support\Carbon|null $last_login_at
 * @property \Illuminate\Support\Carbon|null $password_changed_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property \Illuminate\Support\Carbon|null $self_erased_at
 * @property \Illuminate\Support\Carbon|null $identity_erased_at
 * @property-read \App\Models\Profile|null $profile
 * @property-read \App\Models\Subscription|null $activeSubscription
 * @property-read \App\Models\OrganizationMember|null $heldSeat
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\OrganizationMember> $organizationMemberships
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \Spatie\Permission\Models\Role> $roles
 */
class User extends Authenticatable implements FilamentUser, HasEmailAuthentication, HasLocalePreference
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected string $guard_name = 'web';

    private ?bool $consoleSeatMemo = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'locale',
        'registered_via',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_ban' => 'boolean',
            'is_verified' => 'boolean',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'deleted_at' => 'datetime',
            'self_erased_at' => 'datetime',
            'identity_erased_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * @return HasMany<EmailVerificationReminder, $this>
     */
    public function verificationReminders(): HasMany
    {
        return $this->hasMany(EmailVerificationReminder::class);
    }

    public function isBanned(): bool
    {
        return (bool) $this->is_ban;
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeBanned(Builder $query): Builder
    {
        return $query->where('is_ban', true);
    }

    public function isVerified(): bool
    {
        return (bool) $this->is_verified;
    }

    public function preferredLocale(): string
    {
        $locale = Localization::normalize((string) ($this->locale ?? ''));

        return Localization::isEnabled($locale) ? $locale : Localization::defaultLocale();
    }

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function attribution(): HasOne
    {
        return $this->hasOne(UserAttribution::class);
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(UserConsent::class);
    }

    public function emailPreferences(): HasMany
    {
        return $this->hasMany(UserEmailPreference::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * @return HasOne<Subscription, $this>
     */
    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->ofMany(
            [
                'ends_at' => 'max',
                'id' => 'max',
            ],
            function ($query): void {
                $query->grantingAt(now())->outranksFreeAt(now());
            },
        );
    }

    public function organizationMemberships(): HasMany
    {
        return $this->hasMany(OrganizationMember::class);
    }

    /**
     * Per-request memo: the sidebar and the dashboard body ask the same question, and the
     * guard hands both of them this same instance.
     */
    public function holdsOrganizationConsoleSeat(): bool
    {
        return $this->consoleSeatMemo ??= OrganizationMember::query()
            ->where('user_id', $this->getKey())
            ->withConsoleAccess()
            ->exists();
    }

    /**
     * The single seat a user may hold platform-wide, in any seat-consuming state.
     * `organization_members.held_seat_user_id` is uniquely indexed, so this can
     * never resolve to more than one row.
     */
    public function heldSeat(): HasOne
    {
        return $this->hasOne(OrganizationMember::class, 'held_seat_user_id');
    }

    public function contentSets(): HasMany
    {
        return $this->hasMany(ContentSet::class, 'owner_id');
    }

    public function notificationRecipients(): HasMany
    {
        return $this->hasMany(NotificationRecipient::class);
    }

    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    public function assignedSupportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'assigned_admin_id');
    }

    public function supportParticipations(): HasMany
    {
        return $this->hasMany(SupportParticipant::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    public function browserPushSubscriptions(): HasMany
    {
        return $this->hasMany(BrowserPushSubscription::class);
    }

    /**
     * @return HasOne<TelegramConnection, $this>
     */
    public function telegramConnection(): HasOne
    {
        return $this->hasOne(TelegramConnection::class);
    }

    public function adminAuditLogs(): HasMany
    {
        $relation = $this->hasMany(AdminAuditLog::class, 'target_user_id');
        $relation->latest('id');

        return $relation;
    }

    public function authoredAdminAuditLogs(): HasMany
    {
        $relation = $this->hasMany(AdminAuditLog::class, 'actor_user_id');
        $relation->latest('id');

        return $relation;
    }

    public function auditLogs(): HasMany
    {
        $relation = $this->hasMany(UserAuditLog::class);
        $relation->latest('id');

        return $relation;
    }

    public function recentSearches(): HasMany
    {
        $relation = $this->hasMany(UserRecentSearch::class);
        $relation->orderByDesc('last_used_at')
            ->orderByDesc('id');

        return $relation;
    }

    public function blogPosts(): HasMany
    {
        return $this->hasMany(BlogPost::class, 'author_id');
    }

    public function createdBlogCategories(): HasMany
    {
        return $this->hasMany(BlogCategory::class, 'created_by_id');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() !== config('admin.panel.id')) {
            return false;
        }

        return ! $this->isBanned()
            && $this->email_verified_at !== null
            && $this->hasAdminAccess();
    }

    public function hasPlaceholderEmail(): bool
    {
        return PlaceholderEmail::isPlaceholder($this->email);
    }

    public function hasEmailAuthentication(): bool
    {
        return true;
    }

    public function toggleEmailAuthentication(bool $condition): void {}

    public function hasAdminAccess(): bool
    {
        return $this->hasAdminPermission(config('admin.permissions.admin_access'));
    }

    public function isSuperAdmin(): bool
    {
        return AdminSupport::isReady()
            && $this->hasRole(config('admin.roles.superadmin'));
    }

    public function hasAdminPermission(string $permission): bool
    {
        if (! AdminSupport::isReady()) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        try {
            return $this->hasPermissionTo($permission);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }
}
