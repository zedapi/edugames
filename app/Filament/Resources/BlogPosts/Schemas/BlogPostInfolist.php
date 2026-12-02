<?php

namespace App\Filament\Resources\BlogPosts\Schemas;

use App\Models\BlogPost;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class BlogPostInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('public_id')
                    ->icon('heroicon-o-hashtag'),
                TextEntry::make('author_id')
                    ->icon('heroicon-o-user-circle')
                    ->numeric(),
                TextEntry::make('category_id')
                    ->icon('heroicon-o-tag')
                    ->numeric()
                    ->placeholder('-'),
                TextEntry::make('locale')
                    ->icon('heroicon-o-language'),
                TextEntry::make('title')
                    ->icon('heroicon-o-newspaper'),
                TextEntry::make('slug')
                    ->icon('heroicon-o-link'),
                TextEntry::make('excerpt')
                    ->icon('heroicon-o-document-text')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('content')
                    ->icon('heroicon-o-document-text')
                    ->columnSpanFull(),
                ImageEntry::make('cover_image_media_id')
                    ->numeric()
                    ->placeholder('-'),
                TextEntry::make('views_count')
                    ->icon('heroicon-o-eye')
                    ->numeric(),
                IconEntry::make('is_featured')
                    ->boolean(),
                IconEntry::make('is_published')
                    ->boolean(),
                TextEntry::make('published_at')
                    ->icon('heroicon-o-calendar-days')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('meta_title')
                    ->icon('heroicon-o-document-text')
                    ->placeholder('-'),
                TextEntry::make('meta_description')
                    ->icon('heroicon-o-document-text')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('reading_time_minutes')
                    ->icon('heroicon-o-clock')
                    ->numeric(),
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
                    ->visible(fn (BlogPost $record): bool => $record->trashed()),
            ]);
    }
}
