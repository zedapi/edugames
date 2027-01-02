<?php

namespace Tests\Support;

use App\Models\ContentSet;
use App\Services\Games\GameContentService;

final class GameSetEdit
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function opened(ContentSet $set, array $payload): array
    {
        return ['revision' => self::revision($set), ...$payload];
    }

    public static function revision(ContentSet $set): string
    {
        $stored = ContentSet::query()->findOrFail($set->getKey());

        return app(GameContentService::class)->revision($stored, $stored->items()->with('options')->get());
    }
}
