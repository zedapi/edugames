<?php

namespace App\Filament\Resources\SupportCannedReplies;

use App\Filament\Resources\SupportCannedReplies\Pages\ManageSupportCannedReplies;
use App\Models\SupportCannedReply;
use App\Support\AdminIcon;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class SupportCannedReplyResource extends Resource
{
    protected static ?string $model = SupportCannedReply::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')
                ->label(__('support.canned_replies.fields.title'))
                ->required()
                ->maxLength(SupportCannedReply::TITLE_MAX_LENGTH),
            Textarea::make('body')
                ->label(__('support.canned_replies.fields.body'))
                ->required()
                ->rows(6)
                ->maxLength(SupportCannedReply::BODY_MAX_LENGTH),
            Toggle::make('is_active')
                ->label(__('support.canned_replies.fields.is_active'))
                ->default(true),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-chat-bubble-bottom-center-text', __('support.canned_replies.fields.title')))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('body')
                    ->label(__('support.canned_replies.fields.body'))
                    ->limit(80)
                    ->searchable()
                    ->toggleable(),
                ToggleColumn::make('is_active')
                    ->label(__('support.canned_replies.fields.is_active')),
                TextColumn::make('updated_at')
                    ->label(__('admin.fields.updated_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('title')
            ->striped()
            ->stackedOnMobile()
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('support.canned_replies.fields.is_active')),
            ])
            ->recordActions([
                EditAction::make()->icon('heroicon-o-pencil-square'),
                DeleteAction::make()->icon('heroicon-o-trash'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSupportCannedReplies::route('/'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('support.canned_replies.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('support.canned_replies.title');
    }

    public static function getModelLabel(): string
    {
        return __('support.canned_replies.single');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }
}
