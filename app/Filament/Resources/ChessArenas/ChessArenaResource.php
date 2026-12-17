<?php

namespace App\Filament\Resources\ChessArenas;

use App\Filament\Resources\ChessArenas\Pages\CreateChessArena;
use App\Filament\Resources\ChessArenas\Pages\EditChessArena;
use App\Filament\Resources\ChessArenas\Pages\ListChessArenas;
use App\Filament\Resources\ChessArenas\Schemas\ChessArenaForm;
use App\Models\ChessArena;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class ChessArenaResource extends Resource
{
    protected static ?string $model = ChessArena::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $slug = 'chess-arenas';

    protected static ?int $navigationSort = 17;

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.chess_arenas');
    }

    public static function getModelLabel(): string
    {
        return __('admin.chess_admin.arena.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.chess_admin.arena.plural_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.content');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('chess.enabled') && parent::shouldRegisterNavigation();
    }

    public static function form(Schema $schema): Schema
    {
        return ChessArenaForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at', 'desc')
            ->columns([
                TextColumn::make('title')
                    ->label(__('admin.chess_admin.arena.title'))
                    ->searchable(),
                TextColumn::make('time_control')
                    ->label(__('admin.chess_admin.arena.time_control'))
                    ->badge(),
                TextColumn::make('starts_at')
                    ->label(__('admin.chess_admin.arena.starts_at'))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('ends_at')
                    ->label(__('admin.chess_admin.arena.ends_at'))
                    ->dateTime('d.m.Y H:i'),
                TextColumn::make('status')
                    ->label(__('admin.chess_admin.arena.status'))
                    ->state(fn (ChessArena $record): string => __('admin.chess_admin.arena.statuses.'.$record->status()))
                    ->badge(),
                TextColumn::make('players_count')
                    ->label(__('admin.chess_admin.arena.players'))
                    ->numeric(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('cancel')
                    ->label(__('admin.chess_admin.arena.cancel'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (ChessArena $record): bool => Gate::allows('cancel', $record))
                    ->action(function (ChessArena $record): void {
                        abort_unless(Gate::allows('cancel', $record), 403);

                        $record->forceFill(['cancelled_at' => now()])->save();
                    }),
            ]);
    }

    public static function canEdit(Model $record): bool
    {
        return parent::canEdit($record)
            && $record instanceof ChessArena
            && $record->cancelled_at === null
            && ! $record->hasStarted();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListChessArenas::route('/'),
            'create' => CreateChessArena::route('/create'),
            'edit' => EditChessArena::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('players');
    }
}
