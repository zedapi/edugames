<?php

namespace App\Filament\Resources\ContactMessages\Schemas;

use App\Models\ContactMessage;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ContactMessageInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.navigation.contact_message'))
                ->icon('heroicon-o-envelope-open')
                ->columns(3)
                ->schema([
                    TextEntry::make('name')->label(__('admin.fields.name')),
                    TextEntry::make('email')
                        ->label(__('admin.fields.email'))
                        ->copyable()
                        ->url(fn (ContactMessage $record): ?string => filled($record->email) ? 'mailto:'.$record->email : null),
                    TextEntry::make('locale')->label(__('admin.fields.locale'))->badge(),
                    TextEntry::make('created_at')->label(__('admin.fields.created_at'))->dateTime('d.m.Y H:i'),
                    TextEntry::make('mail_delivered_at')
                        ->label(__('admin.contact_messages.mail_delivered_at'))
                        ->dateTime('d.m.Y H:i')
                        ->placeholder(__('admin.contact_messages.mail_not_delivered')),
                    TextEntry::make('handled_at')
                        ->label(__('admin.contact_messages.handled_at'))
                        ->dateTime('d.m.Y H:i')
                        ->placeholder(__('admin.contact_messages.unhandled')),
                ]),

            Section::make(__('admin.contact_messages.message'))
                ->icon('heroicon-o-chat-bubble-left-right')
                ->schema([
                    TextEntry::make('message')
                        ->label(__('admin.contact_messages.message'))
                        ->hiddenLabel()
                        ->prose(),
                ]),
        ]);
    }
}
