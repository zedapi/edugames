<?php

namespace App\Filament\Resources\OnlineGameRoomReports;

use App\Filament\Resources\OnlineGameRoomReports\Pages\ListOnlineGameRoomReports;
use App\Filament\Resources\OnlineGameRoomReports\Pages\ViewOnlineGameRoomReport;
use App\Models\OnlineGameRoomReport;
use App\Support\AdminIcon;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class OnlineGameRoomReportResource extends Resource
{
    protected static ?string $model = OnlineGameRoomReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?string $slug = 'online-game-room-reports';

    protected static ?int $navigationSort = 21;

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.online_game_room_reports');
    }

    public static function getModelLabel(): string
    {
        return __('admin.online_game_room_reports.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.online_game_room_reports.plural_label');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('room_code')
                ->label(__('admin.online_game_room_reports.room_code')),
            TextEntry::make('reason_code')
                ->label(__('admin.online_game_room_reports.reason_code'))
                ->formatStateUsing(fn (?string $state): string => __('admin.online_game_room_reports.reasons.'.$state)),
            TextEntry::make('reporter.username')
                ->label(__('admin.online_game_room_reports.reporter'))
                ->placeholder('—'),
            TextEntry::make('reported.username')
                ->label(__('admin.online_game_room_reports.reported'))
                ->placeholder('—'),
            TextEntry::make('reporter_user_id')
                ->label(__('admin.online_game_room_reports.reporter_id')),
            TextEntry::make('reported_user_id')
                ->label(__('admin.online_game_room_reports.reported_id')),
            TextEntry::make('created_at')
                ->label(__('admin.fields.created_at'))
                ->dateTime('d.m.Y H:i'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('room_code')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.online_game_room_reports.room_code')))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('reason_code')
                    ->label(AdminIcon::label('heroicon-o-flag', __('admin.online_game_room_reports.reason_code')))
                    ->formatStateUsing(fn (?string $state): string => __('admin.online_game_room_reports.reasons.'.$state))
                    ->badge(),
                TextColumn::make('reporter.username')
                    ->label(AdminIcon::label('heroicon-o-user', __('admin.online_game_room_reports.reporter')))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('reported.username')
                    ->label(AdminIcon::label('heroicon-o-user-minus', __('admin.online_game_room_reports.reported')))
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('reason_code')
                    ->label(__('admin.online_game_room_reports.reason_code'))
                    ->options(collect(OnlineGameRoomReport::reasonCodes())
                        ->mapWithKeys(fn (string $code): array => [
                            $code => __('admin.online_game_room_reports.reasons.'.$code),
                        ])
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOnlineGameRoomReports::route('/'),
            'view' => ViewOnlineGameRoomReport::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->with([
            'reporter:id,name,username',
            'reported:id,name,username',
        ]);
    }
}
