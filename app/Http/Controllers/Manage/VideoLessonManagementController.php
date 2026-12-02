<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Http\Requests\VideoLesson\ManageVideoLessonRequest;
use App\Models\VideoLesson;
use App\Services\VideoLesson\VideoLessonManagementService;
use App\Support\QueryParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VideoLessonManagementController extends Controller
{
    public function __construct(
        private readonly VideoLessonManagementService $service,
    ) {}

    public function index(Request $request): View
    {
        $filters = [
            'locale' => \App\Support\Localization::normalize(QueryParam::nullable($request, 'locale')) ?? '',
            'status' => QueryParam::string($request, 'status'),
        ];

        $lessons = VideoLesson::query()
            ->with('creator')
            ->when($filters['locale'] !== '', fn ($q) => $q->where('locale', $filters['locale']))
            ->when($filters['status'] === 'draft', fn ($q) => $q->where('is_published', false))
            ->when($filters['status'] === 'published', fn ($q) => $q->where('is_published', true))
            ->orderBy('sort_order')
            ->orderByDesc('updated_at')
            ->paginate(15)
            ->withQueryString();

        return view('pages.videos.manage.index', [
            'title' => __('videos.manage_title'),
            'lessons' => $lessons,
            'filters' => $filters,
        ]);
    }

    public function create(): View
    {
        return view('pages.videos.manage.form', [
            'title' => __('videos.create'),
            'lesson' => new VideoLesson([
                'locale' => app()->getLocale(),
                'is_published' => false,
                'sort_order' => 0,
            ]),
            'formAction' => route('videos.manage.store', ['locale' => app()->getLocale()]),
            'formMethod' => 'POST',
        ]);
    }

    public function store(ManageVideoLessonRequest $request): RedirectResponse
    {
        $this->service->createLesson($request->user(), $request->validated());

        return redirect()
            ->route('videos.manage.index', ['locale' => app()->getLocale()])
            ->with('status', __('videos.created'));
    }

    public function edit(string $locale, VideoLesson $lesson): View
    {
        return view('pages.videos.manage.form', [
            'title' => __('videos.edit'),
            'lesson' => $lesson,
            'formAction' => route('videos.manage.update', ['locale' => app()->getLocale(), 'lesson' => $lesson]),
            'formMethod' => 'PUT',
        ]);
    }

    public function update(ManageVideoLessonRequest $request, string $locale, VideoLesson $lesson): RedirectResponse
    {
        $this->service->updateLesson($lesson, $request->validated());

        return redirect()
            ->route('videos.manage.index', ['locale' => app()->getLocale()])
            ->with('status', __('videos.updated'));
    }

    public function destroy(string $locale, VideoLesson $lesson): RedirectResponse
    {
        $this->service->deleteLesson($lesson);

        return redirect()
            ->route('videos.manage.index', ['locale' => app()->getLocale()])
            ->with('status', __('videos.deleted'));
    }
}
