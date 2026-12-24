<?php

namespace App\Support;

use App\Services\Games\GameContentService;
use App\Services\Games\OfficialSetImporter;

class ContentSetRobots
{
    private const INDEXED = 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1';

    private const NOT_INDEXED = 'noindex, nofollow';

    public static function for(mixed $contentSet): string
    {
        return data_get($contentSet, 'visibility') === GameContentService::VISIBILITY_PUBLIC && self::isIndexed($contentSet)
            ? self::INDEXED
            : self::NOT_INDEXED;
    }

    public static function isIndexed(mixed $contentSet): bool
    {
        return data_get($contentSet, 'config.'.OfficialSetImporter::INDEXED_KEY) !== false;
    }
}
