@php
    use App\Http\Controllers\GameHubController;
    use App\Support\ContentLanguages;

    $extraQuery = array_filter($extraQuery ?? [], fn ($value): bool => is_scalar($value) && trim((string) $value) !== '');
    $extraLabels = $extraLabels ?? [];
    $tabParam = $tabParam ?? null;
    $panelPrefix = $panelPrefix ?? 'hub-panel-';
    $allowGradeOther = $allowGradeOther ?? true;
    $withLanguage = isset($languageOptions);
    $withSubject = $withSubject ?? true;
    $appliedLabels = $appliedLabels ?? [];

    $applied = array_filter([
        'grade' => $selectedGradeId,
        'subject' => $selectedSubjectId,
        'language' => $selectedLanguage ?? '',
    ], fn (string $value): bool => $value !== '');
    $hasAppliedFilters = $applied !== [] || $extraQuery !== [];
    $baseQuery = ['locale' => app()->getLocale(), ...$extraQuery];
    $clearUrl = route($hubRouteName, ['locale' => app()->getLocale()]);

    $languageChoices = collect($languageOptions ?? [])
        ->map(fn ($language, $locale) => [
            'code' => (string) $locale,
            'name' => $language['native'] ?? strtoupper((string) $locale),
            'english' => $language['english'] ?? '',
        ])
        ->values()
        ->all();

    // The Other level travels as its own parameter, so a chip's remove link
    // rewrites it rather than putting the sentinel back on `grade`.
    $asQuery = function (array $filters): array {
        if (($filters['grade'] ?? null) === GameHubController::GRADE_OTHER_KEY) {
            unset($filters['grade']);
            $filters['grade_other'] = '1';
        }

        return $filters;
    };

    $chips = [];

    foreach ($applied as $field => $value) {
        $label = $appliedLabels[$field] ?? match ($field) {
            'grade' => $value === GameHubController::GRADE_OTHER_KEY
                ? __('games.fields.grade_other')
                : (collect($gradeOptions)->firstWhere('id', (int) $value)['name'] ?? null),
            'subject' => collect($subjectCatalog ?? [])->first(fn (array $subject): bool => (string) $subject['id'] === $value)['name'] ?? null,
            default => ContentLanguages::map()[$value]['native'] ?? strtoupper($value),
        };

        if ($label === null) {
            continue;
        }

        $remaining = $applied;
        unset($remaining[$field]);

        if ($field === 'grade') {
            unset($remaining['subject']);
        }

        $chips[] = [
            'label' => $label,
            'url' => route($hubRouteName, [...$baseQuery, ...$asQuery($remaining)]),
        ];
    }

    foreach ($extraQuery as $field => $value) {
        $remaining = $extraQuery;
        unset($remaining[$field]);

        $chips[] = [
            'label' => $extraLabels[$field] ?? (string) $value,
            'url' => route($hubRouteName, ['locale' => app()->getLocale(), ...$remaining, ...$asQuery($applied)]),
        ];
    }

    $fields = [
        ['key' => 'grade', 'icon' => 'layer-group', 'label' => __('games.fields.grade')],
        ...($withSubject ? [['key' => 'subject', 'icon' => 'book-open', 'label' => __('games.fields.subject')]] : []),
        ...($withLanguage ? [['key' => 'language', 'icon' => 'sparkles', 'label' => __('games.fields.language')]] : []),
    ];

    [$rowClass, $buttonsClass] = match (true) {
        $withLanguage => ['grid gap-3 sm:grid-cols-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_auto] lg:items-end', 'flex gap-2 sm:col-span-3 lg:col-span-1'],
        $withSubject => ['grid gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] lg:items-end', 'flex gap-2 sm:col-span-2 lg:col-span-1'],
        default => ['grid items-end gap-3 sm:grid-cols-2', 'flex gap-2'],
    };
@endphp

<button
    type="button"
    class="peer mt-3 flex w-full items-center justify-between gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5 sm:hidden"
    data-hub-filters-toggle
    aria-expanded="true"
    aria-controls="{{ $panelPrefix }}filters-body"
>
    <span class="inline-flex items-center gap-2">
        <x-menu.icon name="filter" class="h-4 w-4" aria-hidden="true" />
        {{ __('games.filters_toggle') }}
        @if ($chips !== [])
            <span data-hub-filters-count class="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-brand-500 px-1.5 text-[11px] font-semibold text-white">{{ count($chips) }}</span>
        @endif
    </span>
    <x-menu.icon name="chevron-down" class="hub-filters-chevron h-4 w-4" aria-hidden="true" />
</button>
@if ($chips !== [])
    <div data-hub-filters-applied class="no-scrollbar -mx-1 mt-2 flex gap-2 overflow-x-auto p-1 peer-aria-expanded:hidden sm:hidden">
        @include('pages.games.partials.hub-filter-chips', ['listClass' => 'shrink-0', 'chipClass' => 'min-h-11 max-w-[80vw] [&>span]:truncate [&>svg]:shrink-0'])
        @if (count($chips) > 1)
            <a
                href="{{ $clearUrl }}"
@if ($tabParam !== null)
                :href="tabUrl(@js($clearUrl))"
@endif
                class="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-lg px-3 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 active:bg-gray-200 dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10"
            >
                <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                {{ __('games.reset_filters') }}
            </a>
        @endif
    </div>
@endif
<form
    id="{{ $panelPrefix }}filters-body"
    data-hub-filters-body
    method="GET"
    action="{{ route($hubRouteName, ['locale' => app()->getLocale()]) }}"
    class="mt-3 rounded-2xl bg-gray-50 p-3 dark:bg-white/[0.03] sm:p-4"
    data-game-hub-filter
    x-data="gameHubFilter({
        grades: @js($gradeOptions),
        subjects: @js($subjectCatalog ?? []),
        subjectAvailability: @js($subjectAvailability ?? []),
        languages: @js($languageChoices),
        grade: @js($selectedGradeId),
        subject: @js($selectedGradeId === '' ? '' : $selectedSubjectId),
        language: @js($selectedLanguage ?? ''),
@if ($selectedGradeId === '' && $selectedSubjectId !== '')
        waitingSubject: @js($selectedSubjectId),
@endif
@if (! $allowGradeOther)
        allowGradeOther: false,
@endif
        hasApplied: @js($hasAppliedFilters),
        clearUrl: @js($clearUrl),
        labels: {
            allGrades: @js(__('games.filter_all_grades')),
            gradeOther: @js(__('games.fields.grade_other')),
            selectSubject: @js(__('games.select_subject')),
            selectGradeFirst: @js(__('games.select_grade_first')),
            allLanguages: @js(__('games.filter_all_languages')),
        },
    })"
>
@if ($tabParam !== null)
    <input type="hidden" name="{{ $tabParam }}" :value="activeTab">
@endif
    <input type="hidden" name="grade" :value="grade === 'other' ? '' : grade">
@if ($allowGradeOther)
    <input type="hidden" name="grade_other" :value="grade === 'other' ? '1' : ''">
@endif
@if ($withSubject)
    <input type="hidden" name="subject" :value="subject">
@endif
@if ($withLanguage)
    <input type="hidden" name="language" :value="language">
@endif
    @foreach ($extraQuery as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach

    <div class="{{ $rowClass }}">
        @include('pages.games.partials.hub-filter-pickers', ['fields' => $fields])

        <div class="{{ $buttonsClass }}">
            <button
                type="submit"
                :disabled="!isDirty()"
                class="inline-flex h-11 min-w-[7.5rem] flex-1 items-center justify-center gap-2 rounded-lg bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs ring-1 ring-brand-500 transition hover:bg-brand-600 active:bg-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:bg-white disabled:text-brand-600 disabled:opacity-60 disabled:shadow-none dark:focus-visible:ring-offset-gray-900 dark:disabled:bg-transparent dark:disabled:text-brand-300 md:flex-none"
            >
                <x-menu.icon name="filter" class="h-4 w-4" aria-hidden="true" />
                {{ __('games.apply_filters') }}
            </button>

            <button
                type="button"
                data-hub-reset
                @click="clearFilters()"
                @disabled(! $hasAppliedFilters)
                :disabled="!canClear()"
                :class="canClear() ? 'inline-flex' : 'max-lg:hidden lg:inline-flex lg:invisible'"
                @class([
                    'h-11 items-center justify-center gap-2 rounded-lg border border-transparent px-3 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 active:bg-gray-200 disabled:cursor-not-allowed disabled:opacity-50 dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10',
                    'inline-flex' => $hasAppliedFilters,
                    'max-lg:hidden lg:inline-flex lg:invisible' => ! $hasAppliedFilters,
                ])
            >
                <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                {{ __('games.reset_filters') }}
            </button>
        </div>
    </div>

    @if ($chips !== [])
        @include('pages.games.partials.hub-filter-chips', ['listClass' => 'mt-3 flex-wrap', 'chipClass' => 'min-h-10'])
    @endif
</form>
{{-- Inline and synchronous: the block is hidden before the first paint, so a phone never
     shows the filters and then drops them. Without JavaScript nothing is hidden. --}}
<script nonce="{{ $cspNonce }}">
    (() => {
        const body = document.querySelector('[data-hub-filters-body]');
        const toggle = document.querySelector('[data-hub-filters-toggle]');

        if (!body || !toggle) {
            return;
        }

        const wide = window.matchMedia('(min-width: 640px)');
        const set = (open) => {
            body.hidden = !open;
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        };

        set(wide.matches);
        toggle.addEventListener('click', () => set(body.hidden));
        wide.addEventListener('change', (event) => set(event.matches));
    })();
</script>

