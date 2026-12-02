<?php

namespace App\Filament\Resources\Users;

use App\Enums\EmailNotificationCategory;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Schemas\UserInfolist;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Notifications\EmailAudienceResolver;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return UserForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return UserInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'view' => ViewUser::route('/{record}'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            SubscriptionsRelationManager::class,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with([
            'roles',
            'profile.avatar',
            'profile.country',
            'activeSubscription.plan',
        ]);

        $actor = static::currentActor();

        if ($actor instanceof User && ! $actor->isSuperAdmin()) {
            $query->withoutPermission(config('admin.permissions.admin_access'));
        }

        return $query;
    }

    public static function canView(Model $record): bool
    {
        $actor = static::currentActor();

        return $actor instanceof User
            && $record instanceof User
            && $actor->can('view', $record);
    }

    public static function canEdit(Model $record): bool
    {
        $actor = static::currentActor();

        return $actor instanceof User
            && $record instanceof User
            && $actor->can('update', $record);
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.users');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.users');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.user');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.access');
    }

    /**
     * Lets an administrator record which e-mail categories one account receives,
     * their own included. Switching a category back on carries the evidence the
     * administrator acted on, so a refusal cannot be reversed silently.
     */
    public static function emailPreferencesAction(): Action
    {
        return Action::make('emailPreferences')
            ->label(__('admin.users.email_preferences.title'))
            ->icon('heroicon-o-envelope')
            ->modalHeading(__('admin.users.email_preferences.heading'))
            ->modalDescription(__('admin.users.email_preferences.description'))
            ->modalSubmitActionLabel(__('admin.users.email_preferences.submit'))
            ->modalCancelActionLabel(__('admin.actions.cancel'))
            ->fillForm(fn (User $record): array => app(EmailAudienceResolver::class)->states($record))
            ->schema([
                ...array_map(
                    fn (EmailNotificationCategory $category): Toggle => Toggle::make($category->value)
                        ->label($category->label())
                        ->helperText($category->description())
                        ->inline(false),
                    EmailNotificationCategory::broadcastable(),
                ),
                Textarea::make('evidence')
                    ->label(__('admin.users.email_preferences.evidence'))
                    ->helperText(__('admin.users.email_preferences.evidence_help'))
                    ->maxLength(255)
                    ->rows(2),
            ])
            ->action(function (User $record, array $data): void {
                $actor = self::currentActor();

                if (! $actor instanceof User) {
                    return;
                }

                try {
                    app(AdminUserManagementService::class)->setEmailPreferences(
                        $actor,
                        $record,
                        collect(EmailNotificationCategory::broadcastable())
                            ->mapWithKeys(fn (EmailNotificationCategory $category): array => [
                                $category->value => (bool) ($data[$category->value] ?? false),
                            ])
                            ->all(),
                        $data['evidence'] ?? null,
                    );
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title((string) collect($exception->errors())->flatten()->first())
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('admin.users.email_preferences.saved'))
                    ->send();
            });
    }

    private static function currentActor(): ?User
    {
        $actor = Auth::guard('admin')->user();

        if ($actor instanceof User) {
            return $actor;
        }

        $actor = Auth::user();

        return $actor instanceof User ? $actor : null;
    }
}
