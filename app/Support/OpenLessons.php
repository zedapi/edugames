<?php

namespace App\Support;

use App\Models\ContentSet;
use App\Models\ReadingPassage;
use Illuminate\Http\Request;

final class OpenLessons
{
    private const SESSION_KEY = 'games.open_lessons';

    private const MINUTES = 120;

    private const LIMIT = 10;

    public static function remember(Request $request, ContentSet|ReadingPassage $content): void
    {
        if (! $request->hasSession() || ! $content->isPubliclyVisible()) {
            return;
        }

        $open = (array) $request->session()->get(self::SESSION_KEY, []);
        unset($open[self::key($content)]);
        $open[self::key($content)] = now()->getTimestamp();

        $request->session()->put(self::SESSION_KEY, array_slice($open, -self::LIMIT, null, true));
    }

    public static function continues(Request $request, ContentSet|ReadingPassage $content): bool
    {
        if (! $request->hasSession() || ! $content->isHiddenByBan()) {
            return false;
        }

        $openedAt = data_get($request->session()->get(self::SESSION_KEY), self::key($content));

        return is_int($openedAt) && $openedAt > now()->subMinutes(self::MINUTES)->getTimestamp();
    }

    private static function key(ContentSet|ReadingPassage $content): string
    {
        return class_basename($content).':'.$content->getKey();
    }
}
