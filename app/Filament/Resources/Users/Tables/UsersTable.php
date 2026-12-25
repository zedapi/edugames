<?php

namespace App\Filament\Resources\Users\Tables;

use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Users\Schemas\UserSubscriptionForm;
use App\Filament\Resources\Users\UserResource;
use App\Models\Country;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\SubscriptionQueue;
use App\Support\AdminIcon;
use App\Support\FlagIcon;
use App\Support\UserProfileData;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort(function (Builder $query, mixed $livewire): Builder {
                if (method_exists($livewire, 'getTableSortColumn') && filled($livewire->getTableSortColumn())) {
                    return $query;
                }

                return self::applyRequestedOrder(
                    $query,
                    data_get($livewire, 'tableFilters.order.value'),
                );
            }, 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label(AdminIcon::label('heroicon-o-hashtag', 'ID'))
                    ->badge()
                    ->color('gray')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $search = trim($search);

                        if ($search === '' || ! ctype_digit($search)) {
                            return $query;
                        }

                        return $query->where('users.id', (int) $search);
                    })
                    ->sortable()
                    ->grow(false),
                ImageColumn::make('avatar_url')
                    ->label(AdminIcon::label('heroicon-o-photo', __('admin.users.avatar')))
                    ->state(fn (User $record): string => UserProfileData::adminAvatarUrl($record))
                    ->defaultImageUrl(UserProfileData::defaultAvatarUrl())
                    ->checkFileExistence(false)
                    ->extraImgAttributes([
                        'loading' => 'lazy',
                        'decoding' => 'async',
                    ])
                    ->imageWidth(44)
                    ->imageHeight(44)
                    ->circular()
                    ->grow(false),
                TextColumn::make('name')
                    ->label(__('admin.fields.user'))
                    ->searchable(['name', 'username', 'email'])
                    ->sortable()
                    ->limit(34)
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (User $record): string => self::identityDescription($record))
                    ->tooltip(fn (User $record): string => self::identityTooltip($record))
                    ->url(fn (User $record): ?string => UserResource::canView($record)
                        ? UserResource::getUrl('view', ['record' => $record])
                        : null),
                TextColumn::make('role_display')
                    ->label(AdminIcon::label('heroicon-o-shield-check', __('admin.users.role_column')))
                    ->state(fn (User $record): string => UserProfileData::roleLabel($record))
                    ->badge()
                    ->icon('heroicon-o-shield-check')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('country_display')
                    ->label(AdminIcon::label('heroicon-o-flag', __('admin.users.country_column')))
                    ->state(fn (User $record): ?string => $record->profile?->country?->name)
                    ->formatStateUsing(fn (User $record): HtmlString => self::countryHtml($record))
                    ->html()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('activeSubscription.plan.name')
                    ->label(AdminIcon::label('heroicon-o-sparkles', __('admin.users.subscription_column')))
                    ->state(fn (User $record): ?string => self::subscriptionLabel($record))
                    ->badge()
                    ->color(fn (User $record): string => self::subscriptionColor($record))
                    ->icon(fn (User $record): ?string => $record->activeSubscription ? 'heroicon-o-sparkles' : null)
                    ->placeholder('-')
                    ->description(fn (User $record): ?string => $record->activeSubscription?->current_period_ends_at?->format('d.m.Y H:i'))
                    ->toggleable(),
                TextColumn::make('registered_via')
                    ->label(AdminIcon::label('heroicon-o-envelope', __('admin.fields.registered_via')))
                    ->badge()
                    ->icon(fn (?string $state): string => $state === 'google' ? 'heroicon-o-globe-alt' : 'heroicon-o-envelope')
                    ->formatStateUsing(fn (?string $state): string => __('admin.users.registration_methods.'.($state ?: 'email')))
                    ->color(fn (?string $state): string => $state === 'google' ? 'info' : 'gray')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(),
            ])
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50, 100])
            ->extremePaginationLinks()
            ->filtersFormWidth(Width::Medium)
            ->filtersFormMaxHeight('calc(100dvh - 8rem)')
            ->filters([
                SelectFilter::make('roles')
                    ->label(__('admin.fields.roles'))
                    ->relationship('roles', 'name'),
                SelectFilter::make('country_id')
                    ->label(__('admin.fields.country'))
                    ->options(self::countryOptions())
                    ->searchable()
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $countryId = (int) ($data['value'] ?? 0);

                        if ($countryId <= 0) {
                            return;
                        }

                        $query->whereHas('profile', fn (Builder $profileQuery) => $profileQuery->where('country_id', $countryId));
                    }),
                SelectFilter::make('plan_id')
                    ->label(__('admin.users.subscription_column'))
                    ->options(self::subscriptionPlanOptions())
                    ->searchable()
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $planId = (int) ($data['value'] ?? 0);

                        if ($planId <= 0) {
                            return;
                        }

                        $now = now();

                        $query->whereHas('subscriptions', fn (Builder $subscriptionQuery) => $subscriptionQuery
                            ->where('plan_id', $planId)
                            ->grantingAt($now));
                    }),
                SelectFilter::make('locale')
                    ->label(__('admin.fields.locale'))
                    ->options(self::localeOptions())
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $locale = trim((string) ($data['value'] ?? ''));

                        if ($locale === '') {
                            return;
                        }

                        $query->where('users.locale', $locale);
                    }),
                SelectFilter::make('verification_state')
                    ->label(__('admin.users.filters.verification_state'))
                    ->options([
                        'verified' => __('admin.users.filters.verification_states.verified'),
                        'unverified' => __('admin.users.filters.verification_states.unverified'),
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $state = (string) ($data['value'] ?? '');

                        match ($state) {
                            'verified' => $query->where('users.is_verified', true),
                            'unverified' => $query->where('users.is_verified', false),
                            default => null,
                        };
                    }),
                SelectFilter::make('access_state')
                    ->label(__('admin.users.filters.access_state'))
                    ->options([
                        'active' => __('admin.users.filters.access_states.active'),
                        'banned' => __('admin.users.filters.access_states.banned'),
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $state = (string) ($data['value'] ?? '');

                        match ($state) {
                            'active' => $query->where('users.is_ban', false),
                            'banned' => $query->where('users.is_ban', true),
                            default => null,
                        };
                    }),
                SelectFilter::make('registration_method')
                    ->label(__('admin.fields.registered_via'))
                    ->options([
                        'email' => __('admin.users.registration_methods.email'),
                        'google' => __('admin.users.registration_methods.google'),
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $method = trim((string) ($data['value'] ?? ''));

                        match ($method) {
                            'email' => $query->where(function (Builder $subQuery): void {
                                $subQuery
                                    ->whereNull('users.registered_via')
                                    ->orWhere('users.registered_via', '')
                                    ->orWhere('users.registered_via', 'email');
                            }),
                            'google' => $query->where('users.registered_via', 'google'),
                            default => null,
                        };
                    }),
                SelectFilter::make('subscription_state')
                    ->label(__('admin.users.filters.subscription_state'))
                    ->options([
                        'active' => __('admin.users.filters.subscription_states.active'),
                        'expired' => __('admin.users.filters.subscription_states.expired'),
                        'ending_soon' => __('admin.users.filters.subscription_states.ending_soon'),
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $state = (string) ($data['value'] ?? '');

                        if ($state === '') {
                            return;
                        }

                        $now = now();
                        $activeSubscription = fn (Builder $subscriptionQuery): Builder => $subscriptionQuery
                            ->grantingAt($now);

                        match ($state) {
                            'active' => $query->whereHas('subscriptions', $activeSubscription),
                            'ending_soon' => $query->whereIn('users.id', self::usersWhoseCoverageEndsBy($now, $now->copy()->addDays(7))),
                            'expired' => $query
                                ->whereDoesntHave('subscriptions', $activeSubscription)
                                ->whereHas('subscriptions', fn (Builder $subscriptionQuery) => $subscriptionQuery
                                    ->where(function (Builder $expiredQuery) use ($now): void {
                                        $expiredQuery
                                            ->whereIn('status', SubscriptionStatus::terminalValues())
                                            ->orWhere('current_period_ends_at', '<', $now);
                                    })),
                            default => null,
                        };
                    }),
                SelectFilter::make('order')
                    ->label(__('admin.users.filters.sort_by'))
                    ->options([
                        'created_desc' => __('admin.users.filters.sort_options.created_desc'),
                        'created_asc' => __('admin.users.filters.sort_options.created_asc'),
                        'name_asc' => __('admin.users.filters.sort_options.name_asc'),
                        'name_desc' => __('admin.users.filters.sort_options.name_desc'),
                    ])
                    ->native(false)
                    ->query(static function (): void {}),
                Filter::make('created_between')
                    ->label(__('admin.users.filters.created_between'))
                    ->form([
                        DatePicker::make('from')
                            ->label(__('admin.users.filters.date_from')),
                        DatePicker::make('until')
                            ->label(__('admin.users.filters.date_until')),
                    ])
                    ->query(function (Builder $query, array $data): void {
                        $from = $data['from'] ?? null;
                        $until = $data['until'] ?? null;

                        if ($from) {
                            $query->whereDate('users.created_at', '>=', $from);
                        }

                        if ($until) {
                            $query->whereDate('users.created_at', '<=', $until);
                        }
                    }),
                TrashedFilter::make(),
            ])
            ->recordActionsColumnLabel(AdminIcon::label('heroicon-o-bolt', __('admin.users.actions_column_title')))
            ->recordActionsAlignment('center')
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->authorize(fn (User $record): bool => UserResource::canView($record))
                        ->icon('heroicon-o-eye')
                        ->slideOver()
                        ->modalWidth(Width::ScreenLarge),
                    EditAction::make()
                        ->authorize(fn (User $record): bool => UserResource::canEdit($record))
                        ->icon('heroicon-o-pencil-square')
                        ->slideOver()
                        ->modalWidth(Width::FiveExtraLarge),
                    Action::make('toggle_verify')
                        ->authorize(fn (User $record): bool => UserResource::canEdit($record))
                        ->label(fn (User $record): HtmlString => self::switchActionLabel(
                            __('admin.actions.verified_toggle'),
                            $record->isVerified(),
                        ))
                        ->icon('heroicon-o-check-badge')
                        ->color(fn (User $record): string => $record->isVerified() ? 'warning' : 'success')
                        ->requiresConfirmation()
                        ->modalHeading(fn (User $record): string => self::confirmationHeading($record, 'verify'))
                        ->modalDescription(fn (User $record): string => self::confirmationDescription($record, 'verify'))
                        ->modalSubmitActionLabel(fn (User $record): string => self::confirmationSubmitLabel($record, 'verify'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->action(function (User $record): void {
                            $isVerified = app(AdminUserManagementService::class)->toggleVerify(auth()->user(), $record);

                            Notification::make()
                                ->success()
                                ->title($isVerified ? __('admin.users.verified') : __('admin.users.unverified'))
                                ->send();
                        }),
                    Action::make('toggle_ban')
                        ->authorize(fn (User $record): bool => UserResource::canEdit($record))
                        ->disabled(fn (User $record): bool => auth()->id() === $record->getKey())
                        ->label(fn (User $record): HtmlString => self::switchActionLabel(
                            __('admin.actions.ban_toggle'),
                            $record->isBanned(),
                        ))
                        ->icon(fn (User $record): string => $record->isBanned() ? 'heroicon-o-lock-open' : 'heroicon-o-no-symbol')
                        ->color(fn (User $record): string => $record->isBanned() ? 'success' : 'danger')
                        ->requiresConfirmation()
                        ->modalHeading(fn (User $record): string => self::confirmationHeading($record, 'ban'))
                        ->modalDescription(fn (User $record): string => self::confirmationDescription($record, 'ban'))
                        ->modalSubmitActionLabel(fn (User $record): string => self::confirmationSubmitLabel($record, 'ban'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->action(function (User $record): void {
                            $isBanned = app(AdminUserManagementService::class)->toggleBan(auth()->user(), $record);

                            Notification::make()
                                ->success()
                                ->title($isBanned ? __('admin.users.banned') : __('admin.users.unbanned'))
                                ->send();
                        }),
                    Action::make('change_role')
                        ->visible(fn (User $record): bool => auth()->id() !== $record->getKey() && app(AdminUserManagementService::class)->canManageRoles(auth()->user()))
                        ->label(__('admin.actions.change_role'))
                        ->icon('heroicon-o-shield-check')
                        ->schema([
                            Select::make('role_id')
                                ->label(__('admin.navigation.role'))
                                ->options(app(AdminUserManagementService::class)->roleOptionsFor(auth()->user()))
                                ->required()
                                ->searchable()
                                ->native(false),
                        ])
                        ->modalWidth(Width::Medium)
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->action(function (User $record, array $data): void {
                            app(AdminUserManagementService::class)->syncPrimaryRole(
                                auth()->user(),
                                $record,
                                $data['role_id'] ?? null,
                            );
                        }),
                    Action::make('grant_subscription')
                        ->authorize(fn (User $record): bool => Gate::allows('createForUser', [Subscription::class, $record]))
                        ->visible(fn (User $record): bool => Gate::allows('createForUser', [Subscription::class, $record]))
                        ->label(__('admin.actions.grant_subscription'))
                        ->icon('heroicon-o-sparkles')
                        ->schema(UserSubscriptionForm::components())
                        ->slideOver()
                        ->modalWidth(Width::FiveExtraLarge)
                        ->modalSubmitActionLabel(__('admin.actions.grant_subscription'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->action(function (User $record, array $data): void {
                            try {
                                app(AdminSubscriptionManagementService::class)->createForUser($record, $data);
                            } catch (ValidationException $exception) {
                                Notification::make()
                                    ->danger()
                                    ->title((string) collect($exception->errors())->flatten()->first())
                                    ->send();

                                throw new Halt;
                            }
                        }),
                    Action::make('request_password_reset')
                        ->authorize(fn (User $record): bool => UserResource::canEdit($record))
                        ->label(__('admin.actions.request_password_reset'))
                        ->icon('heroicon-o-key')
                        ->requiresConfirmation()
                        ->modalHeading(__('admin.users.confirmations.password_reset.heading'))
                        ->modalDescription(fn (User $record): string => __('admin.users.confirmations.password_reset.description', [
                            'user' => self::recordDisplayName($record),
                        ]))
                        ->modalSubmitActionLabel(__('admin.users.confirmations.password_reset.submit'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->action(function (User $record): void {
                            try {
                                app(AdminUserManagementService::class)->requestPasswordReset(auth()->user(), $record);
                            } catch (ValidationException $exception) {
                                Notification::make()
                                    ->danger()
                                    ->title((string) collect($exception->errors())->flatten()->first())
                                    ->send();

                                return;
                            }

                            Notification::make()
                                ->success()
                                ->title(__('admin.users.password_reset_sent'))
                                ->send();
                        }),
                    RestoreAction::make()
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->using(function (RestoreAction $action, User $record): bool {
                            try {
                                return app(AdminUserManagementService::class)->restoreByAdmin(auth()->user(), $record);
                            } catch (ValidationException $exception) {
                                Notification::make()
                                    ->danger()
                                    ->title((string) collect($exception->errors())->flatten()->first())
                                    ->send();

                                $action->cancel();
                            }
                        }),
                ])
                    ->label(__('admin.users.actions_column_title'))
                    ->icon('heroicon-o-ellipsis-horizontal')
                    ->button()
                    ->outlined(),
            ], position: RecordActionsPosition::AfterColumns)
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete')
                        ->using(function (DeleteBulkAction $action, EloquentCollection|Collection|LazyCollection $records): void {
                            $service = app(AdminUserManagementService::class);

                            $records->each(function (User $record) use ($action, $service): void {
                                try {
                                    $service->softDeleteByAdmin(auth()->user(), $record) || $action->reportBulkProcessingFailure();
                                } catch (ValidationException $exception) {
                                    $action->reportBulkProcessingFailure(
                                        'validation',
                                        (string) collect($exception->errors())->flatten()->first(),
                                    );
                                } catch (Throwable $exception) {
                                    $action->reportBulkProcessingFailure();
                                    report($exception);
                                }
                            });
                        }),
                ]),
            ]);
    }

    private static function identityDescription(User $record): string
    {
        return collect([
            filled($record->username) ? '@'.$record->username : null,
            $record->email,
        ])
            ->filter()
            ->map(fn (string $value): string => Str::limit($value, 38))
            ->implode(' | ');
    }

    private static function identityTooltip(User $record): string
    {
        return collect([
            $record->name,
            filled($record->username) ? '@'.$record->username : null,
            $record->email,
        ])
            ->filter()
            ->implode(' | ');
    }

    private static function subscriptionLabel(User $record): ?string
    {
        $subscription = $record->activeSubscription;
        $plan = $subscription?->plan;

        if (! $subscription || ! $plan) {
            return null;
        }

        $planName = trim((string) ($plan->name ?: $plan->code));
        $endsAt = $subscription->current_period_ends_at ?? $subscription->ends_at;

        if (! $endsAt) {
            return __('admin.users.subscription_no_expiry', ['plan' => $planName]);
        }

        $days = max(0, (int) now()->startOfDay()->diffInDays($endsAt->copy()->startOfDay(), false));

        if ($days === 0) {
            return __('admin.users.subscription_ends_today', ['plan' => $planName]);
        }

        return __('admin.users.subscription_days_left', [
            'plan' => $planName,
            'days' => $days,
        ]);
    }

    private static function subscriptionColor(User $record): string
    {
        $plan = $record->activeSubscription?->plan;
        $code = strtolower(trim((string) ($plan?->code ?: $plan?->name)));

        return match ($code) {
            'plus' => 'info',
            'premium' => 'warning',
            'vip' => 'success',
            'gift' => 'primary',
            default => $record->activeSubscription ? 'gray' : 'gray',
        };
    }

    private static function confirmationHeading(User $record, string $type): string
    {
        return __('admin.users.confirmations.'.self::confirmationKey($record, $type).'.heading');
    }

    private static function confirmationDescription(User $record, string $type): string
    {
        return __('admin.users.confirmations.'.self::confirmationKey($record, $type).'.description', [
            'user' => self::recordDisplayName($record),
        ]);
    }

    private static function confirmationSubmitLabel(User $record, string $type): string
    {
        return __('admin.users.confirmations.'.self::confirmationKey($record, $type).'.submit');
    }

    private static function confirmationKey(User $record, string $type): string
    {
        return match ($type) {
            'ban' => $record->isBanned() ? 'unban' : 'ban',
            default => $record->isVerified() ? 'unverify' : 'verify',
        };
    }

    private static function recordDisplayName(User $record): string
    {
        return collect([
            filled($record->username) ? '@'.$record->username : null,
            $record->name,
            $record->email,
        ])
            ->filter()
            ->first() ?: '#'.$record->getKey();
    }

    private static function countryOptions(): array
    {
        return Country::query()
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Country $country): array => [
                (string) $country->getKey() => $country->name,
            ])
            ->all();
    }

    private static function subscriptionPlanOptions(): array
    {
        return Plan::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Plan $plan): array => [
                (string) $plan->getKey() => trim((string) ($plan->name ?: $plan->code)),
            ])
            ->all();
    }

    private static function localeOptions(): array
    {
        return collect(config('localization.enabled', []))
            ->mapWithKeys(fn (array $locale, string $key): array => [
                $key => $locale['native'] ?? $key,
            ])
            ->all();
    }

    private static function applyRequestedOrder(Builder $query, ?string $order): Builder
    {
        return match ($order) {
            'created_asc' => $query->reorder('users.created_at', 'asc'),
            'name_asc' => $query->reorder('users.name', 'asc'),
            'name_desc' => $query->reorder('users.name', 'desc'),
            default => $query->reorder('users.created_at', 'desc'),
        };
    }

    private static function countryHtml(User $record): HtmlString
    {
        $country = $record->profile?->country;

        if (! $country) {
            return new HtmlString('-');
        }

        $flagUrl = e(FlagIcon::url(code: $country->code));
        $name = e($country->name);

        return new HtmlString(
            '<span class="admin-country-cell">'
            .'<img src="'.$flagUrl.'" alt="" loading="lazy" decoding="async" class="admin-country-cell__flag">'
            .'<span>'.$name.'</span>'
            .'</span>',
        );
    }

    private static function switchActionLabel(string $label, bool $active): HtmlString
    {
        return new HtmlString(
            '<span class="admin-action-switch'.($active ? ' is-active' : '').'">'
            .'<span class="admin-action-switch__text">'.e($label).'</span>'
            .'<span class="admin-action-switch__track" aria-hidden="true"><span></span></span>'
            .'</span>',
        );
    }

    /**
     * @return list<int>
     */
    private static function usersWhoseCoverageEndsBy(\Carbon\CarbonInterface $now, \Carbon\CarbonInterface $until): array
    {
        $ending = Subscription::query()
            ->grantingAt($now)
            ->whereHas('plan', fn (Builder $plan): Builder => $plan->where('code', '!=', FreeSubscriptionService::PLAN_CODE))
            ->whereNotNull('current_period_ends_at')
            ->whereBetween('current_period_ends_at', [$now, $until])
            ->get();
        $coverageEnds = SubscriptionQueue::coverageEnds($ending);

        return $ending
            ->filter(fn (Subscription $row): bool => ! ($coverageEnds[(int) $row->getKey()]?->greaterThan($until) ?? false))
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
