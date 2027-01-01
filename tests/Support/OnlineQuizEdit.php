<?php

namespace Tests\Support;

use App\Models\OnlineQuizSubject;
use App\Services\Games\OnlineQuizService;

final class OnlineQuizEdit
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function opened(OnlineQuizSubject $quiz, array $payload): array
    {
        return ['revision' => self::revision($quiz), ...$payload];
    }

    public static function revision(OnlineQuizSubject $quiz): string
    {
        $stored = OnlineQuizSubject::query()->findOrFail($quiz->getKey());

        return app(OnlineQuizService::class)->revision($stored, $stored->questions);
    }
}
