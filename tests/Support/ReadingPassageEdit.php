<?php

namespace Tests\Support;

use App\Models\ReadingPassage;
use App\Services\Reading\ReadingPassageService;

final class ReadingPassageEdit
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function opened(ReadingPassage $passage, array $payload): array
    {
        return ['revision' => self::revision($passage), ...$payload];
    }

    public static function revision(ReadingPassage $passage): string
    {
        return app(ReadingPassageService::class)->revision(ReadingPassage::query()->findOrFail($passage->getKey()));
    }
}
