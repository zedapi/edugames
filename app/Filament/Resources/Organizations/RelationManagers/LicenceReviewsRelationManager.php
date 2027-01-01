<?php

namespace App\Filament\Resources\Organizations\RelationManagers;

use Illuminate\Support\Carbon;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Models\Organization;
use App\Models\OrganizationLicenceEntry;
use App\Models\Payment;
use App\Models\User;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\SeatCapacityService;
use App\Support\AdminIcon;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

class LicenceReviewsRelationManager extends RelationManager
{
    protected static string $relationship = 'licenceEntries';

    #[Locked]
    public ?int $shownPaymentId = null;

    /** @var list<int> */
    #[Locked]
    public array $reviewedGrantIds = [];

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.organizations.review_title');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Auth::user()?->can('view', $ownerRecord) === true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->modifyQueryUsing(fn (Builder $query, bool $isResolvingRecord): Builder => $query
                ->when(! $isResolvingRecord, fn (Builder $listed): Builder => $listed->awaitingDecision())
                ->with(['payment', 'invoice:id,number,issued_at', 'licence']))
            ->columns([
                TextColumn::make('payment_id')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('admin.organizations.review_payment')))
                    ->state(fn (OrganizationLicenceEntry $record): string => $this->reference($record))
                    ->description(fn (OrganizationLicenceEntry $record): ?string => $record->payment === null
                        ? null
                        : Money::format((int) $record->payment->amount_minor, (string) $record->payment->currency)),
                TextColumn::make('seats')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.organizations.review_bought')))
                    ->state(fn (OrganizationLicenceEntry $record): string => $this->bought($record)),
                TextColumn::make('reason')
                    ->label(AdminIcon::label('heroicon-o-exclamation-triangle', __('admin.organizations.review_reason')))
                    ->wrap()
                    ->formatStateUsing(fn (OrganizationLicenceEntry $record): string => $this->reason($record)),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i'),
            ])
            ->headerActions([$this->recordHeldPayment()])
            ->recordActions([
                $this->decision('applyEntry', true)
                    ->label(__('admin.organizations.review_apply'))
                    ->icon('heroicon-o-check-circle')
                    ->modalHeading(fn (OrganizationLicenceEntry $record): string => $this->isHeld($record)
                        ? __('admin.organizations.review_apply_heading')
                        : __('admin.organizations.review_keep_heading'))
                    ->modalSubmitActionLabel(fn (OrganizationLicenceEntry $record): string => $this->isHeld($record)
                        ? __('admin.organizations.review_apply')
                        : __('admin.organizations.review_keep_submit'))
                    ->modalDescription(function (OrganizationLicenceEntry $record): string {
                        if (! $this->isHeld($record)) {
                            return $this->paymentLine($record).' '.__('admin.organizations.review_keep_description', [
                                'date' => $record->ends_at?->format('d.m.Y') ?? '—',
                            ]);
                        }

                        $returned = $record->payment?->settledRefundMinor() ?? 0;

                        return $this->paymentLine($record).' '.__('admin.organizations.review_apply_description').($returned === 0
                            ? ''
                            : ' '.__('admin.organizations.review_partly_returned', [
                                'sum' => Money::format($returned, (string) $record->payment?->currency),
                            ]));
                    }),
                $this->coverByGrant(),
                $this->decision('returnEntry', false)
                    ->label(__('admin.organizations.review_returned'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->modalHeading(fn (OrganizationLicenceEntry $record): string => $this->closesLicence($record)
                        ? __('admin.organizations.review_close_heading')
                        : __('admin.organizations.review_returned_heading'))
                    ->modalSubmitActionLabel(fn (OrganizationLicenceEntry $record): string => $this->closesLicence($record)
                        ? __('admin.organizations.review_close_submit')
                        : __('admin.organizations.review_returned_submit'))
                    ->modalDescription(fn (OrganizationLicenceEntry $record): string => $this->paymentLine($record).' '.$this->returnedOutcome($record)),
            ])
            ->stackedOnMobile()
            ->emptyStateHeading(__('admin.organizations.review_empty'))
            ->defaultSort('organization_licence_entries.id');
    }

    private function recordHeldPayment(): Action
    {
        return Action::make('recordHeldPayment')
            ->label(__('admin.organizations.review_unrecorded'))
            ->icon('heroicon-o-lifebuoy')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (): bool => $this->oldestUnrecorded() !== null)
            ->authorize(fn (): bool => $this->canDecide())
            ->mountUsing(function (): void {
                $this->shownPaymentId = $this->oldestUnrecorded()?->getKey();
            })
            ->modalDescription(function (): ?string {
                $payment = $this->shownPayment();

                return $payment === null ? null : $this->school().': '.__('admin.organizations.review_unrecorded_description', [
                    'payment' => $payment->displayReference(),
                    'sum' => Money::format((int) $payment->amount_minor, (string) $payment->currency),
                    'date' => $payment->paid_at?->format('d.m.Y H:i') ?? '—',
                ]);
            })
            ->action(function (): void {
                $admin = Auth::user();
                $organization = $this->getOwnerRecord();
                $payment = $this->shownPayment();

                if (! $admin instanceof User || ! $organization instanceof Organization || $payment === null) {
                    return;
                }

                try {
                    $recorded = app(OrganizationLicenceService::class)->recordHeldFor($organization, $payment, $admin);
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()
                        ->danger()
                        ->title(__('admin.organizations.review_unrecorded_failed'))
                        ->body(__('admin.organizations.review_unrecorded_failed_body', ['payment' => $payment->displayReference()]))
                        ->send();

                    return;
                }

                $this->dispatch(ViewOrganization::LICENCE_CHANGED);

                $recorded
                    ? Notification::make()->success()->title(__('admin.organizations.review_unrecorded_done'))->send()
                    : Notification::make()->warning()->title(__('admin.organizations.review_already_decided'))->send();
            });
    }

    /**
     * @return list<int>
     */
    private function grantsBehind(OrganizationLicenceEntry $record): array
    {
        $licence = $record->licence;

        return $licence === null
            ? []
            : app(OrganizationLicenceService::class)->grantIdsSince($licence, $record);
    }

    /**
     * The pinned grants only: one that arrived later was not reviewed.
     *
     * @return list<string>
     */
    private function reviewedGrants(OrganizationLicenceEntry $record): array
    {
        $licence = $record->licence;

        if ($licence === null) {
            return [];
        }

        return array_values($this->grantLines(app(OrganizationLicenceService::class)->grantsSince($licence, $record)
            ->filter(fn (OrganizationLicenceEntry $grant): bool => in_array((int) $grant->getKey(), $this->reviewedGrantIds, true))));
    }

    /**
     * @param  Collection<int, OrganizationLicenceEntry>  $grants
     * @return array<int, string>
     */
    private function grantLines(Collection $grants): array
    {
        $names = User::query()->whereKey($grants->pluck('granted_by_admin_id')->all())->pluck('name', 'id');

        return $grants->mapWithKeys(function (OrganizationLicenceEntry $grant) use ($names): array {
            $admin = $names->get($grant->granted_by_admin_id) ?? '—';

            return [(int) $grant->getKey() => __('admin.organizations.review_grant_line', [
                'seats' => $grant->seats,
                'months' => (int) $grant->months,
                'from' => $grant->starts_at?->format('d.m.Y') ?? '—',
                'until' => $grant->ends_at?->format('d.m.Y') ?? '—',
                'given' => $grant->reason === OrganizationLicenceEntry::REASON_ADOPTED || $grant->applied_at === null
                    ? __('admin.organizations.review_grant_given_undated', ['admin' => $admin])
                    : __('admin.organizations.review_grant_given', ['admin' => $admin, 'date' => $grant->applied_at->format('d.m.Y')]),
            ])];
        })->all();
    }

    private function grantWarning(OrganizationLicenceEntry $record): string
    {
        return __('admin.organizations.review_grant_overlap').' '.($this->isCoverable($record)
            ? __('admin.organizations.review_grant_overlap_cover', ['action' => __('admin.organizations.review_cover')])
            : __('admin.organizations.review_grant_overlap_return'));
    }

    private function reference(OrganizationLicenceEntry $record): string
    {
        return $record->invoice->number ?? $record->payment?->displayReference() ?? '—';
    }

    private function bought(OrganizationLicenceEntry $record): string
    {
        return $record->kind === OrganizationLicenceEntry::KIND_SEATS
            ? __('admin.organizations.review_seats', [
                'seats' => $record->seats,
                'date' => $record->ends_at?->format('d.m.Y') ?? '—',
            ])
            : __('admin.organizations.review_period', [
                'seats' => $record->seats,
                'months' => (int) $record->months,
            ]);
    }

    private function paymentLine(OrganizationLicenceEntry $record): string
    {
        return $this->school().': '.implode(', ', array_filter([
            $this->reference($record),
            $record->payment === null ? null : Money::format((int) $record->payment->amount_minor, (string) $record->payment->currency),
            $this->bought($record),
        ])).'.';
    }

    private function school(): string
    {
        $organization = $this->getOwnerRecord();

        return $organization instanceof Organization ? $organization->name : '—';
    }

    private function isHeld(OrganizationLicenceEntry $record): bool
    {
        return $record->status === OrganizationLicenceEntry::STATUS_DEFERRED;
    }

    /**
     * What `OrganizationLicenceService::decide()` does when the money of a running period went back.
     */
    private function closesLicence(OrganizationLicenceEntry $record): bool
    {
        return $record->status === OrganizationLicenceEntry::STATUS_APPLIED
            && $record->kind === OrganizationLicenceEntry::KIND_PERIOD
            && $record->covers(now())
            && $record->licence?->grantsAccess() === true;
    }

    private function returnedOutcome(OrganizationLicenceEntry $record): string
    {
        if ($this->isHeld($record)) {
            return __('admin.organizations.review_returned_description');
        }

        if (! $this->closesLicence($record) || $record->licence === null) {
            return __('admin.organizations.review_returned_over');
        }

        $next = app(OrganizationLicenceService::class)->terms($record->licence)['running']->next?->starts_at;

        return __('admin.organizations.review_close_description').($next === null
            ? ''
            : ' '.__('admin.organizations.review_close_next', ['date' => $next->format('d.m.Y')]));
    }

    private function oldestUnrecorded(): ?Payment
    {
        return app(OrganizationLicenceService::class)->unrecordedPayments((int) $this->getOwnerRecord()->getKey())->first();
    }

    private function shownPayment(): ?Payment
    {
        return $this->shownPaymentId === null ? null : Payment::query()->find($this->shownPaymentId);
    }

    private function decision(string $name, bool $apply): Action
    {
        return Action::make($name)
            ->requiresConfirmation()
            ->authorize(fn (): bool => $this->canDecide())
            ->mountUsing(function (Action $action) use ($apply): void {
                $record = $action->getRecord();

                $this->reviewedGrantIds = $apply && $record instanceof OrganizationLicenceEntry
                    ? $this->grantsBehind($record)
                    : [];
            })
            ->schema(fn (OrganizationLicenceEntry $record): array => [
                ...($apply && app(OrganizationLicenceService::class)->overlapsGrant($record) ? [
                    TextEntry::make('reviewed_grants')
                        ->label(__('admin.organizations.review_grants_given'))
                        ->state(fn (): array => $this->reviewedGrants($record))
                        ->listWithLineBreaks()
                        ->bulleted()
                        ->extraAttributes(['style' => 'list-style-position: outside; padding-inline-start: 1.25rem']),
                    Checkbox::make('separate_from_grant')
                        ->label(__('admin.organizations.review_separate_from_grant'))
                        ->helperText($this->grantWarning($record))
                        ->accepted(),
                ] : []),
                Text::make(match (true) {
                    ! $apply => __('admin.organizations.review_returned_final'),
                    $this->isHeld($record) => __('admin.organizations.review_apply_final'),
                    default => __('admin.organizations.review_keep_final'),
                })->color('danger'),
            ])
            ->action(function (OrganizationLicenceEntry $record, array $data) use ($apply): void {
                $admin = Auth::user();

                if (! $admin instanceof User) {
                    return;
                }

                try {
                    $decided = app(OrganizationLicenceService::class)->decide($record, $admin, $apply, (bool) ($data['separate_from_grant'] ?? false), $this->reviewedGrantIds);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('admin.organizations.review_not_applied'))
                        ->body($exception->getMessage())
                        ->persistent()
                        ->send();

                    return;
                } catch (SeatConflictException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__($apply ? 'admin.organizations.review_not_applied' : 'admin.organizations.review_not_closed'))
                        ->body($exception->translatedMessage())
                        ->persistent()
                        ->send();

                    return;
                }

                $this->dispatch(ViewOrganization::LICENCE_CHANGED);

                $decided
                    ? Notification::make()->success()->title(__($apply
                        ? 'admin.organizations.review_applied'
                        : 'admin.organizations.review_closed'))->send()
                    : Notification::make()->warning()->title(__('admin.organizations.review_already_decided'))->send();
            });
    }

    private function coverByGrant(): Action
    {
        return Action::make('coverEntry')
            ->label(__('admin.organizations.review_cover'))
            ->icon('heroicon-o-link')
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(__('admin.organizations.review_cover_heading'))
            ->modalSubmitActionLabel(__('admin.organizations.review_cover_submit'))
            ->modalDescription(function (OrganizationLicenceEntry $record): string {
                $returned = $record->payment?->settledRefundMinor() ?? 0;

                return $this->paymentLine($record).' '.__('admin.organizations.review_cover_description').($returned === 0
                    ? ''
                    : ' '.__('admin.organizations.review_cover_partly_returned', [
                        'sum' => Money::format($returned, (string) $record->payment?->currency),
                    ]));
            })
            ->visible(fn (OrganizationLicenceEntry $record): bool => $this->isCoverable($record) || ! $record->awaitsDecision())
            ->authorize(fn (): bool => $this->canDecide())
            ->schema(fn (OrganizationLicenceEntry $record): array => [
                Select::make('grant_entry_id')
                    ->label(__('admin.organizations.review_cover_grant'))
                    ->options($this->grantLines(app(OrganizationLicenceService::class)->grantsCovering($record)))
                    ->helperText(__('admin.organizations.review_cover_grant_help'))
                    ->native(false)
                    ->required()
                    ->validationMessages(['in' => __('admin.organizations.review_cover_unavailable')]),
                Text::make(__('admin.organizations.review_cover_final'))
                    ->color('danger'),
            ])
            ->action(function (OrganizationLicenceEntry $record, array $data): void {
                $admin = Auth::user();

                if (! $admin instanceof User) {
                    return;
                }

                try {
                    $covered = app(OrganizationLicenceService::class)->coverByGrant($record, $admin, (int) $data['grant_entry_id']);
                } catch (ValidationException|SeatConflictException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('admin.organizations.review_not_closed'))
                        ->body($exception instanceof SeatConflictException ? $exception->translatedMessage() : $exception->getMessage())
                        ->persistent()
                        ->send();

                    return;
                }

                $this->dispatch(ViewOrganization::LICENCE_CHANGED);

                $covered
                    ? Notification::make()->success()->title(__('admin.organizations.review_covered'))->send()
                    : Notification::make()->warning()->title(__('admin.organizations.review_already_decided'))->send();
            });
    }

    private function isCoverable(OrganizationLicenceEntry $record): bool
    {
        return app(OrganizationLicenceService::class)->grantsCovering($record)->isNotEmpty();
    }

    private function reason(OrganizationLicenceEntry $record): string
    {
        return match ($record->reason) {
            OrganizationLicenceEntry::REASON_REFUND_WAITS => __('admin.organizations.review_refund_waits'),
            SeatConflictException::SEATS_BELOW_USED => __('organization.errors.seats_below_used', [
                'used' => app(SeatCapacityService::class)->numbers($record->licence)['used'],
            ]),
            SeatConflictException::SEATS_OVER_LIMIT => __('organization.errors.seats_over_limit', [
                'max' => (int) config('organizations.seats_max_online', 99),
            ]),
            SeatConflictException::PERIOD_TOO_LONG => __('organization.errors.period_too_long', [
                'date' => Carbon::parse(OrganizationLicenceService::LAST_DAY)->format('d.m.Y'),
            ]),
            SeatConflictException::NEXT_YEAR_PAID => __('organization.errors.next_year_paid', [
                'date' => $record->licence?->current_period_ends_at?->format('d.m.Y') ?? '—',
            ]),
            default => __('organization.errors.'.$record->reason),
        };
    }

    private function canDecide(): bool
    {
        $organization = $this->getOwnerRecord();

        return $organization instanceof Organization
            && Auth::user()?->can('manageLicence', $organization) === true;
    }
}
