<?php

namespace App\Http\Controllers;

use App\Services\Lessons\LessonCatalog;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LessonPresentController extends Controller
{
    public function __invoke(Request $request, string $locale, string $slug, LessonCatalog $catalog): View
    {
        abort_unless($locale === LessonCatalog::LANGUAGE, 404);
        abort_if($catalog->find($slug, $request->user()) === null, 404);
        abort(404);
    }
}
