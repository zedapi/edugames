<?php

namespace App\Http\Controllers;

use App\Models\VideoLesson;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VideoLessonController extends Controller
{
    public function index(Request $request): View
    {
        $locale = app()->getLocale();

        $lessons = VideoLesson::query()
            ->with('creator')
            ->forLocale($locale)
            ->published()
            ->orderBy('sort_order')
            ->orderByDesc('published_at')
            ->paginate(12)
            ->withQueryString();

        return view('pages.videos.index', [
            'title' => __('videos.title'),
            'lessons' => $lessons,
        ]);
    }

    public function show(string $locale, string $slug): View
    {
        $lesson = VideoLesson::query()
            ->with('creator')
            ->forLocale(app()->getLocale())
            ->published()
            ->where('slug', $slug)
            ->firstOrFail();

        return view('pages.videos.show', [
            'title' => $lesson->title,
            'lesson' => $lesson,
        ]);
    }
}
