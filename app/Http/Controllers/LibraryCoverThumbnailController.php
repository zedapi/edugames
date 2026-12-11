<?php

namespace App\Http\Controllers;

use App\Models\MediaAsset;
use App\Services\Library\LibraryCoverAccess;
use App\Services\Library\LibraryCoverThumbnailService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LibraryCoverThumbnailController extends Controller
{
    public function __invoke(Request $request, MediaAsset $mediaAsset, int $width, LibraryCoverAccess $access, LibraryCoverThumbnailService $thumbnails): Response
    {
        abort_unless($width === 192, 404);
        $book = $access->book($mediaAsset, $request->user());
        $bytes = $thumbnails->render($mediaAsset, $width);
        abort_if($bytes === null, 404);

        $response = response($bytes, 200, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => $book->isPublished() ? 'public, max-age=60' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noimageindex',
        ]);
        $response->setEtag(hash('sha256', $bytes));
        $response->isNotModified($request);

        return $response;
    }
}
