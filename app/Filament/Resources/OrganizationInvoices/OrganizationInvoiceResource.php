<?php

namespace App\Filament\Resources\OrganizationInvoices;

use App\Enums\OrganizationInvoiceStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\OrganizationInvoices\Pages\ListOrganizationInvoices;
use App\Models\OrganizationInvoice;
use App\Models\User;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Support\AdminIcon;
use App\Support\Money;
use App\Support\OrganizationSupport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationInvoiceResource extends Resource
{
    protected static ?string $model = OrganizationInvoice::class;

    public static function canAccess(): bool
    {
        return OrganizationSupport::isEnabled() && parent::canAccess();
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?int $navigationSort = 20;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.fields.reference')))
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('organization.name')
                    ->label(AdminIcon::label('heroicon-o-user-group', __('admin.navigation.organization')))
                    ->searchable(),
                TextColumn::make('seats')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.sections.seats')))
                    ->numeric(),
                TextColumn::make('total_minor')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('admin.fields.price')))
                    ->formatStateUsing(fn (OrganizationInvoice $record): string => Money::format((int) $record->total_minor, (string) $record->currency))
                    ->sortable(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-flag', __('admin.fields.status')))
                    ->formatStateUsing(fn (OrganizationInvoiceStatus $state): string => __($state->labelKey()))
                    ->badge(),
                TextColumn::make('due_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->options(collect(OrganizationInvoiceStatus::cases())
                        ->mapWithKeys(fn (OrganizationInvoiceStatus $case): array => [$case->value => __($case->labelKey())])
                        ->all()),
            ])
            ->recordActions([
                // Streams from the private disk through the same policy the console
                // uses; the PDF is never publicly addressable.
                ...collect(OrganizationInvoiceService::DOCUMENTS)
                    ->map(fn (string $document): Action => Action::make('download_'.$document)
                        ->label(__('admin.organizations.download_'.$document))
                        ->icon('heroicon-o-arrow-down-tray')
                        ->authorize(fn (OrganizationInvoice $record): bool => Auth::user()?->can('download', $record) === true)
                        ->action(function (OrganizationInvoice $record) use ($document): StreamedResponse {
                            $path = app(OrganizationInvoiceService::class)
                                ->documentPath($record, $document, app()->getLocale());

                            return Storage::disk('local')->download(
                                $path,
                                $record->number.'-'.$document.'.pdf',
                                ['Content-Type' => 'application/pdf'],
                            );
                        }))
                    ->all(),
                Action::make('markPaid')
                    ->label(__('admin.organization_invoices.mark_paid'))
                    ->icon('heroicon-o-check-circle')
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.organization_invoices.mark_paid_heading'))
                    ->modalDescription(__('admin.organization_invoices.mark_paid_description'))
                    ->schema([
                        TextInput::make('payment_reference')
                            ->label(__('admin.organization_invoices.payment_reference'))
                            ->required()
                            ->maxLength(120),
                    ])
                    ->visible(fn (OrganizationInvoice $record): bool => $record->status !== OrganizationInvoiceStatus::Paid)
                    ->authorize(fn (OrganizationInvoice $record): bool => Auth::user()?->can('markPaid', $record) === true)
                    ->action(function (OrganizationInvoice $record, array $data): void {
                        $admin = Auth::user();

                        if (! $admin instanceof User) {
                            return;
                        }

                        app(OrganizationInvoiceService::class)->markPaid(
                            $record,
                            $admin,
                            (string) $data['payment_reference'],
                            $deferral,
                        );

                        if ($deferral instanceof SeatConflictException) {
                            Notification::make()
                                ->warning()
                                ->title(__('admin.organization_invoices.marked_paid_licence_deferred'))
                                ->body(__('admin.organization_invoices.licence_deferred_body', [
                                    'reason' => $deferral->translatedMessage(),
                                ]))
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.organization_invoices.marked_paid'))
                            ->send();
                    }),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrganizationInvoices::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('organization:id,name');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.organization_invoices');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.organization_invoices');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.organization_invoice');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.organizations');
    }
}
