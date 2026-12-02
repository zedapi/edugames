<?php

namespace App\Filament\Resources\LibraryBooks\Pages;

use App\Filament\Resources\LibraryBooks\LibraryBookResource;
use App\Models\LibraryBook;
use App\Models\User;
use App\Services\Library\LibraryBookManagementService;
use App\Services\Media\CdnMediaRefused;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class EditLibraryBook extends EditRecord
{
    protected static string $resource = LibraryBookResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->label(__('admin.library.actions.publish'))
                ->icon('heroicon-o-eye')
                ->color('success')
                ->requiresConfirmation()
                ->visible(fn (LibraryBook $record): bool => ! $record->is_active && ! $record->trashed())
                ->action(fn (LibraryBook $record) => $this->publish($record)),
            Action::make('unpublish')
                ->label(__('admin.library.actions.unpublish'))
                ->icon('heroicon-o-eye-slash')
                ->color('warning')
                ->requiresConfirmation()
                ->visible(fn (LibraryBook $record): bool => $record->is_active)
                ->action(fn (LibraryBook $record) => $this->unpublish($record)),
            DeleteAction::make()->using(function (LibraryBook $record): void {
                app(LibraryBookManagementService::class)->softDelete($record);
            }),
            RestoreAction::make()->using(function (LibraryBook $record): Model {
                return app(LibraryBookManagementService::class)->restore($record);
            }),
            ForceDeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $authors = $data['authors'] ?? null;
        $data['authors'] = is_array($authors) ? implode("\n", $authors) : (string) $authors;
        $data['grade_ids'] = $this->getRecord()->grades()->pluck('grade_id')->all();
        $data['remove_cover'] = false;

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $operator */
        $operator = auth()->user();

        try {
            /** @var LibraryBook $record */
            return app(LibraryBookManagementService::class)->update(
                $operator,
                $record,
                $data,
                CreateLibraryBook::uploadedFile($data['pdf'] ?? null),
                CreateLibraryBook::uploadedFile($data['cover'] ?? null),
                (bool) ($data['remove_cover'] ?? false),
            );
        } catch (CdnMediaRefused $exception) {
            // The record keeps its current files: the refused upload never became an asset the
            // book could point at. The save is halted with it, or Filament would report success
            // beside this refusal and drop every other field the operator edited.
            Notification::make()
                ->title(__('uploads.upload_refused_title'))
                ->body($exception->userMessage())
                ->danger()
                ->send();

            throw new Halt;
        } catch (RuntimeException $exception) {
            // Both gates a listed book can be walked back out through: the provenance it
            // must be able to answer a takedown with, and the page count the reader clamps
            // against. Anything else is not a refusal and must keep its own handling.
            $refusal = match ($exception->getMessage()) {
                'library_book_provenance_missing' => 'provenance',
                'library_book_not_ready' => 'not_ready',
                default => null,
            };

            if ($refusal === null) {
                throw $exception;
            }

            Notification::make()
                ->title(__('admin.library.notifications.'.$refusal.'_title'))
                ->body(__('admin.library.notifications.'.$refusal.'_body'))
                ->danger()
                ->send();

            throw new Halt;
        }
    }

    private function publish(LibraryBook $record): void
    {
        try {
            app(LibraryBookManagementService::class)->publish($record);
        } catch (RuntimeException $exception) {
            $provenance = $exception->getMessage() === 'library_book_provenance_missing';

            Notification::make()
                ->title(__($provenance
                    ? 'admin.library.notifications.provenance_title'
                    : 'admin.library.notifications.not_ready_title'))
                ->body(__($provenance
                    ? 'admin.library.notifications.provenance_body'
                    : 'admin.library.notifications.not_ready_body'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()->title(__('admin.library.notifications.published'))->success()->send();
    }

    private function unpublish(LibraryBook $record): void
    {
        app(LibraryBookManagementService::class)->unpublish($record);

        Notification::make()->title(__('admin.library.notifications.unpublished'))->success()->send();
    }
}
