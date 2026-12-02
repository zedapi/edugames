<?php

namespace App\Filament\Resources\RefundRequests\Tables;

use App\Filament\Support\BillingPresentation;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Billing\RefundRules;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use App\Services\Billing\SupportRefundRequestService;
use App\Support\AdminIcon;
use App\Support\Localization;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RefundRequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('public_id')
                    ->label(__('admin.fields.code'))
                    ->icon('heroicon-o-hashtag')
                    ->copyable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('admin.refund_requests.statuses.'.$state))
                    ->color(fn (string $state): string => self::statusColor($state))
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('admin.fields.user')))
                    ->description(fn (RefundRequest $record): ?string => filled($record->user?->username)
                        ? '@'.$record->user->username
                        : null)
                    ->searchable()
                    ->placeholder('-')
                    ->wrap(),
                TextColumn::make('payment.public_id')
                    ->label(AdminIcon::label('heroicon-o-credit-card', __('admin.navigation.payment')))
                    ->formatStateUsing(fn (RefundRequest $record): string => $record->payment?->displayReference() ?? '-')
                    ->description(fn (RefundRequest $record): ?string => $record->payment?->plan?->name)
                    ->copyable()
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('payment.amount_minor')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('billing.amount')))
                    ->formatStateUsing(fn (mixed $state, RefundRequest $record): string => Money::format(
                        (int) $state,
                        (string) ($record->payment?->currency ?: 'UZS'),
                    ))
                    ->placeholder('-'),
                TextColumn::make('payment.provider.code')
                    ->label(__('billing.provider'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (RefundRequest $record): string => BillingPresentation::providerLabel(
                        $record->payment?->provider?->code,
                        $record->payment?->provider?->name ?: $record->payment?->provider?->code,
                    ))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('payment.paid_at')
                    ->label(__('admin.refund_requests.paid_at'))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('reason')
                    ->label(__('admin.refund_requests.reason'))
                    ->limit(60)
                    ->tooltip(fn (RefundRequest $record): string => $record->reason)
                    ->wrap()
                    ->placeholder('-'),
                TextColumn::make('supportTicket.number')
                    ->label(AdminIcon::label('heroicon-o-chat-bubble-left-right', __('admin.refund_requests.support_ticket')))
                    ->url(fn (RefundRequest $record): ?string => filled($record->supportTicket?->public_id)
                        ? Localization::configuredAbsoluteUrl(Localization::path('/support/'.$record->supportTicket->public_id))
                        : null)
                    ->openUrlInNewTab()
                    ->placeholder('-'),
                TextColumn::make('reviewedBy.name')
                    ->label(AdminIcon::label('heroicon-o-shield-check', __('admin.refund_requests.reviewed_by')))
                    ->description(fn (RefundRequest $record): ?string => $record->reviewed_at?->format('d.m.Y H:i'))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('review_reason')
                    ->label(__('admin.refund_requests.review_reason'))
                    ->limit(60)
                    ->tooltip(fn (RefundRequest $record): ?string => $record->review_reason)
                    ->wrap()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('refundTransaction.status')
                    ->label(AdminIcon::label('heroicon-o-arrow-uturn-left', __('admin.refund_requests.refund_transaction')))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::transactionStatusLabel($state))
                    ->color(fn (string $state): string => self::transactionStatusColor($state))
                    ->placeholder(__('admin.refund_requests.transaction_missing')),
                TextColumn::make('requested_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.refund_requests.requested_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw('case when status = ? then 0 else 1 end', [RefundRequest::STATUS_PENDING])
                ->orderByDesc('requested_at'))
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->options(self::statusOptions()),
            ])
            ->recordActions([
                Action::make('view_reason')
                    ->label(__('admin.refund_requests.view_reason'))
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->color('gray')
                    ->authorize(fn (RefundRequest $record): bool => self::canReview($record))
                    ->modalHeading(__('admin.refund_requests.view_reason_heading'))
                    ->modalContent(fn (RefundRequest $record) => view(
                        'filament.actions.refund-request-texts',
                        ['record' => $record],
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('admin.actions.cancel')),
                Action::make('approve')
                    ->label(__('admin.refund_requests.approve'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->authorize(fn (RefundRequest $record): bool => self::canDecide($record))
                    ->visible(fn (RefundRequest $record): bool => $record->status === RefundRequest::STATUS_PENDING)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.refund_requests.approve_heading'))
                    ->modalDescription(__('admin.refund_requests.approve_description'))
                    ->modalSubmitActionLabel(__('admin.refund_requests.approve'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        // Carried onto the refund transaction, where RefundService caps
                        // the reason at 500; a longer one approves and then refuses.
                        Textarea::make('review_reason')
                            ->label(__('admin.refund_requests.approve_reason'))
                            ->helperText(__('admin.refund_requests.approve_reason_help'))
                            ->rows(4)
                            ->required()
                            ->minLength(3)
                            ->maxLength(500),
                    ])
                    ->action(function (RefundRequest $record, array $data): void {
                        $reviewer = self::reviewer();

                        if (! $reviewer instanceof User) {
                            self::deny();

                            return;
                        }

                        try {
                            $approved = app(SupportRefundRequestService::class)->approve(
                                $reviewer,
                                $record,
                                (string) ($data['review_reason'] ?? ''),
                            );
                        } catch (ValidationException $exception) {
                            self::refuse($exception);

                            return;
                        }

                        if ($approved->refundTransaction?->status === RefundGatewayResult::REFUNDED) {
                            Notification::make()
                                ->success()
                                ->title(__('admin.refund_requests.approved_settled_title'))
                                ->body(__('admin.refund_requests.approved_settled_body'))
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->warning()
                            ->title(__('admin.refund_requests.approved_title'))
                            ->body(__(self::approvedBodyKey($approved)))
                            ->persistent()
                            ->send();
                    }),
                Action::make('reject')
                    ->label(__('admin.refund_requests.reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->authorize(fn (RefundRequest $record): bool => self::canDecide($record))
                    ->visible(fn (RefundRequest $record): bool => $record->isRejectable())
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.refund_requests.reject_heading'))
                    ->modalDescription(__('admin.refund_requests.reject_description'))
                    ->modalSubmitActionLabel(__('admin.refund_requests.reject'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        Textarea::make('review_reason')
                            ->label(__('admin.refund_requests.reject_reason'))
                            ->helperText(__('admin.refund_requests.reject_reason_help'))
                            ->rows(4)
                            ->required()
                            ->minLength(3)
                            ->maxLength(2000),
                    ])
                    ->action(function (RefundRequest $record, array $data): void {
                        $reviewer = self::reviewer();

                        if (! $reviewer instanceof User) {
                            self::deny();

                            return;
                        }

                        try {
                            app(SupportRefundRequestService::class)->reject(
                                $reviewer,
                                $record,
                                (string) ($data['review_reason'] ?? ''),
                            );
                        } catch (ValidationException $exception) {
                            self::refuse($exception);

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.refund_requests.rejected_title'))
                            ->body(__('admin.refund_requests.rejected_body'))
                            ->send();
                    }),
                // Approved with no transaction is otherwise unreachable — approve and settle
                // are both hidden — while it still consumes the payer's lifetime allowance.
                Action::make('prepare_settlement')
                    ->label(__('admin.refund_requests.prepare'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->authorize(fn (RefundRequest $record): bool => self::canDecide($record))
                    ->visible(fn (RefundRequest $record): bool => $record->status === RefundRequest::STATUS_APPROVED
                        && $record->refund_transaction_id === null)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.refund_requests.prepare_heading'))
                    ->modalDescription(__('admin.refund_requests.prepare_description'))
                    ->modalSubmitActionLabel(__('admin.refund_requests.prepare'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (RefundRequest $record): void {
                        $reviewer = self::reviewer();

                        if (! $reviewer instanceof User) {
                            self::deny();

                            return;
                        }

                        try {
                            $prepared = app(SupportRefundRequestService::class)->processApproved($reviewer, $record);
                        } catch (ValidationException $exception) {
                            self::refuse($exception);

                            return;
                        }

                        if ($prepared->refundTransaction?->status === RefundGatewayResult::REFUNDED) {
                            Notification::make()
                                ->success()
                                ->title(__('admin.refund_requests.approved_settled_title'))
                                ->body(__('admin.refund_requests.approved_settled_body'))
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->warning()
                            ->title(__('admin.refund_requests.approved_title'))
                            ->body(__(self::approvedBodyKey($prepared)))
                            ->persistent()
                            ->send();
                    }),
                Action::make('settle_manually')
                    ->label(__('admin.refund_requests.settle'))
                    ->icon('heroicon-o-banknotes')
                    ->color('warning')
                    ->authorize(fn (RefundRequest $record): bool => self::canReview($record))
                    ->visible(fn (RefundRequest $record): bool => self::settleableRefund($record) instanceof PaymentTransaction
                        && ! self::staleRefund($record) instanceof PaymentTransaction)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.refund_requests.settle_heading'))
                    ->modalDescription(__('admin.refund_requests.settle_description'))
                    ->modalSubmitActionLabel(__('admin.refund_requests.settle'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        TextInput::make('reference')
                            ->label(__('admin.refund_requests.settle_reference'))
                            ->helperText(__('admin.refund_requests.settle_reference_help'))
                            ->required()
                            ->maxLength(191),
                    ])
                    ->action(function (RefundRequest $record, array $data): void {
                        $refund = self::settleableRefund($record);

                        if (! $refund instanceof PaymentTransaction) {
                            Notification::make()
                                ->danger()
                                ->title(__('admin.payments.errors.refund_not_pending_review'))
                                ->send();

                            return;
                        }

                        try {
                            $settled = app(RefundService::class)->settleManually(
                                $refund,
                                (string) ($data['reference'] ?? ''),
                            );
                        } catch (ValidationException $exception) {
                            self::refuse($exception);

                            return;
                        }

                        if ($settled->status !== RefundGatewayResult::REFUNDED) {
                            Notification::make()
                                ->danger()
                                ->title(__('admin.payments.errors.refund_manual_settlement_failed'))
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.refund_requests.settled_title'))
                            ->body(__('admin.refund_requests.settled_body'))
                            ->send();
                    }),
                Action::make('confirm_stale_refund')
                    ->label(__('admin.actions.confirm_stale_refund'))
                    ->icon('heroicon-o-check-badge')
                    ->color('warning')
                    ->authorize(fn (RefundRequest $record): bool => self::canReview($record))
                    ->visible(fn (RefundRequest $record): bool => self::staleRefund($record) instanceof PaymentTransaction)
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
                    ->action(function (RefundRequest $record, array $data): void {
                        $refund = self::staleRefund($record);
                        $reviewer = self::reviewer();

                        if (! $reviewer instanceof User) {
                            self::deny();

                            return;
                        }

                        if (! $refund instanceof PaymentTransaction) {
                            Notification::make()
                                ->danger()
                                ->title(__('admin.payments.errors.refund_not_pending_review'))
                                ->send();

                            return;
                        }

                        try {
                            app(RefundService::class)->confirmStaleSettlement($reviewer, $refund, (string) ($data['provider_refund_id'] ?? ''));
                        } catch (ValidationException $exception) {
                            self::refuse($exception);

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
                    ->authorize(fn (RefundRequest $record): bool => self::canDecide($record))
                    ->visible(fn (RefundRequest $record): bool => self::abandonableRefund($record) instanceof PaymentTransaction)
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
                    ->action(function (RefundRequest $record, array $data): void {
                        $refund = self::abandonableRefund($record);
                        $reviewer = self::reviewer();

                        if (! $reviewer instanceof User) {
                            self::deny();

                            return;
                        }

                        if (! $refund instanceof PaymentTransaction) {
                            Notification::make()
                                ->danger()
                                ->title(__('admin.payments.errors.refund_not_abandonable'))
                                ->send();

                            return;
                        }

                        try {
                            app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $refund, (string) ($data['reason'] ?? ''));
                        } catch (ValidationException $exception) {
                            self::refuse($exception);

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.payments.refund_abandoned'))
                            ->send();
                    }),
            ])
            ->toolbarActions([])
            ->emptyStateHeading(__('admin.refund_requests.empty'))
            ->emptyStateDescription(__('admin.refund_requests.empty_description'))
            ->emptyStateIcon('heroicon-o-receipt-refund');
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return collect([
            RefundRequest::STATUS_PENDING,
            RefundRequest::STATUS_APPROVED,
            RefundRequest::STATUS_REJECTED,
            RefundRequest::STATUS_REFUNDED,
        ])
            ->mapWithKeys(fn (string $status): array => [$status => __('admin.refund_requests.statuses.'.$status)])
            ->all();
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            RefundRequest::STATUS_PENDING => 'warning',
            RefundRequest::STATUS_APPROVED => 'info',
            RefundRequest::STATUS_REJECTED => 'gray',
            RefundRequest::STATUS_REFUNDED => 'success',
            default => 'gray',
        };
    }

    private static function transactionStatusLabel(string $status): string
    {
        return match ($status) {
            RefundGatewayResult::REFUNDED => __('billing.statuses.refunded'),
            RefundGatewayResult::PENDING_MANUAL_REVIEW => __('admin.payments.pending_manual_review'),
            RefundGatewayResult::ABANDONED => __('admin.refund_requests.transaction_abandoned'),
            default => __('admin.refund_requests.transaction_processing'),
        };
    }

    private static function transactionStatusColor(string $status): string
    {
        return match ($status) {
            RefundGatewayResult::REFUNDED => 'success',
            RefundGatewayResult::PENDING_MANUAL_REVIEW => 'warning',
            default => 'gray',
        };
    }

    private static function canReview(RefundRequest $request): bool
    {
        $payment = $request->payment;

        return $payment instanceof Payment && Gate::allows('refund', $payment);
    }

    /**
     * A decision is posted into the linked support ticket, so the reviewer needs the
     * permission to write there. The service refuses without it; hiding the action
     * keeps the panel from offering a button that can only fail.
     */
    private static function canDecide(RefundRequest $request): bool
    {
        return self::canReview($request)
            && self::reviewer()?->hasAdminPermission((string) config('admin.permissions.support_reply')) === true;
    }

    /**
     * Only an approved request whose refund is still waiting for the hand transfer
     * can be settled; every other state resolves to null and hides the action.
     */
    /**
     * The operator instruction is the published refund clause seen from the panel, so
     * which settlement it describes is read from the one place that states it per rail.
     */
    private static function approvedBodyKey(RefundRequest $request): string
    {
        $request->loadMissing('payment.provider');
        $payment = $request->payment;

        return $payment instanceof Payment && RefundRules::returnsToOriginalCard($payment)
            ? 'admin.refund_requests.approved_body_card'
            : 'admin.refund_requests.approved_body';
    }

    private static function settleableRefund(RefundRequest $request): ?PaymentTransaction
    {
        if ($request->status !== RefundRequest::STATUS_APPROVED) {
            return null;
        }

        $refund = $request->refundTransaction;

        return $refund instanceof PaymentTransaction && $refund->status === RefundGatewayResult::PENDING_MANUAL_REVIEW
            ? $refund
            : null;
    }

    private static function abandonableRefund(RefundRequest $request): ?PaymentTransaction
    {
        $refund = self::settleableRefund($request);

        return $refund instanceof PaymentTransaction && RefundService::isAbandonable($refund) ? $refund : null;
    }

    private static function staleRefund(RefundRequest $request): ?PaymentTransaction
    {
        $refund = self::settleableRefund($request);

        return $refund instanceof PaymentTransaction && RefundService::awaitsProviderConfirmation($refund) ? $refund : null;
    }

    private static function reviewer(): ?User
    {
        $user = Auth::guard('admin')->user() ?? Auth::user();

        return $user instanceof User ? $user : null;
    }

    private static function deny(): void
    {
        Notification::make()
            ->danger()
            ->title(__('auth.messages.forbidden'))
            ->send();
    }

    private static function refuse(ValidationException $exception): void
    {
        Notification::make()
            ->danger()
            ->title((string) collect($exception->errors())->flatten()->first())
            ->send();
    }
}
