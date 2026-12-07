<?php

namespace App\Filament\Resources\LibraryBooks;

use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Services\Library\LibraryBookManagementService;
use App\Support\MediaAssetUrl;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Notifications\Notification;

class LibraryBookTakedownActions
{
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(__('admin.library.notifications.cache_window'))
            ->using(function (LibraryBook $record): void {
                self::notice(app(LibraryBookManagementService::class)->softDelete($record))->send();
            })
            ->successNotification(null);
    }

    public static function forceDeleteAction(): ForceDeleteAction
    {
        return ForceDeleteAction::make()
            ->using(function (LibraryBook $record): void {
                app(LibraryBookManagementService::class)->forceDelete($record);
            });
    }

    public static function liftAction(): Action
    {
        return Action::make('liftBlock')
            ->label(__('admin.library.actions.lift_block'))
            ->icon('heroicon-o-lock-open')
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (LibraryBook $record): bool => ! $record->trashed() && self::fileIsBlocked($record))
            ->action(function (LibraryBook $record): void {
                $outcome = app(LibraryBookManagementService::class)->liftBlock($record);
                self::notice($outcome)->send();
            });
    }

    public static function bulkDelete(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->modalDescription(__('admin.library.notifications.cache_window'))
            ->using(function ($records): void {
                $service = app(LibraryBookManagementService::class);
                $incomplete = [];

                foreach ($records as $record) {
                    if (! $record instanceof LibraryBook) {
                        continue;
                    }

                    if ($service->softDelete($record) === 'incomplete') {
                        $incomplete[] = (string) $record->title;
                    }
                }

                if ($incomplete !== []) {
                    Notification::make()
                        ->danger()
                        ->title(__('admin.library.notifications.takedown_incomplete_title'))
                        ->body(__('admin.library.notifications.takedown_incomplete_list', [
                            'titles' => implode(', ', $incomplete),
                        ]).' '.__('admin.library.notifications.cache_window'))
                        ->send();

                    return;
                }

                self::notice('successful')->send();
            })
            ->successNotification(null);
    }

    public static function bulkForceDelete(): ForceDeleteBulkAction
    {
        return ForceDeleteBulkAction::make()
            ->using(function ($records): void {
                $service = app(LibraryBookManagementService::class);

                foreach ($records as $record) {
                    if ($record instanceof LibraryBook) {
                        $service->forceDelete($record);
                    }
                }
            });
    }

    public static function notice(string $outcome): Notification
    {
        $notification = Notification::make()
            ->title(__('admin.library.notifications.takedown_'.$outcome.'_title'))
            ->body(trim(__('admin.library.notifications.takedown_'.$outcome.'_body').' '.__('admin.library.notifications.cache_window')));

        return $outcome === 'incomplete' ? $notification->danger() : $notification->success();
    }

    public static function fileIsBlocked(LibraryBook $record): bool
    {
        $record->loadMissing(['pdfMedia', 'coverMedia']);

        foreach ([$record->pdfMedia, $record->coverMedia] as $asset) {
            if ($asset instanceof MediaAsset
                && MediaAssetUrl::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn')) === 'blocked') {
                return true;
            }
        }

        return false;
    }
}
