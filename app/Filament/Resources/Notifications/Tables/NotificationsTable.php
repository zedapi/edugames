<?php

namespace App\Filament\Resources\Notifications\Tables;

use App\Filament\Resources\Notifications\NotificationResource;
use App\Models\Notification;
use App\Support\AdminIcon;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class NotificationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-bell-alert', __('admin.fields.title')))
                    ->icon('heroicon-o-bell-alert')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('type')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.type')))
                    ->icon('heroicon-o-tag')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('notifications.types.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        'success' => 'success',
                        'warning' => 'warning',
                        'error' => 'danger',
                        default => 'info',
                    }),
                TextColumn::make('sender.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('admin.fields.sender')))
                    ->placeholder(__('notifications.senders.system')),
                TextColumn::make('params.audience.label')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.notifications.recipient_mode')))
                    ->state(fn (Notification $record): string => \App\Filament\Resources\Notifications\NotificationResource::recipientModeLabel(
                        (string) data_get($record->params, 'audience.mode', $record->is_broadcast ? 'broadcast' : 'user'),
                    ))
                    ->badge()
                    ->color('gray'),
                TextColumn::make('params.template.label')
                    ->label(AdminIcon::label('heroicon-o-rectangle-group', __('admin.notifications.template')))
                    ->state(fn (Notification $record): string => \App\Filament\Resources\Notifications\NotificationResource::templateLabel(
                        (string) data_get($record->params, 'template.key', 'general'),
                    ))
                    ->badge()
                    ->color('info'),
                TextColumn::make('recipients_count')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.notifications.recipients_count')))
                    ->icon('heroicon-o-users')
                    ->numeric(),
                TextColumn::make('read_recipients_count')
                    ->label(AdminIcon::label('heroicon-o-eye', __('notifications.read')))
                    ->icon('heroicon-o-eye')
                    ->numeric()
                    ->badge()
                    ->color('success'),
                TextColumn::make('unread_recipients_count')
                    ->label(AdminIcon::label('heroicon-o-bell', __('notifications.unread')))
                    ->icon('heroicon-o-bell')
                    ->numeric()
                    ->badge()
                    ->color('warning')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('read_rate')
                    ->label(AdminIcon::label('heroicon-o-chart-bar', __('admin.notifications.read_rate')))
                    ->state(fn (Notification $record): string => NotificationResource::readRateLabel($record))
                    ->badge()
                    ->color(fn (Notification $record): string => match (true) {
                        NotificationResource::readRatePercent($record) >= 75 => 'success',
                        NotificationResource::readRatePercent($record) >= 30 => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('message')
                    ->label(AdminIcon::label('heroicon-o-document-text', __('admin.fields.message')))
                    ->state(fn (Notification $record): string => Str::limit(trim(strip_tags((string) $record->message)), 90))
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.created_at')))
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('type')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.type')))
                    ->options(NotificationResource::typeOptions()),
                TernaryFilter::make('is_broadcast')
                    ->label(AdminIcon::label('heroicon-o-megaphone', __('admin.notifications.broadcast'))),
            ])
            ->recordActionsColumnLabel(AdminIcon::label('heroicon-o-bolt', __('admin.notifications.actions_column_title')))
            ->recordActionsAlignment('center')
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->icon('heroicon-o-eye'),
                    EditAction::make()
                        ->icon('heroicon-o-pencil-square'),
                    DeleteAction::make()
                        ->icon('heroicon-o-trash')
                        ->using(fn (Notification $record): bool => NotificationResource::deleteNotification($record)),
                ])
                    ->label(__('admin.notifications.actions_column_title'))
                    ->icon('heroicon-o-ellipsis-horizontal')
                    ->button()
                    ->outlined(),
            ], position: RecordActionsPosition::AfterColumns)
            ->toolbarActions([]);
    }
}
