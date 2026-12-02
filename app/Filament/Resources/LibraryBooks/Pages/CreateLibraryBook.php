<?php

namespace App\Filament\Resources\LibraryBooks\Pages;

use App\Filament\Resources\LibraryBooks\LibraryBookResource;
use App\Models\LibraryBook;
use App\Models\User;
use App\Services\Library\LibraryBookManagementService;
use App\Services\Media\CdnMediaRefused;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class CreateLibraryBook extends CreateRecord
{
    protected static string $resource = LibraryBookResource::class;

    /**
     * The page never calls Model::create(): slug, media pipeline, grades and the
     * transaction all live in one service so the admin panel and any later entry path
     * cannot write a book two different ways.
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $operator */
        $operator = auth()->user();

        try {
            return app(LibraryBookManagementService::class)->create(
                $operator,
                $data,
                self::uploadedFile($data['pdf'] ?? null),
                self::uploadedFile($data['cover'] ?? null),
            );
        } catch (CdnMediaRefused $exception) {
            // Filament halts the create action on a validation failure, so the operator stays on
            // the form with the file named rather than losing what they typed. The refusal names the
            // file it refused, so the error lands on that field whatever the reason was.
            $field = $exception->kind === LibraryBookManagementService::COVER_KIND ? 'data.cover' : 'data.pdf';

            throw ValidationException::withMessages([$field => $exception->userMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        /** @var LibraryBook $record */
        $record = $this->getRecord();

        return LibraryBookResource::getUrl('edit', ['record' => $record]);
    }

    /**
     * `storeFiles(false)` hands back the raw upload, or an array of them.
     */
    public static function uploadedFile(mixed $value): ?UploadedFile
    {
        if ($value instanceof UploadedFile) {
            return $value;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if ($item instanceof UploadedFile) {
                    return $item;
                }
            }
        }

        return null;
    }
}
