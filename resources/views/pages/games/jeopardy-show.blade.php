@extends('layouts.app')

@push('head')
    @include('partials.mathjax-head')
    @vite('resources/js/jeopardy-preview.js')
@endpush

@section('content')
    @php
        use App\Services\Games\GameContentService;
        use App\Support\Localization;

        $ownerBack = auth()->check() && (int) auth()->id() === (int) $set->owner_id;

        $canManageSet = auth()->check() && (int) $set->owner_id === (int) auth()->id();
        $subjectLabel = $set->subjectLabel();
        $normalizeCategory = fn ($value): string => (string) (preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '');
        $questionLookup = collect($board['questions'] ?? [])->keyBy(fn (array $question): string => $normalizeCategory(data_get($question, 'category')).'__'.(string) data_get($question, 'points'));
        $categories = $board['categories'] ?? [];
        $rows = (int) ($board['rows'] ?? 0);
        $pointStep = (int) ($board['pointStep'] ?? 100);
        $questionCount = (int) ($board['questionCount'] ?? count($questionLookup));
        $totalPoints = (int) ($board['totalPoints'] ?? 0);
        $mapLabelWidth = 64;
        $mapCellWidth = 84;
        $questionsByCategory = collect($board['questions'] ?? [])
            ->groupBy(fn (array $question): string => $normalizeCategory(data_get($question, 'category')))
            ->map(fn ($group) => $group->sortBy(fn (array $question): int => (int) data_get($question, 'points'))->values());
    @endphp

    @include('partials.form-feedback')

    <div class="space-y-6" x-data="{ showAnswers: false, playChooserOpen: false }">
        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            {{-- O-372: the publish control lives in the header, so the scope that
                 owns the visibility state is the header itself. --}}
            <div
                class="border-b border-gray-100 px-5 py-5 dark:border-gray-800"
                x-data="gameSetPublishNotice({
                    action: @js(route('games.visibility.update', ['locale' => app()->getLocale(), 'contentSet' => $set])),
                    actionFailedMessage: @js(__('games.copy_failed')),
                    publishedMessage: @js(__('games.messages.visibility_updated')),
                    visibility: @js($set->visibility),
                    canPublish: @js((int) $set->items_count >= \App\Services\Games\GameContentService::PUBLIC_MIN_ITEMS),
                })"
            >
                <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
                    <div class="min-w-0 flex-1">
                        <div class="flex min-w-0 items-start gap-4">
                            <a
                                href="{{ $ownerBack ? route('games.mine', ['locale' => app()->getLocale()]) : $gameMeta['hub_url'] }}"
                                class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl border border-gray-200 bg-white text-gray-500 shadow-theme-xs transition hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-brand-500/30 dark:hover:text-brand-300"
                                aria-label="{{ $ownerBack ? __('games.my_games.back') : __('games.back_to_hub') }}"
                                title="{{ $ownerBack ? __('games.my_games.back') : __('games.back_to_hub') }}"
                            >
                                <x-menu.icon name="chevron-left" class="h-5 w-5" />
                            </a>
                            <div class="min-w-0 flex-1">
                                <h1 class="text-2xl font-semibold text-gray-800 dark:text-white/90">{{ $set->title }}</h1>
                                <p class="mt-2 max-w-3xl text-sm leading-7 text-gray-500 dark:text-gray-400">{{ $set->ownerDescription() ?? $set->pageSummary() }}</p>
                                <div class="mt-3 flex flex-wrap gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                    @if ($subjectLabel)
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                            <x-menu.icon name="book-open" class="h-3.5 w-3.5 text-brand-500" />
                                            {{ $subjectLabel }}
                                        </span>
                                    @endif
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                        <x-menu.icon name="layer-group" class="h-3.5 w-3.5 text-brand-500" />
                                        <x-games.grade-badge-text :set="$set" :fallback="__('games.no_grade')" />
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                        <x-menu.icon name="sparkles" class="h-3.5 w-3.5 text-brand-500" />
                                        {{ strtoupper((string) $set->language) }}
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                        <x-menu.icon name="play-circle" class="h-3.5 w-3.5 text-brand-500" />
                                        {{ \App\Support\PlayCount::label((int) ($set->display_plays_count ?? $set->plays_count ?? 0)) }}
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium ring-1" :class="isPublic() ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20' : 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700'">
                                        <x-menu.icon name="shield-check" class="h-3.5 w-3.5" />
                                        <span x-text="isPublic() ? @js(__('games.public_label')) : @js(__('games.private_label'))">{{ $set->visibility === GameContentService::VISIBILITY_PUBLIC ? __('games.public_label') : __('games.private_label') }}</span>
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                        {{ trans('jeopardy.meta_questions', ['count' => $questionCount]) }}
                                    </span>
                                </div>
                                @include('pages.games.partials.set-publish-line')
                                @include('pages.games.partials.author-line')
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-2 lg:justify-end">
                        <a
                            href="{{ $playUrl }}"
                            @if (count($switchTargets ?? []) > 1) @click.prevent="playChooserOpen = true" @endif
                            class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600"
                        >
                            <x-menu.icon name="play-circle" class="h-4 w-4" />
                            {{ $playLabel }}
                        </a>
                        @if ($canManageSet)
                            <a
                                href="{{ Localization::path('/games/'.$set->uuid.'/edit') }}"
                                class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                            >
                                <x-menu.icon name="edit" class="h-4 w-4" />
                                {{ __('games.edit_set') }}
                            </a>
                        @endif
                        @include('pages.games.partials.set-publish-control')
                    </div>
                </div>
            </div>

            <div class="space-y-4 p-5">
                <section class="rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="text-base font-semibold text-gray-900 dark:text-white/90">{{ __('jeopardy.board_matrix_title') }}</h2>
                            <p class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('jeopardy.board_matrix_subtitle') }}</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-xs font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-300 dark:ring-gray-700">
                                <x-menu.icon name="layout-grid" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />
                                {{ trans('jeopardy.meta_categories', ['count' => count($categories)]) }}
                            </span>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-xs font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-300 dark:ring-gray-700">
                                <x-menu.icon name="list" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />
                                {{ trans('jeopardy.meta_rows', ['count' => $rows]) }}
                            </span>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-xs font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-300 dark:ring-gray-700">
                                <x-menu.icon name="trophy" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />
                                {{ trans('jeopardy.meta_points', ['count' => $totalPoints]) }}
                            </span>
                        </div>
                    </div>

                    @if ($rows < 1 || count($categories) < 1)
                        <div class="mt-4 flex flex-col items-center gap-3 rounded-2xl border border-dashed border-gray-300 bg-white px-4 py-10 text-center dark:border-gray-700 dark:bg-white/[0.04]">
                            <span class="flex h-12 w-12 items-center justify-center rounded-full bg-gray-100 text-gray-400 dark:bg-white/5 dark:text-gray-500">
                                <x-menu.icon name="layout-grid" class="h-7 w-7" aria-hidden="true" />
                            </span>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('jeopardy.play.no_questions') }}</p>
                        </div>
                    @else
                        <div class="mt-4 overflow-x-auto rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.04]">
                            <div class="grid" style="grid-template-columns: minmax(max-content, auto) repeat({{ count($categories) }}, minmax({{ $mapCellWidth }}px, 1fr)); min-width: {{ $mapLabelWidth + $mapCellWidth * count($categories) }}px;">
                                <div class="sticky left-0 z-20 border-b border-r border-gray-200 bg-gray-50 px-3 py-3 text-center text-[11px] font-semibold uppercase tracking-[0.14em] text-gray-500 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-400">
                                    {{ __('jeopardy.play.points_suffix') }}
                                </div>
                                @foreach ($categories as $category)
                                    <div class="border-b border-gray-200 px-2 py-3 dark:border-gray-800">
                                        <span class="line-clamp-2 break-words text-center text-xs font-semibold text-gray-900 dark:text-white/90" title="{{ $category }}">{{ $category }}</span>
                                    </div>
                                @endforeach

                                @for ($row = 1; $row <= $rows; $row++)
                                    @php($points = $row * $pointStep)
                                    @php($rowBorder = $row < $rows ? 'border-b' : '')
                                    <div class="sticky left-0 z-20 flex items-center justify-center border-r border-gray-200 bg-gray-50 px-2 py-2 text-xs font-semibold text-brand-600 dark:border-gray-800 dark:bg-gray-900 dark:text-brand-300 {{ $rowBorder }}">
                                        {{ $points }}
                                    </div>

                                    @foreach ($categories as $category)
                                        @php($question = $questionLookup->get($normalizeCategory($category).'__'.$points))
                                        @php($cellLabel = __('jeopardy.board_cell_go', ['category' => $category, 'points' => $points]))
                                        @if ($question)
                                            <a
                                                href="#jeopardy-q-{{ $loop->index }}-{{ $points }}"
                                                class="group flex h-10 items-center justify-center border-gray-200 transition hover:bg-brand-50/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-500 dark:border-gray-800 dark:hover:bg-brand-500/10 {{ $rowBorder }}"
                                                aria-label="{{ $cellLabel }}"
                                                title="{{ $cellLabel }}"
                                            >
                                                <span class="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-brand-50 text-brand-600 transition group-hover:bg-brand-100 dark:bg-brand-500/15 dark:text-brand-300 dark:group-hover:bg-brand-500/25">
                                                    <x-menu.icon name="{{ data_get($question, 'type') === 'image' ? 'image' : 'article' }}" class="h-4 w-4" aria-hidden="true" />
                                                </span>
                                            </a>
                                        @else
                                            <div class="flex h-10 items-center justify-center border-gray-200 dark:border-gray-800 {{ $rowBorder }}">
                                                <span class="h-1.5 w-1.5 rounded-full bg-gray-300 dark:bg-gray-700" aria-hidden="true"></span>
                                            </div>
                                        @endif
                                    @endforeach
                                @endfor
                            </div>
                        </div>
                    @endif
                </section>

                @if (count($categories) > 0)
                    <section class="rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                        <div class="min-w-0">
                            <h2 class="text-base font-semibold text-gray-900 dark:text-white/90">{{ __('jeopardy.board_list_title') }}</h2>
                            <p class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('jeopardy.board_list_subtitle') }}</p>
                        </div>

                        <div class="mt-4">
                            @include('pages.games.partials.answers-toggle')
                        </div>

                        <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            @foreach ($categories as $category)
                                @php($categoryQuestions = $questionsByCategory->get($normalizeCategory($category), collect()))
                                <div class="flex h-full flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
                                    <div class="flex items-center gap-3 border-b border-gray-100 bg-gray-50/70 px-4 py-3 dark:border-gray-800 dark:bg-white/[0.02]">
                                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-brand-500 to-brand-600 text-sm font-bold text-white shadow-theme-sm">{{ $loop->iteration }}</span>
                                        <div class="min-w-0">
                                            <div class="line-clamp-2 break-words text-sm font-semibold text-gray-800 dark:text-white/90" title="{{ $category }}">{{ $category }}</div>
                                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ trans('jeopardy.meta_questions', ['count' => $categoryQuestions->count()]) }}</div>
                                        </div>
                                    </div>

                                    <div class="flex-1 space-y-3 p-4">
                                        @forelse ($categoryQuestions as $question)
                                            @php($questionPoints = (int) data_get($question, 'points'))
                                            @php($isImage = data_get($question, 'type') === 'image')
                                            @php($imageUrl = (string) data_get($question, 'imageUrl'))
                                            <div id="jeopardy-q-{{ $loop->parent->index }}-{{ $questionPoints }}" class="scroll-mt-24 rounded-xl border border-gray-100 bg-gray-50/60 p-3 dark:border-gray-800 dark:bg-white/[0.02]">
                                                <div class="flex items-start gap-2">
                                                    <span class="mt-0.5 inline-flex shrink-0 items-center rounded-md bg-brand-500 px-2 py-0.5 text-[11px] font-bold text-white">{{ $questionPoints }}</span>
                                                    <p class="min-w-0 flex-1 break-words text-sm font-medium leading-6 text-gray-800 dark:text-white/90" data-quiz-rich-text data-display-auto="true">{{ $isImage ? (data_get($question, 'caption') ?: __('jeopardy.board_type_image')) : (data_get($question, 'content') ?: __('jeopardy.play.question_missing')) }}</p>
                                                </div>

                                                @if ($isImage && $imageUrl !== '')
                                                    <button
                                                        type="button"
                                                        @click="$dispatch('game-image-preview', { url: @js($imageUrl), name: @js(data_get($question, 'caption') ?: __('jeopardy.play.question_image_alt')) })"
                                                        class="group relative mt-3 block h-32 w-full overflow-hidden rounded-xl border border-gray-200 bg-white transition hover:border-brand-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:bg-gray-900 dark:hover:border-brand-500/30"
                                                        aria-label="{{ __('games.builder.preview_image') }}"
                                                    >
                                                        <img
                                                            src="{{ (string) data_get($question, 'imageThumbUrl') ?: $imageUrl }}"
                                                            alt="{{ __('jeopardy.play.question_image_alt') }}"
                                                            class="h-full w-full object-contain"
                                                            loading="lazy"
                                                        >
                                                        <span class="absolute right-1.5 top-1.5 inline-flex h-6 w-6 items-center justify-center rounded-md bg-gray-950/45 text-white opacity-0 transition group-hover:opacity-100 group-focus-visible:opacity-100">
                                                            <x-menu.icon name="eye" class="h-3.5 w-3.5" aria-hidden="true" />
                                                        </span>
                                                    </button>
                                                @endif

                                                @if ($canSeeAnswers)
                                                    <div class="mt-2 flex items-start gap-2 rounded-lg bg-success-50/60 px-2.5 py-2 dark:bg-success-500/5" x-show="showAnswers" x-cloak>
                                                        <x-menu.icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-success-600 dark:text-success-300" aria-hidden="true" />
                                                        <p class="min-w-0 break-words text-sm leading-6 text-gray-600 dark:text-gray-300" data-quiz-rich-text data-display-auto="true">{{ data_get($question, 'answer') ?: __('jeopardy.play.answer_missing') }}</p>
                                                    </div>
                                                @endif
                                            </div>
                                        @empty
                                            <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-gray-200 px-3 py-6 text-center dark:border-gray-800">
                                                <span class="flex h-12 w-12 items-center justify-center rounded-full bg-gray-100 text-gray-400 dark:bg-white/5 dark:text-gray-500">
                                                    <x-menu.icon name="question-circle" class="h-7 w-7" aria-hidden="true" />
                                                </span>
                                                <p class="text-xs leading-5 text-gray-500 dark:text-gray-400">{{ __('jeopardy.board_category_empty') }}</p>
                                            </div>
                                        @endforelse
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif
            </div>
        </section>

        @include('pages.games.partials.play-chooser')

        @include('pages.games.partials.image-lightbox')
    </div>
@endsection
