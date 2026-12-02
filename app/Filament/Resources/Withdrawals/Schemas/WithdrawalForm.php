<?php

namespace App\Filament\Resources\Withdrawals\Schemas;

use App\Models\Withdrawal;
use App\Services\Billing\WithdrawalManagementService;
use App\Support\Money;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class WithdrawalForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components(self::components());
    }

    public static function components(): array
    {
        return [
            Section::make(__('admin.withdrawals.balance_section'))
                ->icon('heroicon-o-wallet')
                ->schema([
                    Placeholder::make('available_balance')
                        ->label(__('admin.withdrawals.available_balance'))
                        ->content(fn (?Withdrawal $record): string => self::formattedAvailableBalance($record)),
                ]),
            Section::make(__('admin.sections.content'))
                ->icon('heroicon-o-arrow-trending-down')
                ->columns(2)
                ->schema([
                    TextInput::make('amount_minor')
                        ->label(__('billing.amount'))
                        ->prefixIcon('heroicon-o-banknotes')
                        ->numeric()
                        ->minValue(1)
                        ->step('0.01')
                        ->required()
                        ->formatStateUsing(fn (mixed $state): int|float => Money::major((int) $state))
                        ->helperText(fn (Get $get, ?Withdrawal $record): ?string => self::balanceHelperText($get, $record))
                        ->rule(fn (Get $get, ?Withdrawal $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record): void {
                            if (! filled($value)) {
                                return;
                            }

                            $status = self::currentStatus($get, $record);

                            if (! Withdrawal::affectsBalance($status)) {
                                return;
                            }

                            $amountMinor = Money::toMinor($value);

                            if ($amountMinor <= 0) {
                                return;
                            }

                            $service = app(WithdrawalManagementService::class);
                            $availableMinor = $service->availableBalance($record);

                            if ($amountMinor <= $availableMinor) {
                                return;
                            }

                            $fail(__('admin.withdrawals.errors.insufficient_balance', [
                                'amount' => $service->formatMoney(Money::major($availableMinor)),
                            ]));
                        }),
                    Select::make('status')
                        ->label(__('admin.fields.status'))
                        ->prefixIcon('heroicon-o-check-circle')
                        ->options(self::statusOptions())
                        ->default(Withdrawal::STATUS_PENDING)
                        ->required()
                        ->live()
                        ->native(false),
                    Select::make('destination_type')
                        ->label(__('admin.fields.destination_type'))
                        ->prefixIcon('heroicon-o-map-pin')
                        ->options(self::destinationOptions())
                        ->default(Withdrawal::DESTINATION_BANK_CARD)
                        ->required()
                        ->native(false),
                    TextInput::make('reference')
                        ->label(__('admin.fields.reference'))
                        ->prefixIcon('heroicon-o-hashtag')
                        ->maxLength(120),
                    TextInput::make('destination_label')
                        ->label(__('admin.fields.destination'))
                        ->prefixIcon('heroicon-o-map-pin')
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Textarea::make('note')
                        ->label(__('admin.fields.description'))
                        ->rows(4)
                        ->columnSpanFull(),
                    DateTimePicker::make('processed_at')
                        ->label(__('admin.fields.processed_at'))
                        ->prefixIcon('heroicon-o-clock')
                        ->seconds(false)
                        ->required(fn (Get $get): bool => $get('status') === Withdrawal::STATUS_PAID)
                        ->visible(fn (Get $get): bool => $get('status') === Withdrawal::STATUS_PAID)
                        ->dehydrated(fn (Get $get): bool => $get('status') === Withdrawal::STATUS_PAID)
                        ->columnSpanFull(),
                ]),
        ];
    }

    private static function statusOptions(): array
    {
        return collect(Withdrawal::statuses())
            ->mapWithKeys(fn (string $status): array => [$status => __('admin.withdrawals.statuses.'.$status)])
            ->all();
    }

    private static function destinationOptions(): array
    {
        return collect(Withdrawal::destinationTypes())
            ->mapWithKeys(fn (string $type): array => [$type => __('admin.withdrawals.destination_types.'.$type)])
            ->all();
    }

    private static function balanceHelperText(Get $get, ?Withdrawal $record): ?string
    {
        $status = self::currentStatus($get, $record);

        if (! Withdrawal::affectsBalance($status)) {
            return null;
        }

        return __('admin.withdrawals.available_balance').': '.self::formattedAvailableBalance($record);
    }

    private static function formattedAvailableBalance(?Withdrawal $record): string
    {
        $service = app(WithdrawalManagementService::class);

        return $service->formatMoney(Money::major($service->availableBalance($record)));
    }

    private static function currentStatus(Get $get, ?Withdrawal $record): string
    {
        $status = strtolower(trim((string) ($get('status') ?? $record?->status ?? Withdrawal::STATUS_PENDING)));

        return in_array($status, Withdrawal::statuses(), true)
            ? $status
            : Withdrawal::STATUS_PENDING;
    }
}
