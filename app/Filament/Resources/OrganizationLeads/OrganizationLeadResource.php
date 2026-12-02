<?php

namespace App\Filament\Resources\OrganizationLeads;

use App\Filament\Resources\OrganizationLeads\Pages\EditOrganizationLead;
use App\Filament\Resources\OrganizationLeads\Pages\ListOrganizationLeads;
use App\Filament\Resources\OrganizationLeads\Pages\ViewOrganizationLead;
use App\Filament\Resources\OrganizationLeads\Schemas\OrganizationLeadInfolist;
use App\Models\Organization;
use App\Models\OrganizationLead;
use App\Models\User;
use App\Support\AdminIcon;
use App\Support\OrganizationSupport;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrganizationLeadResource extends Resource
{
    protected static ?string $model = OrganizationLead::class;

    public static function canAccess(): bool
    {
        return OrganizationSupport::isEnabled() && parent::canAccess();
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?string $recordTitleAttribute = 'organization_name';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('status')
                ->label(__('admin.fields.status'))
                ->options(self::statusOptions())
                ->required()
                ->live()
                ->native(false),
            Select::make('assigned_admin_id')
                ->label(__('admin.organization_leads.assigned_admin'))
                ->helperText(__('admin.organization_leads.assigned_admin_help'))
                // Unscoped, this offered every one of the platform's accounts as
                // an owner, including the learners the lead is being sold to.
                ->options(fn (): array => self::assignableAdminOptions())
                ->searchable()
                ->placeholder(__('admin.organization_leads.unassigned'))
                ->nullable(),
            // Won status and the converted organization are the same fact, so one
            // may never be set without the other: the retention sweep keeps a lead
            // that is won OR converted and deletes the rest.
            Select::make('converted_organization_id')
                ->label(__('admin.organizations.converted_organization'))
                ->helperText(__('admin.organizations.converted_organization_help'))
                ->relationship('convertedOrganization', 'name')
                ->searchable()
                ->preload()
                ->required(fn (Get $get): bool => $get('status') === OrganizationLead::STATUS_WON)
                ->validationMessages([
                    'required' => __('admin.organization_leads.won_requires_organization'),
                ])
                ->nullable(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return OrganizationLeadInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('organization_name')
                    ->label(AdminIcon::label('heroicon-o-building-office-2', __('admin.fields.name')))
                    ->description(fn (OrganizationLead $record): string => $record->contact_name !== ''
                        ? $record->contact_name
                        : '—')
                    ->searchable(['organization_name', 'contact_name', 'contact_email'])
                    ->sortable(),
                TextColumn::make('organization_type')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.type')))
                    ->formatStateUsing(fn (?string $state): string => __('organization.types.'.($state ?: 'other')))
                    ->badge(),
                TextColumn::make('region_label')
                    ->label(AdminIcon::label('heroicon-o-map-pin', __('admin.organization_leads.region')))
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('teacher_count')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.organization_leads.teacher_count')))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-flag', __('admin.fields.status')))
                    ->formatStateUsing(fn (?string $state): string => __('admin.organization_leads.statuses.'.($state ?: 'new')))
                    ->color(fn (?string $state): string => self::statusColor((string) $state))
                    ->badge()
                    ->sortable(),
                TextColumn::make('assignedAdmin.name')
                    ->label(AdminIcon::label('heroicon-o-user', __('admin.organization_leads.assigned_admin')))
                    ->placeholder(__('admin.organization_leads.unassigned'))
                    ->toggleable(),
                TextColumn::make('convertedOrganization.name')
                    ->label(AdminIcon::label('heroicon-o-user-group', __('admin.organizations.converted_organization')))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('consent_accepted_at')
                    ->label(AdminIcon::label('heroicon-o-shield-check', __('admin.fields.consent_accepted_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->multiple()
                    ->options(self::statusOptions()),
                SelectFilter::make('organization_type')
                    ->label(__('admin.fields.type'))
                    ->options(collect((array) config('organizations.types', []))
                        ->mapWithKeys(fn (string $type): array => [$type => __('organization.types.'.$type)])
                        ->all()),
                SelectFilter::make('assigned_admin_id')
                    ->label(__('admin.organization_leads.assigned_admin'))
                    ->options(fn (): array => self::assignableAdminOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrganizationLeads::route('/'),
            'view' => ViewOrganizationLead::route('/{record}'),
            'edit' => EditOrganizationLead::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['assignedAdmin:id,name', 'convertedOrganization:id,name']);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * An unworked lead goes stale in days, so the count of new ones belongs in
     * the navigation rather than behind a filter nobody opens.
     */
    public static function getNavigationBadge(): ?string
    {
        $pending = OrganizationLead::query()
            ->where('status', OrganizationLead::STATUS_NEW)
            ->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return collect(OrganizationLead::statuses())
            ->mapWithKeys(fn (string $status): array => [$status => __('admin.organization_leads.statuses.'.$status)])
            ->all();
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            OrganizationLead::STATUS_WON => 'success',
            OrganizationLead::STATUS_LOST => 'danger',
            OrganizationLead::STATUS_QUALIFIED => 'info',
            OrganizationLead::STATUS_CONTACTED => 'warning',
            default => 'gray',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function assignableAdminOptions(): array
    {
        return User::query()
            ->permission(config('admin.permissions.admin_access'))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * The two columns describe one outcome. Whichever one the admin edited, the
     * saved row carries both or neither, so `purgeStale()` and
     * `anonymizeStaleConverted()` can never disagree about the same lead.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function reconcileConversion(array $data): array
    {
        $organizationId = $data['converted_organization_id'] ?? null;

        if (filled($organizationId) && Organization::query()->whereKey($organizationId)->exists()) {
            $data['status'] = OrganizationLead::STATUS_WON;

            return $data;
        }

        $data['converted_organization_id'] = null;

        if (($data['status'] ?? null) === OrganizationLead::STATUS_WON) {
            $data['status'] = OrganizationLead::STATUS_QUALIFIED;
        }

        return $data;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.organization_leads');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.organization_leads');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.organization_lead');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.organizations');
    }
}
