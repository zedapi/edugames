<?php

namespace App\Filament\Resources\RefundRequests;

use App\Filament\Resources\RefundRequests\Pages\ListRefundRequests;
use App\Filament\Resources\RefundRequests\Tables\RefundRequestsTable;
use App\Models\RefundRequest;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class RefundRequestResource extends Resource
{
    protected static ?string $model = RefundRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static ?int $navigationSort = 30;

    public static function table(Table $table): Table
    {
        return RefundRequestsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRefundRequests::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with([
            'payment.provider',
            'payment.plan',
            'payment.user',
            // The per-row refund gate reads the payer's admin access, which would lazy-load
            // roles and permissions once per payer.
            'payment.user.roles.permissions',
            'payment.user.permissions',
            'user',
            'reviewedBy',
            'supportTicket',
            'refundTransaction',
        ]);

        $actor = self::actor();

        if ($actor instanceof User && ! $actor->isSuperAdmin()) {
            $query->whereHas('user', fn (Builder $userQuery) => $userQuery
                ->withTrashed()
                ->withoutPermission(config('admin.permissions.admin_access')));
        }

        return $query;
    }

    /**
     * The row carries the payer's decrypted reason and every action on it needs
     * `payments_manage`, so read access is held to the same permission instead of the
     * wider `payments_view` the payment list is satisfied by.
     */
    public static function canViewAny(): bool
    {
        return self::actor()?->hasAdminPermission((string) config('admin.permissions.payments_manage')) === true;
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

    /**
     * Filament resolves this only after `canAccess()` passes, so the count never
     * runs for staff without payment access.
     */
    public static function getNavigationBadge(): ?string
    {
        $pending = static::getEloquentQuery()
            ->where('status', RefundRequest::STATUS_PENDING)
            ->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.refund_requests');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.refund_requests');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.refund_request');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.billing');
    }

    private static function actor(): ?User
    {
        $user = Auth::guard('admin')->user() ?? Auth::user();

        return $user instanceof User ? $user : null;
    }
}
