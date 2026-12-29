<?php

namespace App\Filament\Resources\Organizations;

use Livewire\Component;
use App\Services\Organizations\OrganizationService;
use Illuminate\Validation\ValidationException;
use Filament\Schemas\Components\Section;
use Filament\Forms\Components\DatePicker;
use Closure;
use App\Support\Money;
use App\Services\Organizations\ReceivedMoney;
use App\Models\OrganizationLicenceEntry;
use App\Enums\OrganizationSubscriptionStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\Organizations\Pages\CreateOrganization;
use App\Filament\Resources\Organizations\Pages\EditOrganization;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\LicenceReviewsRelationManager;
use App\Filament\Resources\Organizations\RelationManagers\MembersRelationManager;
use App\Filament\Resources\Organizations\Schemas\OrganizationForm;
use App\Filament\Resources\Organizations\Schemas\OrganizationInfolist;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\User;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\SeatCapacityService;
use App\Support\AdminIcon;
use App\Support\OrganizationSupport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class OrganizationResource extends Resource
{
    protected static ?string $model = Organization::class;

    /**
     * The kill switch must close the admin surface too: with the flag off nothing may
     * create a school or move a licence, matching the routes and the pricing tab.
     */
    public static function canAccess(): bool
    {
        return OrganizationSupport::isEnabled() && parent::canAccess();
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return OrganizationForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return OrganizationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(AdminIcon::label('heroicon-o-user-group', __('admin.fields.name')))
                    ->icon('heroicon-o-user-group')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.type')))
                    ->formatStateUsing(fn (?string $state): string => __('organization.types.'.($state ?: 'other')))
                    ->badge(),
                TextColumn::make('region_label')
                    ->label(AdminIcon::label('heroicon-o-map-pin', __('admin.fields.country')))
                    ->formatStateUsing(fn (Organization $record): string => trim($record->region_label.', '.$record->district_label, ', '))
                    ->toggleable(),
                TextColumn::make('seats')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.sections.seats')))
                    // Read from the eager-loaded relation: currentLicence() would run
                    // two queries per row on every page of the table.
                    ->state(fn (Organization $record): string => ($licence = $record->licences->first()) === null
                        ? '—'
                        : self::seatsOf($licence))
                    // Without this line an em dash reads as "no data"; the header
                    // metric sums only the rows that do carry a licence.
                    ->description(fn (Organization $record): string => ($licence = $record->licences->first()) === null
                        ? __('admin.organizations.licence_missing')
                        : __('admin.organizations.licence_until', [
                            'date' => $licence->current_period_ends_at?->format('d.m.Y') ?? '—',
                        ])),
                TextColumn::make('owner.name')
                    ->label(AdminIcon::label('heroicon-o-user', __('admin.organizations.owner')))
                    ->toggleable(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-flag', __('admin.fields.status')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::statusLabel($state))
                    ->color(fn (?string $state): string => self::statusColor($state)),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->options([
                        'active' => __('organization.licence_statuses.active'),
                        'suspended' => __('organization.seat_statuses.suspended'),
                    ]),
                SelectFilter::make('licence')
                    ->label(__('admin.organizations.licence_filter'))
                    ->options([
                        'active' => __('admin.organizations.licence_active'),
                        'none' => __('admin.organizations.licence_none'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'active' => $query->whereHas('licences', fn (Builder $licence) => $licence
                            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())),
                        'none' => $query->whereDoesntHave('licences', fn (Builder $licence) => $licence
                            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())),
                        default => $query,
                    }),
            ])
            ->recordActions([
                self::grantLicenceAction(),
                self::toggleSuspensionAction(),
            ])
            ->defaultSort('id', 'desc');
    }

    /**
     * For a school that arranged the deal off-platform. The seat price still comes
     * from the ladder, so the granted licence carries the amount an invoice would
     * have charged rather than an invented one.
     */
    public static function grantLicenceAction(): Action
    {
        return Action::make('grantLicence')
            ->label(__('admin.organizations.grant_licence'))
            ->icon('heroicon-o-key')
            ->requiresConfirmation()
            ->modalHeading(__('admin.organizations.grant_licence_heading'))
            ->modalDescription(__('admin.organizations.grant_licence_description'))
            ->schema([
                Select::make('plan_id')
                    ->label(__('admin.navigation.plan'))
                    ->options(fn (): array => Plan::query()
                        ->where('is_team', true)
                        ->where('is_active', true)
                        ->pluck('name', 'id')
                        ->all())
                    ->default(fn (): mixed => Plan::query()->where('is_team', true)->where('is_active', true)->value('id'))
                    ->required()
                    ->live()
                    ->native(false),
                TextInput::make('seats')
                    ->label(__('admin.sections.seats'))
                    ->numeric()
                    ->minValue(fn (Get $get): int => self::seatBand($get('plan_id'))[0])
                    ->maxValue(fn (Get $get): int => self::seatBand($get('plan_id'))[1])
                    ->helperText(fn (Get $get): string => __('organization.errors.seats_out_of_range', [
                        'min' => self::seatBand($get('plan_id'))[0],
                        'max' => self::seatBand($get('plan_id'))[1],
                    ]))
                    ->live(onBlur: true)
                    ->required(),
                TextInput::make('duration_months')
                    ->label(__('admin.fields.duration_months'))
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(120)
                    ->default(12)
                    ->live()
                    ->required(),
                Checkbox::make('extend')
                    ->label(__('admin.organizations.extend_licence'))
                    ->helperText(fn (Organization $record, Get $get): string => self::runningLicenceNote($record, (int) $get('duration_months')))
                    ->visible(fn (Organization $record): bool => $record->currentLicence()?->isUsable() === true)
                    ->accepted(),
                Hidden::make('grant_key')
                    ->default(fn (): string => (string) Str::uuid()),
                ...self::receivedMoneyFields(fn (Get $get): ?int => self::grantPrice($get)),
            ])
            ->authorize(fn (Organization $record): bool => Auth::user()?->can('manageLicence', $record) === true)
            ->visible(fn (Organization $record): bool => ! $record->isClosed())
            ->action(function (Organization $record, array $data, Action $action, Component $livewire): void {
                $admin = Auth::user();
                $plan = Plan::query()->find($data['plan_id']);

                if (! $admin instanceof User || ! $plan instanceof Plan) {
                    return;
                }

                $repeated = false;

                try {
                    app(OrganizationLicenceService::class)->grantByAdmin(
                        $record,
                        $plan,
                        (int) $data['seats'],
                        (int) $data['duration_months'],
                        $admin,
                        filled($data['grant_key'] ?? null) ? mb_substr((string) $data['grant_key'], 0, 64) : null,
                        self::receivedMoney($data),
                        $repeated,
                    );
                } catch (ValidationException $exception) {
                    self::refuse($action, __('admin.organizations.licence_not_granted'), $exception);

                    return;
                } catch (SeatConflictException $exception) {
                    Notification::make()
                        ->danger()
                        ->title(__('admin.organizations.licence_not_granted'))
                        ->body($exception->translatedMessage())
                        ->send();

                    return;
                }

                $livewire->dispatch(ViewOrganization::LICENCE_CHANGED);

                $repeated
                    ? Notification::make()->warning()->title(__('admin.organizations.licence_already_granted'))->send()
                    : Notification::make()->success()->title(__('admin.organizations.licence_granted'))->send();
            });
    }

    /**
     * Money taken outside the site for a licence that is already on. Offered only while a
     * period given by our staff carries no payment.
     */
    public static function enterPaymentAction(): Action
    {
        return Action::make('enterPayment')
            ->label(__('admin.organizations.enter_payment'))
            ->icon('heroicon-o-banknotes')
            ->requiresConfirmation()
            ->modalHeading(__('admin.organizations.enter_payment_heading'))
            ->modalDescription(__('admin.organizations.enter_payment_description'))
            ->authorize(fn (Organization $record): bool => Auth::user()?->can('enterLicencePayment', $record) === true)
            ->visible(fn (Organization $record): bool => app(OrganizationLicenceService::class)->entriesWithoutPayment($record)->isNotEmpty())
            ->schema([
                Select::make('entry_id')
                    ->label(__('admin.organizations.received_entry'))
                    ->options(fn (Organization $record): array => app(OrganizationLicenceService::class)->entriesWithoutPayment($record)
                        ->mapWithKeys(fn (OrganizationLicenceEntry $entry): array => [
                            (int) $entry->getKey() => __('admin.organizations.received_entry_option', [
                                'seats' => $entry->seats,
                                'from' => $entry->starts_at?->format('d.m.Y') ?? '—',
                                'until' => $entry->ends_at?->format('d.m.Y') ?? '—',
                            ]),
                        ])->all())
                    ->default(function (Organization $record): ?int {
                        $entries = app(OrganizationLicenceService::class)->entriesWithoutPayment($record);

                        return $entries->count() === 1 ? (int) $entries->firstOrFail()->getKey() : null;
                    })
                    ->required()
                    ->live()
                    ->native(false),
                ...self::receivedMoneyFields(required: true, priceMinor: function (Organization $record, Get $get): ?int {
                    $entry = app(OrganizationLicenceService::class)->entriesWithoutPayment($record)
                        ->first(fn (OrganizationLicenceEntry $entry): bool => (int) $entry->getKey() === (int) $get('entry_id'));

                    return $entry?->priceMinor($entry->licence?->plan?->duration_months);
                }),
            ])
            ->action(function (Organization $record, array $data, Action $action, Component $livewire): void {
                $admin = Auth::user();

                if (! $admin instanceof User) {
                    return;
                }

                try {
                    $received = self::receivedMoney($data);

                    if ($received === null) {
                        Notification::make()->warning()->title(__('admin.organizations.received_sum_empty'))->send();

                        return;
                    }

                    $payment = app(OrganizationLicenceService::class)->enterPaymentFor($record, (int) $data['entry_id'], $received, $admin);
                } catch (ValidationException $exception) {
                    self::refuse($action, __('admin.organizations.payment_not_entered'), $exception);

                    return;
                }

                $livewire->dispatch(ViewOrganization::LICENCE_CHANGED);

                $payment === null
                    ? Notification::make()->warning()->title(__('admin.organizations.payment_already_entered'))->send()
                    : Notification::make()->success()->title(__('admin.organizations.payment_entered'))->send();
            });
    }

    /**
     * @param  Closure(mixed...): (int|null)  $priceMinor
     * @return array<int, Section>
     */
    private static function receivedMoneyFields(Closure $priceMinor, bool $required = false): array
    {
        return [
            Section::make(__('admin.organizations.received_heading'))
                ->visible(fn (Organization $record): bool => Auth::user()?->can('enterLicencePayment', $record) === true)
                ->schema([
                    TextInput::make('received_sum')
                        ->label(__('admin.organizations.received_sum'))
                        ->suffix(__('pricing.currency_label'))
                        ->numeric()
                        ->minValue(0)
                        ->required($required)
                        ->validationMessages(['required' => __('admin.organizations.received_sum_missing')])
                        ->step('1')
                        ->live(onBlur: true)
                        ->helperText(function (TextInput $component) use ($priceMinor, $required): string {
                            $price = $component->evaluate($priceMinor);

                            return $price === null
                                ? __('admin.organizations.'.($required ? 'received_sum_help_period' : 'received_sum_help_unknown'))
                                : __('admin.organizations.'.($required ? 'received_sum_help_required' : 'received_sum_help'), ['max' => Money::formatLocalized($price)]);
                        }),
                    Select::make('received_via')
                        ->label(__('admin.organizations.received_via'))
                        ->options([
                            ReceivedMoney::VIA_BANK => __('admin.organizations.received_via_bank'),
                            ReceivedMoney::VIA_CASH => __('admin.organizations.received_via_cash'),
                        ])
                        ->visible(fn (Get $get): bool => (float) $get('received_sum') > 0)
                        ->required()
                        ->validationMessages(['required' => __('admin.organizations.received_via_missing')])
                        ->live()
                        ->native(false),
                    DatePicker::make('received_on')
                        ->label(__('admin.organizations.received_on'))
                        ->helperText(__('admin.organizations.received_on_help', ['days' => ReceivedMoney::DAYS_BEFORE_PERIOD]))
                        ->visible(fn (Get $get): bool => (float) $get('received_sum') > 0)
                        ->maxDate(fn (): string => now(ReceivedMoney::TIMEZONE)->toDateString())
                        ->required()
                        ->validationMessages(['required' => __('admin.organizations.received_day_missing')])
                        ->native(false),
                    TextInput::make('received_reference')
                        ->label(__('admin.organizations.received_reference'))
                        ->helperText(__('admin.organizations.received_reference_help'))
                        ->visible(fn (Get $get): bool => (float) $get('received_sum') > 0 && $get('received_via') === ReceivedMoney::VIA_BANK)
                        ->maxLength(ReceivedMoney::REFERENCE_MAX_LENGTH),
                ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function receivedMoney(array $data): ?ReceivedMoney
    {
        return ReceivedMoney::entered(
            $data['received_sum'] ?? null,
            $data['received_via'] ?? null,
            $data['received_on'] ?? null,
            $data['received_reference'] ?? null,
        );
    }

    private static function grantPrice(Get $get): ?int
    {
        $plan = Plan::query()->find($get('plan_id'));
        [$min, $max] = self::seatBand($get('plan_id'));
        $seats = (int) $get('seats');

        return ! $plan instanceof Plan || $seats < $min || $seats > $max || (int) $get('duration_months') < 1
            ? null
            : app(OrganizationLicenceService::class)->grantPriceMinor($plan, $seats, (int) $get('duration_months'));
    }

    private static function refuse(Action $action, string $title, ValidationException $exception): void
    {
        Notification::make()
            ->danger()
            ->title($title)
            ->body((string) collect($exception->errors())->flatten()->first())
            ->send();
        $action->halt();
    }

    public static function statusLabel(?string $status): string
    {
        return __('admin.organizations.status_'.match ($status) {
            'suspended' => 'suspended',
            Organization::STATUS_CLOSED => 'closed',
            default => 'active',
        });
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'suspended' => 'warning',
            Organization::STATUS_CLOSED => 'gray',
            default => 'success',
        };
    }

    public static function seatsOf(OrganizationSubscription $licence): string
    {
        return $licence->isUsable() ? $licence->seats_used.' / '.$licence->seats_paid : '0 / 0';
    }

    private static function runningLicenceNote(Organization $organization, int $months): string
    {
        $licence = $organization->currentLicence();
        $endsAt = $licence?->current_period_ends_at;

        return __('admin.organizations.licence_running', [
            'seats' => app(SeatCapacityService::class)->numbers($licence)['paid'],
            'date' => $endsAt?->format('d.m.Y') ?? '—',
            'until' => $endsAt?->copy()->addMonthsNoOverflow(max(1, $months))->format('d.m.Y') ?? '—',
        ]);
    }

    /**
     * The plan band, not the global cap: `OrganizationQuoteService` throws a
     * `ValidationException` from inside the action when the figure leaves the band, and
     * a thrown exception inside a Filament action is not a field error.
     *
     * @return array{0: int, 1: int}
     */
    private static function seatBand(mixed $planId): array
    {
        $plan = $planId === null ? null : Plan::query()->find($planId);

        if (! $plan instanceof Plan) {
            return [1, 1];
        }

        $min = max(1, (int) $plan->seat_min);

        return [$min, max($min, app(OrganizationQuoteService::class)->maxOnlineSeats($plan))];
    }

    public static function toggleSuspensionAction(): Action
    {
        return Action::make('toggleSuspension')
            ->label(fn (Organization $record): string => $record->isSuspended()
                ? __('admin.organizations.activate')
                : __('admin.organizations.suspend'))
            ->icon(fn (Organization $record): string => $record->isSuspended()
                ? 'heroicon-o-play-circle'
                : 'heroicon-o-pause-circle')
            ->color(fn (Organization $record): string => $record->isSuspended() ? 'success' : 'warning')
            ->requiresConfirmation()
            ->modalDescription(__('admin.organizations.suspend_description'))
            ->authorize(fn (Organization $record): bool => Auth::user()?->can('manageLicence', $record) === true)
            ->visible(fn (Organization $record): bool => ! $record->isClosed())
            ->action(function (Organization $record): void {
                $admin = Auth::user();
                [$from, $to] = $record->isSuspended() ? ['suspended', 'active'] : ['active', 'suspended'];

                if (! $admin instanceof User || ! app(OrganizationService::class)->changeStatus($record, $from, $to, $admin)) {
                    return;
                }

                $record->refresh();

                Notification::make()
                    ->success()
                    ->title(__('admin.organizations.status_updated'))
                    ->send();
            });
    }

    public static function getRelations(): array
    {
        return [
            LicenceReviewsRelationManager::class,
            MembersRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrganizations::route('/'),
            'create' => CreateOrganization::route('/create'),
            'view' => ViewOrganization::route('/{record}'),
            'edit' => EditOrganization::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['owner:id,name', 'licences' => fn ($query) => $query
                ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
                ->orderByDesc('current_period_ends_at')
                ->orderByDesc('id')]);
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.organizations');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.organizations');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.organization');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.organizations');
    }
}
