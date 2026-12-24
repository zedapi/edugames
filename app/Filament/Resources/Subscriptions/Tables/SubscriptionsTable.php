<?php

namespace App\Filament\Resources\Subscriptions\Tables;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\BillingPresentation;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Organizations\SeatService;
use App\Support\AdminIcon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class SubscriptionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => self::withLastPurchase($query)
                ->with(['user' => fn ($owner) => $owner->withTrashed()]))
            ->columns([
                TextColumn::make('id')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.fields.id')))
                    ->prefix('#')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereKey((int) (ctype_digit($id = ltrim($search, '#')) ? $id : 0)))
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('admin.fields.user')))
                    ->searchable()
                    ->description(fn (Subscription $record): ?string => collect([
                        filled($record->user?->username) ? '@'.$record->user->username : null,
                        $record->user?->trashed() ? __('admin.subscriptions.owner_closed') : null,
                    ])->filter()->implode(' · ') ?: null)
                    ->placeholder('-')
                    ->wrap(),
                TextColumn::make('plan.name')
                    ->label(AdminIcon::label('heroicon-o-sparkles', __('admin.navigation.plan')))
                    ->searchable()
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => __(SubscriptionStatus::labelKey($state)))
                    ->color(fn (mixed $state): string => BillingPresentation::subscriptionStatusColor($state))
                    ->sortable(),
                TextColumn::make('renewal')
                    ->label(AdminIcon::label('heroicon-o-arrow-path', __('admin.subscriptions.renewal')))
                    ->badge()
                    ->getStateUsing(fn (Subscription $record): string => $record->renewalState())
                    ->formatStateUsing(fn (string $state): string => BillingPresentation::renewalLabel($state))
                    ->color(fn (string $state): string => BillingPresentation::renewalColor($state)),
                TextColumn::make('renews_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.subscriptions.renews_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('current_period_ends_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.ends_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('source')
                    ->label(AdminIcon::label('heroicon-o-arrow-right-circle', __('admin.fields.source')))
                    ->badge()
                    ->formatStateUsing(function (?string $state): string {
                        $normalized = strtolower(trim((string) ($state ?: 'admin')));
                        $key = 'admin.subscriptions.sources.'.$normalized;

                        return __($key) !== $key ? __($key) : str($normalized)->replace(['-', '_'], ' ')->headline()->value();
                    })
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('provider_subscription_id')
                    ->label(AdminIcon::label('heroicon-o-link', __('admin.subscriptions.provider_reference')))
                    ->copyable()
                    ->searchable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_purchase_at')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('admin.subscriptions.last_purchase_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(),
            ])
            ->defaultSort(fn (Builder $query): Builder => self::newestActivityFirst($query), 'desc')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->multiple()
                    ->options(fn (): array => collect(SubscriptionStatus::cases())
                        ->mapWithKeys(fn (SubscriptionStatus $status): array => [
                            $status->value => __(SubscriptionStatus::labelKey($status)),
                        ])
                        ->all()),
                SelectFilter::make('renewal')
                    ->label(__('admin.subscriptions.renewal'))
                    ->options(collect([
                        Subscription::RENEWAL_PROVIDER_RENEWING,
                        Subscription::RENEWAL_PROVIDER_ENDING,
                        Subscription::RENEWAL_ORGANIZATION,
                        Subscription::RENEWAL_CARD_AUTO,
                        Subscription::RENEWAL_MANUAL,
                    ])->mapWithKeys(fn (string $state): array => [$state => BillingPresentation::renewalLabel($state)])->all())
                    // The seat exclusion repeats `renewalState()`'s ordering rather than
                    // living in the shared scopes, which `CheckoutService` and
                    // `SubscriptionReminderService` also read: the filter must partition
                    // the table exactly, and those two must keep refusing on the provider
                    // key alone.
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        Subscription::RENEWAL_PROVIDER_RENEWING => $query->whereNull('organization_subscription_id')->renewingWithProvider(),
                        Subscription::RENEWAL_PROVIDER_ENDING => $query->whereNull('organization_subscription_id')->endingWithProvider(),
                        Subscription::RENEWAL_ORGANIZATION => $query->organizationSeat(),
                        Subscription::RENEWAL_CARD_AUTO => $query->cardAutoRenewing(),
                        Subscription::RENEWAL_MANUAL => $query->locallyRenewed()->whereNot(fn (Builder $card): Builder => $card->cardAutoRenewing()),
                        default => $query,
                    }),
                SelectFilter::make('source')
                    ->label(__('admin.fields.source'))
                    ->multiple()
                    ->options(fn (): array => collect(['payment', 'import', 'admin', 'gift', 'referral', SeatService::SOURCE, 'free'])
                        ->mapWithKeys(fn (string $source): array => [$source => __('admin.subscriptions.sources.'.$source)])
                        ->all()),
                SelectFilter::make('plan_id')
                    ->label(__('admin.navigation.plan'))
                    ->options(fn (): array => Plan::query()
                        ->orderBy('sort_order')
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),
                SelectFilter::make('renewal_window')
                    ->label(__('admin.subscriptions.renewal_window'))
                    ->options([
                        '7' => __('admin.subscriptions.renewal_windows.7'),
                        '30' => __('admin.subscriptions.renewal_windows.30'),
                        'overdue' => __('admin.subscriptions.renewal_windows.overdue'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::renewalWindow($query, $data['value'] ?? null)),
                Filter::make('period_ends_at')
                    ->label(__('admin.fields.ends_at'))
                    ->form([
                        DatePicker::make('from')
                            ->label(__('admin.payments.date_from'))
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->native(false),
                        DatePicker::make('until')
                            ->label(__('admin.payments.date_until'))
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->native(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(
                            filled($data['from'] ?? null),
                            fn (Builder $scoped): Builder => $scoped->whereDate('current_period_ends_at', '>=', $data['from']),
                        )
                        ->when(
                            filled($data['until'] ?? null),
                            fn (Builder $scoped): Builder => $scoped->whereDate('current_period_ends_at', '<=', $data['until']),
                        ))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = __('admin.payments.date_from').': '.$data['from'];
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = __('admin.payments.date_until').': '.$data['until'];
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([
                Action::make('open_user')
                    ->label(__('admin.subscriptions.open_user'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->authorize(fn (Subscription $record): bool => $record->user !== null
                        && ! $record->user->trashed()
                        && Gate::allows('view', $record->user))
                    ->url(fn (Subscription $record): ?string => $record->user !== null && ! $record->user->trashed()
                        ? UserResource::getUrl('view', ['record' => $record->user])
                        : null),
                Action::make('cancel_at_provider')
                    ->label(__('admin.actions.cancel_at_provider'))
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->authorize(fn (Subscription $record): bool => Gate::allows('cancel', self::withOwner($record)))
                    ->visible(fn (Subscription $record): bool => app(ProviderCancellationService::class)->isCancellable($record))
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.subscriptions.provider_cancel_heading'))
                    ->modalDescription(fn (Subscription $record): string => self::cancelDescription($record))
                    ->modalSubmitActionLabel(__('admin.actions.cancel_at_provider'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(fn (Subscription $record) => self::cancelAtProvider($record)),
            ])
            ->toolbarActions([])
            ->emptyStateHeading(__('admin.subscriptions.empty'))
            ->emptyStateDescription(__('admin.subscriptions.empty_description'))
            ->emptyStateIcon('heroicon-o-arrow-path');
    }

    private static function withOwner(Subscription $record): Subscription
    {
        return (clone $record)->setRelation('user', $record->user()->withTrashed()->first());
    }

    private static function cancelDescription(Subscription $record): string
    {
        $owner = self::withOwner($record)->user;

        return implode(' ', array_filter([
            __('admin.subscriptions.provider_cancel_subject', [
                'owner' => filled($owner?->username) ? $owner->name.' (@'.$owner->username.')' : ($owner?->name ?? '-'),
                'plan' => $record->plan?->name ?? '-',
                'id' => $record->getKey(),
            ]),
            __('admin.subscriptions.provider_cancel_description'),
            $owner === null || $owner->trashed() || $owner->is_ban ? null : __($record->grantsAccess()
                ? 'admin.subscriptions.provider_cancel_access_kept'
                : 'admin.subscriptions.provider_cancel_access_none'),
        ]));
    }

    private static function cancelAtProvider(Subscription $record): void
    {
        $owner = self::withOwner($record)->user;
        $actor = Auth::guard('admin')->user() ?? Auth::user();
        $cancelled = app(ProviderCancellationService::class)->cancelNow((clone $record)->unsetRelations());

        app(AdminAuditLogService::class)->record(
            $actor instanceof User ? $actor : null,
            $owner,
            'subscription.provider_cancel_requested',
            __('admin.audit.summaries.subscription_provider_cancel_requested'),
            context: ['subscription_id' => $record->getKey(), 'confirmed' => $cancelled],
        );

        $notification = Notification::make()
            ->title(__($cancelled
                ? 'admin.subscriptions.provider_cancel_success'
                : 'admin.subscriptions.provider_cancel_failed'));

        ($cancelled ? $notification->success() : $notification->danger())->send();
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public static function purchased(Builder $query): Builder
    {
        return $query->whereHas('payments', fn (Builder $payments): Builder => self::purchasePayments($payments));
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public static function newestActivityFirst(Builder $query): Builder
    {
        $lastPurchase = self::purchasePayments((new Payment)->setConnection($query->getModel()->getConnectionName())->newQuery())
            ->selectRaw('MAX(payments.paid_at)')
            ->whereColumn('payments.subscription_id', 'subscriptions.id');

        return $query->orderByRaw(
            'COALESCE(('.$lastPurchase->toSql().'), subscriptions.created_at) DESC',
            $lastPurchase->getBindings(),
        );
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public static function withLastPurchase(Builder $query): Builder
    {
        return $query->withMax(
            ['payments as last_purchase_at' => fn (Builder $payments): Builder => self::purchasePayments($payments)],
            'paid_at',
        );
    }

    /**
     * @param  Builder<Payment>  $payments
     * @return Builder<Payment>
     */
    private static function purchasePayments(Builder $payments): Builder
    {
        return $payments
            ->whereIn('payments.status', [PaymentStatus::Paid->value, PaymentStatus::Refunded->value])
            ->whereNotNull('payments.paid_at')
            ->where(fn (Builder $real): Builder => $real->where('payments.is_synthetic', false)->orWhereNull('payments.is_synthetic'));
    }

    /**
     * The renewal date lives in `renews_at` only for a provider-managed row; every other
     * row — a locally charged one and an organization seat alike — carries the same fact
     * in its period end, with the legacy shape keeping it in `ends_at` alone. Reading one
     * column, or reusing the seat-excluding `locallyRenewed()` scope here, would answer
     * for one rail and drop the rest without saying so.
     *
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    private static function renewalWindow(Builder $query, ?string $window): Builder
    {
        if ($window === null) {
            return $query;
        }

        $notProviderManaged = fn (Builder $scoped): Builder => $scoped
            ->whereNot(fn (Builder $provider): Builder => $provider->providerManaged());

        $renewalDate = fn (Builder $scoped, callable $between): Builder => $scoped->where(
            fn (Builder $group): Builder => $group
                ->where(fn (Builder $provider): Builder => $between($provider->providerManaged(), 'renews_at'))
                ->orWhere(fn (Builder $local): Builder => $between(
                    $notProviderManaged($local),
                    'current_period_ends_at',
                ))
                ->orWhere(fn (Builder $legacy): Builder => $between(
                    $notProviderManaged($legacy)->whereNull('current_period_ends_at'),
                    'ends_at',
                )),
        );

        if ($window === 'overdue') {
            return $renewalDate(
                $query->whereIn('status', SubscriptionStatus::accessGrantingValues()),
                fn (Builder $scoped, string $column): Builder => $scoped->whereNotNull($column)->where($column, '<', now()),
            );
        }

        $days = (int) $window;

        if ($days <= 0) {
            return $query;
        }

        return $renewalDate(
            $query->whereIn('status', SubscriptionStatus::accessGrantingValues()),
            fn (Builder $scoped, string $column): Builder => $scoped->whereBetween($column, [now(), now()->addDays($days)->endOfDay()]),
        );
    }
}
