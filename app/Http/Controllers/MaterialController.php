<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RedirectsPastLastPage;
use App\Models\SavedItem;
use App\Services\Materials\CrosswordUsageService;
use App\Services\Materials\SavedMaterialService;
use App\Support\Localization;
use App\Support\QueryParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class MaterialController extends Controller
{
    use RedirectsPastLastPage;

    public function __construct(
        private readonly CrosswordUsageService $usage,
        private readonly SavedMaterialService $savedMaterials,
        private readonly \App\Services\Materials\MaterialUsageService $materialUsage,
        private readonly \App\Services\Materials\EducationCatalogService $catalog,
        private readonly \App\Services\Materials\PresentationAllowance $presentationAllowance,
    ) {}

    public function index(): View
    {
        return view('pages.materials.index', [
            'title' => __('navigation.materials'),
        ]);
    }

    public function crossword(Request $request): View|RedirectResponse
    {
        if ($request->has('saved')) {
            return $this->crosswordLegacy($request);
        }

        return redirect()->to(Localization::path('/materials/crossword/create'));
    }

    public function crosswordCreate(Request $request): View
    {
        return view('pages.materials.crossword', [
            'title' => __('materials.crossword_title'),
            'mode' => 'create',
            'usage' => $this->materialUsage->snapshot($request->user(), 'crossword'),
            'savedMaterial' => null,
        ]);
    }

    public function crosswordShow(Request $request, string $locale, SavedItem $savedItem): View
    {
        $record = $this->savedMaterials->findForUser($request->user(), $savedItem);
        abort_unless($record->item_type === 'crossword', 404);
        $this->savedMaterials->touch($request->user(), $record);

        return $this->renderSavedMaterialView($request, $record);
    }

    public function worksheetCreate(Request $request): View
    {
        return view('pages.materials.worksheet', [
            'title' => __('materials.worksheet_title'),
            'mode' => 'create',
            'usage' => $this->materialUsage->snapshot($request->user(), 'worksheet'),
            'savedMaterial' => null,
        ]);
    }

    public function worksheetShow(Request $request, string $locale, SavedItem $savedItem): View
    {
        $record = $this->savedMaterials->findForUser($request->user(), $savedItem);
        abort_unless($record->item_type === 'worksheet', 404);
        $this->savedMaterials->touch($request->user(), $record);

        return $this->renderSavedMaterialView($request, $record);
    }

    public function mathCrosswordCreate(Request $request): View
    {
        return view('pages.materials.math-crossword', [
            'title' => __('materials.math_crossword_title'),
            'mode' => 'create',
            'usage' => $this->materialUsage->snapshot($request->user(), 'math_crossword'),
            'savedMaterial' => null,
        ]);
    }

    public function mathCrosswordShow(Request $request, string $locale, SavedItem $savedItem): View
    {
        $record = $this->savedMaterials->findForUser($request->user(), $savedItem);
        abort_unless($record->item_type === 'math-crossword', 404);
        $this->savedMaterials->touch($request->user(), $record);

        return $this->renderSavedMaterialView($request, $record);
    }

    public function topicCreate(Request $request): View
    {
        return view('pages.materials.topic', [
            'title' => __('materials.topic_title'),
            'mode' => 'create',
            'usage' => $this->materialUsage->snapshot($request->user(), 'topic'),
            'savedMaterial' => null,
            'catalog' => $this->catalog->catalog(app()->getLocale(), $request->user()),
            'languages' => \App\Support\TopicLanguages::all(),
        ]);
    }

    public function topicShow(Request $request, string $locale, SavedItem $savedItem): View
    {
        $record = $this->savedMaterials->findForUser($request->user(), $savedItem);
        abort_unless($record->item_type === 'topic', 404);
        $this->savedMaterials->touch($request->user(), $record);

        return $this->renderSavedMaterialView($request, $record);
    }

    public function presentationCreate(Request $request): View
    {
        return view('pages.materials.presentation-create', [
            'title' => __('materials.presentation_title'),
            'usage' => $this->presentationAllowance->snapshot($request->user()),
            'gate' => $this->presentationAllowance->refusal($request->user()),
            'catalog' => $this->catalog->catalog(app()->getLocale(), $request->user()),
            'quickLanguages' => \App\Support\ContentLanguages::quick(),
            'restLanguages' => \App\Support\ContentLanguages::rest(),
            'templates' => \App\Support\PresentationTemplates::all(),
            'templateFallback' => \App\Support\PresentationTemplates::fallback(),
        ]);
    }

    public function presentationShow(Request $request, string $locale, SavedItem $savedItem): View
    {
        $record = $this->savedMaterials->findForUser($request->user(), $savedItem);
        abort_unless($record->item_type === 'presentation', 404);
        $this->savedMaterials->touchShared($record);

        return $this->renderSavedMaterialView($request, $record);
    }

    /** @deprecated Kept for old saved query links. */
    public function crosswordLegacy(Request $request): View|RedirectResponse
    {
        $savedId = max(0, (int) $request->integer('saved'));

        if ($savedId > 0) {
            $record = SavedItem::query()
                ->whereKey($savedId)
                ->where('user_id', $request->user()->getKey())
                ->where('item_type', 'crossword')
                ->first();

            if (! $record instanceof SavedItem) {
                return redirect()->to(Localization::path('/materials/crossword'));
            }

            // Hand the old bookmark to the canonical uuid route: rendering "view" mode here
            // shipped a null payload, so the board stayed empty with every action disabled.
            return redirect()->route('materials.crossword.show', [
                'locale' => app()->getLocale(),
                'savedItem' => $record->uuid,
            ]);
        }

        return view('pages.materials.crossword', [
            'title' => __('materials.crossword_title'),
            'mode' => 'create',
            'usage' => $this->usage->snapshot($request->user()),
            'savedMaterial' => null,
        ]);
    }

    public function saved(Request $request): View
    {
        $payload = [
            'title' => __('navigation.saved_materials'),
            'savedMaterials' => $this->savedMaterials->listPaginated($request->user()),
        ];

        if ($request->boolean('panel')) {
            return view('pages.materials.partials.saved-panel', $payload);
        }

        return view('pages.materials.saved', $payload);
    }

    public function publicIndex(Request $request): RedirectResponse|Response|View
    {
        $type = QueryParam::string($request, 'type');
        $activeType = in_array($type, SavedMaterialService::TYPES, true) ? $type : null;

        $materials = $this->savedMaterials->publicFeedPaginated($activeType);

        if ($redirect = $this->redirectPastLastPage($materials)) {
            return $redirect;
        }

        $payload = [
            'title' => __('materials.public.title'),
            'materials' => $materials,
            'activeType' => $activeType,
            'seo' => ['page' => $materials],
        ];

        if ($request->boolean('panel')) {
            return response()
                ->view('pages.materials.partials.public-panel', $payload)
                ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }

        return view('pages.materials.public', $payload);
    }

    public function publicShow(Request $request, string $locale, SavedItem $savedItem): Response
    {
        $record = $this->savedMaterials->findForViewer($request->user(), $savedItem);
        $this->savedMaterials->touchShared($record);

        return response($this->renderSavedMaterialView($request, $record, true))
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function shared(Request $request, string $locale, SavedItem $savedItem): Response
    {
        $record = $this->savedMaterials->findForViewer($request->user(), $savedItem);
        $this->savedMaterials->touchShared($record);

        return response($this->renderSavedMaterialView($request, $record, true))
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function sharedByToken(Request $request, string $locale, string $shareToken): Response
    {
        $shareLink = $this->savedMaterials->resolveSharedToken($shareToken);
        $this->savedMaterials->touchSharedLink($shareLink);

        return response($this->renderSavedMaterialView($request, $shareLink->savedItem, true))
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    private function renderSavedMaterialView(Request $request, SavedItem $record, bool $sharedView = false): View
    {
        $payload = [
            'title' => $record->title,
            'mode' => 'view',
            'savedMaterial' => $sharedView
                ? $this->savedMaterials->mapPublicDetail($record)
                : $this->savedMaterials->mapDetail($record),
            'sharedView' => $sharedView,
            'sharedBackPath' => $request->routeIs('materials.public.show') ? '/materials/public' : '/',
        ];

        return match ($record->item_type) {
            'crossword' => view('pages.materials.crossword', $payload + [
                'usage' => $sharedView ? null : $this->materialUsage->snapshot($request->user(), 'crossword'),
            ]),
            'worksheet' => view('pages.materials.worksheet', $payload + [
                'usage' => $sharedView ? null : $this->materialUsage->snapshot($request->user(), 'worksheet'),
            ]),
            'math-crossword' => view('pages.materials.math-crossword', $payload + [
                'usage' => $sharedView ? null : $this->materialUsage->snapshot($request->user(), 'math_crossword'),
            ]),
            'topic' => view('pages.materials.topic', $payload + [
                'usage' => $sharedView ? null : $this->materialUsage->snapshot($request->user(), 'topic'),
                'catalog' => $this->catalog->catalog(app()->getLocale(), $request->user()),
                'languages' => \App\Support\TopicLanguages::all(),
            ]),
            'presentation' => view('pages.materials.presentation', [
                'title' => $record->title,
                'mode' => 'show',
                'envelope' => data_get($record->payload, 'data'),
                'updatedAt' => $record->updated_at?->toIso8601String(),
                'savedUuid' => (string) $record->uuid,
                'templates' => \App\Support\PresentationTemplates::all(),
            ]),
            default => abort(404),
        };
    }
}
