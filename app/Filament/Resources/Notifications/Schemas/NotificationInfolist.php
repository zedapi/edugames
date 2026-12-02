<?php

namespace App\Filament\Resources\Notifications\Schemas;

use App\Filament\Resources\Notifications\NotificationResource;
use App\Models\Notification;
use App\Support\NotificationLink;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class NotificationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('admin.sections.content'))
                    ->icon('heroicon-o-bell-alert')
                    ->columns([
                        'sm' => 2,
                        'xl' => 3,
                    ])
                    ->schema([
                        TextEntry::make('title')
                            ->label(__('admin.fields.title'))
                            ->icon('heroicon-o-bell-alert')
                            ->weight('semibold'),
                        TextEntry::make('type')
                            ->label(__('admin.fields.type'))
                            ->icon('heroicon-o-tag')
                            ->state(fn (Notification $record): string => __('notifications.types.'.$record->type))
                            ->badge(),
                        TextEntry::make('sender.name')
                            ->label(__('admin.fields.sender'))
                            ->icon('heroicon-o-user-circle')
                            ->placeholder(__('notifications.senders.system')),
                        TextEntry::make('audience_mode')
                            ->label(__('admin.notifications.recipient_mode'))
                            ->icon('heroicon-o-users')
                            ->state(fn (Notification $record): string => NotificationResource::recipientModeLabel(
                                NotificationResource::audienceMode($record),
                            ))
                            ->badge(),
                        TextEntry::make('recipient_user')
                            ->label(__('admin.notifications.recipient_user'))
                            ->icon('heroicon-o-user')
                            ->state(fn (Notification $record): ?string => NotificationResource::recipientUserLabel($record))
                            ->placeholder('-')
                            ->visible(fn (Notification $record): bool => NotificationResource::audienceMode($record) === 'user'),
                        TextEntry::make('template_key')
                            ->label(__('admin.notifications.template'))
                            ->icon('heroicon-o-rectangle-group')
                            ->state(fn (Notification $record): string => NotificationResource::templateLabel(
                                (string) data_get($record->params, 'template.key', 'general'),
                            ))
                            ->badge(),
                        TextEntry::make('link')
                            ->label(__('admin.fields.link'))
                            ->icon('heroicon-o-link')
                            ->placeholder('-')
                            ->state(fn (Notification $record): ?string => NotificationLink::toSafeHref($record->link))
                            ->formatStateUsing(function (?string $state): ?HtmlString {
                                if ($state === null) {
                                    return null;
                                }

                                $openInNewTab = NotificationLink::opensInNewTab($state);

                                return new HtmlString(
                                    '<a href="'.e($state).'"'
                                    .($openInNewTab ? ' target="_blank" rel="noopener noreferrer"' : '')
                                    .' class="fi-in-entry-link">'
                                    .e($state)
                                    .'</a>',
                                );
                            })
                            ->html()
                            ->columnSpanFull(),
                        TextEntry::make('message')
                            ->label(__('admin.fields.message'))
                            ->icon('heroicon-o-document-text')
                            ->html()
                            ->columnSpanFull(),
                    ]),
                Section::make(__('admin.notifications.delivery_section'))
                    ->icon('heroicon-o-chart-bar')
                    ->columns([
                        'sm' => 2,
                        'xl' => 4,
                    ])
                    ->schema([
                        TextEntry::make('recipients_count')
                            ->label(__('admin.notifications.recipients_count'))
                            ->icon('heroicon-o-users')
                            ->numeric(),
                        TextEntry::make('read_recipients_count')
                            ->label(__('notifications.read'))
                            ->icon('heroicon-o-eye')
                            ->numeric(),
                        TextEntry::make('unread_recipients_count')
                            ->label(__('notifications.unread'))
                            ->icon('heroicon-o-bell')
                            ->numeric(),
                        TextEntry::make('read_rate')
                            ->label(__('admin.notifications.read_rate'))
                            ->icon('heroicon-o-chart-bar')
                            ->state(fn (Notification $record): string => NotificationResource::readRateLabel($record))
                            ->badge(),
                        IconEntry::make('is_broadcast')
                            ->label(__('admin.notifications.broadcast'))
                            ->boolean(),
                        IconEntry::make('browser_push_enabled')
                            ->label(__('admin.notifications.browser_push'))
                            ->state(fn (Notification $record): bool => (bool) data_get($record->params, 'delivery.browser_push', false))
                            ->boolean(),
                        TextEntry::make('created_at')
                            ->label(__('admin.fields.created_at'))
                            ->icon('heroicon-o-calendar-days')
                            ->dateTime('d.m.Y H:i'),
                    ]),
            ]);
    }
}
