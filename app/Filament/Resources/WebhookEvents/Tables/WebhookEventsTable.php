<?php

namespace App\Filament\Resources\WebhookEvents\Tables;

use App\Filament\Resources\WebhookEvents\WebhookEventResource;
use App\Filament\Support\BillingPresentation;
use App\Models\WebhookEvent;
use App\Support\AdminIcon;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class WebhookEventsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('provider.code')
                    ->label(AdminIcon::label('heroicon-o-credit-card', __('billing.provider')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state, WebhookEvent $record): string => BillingPresentation::providerLabel($state, $record->provider?->name))
                    ->color(fn (?string $state): string => BillingPresentation::providerColor($state))
                    ->sortable(),
                TextColumn::make('event')
                    ->label(AdminIcon::label('heroicon-o-bolt', __('admin.webhook_events.event')))
                    ->getStateUsing(fn (WebhookEvent $record): string => $record->eventName())
                    ->badge()
                    ->color('gray')
                    ->wrap(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => __('admin.webhook_events.statuses.'.match ($state) {
                        WebhookEvent::STATUS_PROCESSED => 'processed',
                        WebhookEvent::STATUS_IGNORED => 'ignored',
                        WebhookEvent::STATUS_REFUSED => 'refused',
                        default => 'received',
                    }))
                    ->color(fn (?string $state): string => BillingPresentation::webhookStatusColor($state))
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.webhook_events.received_at')))
                    ->dateTime('d.m.Y H:i')
                    ->description(fn (WebhookEvent $record): ?string => $record->status === WebhookEvent::STATUS_RECEIVED && $record->created_at !== null
                        ? __('admin.webhook_events.stuck_for', ['duration' => $record->created_at->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE)])
                        : null)
                    ->sortable(),
                TextColumn::make('processed_at')
                    ->label(AdminIcon::label('heroicon-o-check-badge', __('admin.webhook_events.processed_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('external_event_id')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.webhook_events.reference')))
                    ->copyable()
                    ->searchable()
                    ->placeholder('-')
                    ->limit(48)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                Filter::make('unprocessed')
                    ->label(__('admin.webhook_events.filters.unprocessed'))
                    // Same window as the navigation badge, so the count and this list agree.
                    ->query(fn (Builder $query): Builder => $query
                        ->unprocessed()
                        ->where('created_at', '>=', now()->subDays(WebhookEventResource::STUCK_WINDOW_DAYS)))
                    ->default(),
                SelectFilter::make('provider_id')
                    ->label(__('billing.provider'))
                    ->options(fn (): array => BillingPresentation::providerOptions()),
                Filter::make('created_at')
                    ->label(__('admin.webhook_events.received_at'))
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
                            fn (Builder $scoped): Builder => $scoped->where('created_at', '>=', Carbon::parse($data['from'])->startOfDay()),
                        )
                        ->when(
                            filled($data['until'] ?? null),
                            fn (Builder $scoped): Builder => $scoped->where('created_at', '<', Carbon::parse($data['until'])->startOfDay()->addDay()),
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
                Action::make('payload')
                    ->label(__('admin.webhook_events.view_payload'))
                    ->icon('heroicon-o-code-bracket')
                    ->color('gray')
                    ->modalHeading(__('admin.webhook_events.payload_heading'))
                    ->modalDescription(__('admin.webhook_events.payload_description'))
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->modalContent(fn (WebhookEvent $record) => view(
                        'filament.actions.webhook-event-payload',
                        ['payload' => self::prettyPayload($record)],
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('admin.actions.cancel')),
            ])
            ->toolbarActions([])
            ->emptyStateHeading(__('admin.webhook_events.empty'))
            ->emptyStateDescription(__('admin.webhook_events.empty_description'))
            ->emptyStateIcon('heroicon-o-bolt');
    }

    /**
     * The stored payload is already redacted at write time by
     * {@see \App\Services\Billing\WebhookAuditService::safeAuditPayload()} — secrets
     * replaced, personal identifiers one-way traced — so this renders what is on the row
     * and never re-reads the provider.
     */
    private static function prettyPayload(WebhookEvent $event): string
    {
        $encoded = json_encode(
            $event->payload ?? [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return $encoded !== false ? $encoded : '{}';
    }
}
