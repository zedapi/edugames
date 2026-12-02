<?php

namespace App\Filament\Resources\BlogCategories\Schemas;

use App\Models\BlogCategory;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class BlogCategoryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('public_id')
                    ->icon('heroicon-o-hashtag'),
                TextEntry::make('created_by_id')
                    ->icon('heroicon-o-user-circle')
                    ->numeric()
                    ->placeholder('-'),
                TextEntry::make('locale')
                    ->icon('heroicon-o-language'),
                TextEntry::make('title')
                    ->icon('heroicon-o-tag'),
                TextEntry::make('slug')
                    ->icon('heroicon-o-link'),
                TextEntry::make('description')
                    ->icon('heroicon-o-document-text')
                    ->placeholder('-')
                    ->columnSpanFull(),
                ImageEntry::make('image_media_id')
                    ->numeric()
                    ->placeholder('-'),
                TextEntry::make('sort_order')
                    ->icon('heroicon-o-numbered-list')
                    ->numeric(),
                IconEntry::make('is_active')
                    ->boolean(),
                TextEntry::make('created_at')
                    ->icon('heroicon-o-calendar-days')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('updated_at')
                    ->icon('heroicon-o-clock')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('deleted_at')
                    ->icon('heroicon-o-trash')
                    ->dateTime()
                    ->visible(fn (BlogCategory $record): bool => $record->trashed()),
            ]);
    }
}
