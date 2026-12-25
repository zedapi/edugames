<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Subscriptions\Tables\SubscriptionsTable;
use App\Filament\Resources\Users\Schemas\UserSubscriptionForm;
use App\Filament\Support\BillingPresentation;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Support\AdminIcon;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.subscription'))
                    ->icon('heroicon-o-sparkles')
                    ->columns(2)
                    ->schema(UserSubscriptionForm::components()),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->modifyQueryUsing(fn (Builder $query): Builder => SubscriptionsTable::withLastPurchase($query->with(['user', 'plan'])))
            ->columns([
                TextColumn::make('plan.name')
                    ->label(AdminIcon::label('heroicon-o-sparkles', __('admin.navigation.plan')))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => __(SubscriptionStatus::labelKey($state)))
                    ->color(fn (mixed $state): string => BillingPresentation::subscriptionStatusColor($state))
                    ->sortable(),
                TextColumn::make('source')
                    ->label(AdminIcon::label('heroicon-o-arrow-right-circle', __('admin.fields.source')))
                    ->badge()
                    ->formatStateUsing(function (?string $state): string {
                        $normalized = strtolower(trim((string) ($state ?: 'admin')));
                        $key = 'admin.subscriptions.sources.'.$normalized;

                        return __($key) !== $key ? __($key) : str($normalized)->replace(['-', '_'], ' ')->headline()->value();
                    })
                    ->sortable(),
                TextColumn::make('renewal')
                    ->label(AdminIcon::label('heroicon-o-arrow-path', __('admin.subscriptions.renewal')))
                    ->badge()
                    ->getStateUsing(fn (Subscription $record): string => $record->renewalState())
                    ->formatStateUsing(fn (string $state): string => BillingPresentation::renewalLabel($state))
                    ->color(fn (string $state): string => BillingPresentation::renewalColor($state)),
                TextColumn::make('renews_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.subscriptions.renews_at')))
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('provider_subscription_id')
                    ->label(AdminIcon::label('heroicon-o-link', __('admin.subscriptions.provider_reference')))
                    ->copyable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('current_period_starts_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.starts_at')))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('current_period_ends_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.ends_at')))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('last_purchase_at')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('admin.subscriptions.last_purchase_at')))
                    ->dateTime()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.created_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->defaultSort(fn (Builder $query): Builder => SubscriptionsTable::newestActivityFirst($query), 'desc')
            ->headerActions([
                CreateAction::make()
                    ->icon('heroicon-o-plus-circle')
                    ->authorize(function (): bool {
                        $owner = $this->getOwnerRecord();

                        return $owner instanceof User
                            && Gate::allows('createForUser', [Subscription::class, $owner]);
                    })
                    ->createAnother(false)
                    ->slideOver()
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalSubmitActionLabel(__('admin.actions.grant_subscription'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->using(function (array $data): Subscription {
                        $owner = $this->getOwnerRecord();

                        if (! $owner instanceof User) {
                            throw new \RuntimeException('Subscription owner record is invalid.');
                        }

                        try {
                            return app(AdminSubscriptionManagementService::class)->createForUser($owner, $data);
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->danger()
                                ->title((string) collect($exception->errors())->flatten()->first())
                                ->send();

                            throw new Halt;
                        }
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->icon('heroicon-o-pencil-square')
                    ->authorize(fn (Subscription $record): bool => Gate::allows('update', $record))
                    ->visible(fn (Subscription $record): bool => ! $record->isProviderManaged()
                        && $record->organization_subscription_id === null)
                    ->slideOver()
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalSubmitActionLabel(__('admin.actions.save'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->using(fn (Subscription $record, array $data): Subscription => app(AdminSubscriptionManagementService::class)->update($record, $data)),
                Action::make('revoke_admin_grant')
                    ->label(__('admin.actions.revoke_subscription'))
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->authorize(fn (Subscription $record): bool => Gate::allows('cancel', $record))
                    ->visible(fn (Subscription $record): bool => $record->grantsAccess()
                        && app(AdminSubscriptionManagementService::class)->isAdminGrant($record))
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.subscriptions.revoke_heading'))
                    ->modalDescription(__('admin.subscriptions.revoke_description'))
                    ->modalSubmitActionLabel(__('admin.actions.revoke_subscription'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        Textarea::make('reason')
                            ->label(__('admin.subscriptions.revoke_reason'))
                            ->helperText(__('admin.subscriptions.revoke_reason_help'))
                            ->rows(4)
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (Subscription $record, array $data): void {
                        app(AdminSubscriptionManagementService::class)->cancelImmediately(
                            $record,
                            (string) ($data['reason'] ?? ''),
                        );

                        Notification::make()
                            ->success()
                            ->title(__('admin.audit.summaries.subscription_revoked'))
                            ->send();
                    }),
                Action::make('cancel_at_period_end')
                    ->label(__('admin.actions.cancel_subscription_at_period_end'))
                    ->icon('heroicon-o-clock')
                    ->color('warning')
                    ->authorize(fn (Subscription $record): bool => Gate::allows('cancel', $record))
                    ->visible(fn (Subscription $record): bool => $record->grantsAccess()
                        && ! $record->cancel_at_period_end
                        && app(AdminSubscriptionManagementService::class)->isAdminGrant($record))
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.subscriptions.schedule_cancel_heading'))
                    ->modalDescription(__('admin.subscriptions.schedule_cancel_description'))
                    ->modalSubmitActionLabel(__('admin.actions.cancel_subscription_at_period_end'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        Textarea::make('reason')
                            ->label(__('admin.subscriptions.revoke_reason'))
                            ->helperText(__('admin.subscriptions.revoke_reason_help'))
                            ->rows(4)
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (Subscription $record, array $data): void {
                        app(AdminSubscriptionManagementService::class)->cancelAtPeriodEnd(
                            $record,
                            (string) ($data['reason'] ?? ''),
                        );

                        Notification::make()
                            ->success()
                            ->title(__('admin.audit.summaries.subscription_cancellation_scheduled'))
                            ->send();
                    }),
            ]);
    }
}
