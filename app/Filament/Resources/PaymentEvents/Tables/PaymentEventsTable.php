<?php

namespace App\Filament\Resources\PaymentEvents\Tables;

use App\Filament\Support\BillingPresentation;
use App\Models\PaymentEvent;
use App\Support\AdminIcon;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class PaymentEventsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.payment_events.recorded_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('event')
                    ->label(AdminIcon::label('heroicon-o-exclamation-triangle', __('admin.payment_events.event')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::eventLabel($state))
                    ->color(fn (?string $state, PaymentEvent $record): string => self::severityColor($record))
                    ->wrap()
                    ->sortable(),
                TextColumn::make('severity')
                    ->label(AdminIcon::label('heroicon-o-signal', __('admin.payment_events.severity')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state, PaymentEvent $record): string => __('admin.payment_events.severities.'.$record->severityLevel()))
                    ->color(fn (?string $state, PaymentEvent $record): string => self::severityColor($record))
                    ->sortable(),
                TextColumn::make('provider.code')
                    ->label(AdminIcon::label('heroicon-o-credit-card', __('billing.provider')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state, PaymentEvent $record): string => BillingPresentation::providerLabel($state, $record->provider?->name))
                    ->color(fn (?string $state): string => BillingPresentation::providerColor($state))
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('amount_minor')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('admin.payment_events.amount')))
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : Money::fromMinor($state))
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('payment_id')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.payment_events.payment')))
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('external_id')
                    ->label(AdminIcon::label('heroicon-o-link', __('admin.payment_events.reference')))
                    ->copyable()
                    ->searchable()
                    ->placeholder('-')
                    ->limit(48)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('request_id')
                    ->label(AdminIcon::label('heroicon-o-finger-print', __('admin.payment_events.request')))
                    ->copyable()
                    ->searchable()
                    ->placeholder('-')
                    ->limit(36)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('event')
                    ->label(__('admin.payment_events.event'))
                    ->multiple()
                    ->options(fn (): array => collect(PaymentEvent::EVENTS)
                        ->mapWithKeys(fn (string $event): array => [$event => self::eventLabel($event)])
                        ->all()),
                SelectFilter::make('provider_id')
                    ->label(__('billing.provider'))
                    ->options(fn (): array => BillingPresentation::providerOptions()),
                SelectFilter::make('severity')
                    ->label(__('admin.payment_events.severity'))
                    ->options(fn (): array => collect(PaymentEvent::SEVERITIES)
                        ->mapWithKeys(fn (string $severity): array => [$severity => __('admin.payment_events.severities.'.$severity)])
                        ->all()),
                Filter::make('created_at')
                    ->label(__('admin.payment_events.recorded_at'))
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
                Action::make('context')
                    ->label(__('admin.payment_events.view_context'))
                    ->icon('heroicon-o-code-bracket')
                    ->color('gray')
                    ->modalHeading(__('admin.payment_events.context_heading'))
                    ->modalDescription(__('admin.payment_events.context_description'))
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalContent(fn (PaymentEvent $record) => view(
                        'filament.actions.webhook-event-payload',
                        ['payload' => self::prettyContext($record)],
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('admin.actions.cancel')),
            ])
            ->toolbarActions([])
            ->emptyStateHeading(__('admin.payment_events.empty'))
            ->emptyStateDescription(__('admin.payment_events.empty_description'))
            ->emptyStateIcon('heroicon-o-shield-check');
    }

    /**
     * An event outside the shipped vocabulary — a row written before a key was retired —
     * renders its stored key rather than an empty cell.
     */
    private static function eventLabel(?string $event): string
    {
        $key = 'admin.payment_events.events.'.(string) $event;

        return __($key) !== $key ? __($key) : (string) $event;
    }

    private static function severityColor(PaymentEvent $event): string
    {
        return $event->severityLevel() === PaymentEvent::SEVERITY_WARNING ? 'warning' : 'danger';
    }

    /**
     * The stored context is already redacted at write time by
     * {@see \App\Services\Billing\PaymentEventRecorder::safeContext()} — secrets replaced,
     * personal identifiers reduced to a one-way trace — so this renders what is on the row.
     */
    private static function prettyContext(PaymentEvent $event): string
    {
        $encoded = json_encode(
            $event->context ?? [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return $encoded !== false ? $encoded : '{}';
    }
}
