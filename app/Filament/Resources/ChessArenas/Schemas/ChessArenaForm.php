<?php

namespace App\Filament\Resources\ChessArenas\Schemas;

use App\Models\ChessArena;
use Carbon\Carbon;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class ChessArenaForm
{
    public const MIN_LEAD_MINUTES = 5;

    public const MIN_LENGTH_MINUTES = 20;

    public const MAX_LENGTH_MINUTES = 180;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.chess_admin.arena.model_label'))
                ->icon('heroicon-o-trophy')
                ->columns(2)
                ->schema([
                    TextInput::make('title')
                        ->label(__('admin.chess_admin.arena.title'))
                        ->required()
                        ->maxLength(120)
                        ->columnSpanFull(),
                    Select::make('time_control')
                        ->label(__('admin.chess_admin.arena.time_control'))
                        ->options(array_combine(
                            (array) config('chess.arena_controls'),
                            (array) config('chess.arena_controls'),
                        ))
                        ->required(),
                    DateTimePicker::make('starts_at')
                        ->label(__('admin.chess_admin.arena.starts_at'))
                        ->seconds(false)
                        ->required()
                        ->live(onBlur: true)
                        ->rule(static function (?ChessArena $record): Closure {
                            return static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                                $start = self::parse($value);

                                if ($start === null) {
                                    return;
                                }

                                if ($record !== null && $record->starts_at->equalTo($start)) {
                                    return;
                                }

                                if ($start->lt(now()->addMinutes(self::MIN_LEAD_MINUTES))) {
                                    $fail(__('admin.chess_admin.validation.starts_too_soon', ['minutes' => self::MIN_LEAD_MINUTES]));
                                }
                            };
                        }),
                    DateTimePicker::make('ends_at')
                        ->label(__('admin.chess_admin.arena.ends_at'))
                        ->seconds(false)
                        ->required()
                        ->rule(static function (Get $get): Closure {
                            return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                $start = self::parse($get('starts_at'));
                                $end = self::parse($value);

                                if ($start === null || $end === null) {
                                    return;
                                }

                                $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);

                                if ($minutes < self::MIN_LENGTH_MINUTES || $minutes > self::MAX_LENGTH_MINUTES) {
                                    $fail(__('admin.chess_admin.validation.length', [
                                        'min' => self::MIN_LENGTH_MINUTES,
                                        'max' => self::MAX_LENGTH_MINUTES,
                                    ]));
                                }
                            };
                        }),
                ]),
        ]);
    }

    private static function parse(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}
