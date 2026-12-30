<?php

namespace App\Filament\Resources\Payments\Tables;

use App\Services\Organizations\LicencePaymentWriter;
use App\Enums\PaymentStatus;
use App\Filament\Support\BillingPresentation;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentSettlementCalculator;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use App\Services\Billing\SupportRefundRequestService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Support\AdminIcon;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PaymentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('public_id')
                    ->label(__('admin.fields.code'))
                    ->icon('heroicon-o-hashtag')
                    ->formatStateUsing(fn (Payment $record): string => $record->displayReference())
                    ->copyable()
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('user.name')
                    ->label(__('admin.fields.user'))
                    ->icon('heroicon-o-user-circle')
                    ->searchable()
                    ->description(fn (Payment $record): ?string => filled($record->user?->username) ? '@'.$record->user->username : null)
                    ->placeholder('-')
                    ->wrap(),
                TextColumn::make('plan.name')
                    ->label(__('billing.plan'))
                    ->icon('heroicon-o-sparkles')
                    ->searchable()
                    ->placeholder('-')
                    ->wrap(),
                TextColumn::make('subscription_id')
                    ->label(AdminIcon::label('heroicon-o-link', __('admin.sections.subscription')))
                    ->formatStateUsing(fn (mixed $state): string => filled($state) ? '#'.$state : '-')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('provider.code')
                    ->label(AdminIcon::label('heroicon-o-credit-card', __('billing.provider')))
                    ->icon('heroicon-o-credit-card')
                    ->badge()
                    ->formatStateUsing(fn (?string $state, Payment $record): string => __('billing.providers.'.($state ?: 'unknown').'.title') !== 'billing.providers.'.($state ?: 'unknown').'.title'
                        ? __('billing.providers.'.($state ?: 'unknown').'.title')
                        : ($record->provider?->name ?: __('billing.unknown_provider')))
                    ->color(fn (?string $state): string => self::providerColor($state))
                    ->sortable(),
                TextColumn::make('amount_minor')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('billing.amount')))
                    ->icon('heroicon-o-banknotes')
                    ->formatStateUsing(fn (mixed $state, Payment $record): string => Money::format((int) $state, (string) ($record->currency ?: 'UZS')))
                    ->tooltip(fn (Payment $record): ?string => $record->gross_minor !== null && (int) $record->gross_minor !== (int) $record->amount_minor
                        ? __('admin.payments.paid_by_customers', ['amount' => Money::format((int) $record->gross_minor, (string) ($record->currency ?: 'UZS'))])
                        : null)
                    ->sortable(),
                TextColumn::make('tax_minor')
                    ->label(__('admin.payments.tax_amount'))
                    ->formatStateUsing(fn (mixed $state, Payment $record): string => Money::format((int) $state, (string) ($record->currency ?: 'UZS')))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('fee_minor')
                    ->label(__('admin.payments.fee_amount'))
                    ->state(fn (Payment $record): int|string|null => ($record->settlement['source'] ?? null) === PaymentSettlementCalculator::SOURCE_RATE_UNKNOWN
                        ? __('admin.payments.settlement_rate_unknown_short')
                        : ($record->feeRetainedMinor() ?? self::settlementShortNote($record)))
                    ->formatStateUsing(fn (mixed $state, Payment $record): string => self::settlementFigure($state, $record))
                    ->tooltip(fn (Payment $record): ?string => self::settlementNote($record))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('net_minor')
                    ->label(__('admin.payments.net_amount'))
                    ->state(fn (Payment $record): int|string|null => $record->netRetainedMinor() ?? self::settlementShortNote($record))
                    ->formatStateUsing(fn (mixed $state, Payment $record): string => self::settlementFigure($state, $record))
                    ->tooltip(fn (Payment $record): ?string => self::settlementNote($record))
                    ->color(fn (Payment $record): ?string => $record->net_minor === null && $record->settlement !== null ? 'warning' : null)
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->icon('heroicon-o-check-circle')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => __('billing.statuses.'.(self::normalizeStatus($state) ?: 'pending')))
                    ->color(fn (mixed $state): string => self::statusColor(self::normalizeStatus($state)))
                    ->sortable(),
                TextColumn::make('refund_review_status')
                    ->label(AdminIcon::label('heroicon-o-exclamation-triangle', __('admin.payments.refund_review_status')))
                    ->getStateUsing(fn (Payment $record): ?string => self::pendingRefund($record)?->status)
                    ->formatStateUsing(fn (?string $state): string => $state === RefundGatewayResult::PENDING_MANUAL_REVIEW
                        ? __('admin.payments.pending_manual_review')
                        : '-')
                    ->badge()
                    ->color('warning')
                    ->placeholder('-'),
                TextColumn::make('refund_review_reason')
                    ->label(__('admin.payments.refund_review_reason'))
                    ->getStateUsing(fn (Payment $record): ?string => self::refundReviewReason($record, self::pendingRefund($record)))
                    ->badge()
                    ->color('danger')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('external_transaction_id')
                    ->label(__('billing.external_id'))
                    ->getStateUsing(fn (Payment $record): string => OrganizationInvoiceService::typedReference($record))
                    ->copyable()
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('billing.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->options([
                        'pending' => __('billing.statuses.pending'),
                        'paid' => __('billing.statuses.paid'),
                        'refunded' => __('billing.statuses.refunded'),
                        'failed' => __('billing.statuses.failed'),
                        'cancelled' => __('billing.statuses.cancelled'),
                        'expired' => __('billing.statuses.expired'),
                    ]),
                SelectFilter::make('provider_id')
                    ->label(__('billing.provider'))
                    ->options(fn (): array => BillingPresentation::providerOptions()),
                Filter::make('refund_review')
                    ->label(__('admin.payments.pending_manual_review'))
                    ->query(fn (Builder $query): Builder => $query->whereHas(
                        'transactions',
                        fn (Builder $query): Builder => $query
                            ->where('type', 'refund')
                            ->where('status', RefundGatewayResult::PENDING_MANUAL_REVIEW),
                    )),
                Filter::make('created_at')
                    ->label(__('billing.created_at'))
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
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['from'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('created_at', '>=', $data['from']),
                            )
                            ->when(
                                filled($data['until'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('created_at', '<=', $data['until']),
                            );
                    })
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
                Action::make('refund')
                    ->label(__('admin.actions.refund_payment'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->authorize(fn (Payment $record): bool => Gate::allows('refund', $record))
                    ->visible(fn (Payment $record): bool => $record->status === PaymentStatus::Paid && ! self::pendingRefund($record))
                    ->disabled(fn (Payment $record): bool => self::isPaynet($record))
                    ->tooltip(fn (Payment $record): ?string => self::isPaynet($record)
                        ? __('admin.payments.refund_paynet_support_only')
                        : null)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.payments.refund_heading'))
                    ->modalDescription(__('admin.payments.refund_description'))
                    ->modalSubmitActionLabel(__('admin.actions.refund_payment'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        Textarea::make('reason')
                            ->label(__('admin.payments.refund_reason'))
                            ->helperText(__('admin.payments.refund_reason_help'))
                            ->rows(4)
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (Payment $record, array $data): void {
                        $refund = app(RefundService::class)->refund(
                            $record,
                            (string) ($data['reason'] ?? ''),
                        );

                        $notification = Notification::make()->title($refund->status === RefundGatewayResult::REFUNDED
                            ? __('admin.audit.summaries.payment_refunded')
                            : __('admin.audit.summaries.payment_refund_pending_review'));

                        ($refund->status === RefundGatewayResult::REFUNDED ? $notification->success() : $notification->warning())->send();
                    }),
                Action::make('resolve_held_renewal')
                    ->label(__('admin.actions.resolve_held_renewal'))
                    ->icon('heroicon-o-clipboard-document-check')
                    ->color('warning')
                    ->authorize(fn (): bool => self::actor()?->hasAdminPermission((string) config('admin.permissions.payments_manage')) === true)
                    ->visible(fn (Payment $record): bool => app(CheckoutService::class)->heldCardOrder($record) !== null)
                    ->modalHeading(__('admin.payments.resolve_held_renewal_heading'))
                    ->modalDescription(__('admin.payments.resolve_held_renewal_description'))
                    ->modalSubmitActionLabel(__('admin.actions.resolve_held_renewal'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        Select::make('outcome')
                            ->label(__('admin.payments.resolve_held_renewal_outcome'))
                            ->validationAttribute(__('admin.payments.resolve_held_renewal_outcome_attribute'))
                            ->options([
                                'paid' => __('admin.payments.resolve_held_renewal_paid'),
                                'failed' => __('admin.payments.resolve_held_renewal_failed'),
                            ])
                            ->live()
                            ->required(),
                        TextInput::make('click_payment_id')
                            ->label(__('admin.payments.resolve_held_renewal_payment_id'))
                            ->helperText(__('admin.payments.resolve_held_renewal_payment_id_help'))
                            ->required(fn (Get $get, Payment $record): bool => $get('outcome') === 'paid'
                                && app(CheckoutService::class)->storedClickPaymentId($record) === '')
                            ->validationMessages(['required' => __('admin.payments.resolve_held_renewal_missing_id')])
                            ->maxLength(64),
                        Textarea::make('reason')
                            ->label(__('admin.payments.resolve_held_renewal_reason'))
                            ->validationAttribute(__('admin.payments.resolve_held_renewal_reason_attribute'))
                            ->rows(3)
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (Payment $record, array $data, Action $action): void {
                        $actor = self::actor();

                        if (! $actor instanceof User) {
                            return;
                        }

                        $unansweredDays = [];

                        try {
                            app(CheckoutService::class)->resolveHeldRenewal(
                                $actor,
                                $record,
                                (string) ($data['outcome'] ?? ''),
                                (string) ($data['reason'] ?? ''),
                                (string) ($data['click_payment_id'] ?? ''),
                                $unansweredDays,
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();
                            $action->halt();

                            return;
                        }

                        Notification::make()->success()->title(__('admin.payments.resolve_held_renewal_done'))->send();

                        if ($unansweredDays !== []) {
                            Notification::make()->warning()->title(__('admin.payments.resolve_held_renewal_unanswered_days', [
                                'days' => collect($unansweredDays)->map(fn (string $day): string => \Carbon\CarbonImmutable::parse($day)->format('d.m.Y'))->implode(', '),
                            ]))->send();
                        }
                    }),
                Action::make('retry_refund')
                    ->label(__('admin.actions.retry_refund'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->authorize(fn (Payment $record): bool => Gate::allows('refund', $record))
                    ->visible(fn (Payment $record): bool => self::retryablePendingRefund($record) instanceof PaymentTransaction)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.payments.retry_refund_heading'))
                    ->modalSubmitActionLabel(__('admin.actions.retry_refund'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (Payment $record): void {
                        $pending = self::pendingRefund($record);
                        if (! $pending instanceof PaymentTransaction) {
                            return;
                        }

                        $refund = app(RefundService::class)->retryPending($pending);
                        $notification = Notification::make()->title($refund->status === RefundGatewayResult::REFUNDED
                            ? __('admin.audit.summaries.payment_refunded')
                            : __('admin.audit.summaries.payment_refund_pending_review'));

                        ($refund->status === RefundGatewayResult::REFUNDED ? $notification->success() : $notification->warning())->send();
                    }),
                Action::make('settle_licence_refund')
                    ->label(__('admin.refund_requests.settle'))
                    ->icon('heroicon-o-banknotes')
                    ->color('warning')
                    ->authorize(fn (Payment $record): bool => Gate::allows('refund', $record))
                    ->visible(fn (Payment $record): bool => self::settleableLicenceRefund($record) instanceof PaymentTransaction)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.refund_requests.settle_heading'))
                    ->modalDescription(__('admin.payments.settle_licence_refund_description'))
                    ->modalSubmitActionLabel(__('admin.refund_requests.settle'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        TextInput::make('reference')
                            ->label(__('admin.refund_requests.settle_reference'))
                            ->helperText(__('admin.refund_requests.settle_reference_help'))
                            ->required()
                            ->maxLength(191),
                    ])
                    ->action(function (Payment $record, array $data): void {
                        $refund = self::settleableLicenceRefund($record);

                        if (! $refund instanceof PaymentTransaction) {
                            Notification::make()->danger()->title(__('admin.payments.errors.refund_not_pending_review'))->send();

                            return;
                        }

                        try {
                            app(RefundService::class)->settleManually($refund, (string) ($data['reference'] ?? ''));
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.refund_requests.settled_title'))
                            ->body(__('admin.payments.licence_refund_settled_body'))
                            ->send();
                    }),
                Action::make('confirm_stale_refund')
                    ->label(__('admin.actions.confirm_stale_refund'))
                    ->icon('heroicon-o-check-badge')
                    ->color('warning')
                    ->authorize(fn (Payment $record): bool => Gate::allows('refund', $record))
                    ->visible(fn (Payment $record): bool => self::staleRefund($record) instanceof PaymentTransaction)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.payments.confirm_stale_refund_heading'))
                    ->modalDescription(__('admin.payments.confirm_stale_refund_description'))
                    ->modalSubmitActionLabel(__('admin.actions.confirm_stale_refund'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        TextInput::make('provider_refund_id')
                            ->label(__('admin.payments.provider_refund_id'))
                            ->helperText(__('admin.payments.provider_refund_id_help'))
                            ->required()
                            ->maxLength(191)
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (app(RefundService::class)->rejectsManualReference((string) $value)) {
                                    $fail(__('admin.payments.errors.provider_refund_id_invalid'));
                                }
                            }),
                    ])
                    ->action(function (Payment $record, array $data): void {
                        $stale = self::staleRefund($record);
                        $actor = Auth::guard('admin')->user() ?? Auth::user();

                        if (! $stale instanceof PaymentTransaction || ! $actor instanceof User) {
                            Notification::make()->danger()->title(__('admin.payments.errors.refund_not_pending_review'))->send();

                            return;
                        }

                        try {
                            app(RefundService::class)->confirmStaleSettlement($actor, $stale, (string) ($data['provider_refund_id'] ?? ''));
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.refund_requests.settled_title'))
                            ->body(__('admin.refund_requests.settled_body'))
                            ->send();
                    }),
                Action::make('abandon_refund')
                    ->label(__('admin.actions.abandon_refund'))
                    ->icon('heroicon-o-x-circle')
                    ->color('gray')
                    ->authorize(fn (Payment $record): bool => Gate::allows('refund', $record))
                    ->visible(fn (Payment $record): bool => self::abandonableRefund($record) instanceof PaymentTransaction)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.payments.abandon_refund_heading'))
                    ->modalDescription(__('admin.payments.abandon_refund_description'))
                    ->modalSubmitActionLabel(__('admin.actions.abandon_refund'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        Textarea::make('reason')
                            ->label(__('admin.payments.abandon_refund_reason'))
                            ->helperText(__('admin.payments.abandon_refund_reason_help'))
                            ->rows(4)
                            ->required()
                            ->minLength(RefundService::ABANDON_REASON_MIN_LENGTH)
                            ->maxLength(RefundService::REASON_MAX_LENGTH),
                    ])
                    ->action(function (Payment $record, array $data): void {
                        $held = self::abandonableRefund($record);
                        $actor = Auth::guard('admin')->user() ?? Auth::user();

                        if (! $held instanceof PaymentTransaction || ! $actor instanceof User) {
                            Notification::make()->danger()->title(__('admin.payments.errors.refund_not_abandonable'))->send();

                            return;
                        }

                        try {
                            app(SupportRefundRequestService::class)->abandonHeldRefund($actor, $held, (string) ($data['reason'] ?? ''));
                        } catch (ValidationException $exception) {
                            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

                            return;
                        }

                        Notification::make()->success()->title(__('admin.payments.refund_abandoned'))->send();
                    }),
            ])
            ->toolbarActions([])
            ->emptyStateHeading(__('admin.payments.empty'))
            ->emptyStateDescription(__('admin.payments.empty_description'))
            ->emptyStateIcon('heroicon-o-banknotes');
    }

    /**
     * Paynet has no refund API and `RefundService` refuses every direct call for it,
     * so the button stays visible but inert with the reason attached to it. A school has no
     * refund request to go through, so its old order is returned like any other.
     */
    private static function isPaynet(Payment $payment): bool
    {
        return $payment->organization_subscription_id === null
            && strtolower(trim((string) $payment->provider?->code)) === 'paynet';
    }

    private static function settlementFigure(mixed $state, Payment $record): string
    {
        return is_int($state)
            ? Money::format($state, (string) ($record->currency ?: 'UZS'))
            : (string) $state;
    }

    private static function settlementShortNote(Payment $record): ?string
    {
        return self::settlementNote($record) === null ? null : __('admin.payments.settlement_short');
    }

    private static function settlementNote(Payment $record): ?string
    {
        return match ($record->settlement['source'] ?? null) {
            PaymentSettlementCalculator::SOURCE_RATE_UNKNOWN => __('admin.payments.settlement_rate_unknown'),
            PaymentSettlementCalculator::SOURCE_MISSING_PROVIDER_FIGURES => __('admin.payments.settlement_missing'),
            PaymentSettlementCalculator::SOURCE_NO_RATE => __('admin.payments.settlement_no_rate'),
            default => null,
        };
    }

    private static function providerColor(?string $code): string
    {
        return match ($code) {
            'paynet' => 'success',
            'click', 'click_card' => 'info',
            'lemon_squeezy' => 'warning',
            default => 'gray',
        };
    }

    /**
     * Payment `status` is cast to the {@see PaymentStatus} enum, so Filament hands the
     * enum instance (not a string) to column closures. Normalize to the backed value.
     */
    private static function normalizeStatus(mixed $status): ?string
    {
        if ($status instanceof PaymentStatus) {
            return $status->value;
        }

        return $status !== null ? (string) $status : null;
    }

    private static function statusColor(?string $status): string
    {
        return match ($status) {
            'paid' => 'success',
            'refunded' => 'info',
            'pending' => 'warning',
            'failed', 'cancelled', 'expired' => 'danger',
            default => 'gray',
        };
    }

    private static function pendingRefund(Payment $payment): ?PaymentTransaction
    {
        if ($payment->relationLoaded('transactions')) {
            return $payment->transactions
                ->where('type', 'refund')
                ->where('status', RefundGatewayResult::PENDING_MANUAL_REVIEW)
                ->sortByDesc('id')
                ->first();
        }

        return $payment->transactions()
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::PENDING_MANUAL_REVIEW)
            ->latest('id')
            ->first();
    }

    private static function retryablePendingRefund(Payment $payment): ?PaymentTransaction
    {
        $refund = self::pendingRefund($payment);

        return $refund instanceof PaymentTransaction && data_get($refund->payload, 'stale_processing') === null
            ? $refund
            : null;
    }

    /**
     * A school's refund has no refund request to be settled from, and no rail returns the
     * money by itself while its contract is uncertified, so the hand transfer is recorded here.
     */
    private static function settleableLicenceRefund(Payment $payment): ?PaymentTransaction
    {
        if ($payment->organization_subscription_id === null) {
            return null;
        }

        return self::staleRefund($payment) instanceof PaymentTransaction ? null : self::pendingRefund($payment);
    }

    private static function abandonableRefund(Payment $payment): ?PaymentTransaction
    {
        $refund = self::pendingRefund($payment);

        return $refund instanceof PaymentTransaction && RefundService::isAbandonable($refund) ? $refund : null;
    }

    private static function staleRefund(Payment $payment): ?PaymentTransaction
    {
        $refund = self::pendingRefund($payment);

        return $refund instanceof PaymentTransaction && RefundService::awaitsProviderConfirmation($refund) ? $refund : null;
    }

    private static function refundReviewReason(Payment $payment, ?PaymentTransaction $refund): ?string
    {
        if (! $refund instanceof PaymentTransaction) {
            return null;
        }

        return __(match (true) {
            data_get($refund->payload, 'stale_processing') !== null => 'admin.payments.refund_review_provider_verification',
            $payment->provider?->code === LicencePaymentWriter::PROVIDER_CODE => 'admin.payments.refund_review_by_hand',
            default => 'admin.payments.refund_review_configuration',
        });
    }

    private static function actor(): ?User
    {
        $actor = Auth::guard('admin')->user() ?? Auth::user();

        return $actor instanceof User ? $actor : null;
    }
}
