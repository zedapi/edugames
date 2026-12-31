<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RedirectsPastLastPage;
use App\Models\VideoLesson;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VideoLessonController extends Controller
{
    use RedirectsPastLastPage;

    public function index(Request $request): RedirectResponse|View
    {
        $locale = app()->getLocale();

        $lessons = VideoLesson::query()
            ->with('creator:id,name,is_verified')
            ->forLocale($locale)
            ->published()
            ->orderBy('sort_order')
            ->orderByDesc('published_at')
            ->paginate(12)
            ->withQueryString();

        if ($redirect = $this->redirectPastLastPage($lessons)) {
            return $redirect;
        }

        return view('pages.videos.index', [
            'title' => __('videos.title'),
            'seo' => $lessons->total() === 0
                ? ['page' => $lessons, 'robots' => 'noindex, follow']
                : ['page' => $lessons, 'alternates' => $lessons->currentPage() === 1],
            'lessons' => $lessons,
        ]);
    }

    public function show(string $locale, string $slug): View
    {
        $lesson = VideoLesson::query()
            ->with('creator:id,name,is_verified')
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
