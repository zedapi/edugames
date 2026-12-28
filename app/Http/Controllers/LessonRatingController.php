<?php

namespace App\Http\Controllers;

use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonRatings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LessonRatingController extends Controller
{
    public function __invoke(Request $request, string $locale, string $slug, LessonCatalog $catalog, LessonRatings $ratings): JsonResponse
    {
        abort_unless($locale === LessonCatalog::LANGUAGE, 404);

        $lesson = $catalog->find($slug, null);
        abort_if($lesson === null, 404);

        $user = $request->user();

        if (! $ratings->accepts($user, $lesson)) {
            return ApiResponse::error('lesson_closed', 'lessons.rating.closed', 403);
        }

        $vote = $request->validate([
            'stars' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:'.LessonRatings::COMMENT_MAX],
        ]);

        $ratings->store($user, $lesson, (int) $vote['stars'], $vote['comment'] ?? null);

        return ApiResponse::success('lesson_rated', 'lessons.rating.thanks');
    }
}
