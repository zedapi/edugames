<?php

namespace App\Filament\Resources\ContactMessages;

use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Resources\ContactMessages\Pages\ViewContactMessage;
use App\Filament\Resources\ContactMessages\Schemas\ContactMessageInfolist;
use App\Models\ContactMessage;
use App\Support\AdminIcon;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ContactMessageResource extends Resource
{
    protected static ?string $model = ContactMessage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelopeOpen;

    protected static ?string $slug = 'contact-messages';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 20;

    public static function infolist(Schema $schema): Schema
    {
        return ContactMessageInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(AdminIcon::label('heroicon-o-user', __('admin.fields.name')))
                    ->description(fn (ContactMessage $record): string => $record->email)
                    ->searchable(['name', 'email'])
                    ->sortable(),
                TextColumn::make('locale')
                    ->label(AdminIcon::label('heroicon-o-language', __('admin.fields.locale')))
                    ->badge()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('mail_delivered_at')
                    ->label(AdminIcon::label('heroicon-o-paper-airplane', __('admin.contact_messages.mail_delivered_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder(__('admin.contact_messages.mail_not_delivered'))
                    ->color(fn (ContactMessage $record): string => $record->mail_delivered_at === null ? 'danger' : 'gray')
                    ->toggleable(),
                TextColumn::make('handled_at')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.contact_messages.handled_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder(__('admin.contact_messages.unhandled'))
                    ->color(fn (ContactMessage $record): string => $record->isHandled() ? 'success' : 'warning')
                    ->sortable(),
                TextColumn::make('handledBy.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('admin.contact_messages.handled_by')))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('handled_at')
                    ->label(__('admin.contact_messages.handled_filter'))
                    ->nullable()
                    ->trueLabel(__('admin.contact_messages.handled'))
                    ->falseLabel(__('admin.contact_messages.unhandled')),
                TernaryFilter::make('mail_delivered_at')
                    ->label(__('admin.contact_messages.mail_filter'))
                    ->nullable()
                    ->trueLabel(__('admin.contact_messages.mail_delivered'))
                    ->falseLabel(__('admin.contact_messages.mail_not_delivered')),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('markHandled')
                    ->label(__('admin.contact_messages.mark_handled'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->authorize(fn (ContactMessage $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->visible(fn (ContactMessage $record): bool => ! $record->isHandled())
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.contact_messages.mark_handled'))
                    ->modalSubmitActionLabel(__('admin.contact_messages.mark_handled'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(fn (ContactMessage $record) => $record->update([
                        'handled_at' => now(),
                        'handled_by_id' => Auth::id(),
                    ])),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContactMessages::route('/'),
            'view' => ViewContactMessage::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('handledBy:id,name');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * An unanswered message is the whole point of the store, so the count sits in the
     * navigation rather than behind a filter nobody opens.
     */
    public static function getNavigationBadge(): ?string
    {
        $pending = ContactMessage::query()->whereNull('handled_at')->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.contact_messages');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.contact_messages');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.contact_message');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }
}
