<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Support\LibrarySupport;

class LibraryCoverAccess
{
    public function __construct(private readonly LibraryAccessService $access) {}

    public function book(MediaAsset $asset, ?User $viewer): LibraryBook
    {
        abort_unless(LibrarySupport::isEnabled() && $asset->kind === LibraryBookManagementService::COVER_KIND, 404);
        $book = LibraryBook::query()->where('cover_media_id', $asset->getKey())->first();
        abort_unless($book instanceof LibraryBook && ($book->isPublished() || $this->access->canManage($viewer)), 404);

        return $book;
    }
}
