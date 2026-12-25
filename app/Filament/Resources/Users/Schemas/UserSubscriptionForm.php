<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Support\Str;

class UserSubscriptionForm
{
    private const DURATION_PRESET_MONTHS = [1, 3, 6, 12, 24];

    private const LATEST_END = '2037-12-31 23:59:59';

    public static function components(string $prefix = '', bool $toggleable = false): array
    {
        $isRequired = fn (Get $get): bool => ! $toggleable || (bool) $get(self::field($prefix, 'enabled'));

        $durationPreset = ToggleButtons::make(self::field($prefix, 'duration_preset_months'))
            ->label(__('admin.subscriptions.duration_presets.label'))
            ->options(self::durationPresetOptions())
            ->inline()
            ->live()
            ->dehydrated(false)
            ->hiddenOn('edit')
            ->columnSpanFull()
            ->afterStateUpdated(fn (Set $set, mixed $state) => self::applyDurationPreset($set, $state, $prefix));

        $fields = [
            Select::make(self::field($prefix, 'plan_id'))
                ->label(__('admin.navigation.plan'))
                ->prefixIcon('heroicon-o-sparkles')
                ->options(app(AdminSubscriptionManagementService::class)->planOptions())
                ->searchable()
                ->preload()
                ->required($isRequired)
                ->native(false)
                ->live()
                ->afterStateUpdated(function (Field $component, HasSchemas $livewire, Get $get, Set $set, int|string|null $state) use ($prefix): void {
                    self::syncEndsAt($component, $livewire, $get, $set, $state, $prefix);
                    self::syncPaymentAmountWithPlan($get, $set, $prefix);
                }),
            Select::make(self::field($prefix, 'status'))
                ->label(__('admin.fields.status'))
                ->prefixIcon('heroicon-o-check-circle')
                ->options(self::statusOptions())
                ->default(SubscriptionStatus::Active->value)
                ->required($isRequired)
                ->live()
                ->native(false),
            TextInput::make(self::field($prefix, 'payment_amount'))
                ->label(__('billing.amount'))
                ->prefixIcon('heroicon-o-banknotes')
                ->suffix(__('pricing.currency_label'))
                ->numeric()
                ->default(0)
                ->minValue(0)
                ->maxValue(fn (Get $get): int|float => self::planPriceMajor($get(self::field($prefix, 'plan_id'))))
                ->step('1')
                ->hiddenOn('edit')
                ->helperText(__('admin.subscriptions.grant_amount_hint')),
            DateTimePicker::make(self::field($prefix, 'starts_at'))
                ->label(__('admin.fields.starts_at'))
                ->prefixIcon('heroicon-o-calendar-days')
                ->seconds(false)
                ->default(app(AdminSubscriptionManagementService::class)->defaultStartAt())
                ->required($isRequired)
                ->live()
                ->afterStateUpdated(fn (Field $component, HasSchemas $livewire, Get $get, Set $set) => self::syncEndsAt($component, $livewire, $get, $set, $get(self::field($prefix, 'plan_id')), $prefix)),
            DateTimePicker::make(self::field($prefix, 'ends_at'))
                ->label(__('admin.fields.ends_at'))
                ->prefixIcon('heroicon-o-clock')
                ->seconds(false)
                ->default(app(AdminSubscriptionManagementService::class)->defaultEndsAtForPlanId(null))
                ->maxDate(self::LATEST_END)
                ->validationMessages(['before_or_equal' => __('admin.subscriptions.ends_at_too_late')])
                ->required($isRequired)
                ->live(onBlur: true)
                ->afterStateUpdated(fn (Field $component, HasSchemas $livewire, Set $set) => self::clearDurationPresetAfterManualEnd($component, $livewire, $set, $prefix))
                ->helperText(fn (string $operation): string => __($operation === 'edit' ? 'admin.subscriptions.ends_at_help_edit' : 'admin.subscriptions.ends_at_help')),
            $durationPreset,
            Textarea::make(self::field($prefix, 'cancellation_reason'))
                ->label(__('admin.subscriptions.cancellation_reason'))
                ->rows(3)
                ->maxLength(500)
                ->visible(fn (Get $get): bool => self::statusEquals($get(self::field($prefix, 'status')), SubscriptionStatus::Cancelled))
                ->dehydrated(fn (Get $get): bool => self::statusEquals($get(self::field($prefix, 'status')), SubscriptionStatus::Cancelled)),
            DateTimePicker::make(self::field($prefix, 'cancelled_at'))
                ->label(__('admin.subscriptions.cancelled_at'))
                ->prefixIcon('heroicon-o-no-symbol')
                ->seconds(false)
                ->visible(fn (Get $get): bool => self::statusEquals($get(self::field($prefix, 'status')), SubscriptionStatus::Cancelled))
                ->dehydrated(fn (Get $get): bool => self::statusEquals($get(self::field($prefix, 'status')), SubscriptionStatus::Cancelled)),
        ];

        if (! $toggleable) {
            return $fields;
        }

        foreach (array_filter($fields, fn ($field): bool => $field !== $durationPreset) as $field) {
            $field
                ->visible(fn (Get $get): bool => (bool) $get(self::field($prefix, 'enabled')))
                ->dehydrated(fn (Get $get): bool => (bool) $get(self::field($prefix, 'enabled')));
        }

        $durationPreset->visible(fn (Get $get): bool => (bool) $get(self::field($prefix, 'enabled')));

        return $fields;
    }

    public static function extract(array $data, string $prefix): array
    {
        $payload = [];

        foreach (self::fieldKeys() as $key) {
            $field = self::field($prefix, $key);

            if (! array_key_exists($field, $data)) {
                continue;
            }

            $payload[$key] = $data[$field];
            unset($data[$field]);
        }

        return [$payload, $data];
    }

    public static function field(string $prefix, string $field): string
    {
        return $prefix.$field;
    }

    private static function fieldKeys(): array
    {
        return [
            'enabled',
            'plan_id',
            'status',
            'payment_amount',
            'starts_at',
            'ends_at',
            'cancellation_reason',
            'cancelled_at',
        ];
    }

    private static function statusOptions(): array
    {
        return [
            SubscriptionStatus::Trialing->value => __('admin.subscriptions.statuses.trialing'),
            SubscriptionStatus::Active->value => __('admin.subscriptions.statuses.active'),
            SubscriptionStatus::PastDue->value => __('admin.subscriptions.statuses.past_due'),
            SubscriptionStatus::Cancelled->value => __('admin.subscriptions.statuses.cancelled'),
            SubscriptionStatus::Expired->value => __('admin.subscriptions.statuses.expired'),
            SubscriptionStatus::Refunded->value => __('admin.subscriptions.statuses.refunded'),
        ];
    }

    private static function durationPresetOptions(): array
    {
        $options = [];

        foreach (self::DURATION_PRESET_MONTHS as $months) {
            $options[$months] = trans_choice('admin.subscriptions.duration_presets.option', $months, ['count' => $months]);
        }

        return $options;
    }

    private static function applyDurationPreset(Set $set, mixed $months, string $prefix): void
    {
        if (! filled($months)) {
            return;
        }

        $startsAt = app(AdminSubscriptionManagementService::class)->defaultStartAt();

        $set(self::field($prefix, 'starts_at'), $startsAt->format('Y-m-d H:i:s'));
        $set(self::field($prefix, 'ends_at'), $startsAt->addMonthsNoOverflow((int) $months)->format('Y-m-d H:i:s'));
    }

    private static function clearDurationPresetAfterManualEnd(Field $endsAt, HasSchemas $livewire, Set $set, string $prefix): void
    {
        if (self::changedThisRequest($endsAt, $livewire, $prefix, 'duration_preset_months')) {
            return;
        }

        $set(self::field($prefix, 'duration_preset_months'), null);
    }

    private static function changedThisRequest(Field $sibling, HasSchemas $livewire, string $prefix, string $key): bool
    {
        $path = Str::beforeLast($sibling->getStatePath(), '.').'.'.self::field($prefix, $key);

        return (string) data_get($livewire, $path) !== (string) $livewire->getOldSchemaState($path);
    }

    private static function syncEndsAt(Field $component, HasSchemas $livewire, Get $get, Set $set, int|string|null $planId, string $prefix): void
    {
        $startsAt = $get(self::field($prefix, 'starts_at'));
        $presetMonths = $get(self::field($prefix, 'duration_preset_months'));
        $endTypedThisRequest = self::changedThisRequest($component, $livewire, $prefix, 'ends_at')
            && ! self::changedThisRequest($component, $livewire, $prefix, 'duration_preset_months');

        if (filled($presetMonths) && ! $endTypedThisRequest) {
            if (filled($startsAt)) {
                $endsAt = CarbonImmutable::parse($startsAt)->addMonthsNoOverflow((int) $presetMonths);
                $set(self::field($prefix, 'ends_at'), $endsAt->format('Y-m-d H:i:s'));
            }

            return;
        }

        if (! filled($planId)) {
            return;
        }

        $endsAt = app(AdminSubscriptionManagementService::class)->defaultEndsAtForPlanId($planId, $startsAt);

        $set(self::field($prefix, 'ends_at'), $endsAt->format('Y-m-d H:i:s'));
    }

    private static function syncPaymentAmountWithPlan(Get $get, Set $set, string $prefix): void
    {
        if (! filled($get(self::field($prefix, 'payment_amount')))) {
            $set(self::field($prefix, 'payment_amount'), 0);
        }
    }

    private static function planPriceMajor(mixed $planId): int|float
    {
        $priceMinor = is_numeric($planId)
            ? Plan::query()->whereKey((int) $planId)->value('price_minor')
            : null;

        return Money::major((int) ($priceMinor ?? 0));
    }

    private static function statusEquals(mixed $status, SubscriptionStatus $expected): bool
    {
        return SubscriptionStatus::normalize($status) === $expected;
    }
}
