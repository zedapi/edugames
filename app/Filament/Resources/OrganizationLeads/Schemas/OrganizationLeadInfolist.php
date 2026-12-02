<?php

namespace App\Filament\Resources\OrganizationLeads\Schemas;

use App\Filament\Resources\OrganizationLeads\OrganizationLeadResource;
use App\Models\OrganizationLead;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OrganizationLeadInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.navigation.organization_lead'))
                ->icon('heroicon-o-building-office-2')
                ->columns(3)
                ->schema([
                    TextEntry::make('organization_name')->label(__('admin.fields.name')),
                    TextEntry::make('organization_type')
                        ->label(__('admin.fields.type'))
                        ->formatStateUsing(fn (?string $state): string => __('organization.types.'.($state ?: 'other')))
                        ->badge(),
                    TextEntry::make('status')
                        ->label(__('admin.fields.status'))
                        ->badge()
                        ->color(fn (?string $state): string => OrganizationLeadResource::statusColor((string) $state))
                        ->formatStateUsing(fn (?string $state): string => __('admin.organization_leads.statuses.'.($state ?: 'new'))),
                    TextEntry::make('region_label')
                        ->label(__('organization.checkout.region'))
                        ->formatStateUsing(fn (OrganizationLead $record): string => trim($record->region_label.', '.$record->district_label, ', '))
                        ->placeholder('—'),
                    TextEntry::make('teacher_count')->label(__('admin.organization_leads.teacher_count')),
                    TextEntry::make('student_count')
                        ->label(__('organization.checkout.student_count'))
                        ->placeholder('—'),
                    TextEntry::make('created_at')->label(__('admin.fields.created_at'))->dateTime('d.m.Y H:i'),
                    TextEntry::make('locale')->label(__('admin.fields.locale'))->badge(),
                ]),

            Section::make(__('admin.organization_leads.contact'))
                ->icon('heroicon-o-user-circle')
                ->columns(3)
                ->schema([
                    TextEntry::make('contact_name')
                        ->label(__('admin.fields.name'))
                        ->placeholder('—'),
                    TextEntry::make('contact_job_title')
                        ->label(__('admin.organization_leads.job_title'))
                        ->placeholder('—'),
                    TextEntry::make('contact_email')
                        ->label(__('admin.fields.email'))
                        ->copyable()
                        ->url(fn (OrganizationLead $record): ?string => filled($record->contact_email) ? 'mailto:'.$record->contact_email : null)
                        ->placeholder('—'),
                    TextEntry::make('contact_phone')
                        ->label(__('admin.fields.phone'))
                        ->copyable()
                        ->url(fn (OrganizationLead $record): ?string => filled($record->contact_phone) ? 'tel:'.$record->contact_phone : null)
                        ->placeholder('—'),
                    TextEntry::make('note')
                        ->label(__('admin.fields.message'))
                        ->placeholder('—')
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.organization_leads.handling'))
                ->icon('heroicon-o-flag')
                ->columns(3)
                ->schema([
                    TextEntry::make('assignedAdmin.name')
                        ->label(__('admin.organization_leads.assigned_admin'))
                        ->placeholder('—'),
                    TextEntry::make('convertedOrganization.name')
                        ->label(__('admin.organizations.converted_organization'))
                        ->placeholder('—'),
                    TextEntry::make('consent_accepted_at')
                        ->label(__('admin.fields.consent_accepted_at'))
                        ->dateTime('d.m.Y H:i')
                        ->placeholder('—'),
                ]),
        ]);
    }
}
