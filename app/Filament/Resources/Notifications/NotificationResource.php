<?php

namespace App\Filament\Resources\Notifications;

use App\Enums\EmailNotificationCategory;
use App\Filament\Resources\Notifications\Pages\CreateNotification;
use App\Filament\Resources\Notifications\Pages\EditNotification;
use App\Filament\Resources\Notifications\Pages\ListNotifications;
use App\Filament\Resources\Notifications\Pages\ViewNotification;
use App\Filament\Resources\Notifications\Schemas\NotificationForm;
use App\Filament\Resources\Notifications\Schemas\NotificationInfolist;
use App\Filament\Resources\Notifications\Tables\NotificationsTable;
use App\Models\Notification;
use App\Models\User;
use App\Services\Notifications\EmailAudienceResolver;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

class NotificationResource extends Resource
{
    protected static ?string $model = Notification::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return NotificationForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return NotificationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return NotificationsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListNotifications::route('/'),
            'create' => CreateNotification::route('/create'),
            'view' => ViewNotification::route('/{record}'),
            'edit' => EditNotification::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $actor = self::currentActor();

        if (! $actor instanceof User) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        $visibleRecipients = $actor->isSuperAdmin()
            ? static fn (Builder $recipientQuery): Builder => $recipientQuery
            : static fn (Builder $recipientQuery): Builder => $recipientQuery
                ->whereHas('user', fn (Builder $userQuery) => self::withoutStaffAccess($userQuery));

        $query = parent::getEloquentQuery()
            ->with('sender')
            ->withCount([
                'recipients as recipients_count' => fn (Builder $query) => $visibleRecipients($query)
                    ->where('is_delete', false),
                'recipients as read_recipients_count' => fn (Builder $query) => $visibleRecipients($query)
                    ->where('is_delete', false)
                    ->whereNotNull('read_at'),
                'recipients as unread_recipients_count' => fn (Builder $query) => $visibleRecipients($query)
                    ->where('is_delete', false)
                    ->whereNull('read_at'),
            ]);

        if ($actor->isSuperAdmin()) {
            return $query;
        }

        // A notification with no recipient row at all stays visible: hiding it would
        // 404 its own author's edit page instead of hiding a staff audience.
        return $query->where(fn (Builder $scoped) => $scoped
            ->whereHas('recipients', fn (Builder $recipientQuery) => $visibleRecipients($recipientQuery))
            ->orWhereDoesntHave('recipients'));
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.notifications');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.notifications');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.notification');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }

    public static function typeOptions(): array
    {
        return [
            'info' => __('notifications.types.info'),
            'success' => __('notifications.types.success'),
            'warning' => __('notifications.types.warning'),
            'error' => __('notifications.types.error'),
        ];
    }

    public static function recipientModeOptions(): array
    {
        return [
            'broadcast' => __('admin.notifications.broadcast'),
            'user' => __('admin.notifications.single_user'),
            'verified' => __('admin.notifications.modes.verified'),
            'active_subscription' => __('admin.notifications.modes.active_subscription'),
            'staff' => __('admin.notifications.modes.staff'),
        ];
    }

    /**
     * The staff audience is defined by admin.access, which visibleRecipientUserQuery()
     * already excludes for non-superadmins, so offering it would always send nothing.
     */
    public static function availableRecipientModeOptions(): array
    {
        $options = self::recipientModeOptions();

        if (self::currentActor()?->isSuperAdmin()) {
            return $options;
        }

        unset($options['staff']);

        return $options;
    }

    public static function recipientModeLabel(string $mode): string
    {
        return self::recipientModeOptions()[$mode] ?? __('admin.notifications.broadcast');
    }

    public static function audienceMode(Notification $record): string
    {
        return (string) data_get($record->params, 'audience.mode', $record->is_broadcast ? 'broadcast' : 'user');
    }

    public static function audienceUserId(Notification $record): ?int
    {
        $userId = data_get($record->params, 'audience.user_id');

        return filled($userId) ? (int) $userId : null;
    }

    public static function recipientUserLabel(Notification $record): ?string
    {
        if (self::audienceMode($record) !== 'user') {
            return null;
        }

        return self::recipientUserOptionLabel(self::audienceUserId($record));
    }

    public static function recipientUserSearchResults(?string $search, int $limit = 50): array
    {
        $term = trim((string) $search);

        if (mb_strlen($term) < 2) {
            return [];
        }

        $like = '%'.$term.'%';

        return self::visibleRecipientUserQuery()
            ->select(['id', 'name', 'email', 'username'])
            ->where(function (Builder $query) use ($like): void {
                $query
                    ->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('username', 'like', $like);
            })
            ->orderBy('name')
            ->limit(max(1, min($limit, 50)))
            ->get()
            ->mapWithKeys(fn (User $user): array => [
                $user->getKey() => self::userOptionLabel($user),
            ])
            ->all();
    }

    public static function recipientUserOptionLabel(int|string|null $userId): ?string
    {
        $resolvedUserId = filled($userId) ? (int) $userId : 0;

        if ($resolvedUserId <= 0) {
            return null;
        }

        $user = self::visibleRecipientUserQuery()
            ->select(['id', 'name', 'email'])
            ->find($resolvedUserId);

        return $user ? self::userOptionLabel($user) : null;
    }

    public static function templateOptions(): array
    {
        return [
            'general' => __('admin.notifications.templates.general'),
            'announcement' => __('admin.notifications.templates.announcement'),
            'support' => __('admin.notifications.templates.support'),
            'billing' => __('admin.notifications.templates.billing'),
            'security' => __('admin.notifications.templates.security'),
        ];
    }

    public static function templateLabel(string $template): string
    {
        return self::templateOptions()[$template] ?? __('admin.notifications.templates.general');
    }

    public static function templateDefaultType(?string $template): string
    {
        return match ($template) {
            'billing' => 'success',
            'security' => 'warning',
            default => 'info',
        };
    }

    public static function activeRecipientsCount(Notification $record): int
    {
        return max(0, (int) ($record->recipients_count ?? 0));
    }

    public static function readRecipientsCount(Notification $record): int
    {
        return max(0, (int) ($record->read_recipients_count ?? 0));
    }

    public static function unreadRecipientsCount(Notification $record): int
    {
        return max(0, (int) ($record->unread_recipients_count ?? 0));
    }

    public static function readRatePercent(Notification $record): int
    {
        $total = self::activeRecipientsCount($record);

        if ($total < 1) {
            return 0;
        }

        return (int) round((self::readRecipientsCount($record) / $total) * 100);
    }

    public static function readRateLabel(Notification $record): string
    {
        return self::readRatePercent($record).'%';
    }

    public static function deleteNotification(Notification $record): bool
    {
        return (bool) $record->delete();
    }

    public static function recipientQuery(string $mode = 'broadcast', ?int $userId = null, ?User $actor = null): Builder
    {
        $query = self::visibleRecipientUserQuery($actor)
            ->select('users.*')
            ->distinct();

        return match ($mode) {
            'user' => $userId ? $query->whereKey($userId) : $query->whereRaw('1 = 0'),
            'verified' => $query->where('is_verified', true),
            'active_subscription' => $query->whereHas('activeSubscription'),
            'staff' => $query->where(function (Builder $staffQuery): void {
                $permission = (string) config('admin.permissions.admin_access');

                $staffQuery
                    ->whereHas('permissions', fn (Builder $permissionQuery) => $permissionQuery->where('name', $permission))
                    ->orWhereHas('roles.permissions', fn (Builder $permissionQuery) => $permissionQuery->where('name', $permission));
            }),
            default => $query,
        };
    }

    public static function recipientCount(string $mode = 'broadcast', ?int $userId = null): int
    {
        return (clone self::recipientQuery($mode, $userId))->count();
    }

    /**
     * @return array<string, string>
     */
    public static function emailCategoryOptions(): array
    {
        return collect(EmailNotificationCategory::broadcastable())
            ->mapWithKeys(fn (EmailNotificationCategory $category): array => [
                $category->value => $category->label(),
            ])
            ->all();
    }

    /**
     * The in-app audience narrowed by the e-mail preference rule. Unsubscribes
     * and suppressions make it smaller, and the admin has to see that before
     * sending rather than after.
     */
    public static function emailRecipientPreviewCount(
        string $mode = 'broadcast',
        ?int $userId = null,
        string $category = 'updates',
    ): int {
        if (! EmailNotificationCategory::isBroadcastable($category)) {
            return 0;
        }

        $resolved = EmailNotificationCategory::normalize($category);
        $actor = self::currentActor();
        $actorKey = $actor instanceof User ? (int) $actor->getKey() : 0;

        if ($mode === 'user') {
            return (int) app(EmailAudienceResolver::class)
                ->eligible(self::recipientQuery($mode, $userId), $resolved)
                ->count();
        }

        return (int) Cache::remember(
            'admin.notifications.email_preview.'.$mode.'.'.$resolved->value.'.'.$actorKey,
            now()->addSeconds(30),
            fn (): int => app(EmailAudienceResolver::class)
                ->eligible(self::recipientQuery($mode, $userId), $resolved)
                ->count(),
        );
    }

    public static function recipientPreviewCount(string $mode = 'broadcast', ?int $userId = null): int
    {
        if ($mode === 'user') {
            return self::recipientUserOptionLabel($userId) !== null ? 1 : 0;
        }

        $actor = self::currentActor();
        $actorKey = $actor instanceof User ? (int) $actor->getKey() : 0;

        return (int) Cache::remember(
            'admin.notifications.recipient_preview.'.$mode.'.'.$actorKey,
            now()->addSeconds(30),
            fn (): int => self::recipientCount($mode),
        );
    }

    public static function editorToolbar(): array
    {
        return [
            ['bold', 'italic', 'underline', 'strike', 'link'],
            ['h2', 'h3'],
            ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
            ['undo', 'redo'],
        ];
    }

    private static function userOptionLabel(User $user): string
    {
        return trim($user->name.' - '.$user->email);
    }

    private static function visibleRecipientUserQuery(?User $actor = null): Builder
    {
        $query = User::query();
        $actor ??= self::currentActor();

        if ($actor instanceof User && ! $actor->isSuperAdmin()) {
            self::withoutStaffAccess($query);
        }

        return $query;
    }

    private static function withoutStaffAccess(Builder $query): Builder
    {
        try {
            return $query->withoutPermission(config('admin.permissions.admin_access'));
        } catch (PermissionDoesNotExist) {
            return $query->whereRaw('1 = 0');
        }
    }

    public static function currentActor(): ?User
    {
        $actor = Auth::guard('admin')->user();

        if ($actor instanceof User) {
            return $actor;
        }

        $actor = Auth::user();

        return $actor instanceof User ? $actor : null;
    }
}
