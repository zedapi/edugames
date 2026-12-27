<?php

namespace App\Http\Controllers;

use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonStats;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class LessonEventController extends Controller
{
    public function __invoke(Request $request, string $locale, string $slug, LessonCatalog $catalog, LessonStats $stats): Response
    {
        abort_unless($locale === LessonCatalog::LANGUAGE, 404);

        $lesson = $catalog->find($slug, null);
        abort_if($lesson === null, 404);

        $event = $request->validate(['metric' => ['required', Rule::in(LessonStats::METRICS)]]);
        $stats->add($lesson, $event['metric']);

        return response()->noContent();
    }
}
