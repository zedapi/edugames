<?php

namespace App\Filament\Resources\WebhookEvents;

use App\Filament\Resources\WebhookEvents\Pages\ListWebhookEvents;
use App\Filament\Resources\WebhookEvents\Tables\WebhookEventsTable;
use App\Models\WebhookEvent;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class WebhookEventResource extends Resource
{
    protected static ?string $model = WebhookEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static ?int $navigationSort = 40;

    public const STUCK_WINDOW_DAYS = 7;

    public static function table(Table $table): Table
    {
        return WebhookEventsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWebhookEvents::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('provider');
    }

    /**
     * The badge is the point of the resource: an unprocessed delivery is a payment the
     * platform was told about and did not finish, and until now it existed only in the
     * log. Bounded to the recent window so an old, already-reconciled row cannot pin the
     * badge on forever. Filament resolves this only after `canAccess()` passes, so the
     * count never runs for staff without payment access.
     */
    public static function getNavigationBadge(): ?string
    {
        $stuck = static::getEloquentQuery()
            ->unprocessed()
            ->where('created_at', '>=', now()->subDays(self::STUCK_WINDOW_DAYS))
            ->count();

        return $stuck > 0 ? (string) $stuck : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return __('admin.webhook_events.badge_tooltip');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.webhook_events');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.webhook_events');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.webhook_event');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.system');
    }
}
