<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use App\Services\Auth\UsernameService;
use App\Support\EmailAddress;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('admin.sections.account'))
                    ->icon('heroicon-o-user-circle')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label(__('admin.fields.name'))
                            ->prefixIcon('heroicon-o-user-circle')
                            ->required()
                            ->maxLength(120)
                            ->dehydrateStateUsing(fn (?string $state): string => trim((string) $state)),
                        TextInput::make('username')
                            ->label(__('admin.fields.username'))
                            ->prefixIcon('heroicon-o-at-symbol')
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->minLength(UsernameService::MIN_LENGTH)
                            ->maxLength(UsernameService::MAX_LENGTH)
                            // A name the editor left alone is the one the account already answers
                            // to: 350 imported accounts carry a legacy shape the regex refuses, and
                            // re-validating it would block every other edit on the record.
                            ->rules(fn (?User $record, ?string $state): array => $record !== null && $state === $record->username ? [] : [
                                'regex:'.UsernameService::REGEX,
                                ...UsernameService::reservedAliasRules($record?->username),
                                Rule::notIn(UsernameService::reservedUsernames()),
                            ])
                            // Validate the string that will be stored, not the one typed:
                            // `normalize()` collapses `_+` and trims, so `admin_` would pass
                            // every rule here and land as `admin`. A field the editor left
                            // alone is passed through untouched by both closures — normalizing
                            // it would rewrite a name the account already answers to, which is
                            // a silent rename rather than a refusal.
                            ->mutateStateForValidationUsing(fn (?string $state, ?User $record): ?string => self::normalizedUsername($state, $record))
                            ->unique(ignorable: fn (?User $record): ?User => $record)
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->dehydrateStateUsing(fn (?string $state, ?User $record): ?string => self::normalizedUsername($state, $record)),
                        TextInput::make('email')
                            ->label(__('admin.fields.email'))
                            ->prefixIcon('heroicon-o-envelope')
                            ->email()
                            ->required()
                            ->maxLength(191)
                            ->rules(fn (?User $record, ?string $state): array => $record !== null && EmailAddress::matches($record->email, $state) ? [] : ['ascii'])
                            ->validationMessages(['ascii' => __('auth.validation.email_format')])
                            ->unique(ignorable: fn (?User $record): ?User => $record)
                            ->disabled(fn (string $operation): bool => ! self::canChangeEmail($operation))
                            ->dehydrated(fn (string $operation): bool => self::canChangeEmail($operation))
                            ->helperText(fn (string $operation): ?string => self::canChangeEmail($operation) ? null : __('admin.users.email_superadmin_only'))
                            ->dehydrateStateUsing(fn (?string $state): string => strtolower(trim((string) $state))),
                        Select::make('locale')
                            ->label(__('admin.fields.locale'))
                            ->prefixIcon('heroicon-o-language')
                            ->options(collect(config('localization.enabled', []))
                                ->mapWithKeys(fn (array $locale, string $key) => [$key => $locale['native'] ?? $key])
                                ->all())
                            ->native(false),
                        TextInput::make('password')
                            ->label(__('admin.fields.password'))
                            ->prefixIcon('heroicon-o-key')
                            ->visible(fn (string $operation): bool => $operation === 'create')
                            ->password()
                            ->revealable()
                            ->minLength(8)
                            ->rules([Password::min(8)->letters()->numbers()])
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->dehydrated(fn (?string $state): bool => filled($state)),
                        Select::make('roles')
                            ->label(__('admin.navigation.role'))
                            ->prefixIcon('heroicon-o-shield-check')
                            ->relationship(
                                'roles',
                                'name',
                                modifyQueryUsing: fn (Builder $query): Builder => auth()->user()?->isSuperAdmin()
                                    ? $query
                                    : $query->where('name', '!=', config('admin.roles.superadmin'))
                            )
                            ->preload()
                            ->searchable()
                            ->native(false)
                            ->required(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                            ->disabled(fn (): bool => ! auth()->user()?->isSuperAdmin())
                            ->dehydrated(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                            ->helperText(fn (): string => auth()->user()?->isSuperAdmin()
                                ? __('admin.users.single_role_help')
                                : __('admin.users.roles_superadmin_only'))
                            ->columnSpanFull(),
                    ]),
                Section::make(__('admin.sections.status'))
                    ->icon('heroicon-o-check-badge')
                    ->visible(fn (string $operation): bool => $operation !== 'create')
                    ->columns(2)
                    ->schema([
                        DateTimePicker::make('last_login_at')
                            ->label(__('admin.fields.last_login_at'))
                            ->prefixIcon('heroicon-o-clock')
                            ->seconds(false)
                            ->disabled(),
                        DateTimePicker::make('password_changed_at')
                            ->label(__('admin.fields.password_changed_at'))
                            ->prefixIcon('heroicon-o-key')
                            ->seconds(false)
                            ->disabled(),
                    ]),
                Section::make(__('admin.sections.subscription'))
                    ->icon('heroicon-o-sparkles')
                    ->visible(fn (string $operation): bool => $operation === 'create' && self::canManageSubscriptions())
                    ->schema([
                        Toggle::make('subscription_enabled')
                            ->label(__('admin.users.add_subscription_now'))
                            ->helperText(__('admin.users.add_subscription_help'))
                            ->default(false)
                            ->live()
                            ->inline(false),
                        Grid::make(2)
                            ->schema(UserSubscriptionForm::components('subscription_', toggleable: true)),
                    ]),
            ]);
    }

    private static function normalizedUsername(?string $state, ?User $record): ?string
    {
        if (! filled($state)) {
            return null;
        }

        return $state === $record?->username
            ? $state
            : app(UsernameService::class)->normalize((string) $state);
    }

    private static function canChangeEmail(string $operation): bool
    {
        return $operation === 'create' || (auth()->user()?->isSuperAdmin() ?? false);
    }

    private static function canManageSubscriptions(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.subscriptions_manage')) ?? false);
    }
}
