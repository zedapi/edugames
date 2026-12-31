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
        $gameContentService = app(GameContentService::class);
        $subjectLabel = $set->subjectLabel();
        $answerNeutralClasses = 'border-gray-200 bg-white text-gray-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300';
        $answerCorrectClasses = 'border-success-200 bg-success-50 text-success-800 dark:border-success-500/20 dark:bg-success-500/10 dark:text-success-200';
    @endphp

    @include('partials.form-feedback')

    <div class="dashboard-page" x-data="{ showAnswers: false, playChooserOpen: false }">
        <section class="dashboard-surface dashboard-surface--viewport">
            {{-- O-372: the publish control lives in the header, so the scope that
                 owns the visibility state is the header itself. --}}
            <div
                class="border-b border-gray-100 px-5 py-5 dark:border-gray-800"
                x-data="gameSetPublishNotice({
                    action: @js(route('games.visibility.update', ['locale' => app()->getLocale(), 'contentSet' => $set])),
                    actionFailedMessage: @js(__('games.copy_failed')),
                    publishedMessage: @js(__('games.messages.visibility_updated')),
                    visibility: @js($set->visibility),
                    canPublish: @js((int) $set->items_count >= $gameContentService->publicMinItems((string) data_get($set->config, 'game_key'))),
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
                                <p class="mt-3 max-w-3xl text-sm leading-7 text-gray-500 dark:text-gray-400">{{ $set->ownerDescription() ?? $set->pageSummary() }}</p>
                                <div class="mt-3 flex flex-wrap items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                    @if ($subjectLabel)
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="book-open" class="h-3.5 w-3.5 text-brand-500" />{{ $subjectLabel }}</span>
                                    @endif
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="layer-group" class="h-3.5 w-3.5 text-brand-500" /><x-games.grade-badge-text :set="$set" :fallback="__('games.no_grade')" /></span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="sparkles" class="h-3.5 w-3.5 text-brand-500" />{{ strtoupper((string) $set->language) }}</span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />{{ trans_choice('games.questions_count', $questions->count(), ['count' => $questions->count()]) }}</span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="play-circle" class="h-3.5 w-3.5 text-brand-500" />{{ \App\Support\PlayCount::label((int) ($set->display_plays_count ?? $set->plays_count ?? 0)) }}</span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium ring-1" :class="isPublic() ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20' : 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700'">
                                        <x-menu.icon name="shield-check" class="h-3.5 w-3.5" />
                                        <span x-text="isPublic() ? @js(__('games.public_label')) : @js(__('games.private_label'))">{{ $set->visibility === GameContentService::VISIBILITY_PUBLIC ? __('games.public_label') : __('games.private_label') }}</span>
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
                            class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600"
                        >
                            <x-menu.icon name="play-circle" class="h-4 w-4" />
                            {{ $playLabel }}
                        </a>
                        @if ($canManageSet)
                            <a
                                href="{{ Localization::path('/games/'.$set->uuid.'/edit') }}"
                                class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                            >
                                <x-menu.icon name="edit" class="h-4 w-4" />
                                {{ __('games.edit_set') }}
                            </a>
                        @endif
                        @include('pages.games.partials.set-publish-control')
                    </div>
                </div>
            </div>

            <div class="dashboard-surface-body">
                @if (count($questions) < 1)
                    <div class="rounded-2xl border border-dashed border-gray-300 bg-white/70 px-5 py-12 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-white/[0.02] dark:text-gray-400">
                        <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-200">
                            <x-menu.icon name="game" class="h-7 w-7" aria-hidden="true" />
                        </div>
                        <h2 class="text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.show_empty_title') }}</h2>
                        <p class="mt-2">{{ __('games.show_empty_text') }}</p>
                    </div>
                @else
                    @include('pages.games.partials.answers-toggle')

                    @php
                        // A per-row type chip is only meaningful when the set mixes types.
                        $mixesTypes = $questions->pluck('type')->unique()->count() > 1;
                        $optionMarkers = ['A', 'B', 'C', 'D', 'E', 'F'];
                    @endphp

                    <ul class="mt-4 space-y-3" role="list">
                        @foreach ($questions as $question)
                            @php
                                $questionImageUrl = $question->media
                                    ? $gameContentService->questionImageUrl($question->media, $set, app()->getLocale())
                                    : null;
                                $questionThumbUrl = $question->media
                                    ? $gameContentService->questionImageVariantUrl($question->media, 'thumb', $set, app()->getLocale())
                                    : null;
                                $correctBool = $canSeeAnswers ? data_get($question->answer_payload, 'correct') : null;
                                $isBoolean = $question->options->isEmpty();
                            @endphp
                            <li class="rounded-2xl border border-gray-200 px-4 py-3 transition hover:bg-gray-50/70 dark:border-gray-800 dark:hover:bg-white/[0.02]">
                                <div class="flex items-start gap-3">
                                    <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-sm font-semibold text-brand-600 dark:bg-white/5 dark:text-brand-300">{{ $loop->iteration }}</span>
                                    @if ($question->media && $questionImageUrl)
                                        <button
                                            type="button"
                                            @click="$dispatch('game-image-preview', { url: @js($questionImageUrl), name: @js($question->media->displayName() ?: $question->prompt) })"
                                            class="group/thumb relative h-12 w-12 shrink-0 overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900"
                                            aria-label="{{ __('games.builder.preview_image') }}"
                                        >
                                            <img src="{{ $questionThumbUrl ?: $questionImageUrl }}" alt="{{ $question->media->displayName() ?: $question->prompt }}" class="h-full w-full object-cover" loading="lazy">
                                            <span class="absolute inset-0 flex items-center justify-center bg-gray-950/30 text-white opacity-0 transition group-hover/thumb:opacity-100"><x-menu.icon name="eye" class="h-4 w-4" aria-hidden="true" /></span>
                                        </button>
                                    @endif
                                    <div class="min-w-0 flex-1">
                                        <div class="flex min-w-0 flex-wrap items-start gap-2">
                                            <span class="min-w-0 break-words font-medium leading-6 text-gray-900 dark:text-white/90" data-quiz-rich-text data-display-auto="true" lang="{{ $set->language }}">{{ $question->prompt }}</span>
                                            @if ($mixesTypes)
                                                <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-medium text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                                    {{ $isBoolean ? __('games.tabs.yes_no') : __('games.tabs.test') }}
                                                </span>
                                            @endif
                                        </div>

                                        @if (! $isBoolean)
                                            {{-- Markers, never radio controls: the list is a reading surface,
                                                 not an answerable form (WP-7.4). --}}
                                            <ul class="mt-2 grid grid-cols-1 gap-1.5 sm:grid-cols-2" role="list">
                                                @foreach ($gameContentService->setPageOptions($question) as $entry)
                                                    @php
                                                        $option = $entry['option'];
                                                        $optionText = $entry['text'];
                                                        $revealOption = $canSeeAnswers && $option->is_correct;
                                                        $optionImageUrl = $option->media
                                                            ? $gameContentService->questionImageUrl($option->media, $set, app()->getLocale())
                                                            : null;
                                                        $optionThumbUrl = $option->media
                                                            ? $gameContentService->questionImageVariantUrl($option->media, 'thumb', $set, app()->getLocale())
                                                            : null;
                                                    @endphp
                                                    <li
                                                        class="flex min-w-0 items-start gap-2 rounded-xl border px-2.5 py-1.5 text-sm font-medium {{ $option->media ? 'flex-wrap' : '' }} {{ $revealOption ? '' : $answerNeutralClasses }}"
                                                        @if ($revealOption) :class="showAnswers ? @js($answerCorrectClasses) : @js($answerNeutralClasses)" @endif
                                                    >
                                                        <span class="shrink-0 font-semibold text-gray-500 dark:text-gray-400" aria-hidden="true">{{ $optionMarkers[$loop->index] ?? ($loop->iteration) }}</span>
                                                        @if ($option->media && $optionImageUrl)
                                                            <button
                                                                type="button"
                                                                @click="$dispatch('game-image-preview', { url: @js($optionImageUrl), name: @js($option->media->displayName() ?: $optionText) })"
                                                                class="group/thumb relative h-10 w-10 shrink-0 overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900"
                                                                aria-label="{{ __('games.builder.preview_image') }}"
                                                            >
                                                                <img src="{{ $optionThumbUrl ?: $optionImageUrl }}" alt="" class="h-full w-full object-cover" loading="lazy">
                                                                <span class="absolute inset-0 flex items-center justify-center bg-gray-950/30 text-white opacity-0 transition group-hover/thumb:opacity-100"><x-menu.icon name="eye" class="h-4 w-4" aria-hidden="true" /></span>
                                                            </button>
                                                        @endif
                                                        @if (trim($optionText) !== '' || ! $option->media)
                                                            <span class="min-w-0 break-words {{ $option->media ? 'flex-1 basis-24' : '' }}" data-quiz-rich-text data-display-auto="true" lang="{{ $set->language }}">{{ $optionText }}</span>
                                                        @endif
                                                        @if ($revealOption)
                                                            <x-menu.icon name="check" class="h-3.5 w-3.5 shrink-0" x-show="showAnswers" x-cloak aria-hidden="true" />
                                                            <span class="sr-only" x-show="showAnswers" x-cloak>{{ __('games.show_correct_answer') }}</span>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @else
                                            {{-- A boolean question renders its pair rather than an empty area. --}}
                                            <ul class="mt-2 flex flex-wrap gap-1.5" role="list">
                                                @foreach ([true, false] as $boolOption)
                                                    @php
                                                        $revealBool = ! is_null($correctBool) && (bool) $correctBool === $boolOption;
                                                    @endphp
                                                    <li
                                                        class="inline-flex items-center gap-1.5 rounded-xl border px-2.5 py-1.5 text-sm font-medium {{ $revealBool ? '' : $answerNeutralClasses }}"
                                                        @if ($revealBool) :class="showAnswers ? @js($answerCorrectClasses) : @js($answerNeutralClasses)" @endif
                                                    >
                                                        <span>{{ $boolOption ? __('games.builder.true') : __('games.builder.false') }}</span>
                                                        @if ($revealBool)
                                                            <x-menu.icon name="check" class="h-3.5 w-3.5 shrink-0" x-show="showAnswers" x-cloak aria-hidden="true" />
                                                            <span class="sr-only" x-show="showAnswers" x-cloak>{{ __('games.show_correct_answer') }}</span>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>

        @include('pages.games.partials.play-chooser')

        @include('pages.games.partials.image-lightbox')
    </div>
@endsection
