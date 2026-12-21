<?php

namespace App\Filament\Resources\Referrals;

use App\Filament\Resources\Referrals\Pages\ListReferrals;
use App\Filament\Resources\Referrals\Tables\ReferralsTable;
use App\Models\Referral;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ReferralResource extends Resource
{
    protected static ?string $model = Referral::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $recordTitleAttribute = 'code';

    protected static ?int $navigationSort = 55;

    public static function table(Table $table): Table
    {
        return ReferralsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReferrals::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['referrer:id,name,email', 'invitee:id,name,email']);
    }

    /**
     * A row names two accounts and what one of them earned, so read access is held to the
     * permission that can also void a grant rather than to a wider view-only one.
     */
    public static function canViewAny(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User
            && $actor->hasAdminPermission((string) config('admin.permissions.referrals_manage'));
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.referrals');
    }

    public static function getModelLabel(): string
    {
        return __('admin.referrals.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.referrals.title');
    }
}
