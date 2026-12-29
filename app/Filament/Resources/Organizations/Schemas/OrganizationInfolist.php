<?php

namespace App\Filament\Resources\Organizations\Schemas;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Services\Organizations\LicenceTerm;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\SeatCapacityService;
use App\Support\Money;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OrganizationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.navigation.organization'))
                ->icon('heroicon-o-user-group')
                ->columns(3)
                ->schema([
                    TextEntry::make('name')->label(__('admin.fields.name')),
                    TextEntry::make('type')
                        ->label(__('admin.fields.type'))
                        ->formatStateUsing(fn (?string $state): string => __('organization.types.'.($state ?: 'other')))
                        ->badge(),
                    TextEntry::make('status')
                        ->label(__('admin.fields.status'))
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => OrganizationResource::statusLabel($state))
                        ->color(fn (?string $state): string => OrganizationResource::statusColor($state)),
                    TextEntry::make('owner.name')->label(__('admin.organizations.owner')),
                    TextEntry::make('contact_phone')->label(__('admin.fields.phone')),
                    TextEntry::make('region_label')
                        ->label(__('organization.checkout.region'))
                        ->formatStateUsing(fn (Organization $record): string => trim($record->region_label.', '.$record->district_label, ', ')),
                    TextEntry::make('join_code')
                        ->label(__('organization.console.overview.join_code'))
                        ->copyable()
                        ->placeholder('—'),
                    TextEntry::make('student_count')
                        ->label(__('organization.checkout.student_count'))
                        ->placeholder('—'),
                    TextEntry::make('created_at')->label(__('admin.fields.created_at'))->dateTime('d.m.Y H:i'),
                ]),
            Section::make(__('organization.console.billing.title'))
                ->icon('heroicon-o-credit-card')
                ->columns(3)
                ->schema([
                    TextEntry::make('licence_plan')
                        ->label(__('organization.console.billing.plan'))
                        ->state(fn (Organization $record): string => $record->currentLicence()?->plan?->name ?? '—'),
                    TextEntry::make('licence_status')
                        ->label(__('admin.fields.status'))
                        ->badge()
                        ->state(fn (Organization $record): string => ($licence = $record->currentLicence()) === null
                            ? '—'
                            : __('organization.licence_statuses.'.$licence->status->value)),
                    TextEntry::make('licence_seats')
                        ->label(__('admin.sections.seats'))
                        ->state(fn (Organization $record): string => ($licence = $record->currentLicence()) === null
                            ? '—'
                            : OrganizationResource::seatsOf($licence))
                        ->helperText(function (Organization $record): ?string {
                            ['paid' => $paid, 'used' => $used] = app(SeatCapacityService::class)->numbers($record->currentLicence());

                            return $used > $paid ? __('admin.organizations.licence_over_used', ['count' => $used - $paid]) : null;
                        }),
                    TextEntry::make('licence_period')
                        ->label(__('organization.console.billing.period'))
                        ->state(fn (Organization $record): string => ($licence = $record->currentLicence()) === null
                            ? '—'
                            : self::period($licence)),
                    TextEntry::make('licence_next_period')
                        ->label(__('admin.organizations.licence_next_period'))
                        ->state(fn (Organization $record): ?string => ($licence = $record->currentLicence()) === null
                            ? null
                            : app(OrganizationLicenceService::class)->terms($licence)['next']?->announcement())
                        ->placeholder('—'),
                    TextEntry::make('licence_unit_price')
                        ->label(__('organization.console.billing.unit_price'))
                        ->state(fn (Organization $record): string => ($licence = $record->currentLicence()) === null
                            ? '—'
                            : Money::format((int) (self::running($licence)->period ?? $licence)->unit_price_minor, (string) $licence->currency)),
                    TextEntry::make('licence_total_price')
                        ->label(__('organization.console.billing.total_price'))
                        ->state(fn (Organization $record): string => ($licence = $record->currentLicence()) === null
                            ? '—'
                            : Money::format(self::running($licence)->period === null ? (int) $licence->total_price_minor : self::running($licence)->totalPriceMinor, (string) $licence->currency)),
                ]),
        ]);
    }

    private static function running(OrganizationSubscription $licence): LicenceTerm
    {
        return app(OrganizationLicenceService::class)->terms($licence)['running'];
    }

    private static function period(OrganizationSubscription $licence): string
    {
        $period = self::running($licence)->period;

        return ($period?->starts_at ?? $licence->current_period_starts_at)?->format('d.m.Y')
            .' – '.($period?->ends_at ?? $licence->current_period_ends_at)?->format('d.m.Y');
    }
}
