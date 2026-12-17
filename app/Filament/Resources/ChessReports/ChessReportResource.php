<?php

namespace App\Filament\Resources\ChessReports;

use App\Filament\Resources\ChessReports\Pages\ListChessReports;
use App\Filament\Resources\ChessReports\Pages\ViewChessReport;
use App\Models\ChessReport;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ChessReportResource extends Resource
{
    protected static ?string $model = ChessReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?string $slug = 'chess-reports';

    protected static ?int $navigationSort = 22;

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.chess_reports');
    }

    public static function getModelLabel(): string
    {
        return __('admin.chess_admin.report.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.chess_admin.report.plural_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('chess.enabled') && parent::shouldRegisterNavigation();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('created_at')
                ->label(__('admin.chess_admin.report.created_at'))
                ->dateTime('d.m.Y H:i'),
            TextEntry::make('reason')
                ->label(__('admin.chess_admin.report.reason'))
                ->formatStateUsing(fn (?string $state): string => __('admin.chess_admin.report.reasons.'.$state)),
            TextEntry::make('game.public_id')
                ->label(__('admin.chess_admin.report.game'))
                ->copyable(),
            TextEntry::make('reporter.username')
                ->label(__('admin.chess_admin.report.reporter'))
                ->placeholder('—'),
            TextEntry::make('reported.username')
                ->label(__('admin.chess_admin.report.reported'))
                ->placeholder('—'),
            TextEntry::make('reporter_user_id')
                ->label(__('admin.chess_admin.report.reporter_id')),
            TextEntry::make('reported_user_id')
                ->label(__('admin.chess_admin.report.reported_id')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('admin.chess_admin.report.created_at'))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('reason')
                    ->label(__('admin.chess_admin.report.reason'))
                    ->formatStateUsing(fn (?string $state): string => __('admin.chess_admin.report.reasons.'.$state))
                    ->badge(),
                TextColumn::make('reporter.username')
                    ->label(__('admin.chess_admin.report.reporter'))
                    ->placeholder('—'),
                TextColumn::make('reported.username')
                    ->label(__('admin.chess_admin.report.reported'))
                    ->placeholder('—'),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListChessReports::route('/'),
            'view' => ViewChessReport::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'game:id,public_id',
            'reporter:id,name,username',
            'reported:id,name,username',
        ]);
    }
}
