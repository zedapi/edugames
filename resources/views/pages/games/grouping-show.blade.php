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
        $playsCount = (int) ($set->display_plays_count ?? $set->plays_count ?? 0);
        $groupsByKey = collect($grouping['groups'])->keyBy('key');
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
                                <p class="mt-3 max-w-3xl text-sm leading-7 text-gray-500 dark:text-gray-400">{{ $set->ownerDescription() ?? $set->pageSummary() }}</p>
                                <div class="mt-3 flex flex-wrap items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                    @if ($subjectLabel)
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="book-open" class="h-3.5 w-3.5 text-brand-500" />{{ $subjectLabel }}</span>
                                    @endif
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="layer-group" class="h-3.5 w-3.5 text-brand-500" /><x-games.grade-badge-text :set="$set" :fallback="__('games.no_grade')" /></span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="layout-grid" class="h-3.5 w-3.5 text-brand-500" />{{ trans_choice('grouping.group_count', count($grouping['groups']), ['count' => count($grouping['groups'])]) }}</span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="clipboard-list" class="h-3.5 w-3.5 text-brand-500" />{{ trans_choice('grouping.element_count', count($grouping['elements']), ['count' => count($grouping['elements'])]) }}</span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="play-circle" class="h-3.5 w-3.5 text-brand-500" />{{ \App\Support\PlayCount::label($playsCount) }}</span>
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
                            {{ __('games.start_game') }}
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

            <div class="p-4 sm:p-5">
                @if ($grouping['elements'] !== [])
                    @include('pages.games.partials.answers-toggle')

                    <div class="overflow-x-auto rounded-2xl border border-gray-200 dark:border-gray-800">
                        <table class="min-w-full text-left text-sm">
                            <thead class="border-b border-gray-100 bg-gray-50/80 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:bg-white/[0.03] dark:text-gray-400">
                                <tr>
                                    <th scope="col" class="w-14 px-4 py-3">#</th>
                                    <th scope="col" class="px-4 py-3">{{ __('grouping.element_content') }}</th>
                                    @if ($canSeeAnswers)
                                        <th scope="col" class="px-4 py-3">{{ __('grouping.group') }}</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($grouping['elements'] as $element)
                                    @php($group = $canSeeAnswers ? $groupsByKey->get($element['group_key']) : null)
                                    @php($cardName = $element['text'] ?: ($element['alt'] ?? '') ?: __('grouping.play_ui.card_number', ['number' => $loop->iteration]))
                                    <tr class="transition hover:bg-gray-50/70 dark:hover:bg-white/[0.02]">
                                        <td class="px-4 py-3 align-middle">
                                            <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-gray-100 text-sm font-semibold text-brand-600 dark:bg-white/5 dark:text-brand-300">{{ $loop->iteration }}</span>
                                        </td>
                                        <td class="px-4 py-3 align-middle">
                                            <div class="flex items-center gap-3">
                                                @if ($element['type'] === 'image' && $element['image_url'])
                                                    <button
                                                        type="button"
                                                        @click="$dispatch('game-image-preview', { url: @js($element['image_url']), name: @js($cardName) })"
                                                        class="group/thumb relative h-12 w-12 shrink-0 overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900"
                                                        aria-label="{{ __('games.builder.preview_image') }}: {{ $cardName }}"
                                                    >
                                                        <img src="{{ ($element['image_thumb_url'] ?? '') ?: $element['image_url'] }}" alt="{{ $cardName }}" class="h-full w-full object-cover" loading="lazy">
                                                        <span class="absolute inset-0 flex items-center justify-center bg-gray-950/30 text-white opacity-0 transition group-hover/thumb:opacity-100">
                                                            <x-menu.icon name="eye" class="h-4 w-4" aria-hidden="true" />
                                                        </span>
                                                    </button>
                                                @endif
                                                <span class="min-w-0 break-words font-medium text-gray-900 dark:text-white/90" data-quiz-rich-text data-display-auto="true">{{ $element['text'] ?: __('grouping.builder.image_ready') }}</span>
                                            </div>
                                        </td>
                                        @if ($canSeeAnswers)
                                            <td class="px-4 py-3 align-middle">
                                                @if ($group)
                                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-xs font-medium text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20" x-show="showAnswers" x-cloak>
                                                        <x-menu.icon name="folder" class="h-3.5 w-3.5" aria-hidden="true" /><span class="min-w-0 break-words" data-quiz-rich-text data-display-auto="true">{{ $group['name'] }}</span>
                                                    </span>
                                                    <span class="text-xs text-gray-500 dark:text-gray-400" x-show="! showAnswers">—</span>
                                                @else
                                                    <span class="text-xs text-gray-500 dark:text-gray-400">—</span>
                                                @endif
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="rounded-2xl border border-dashed border-gray-300 bg-white/70 px-5 py-12 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-white/[0.02] dark:text-gray-400">
                        <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-200">
                            <x-menu.icon name="game" class="h-7 w-7" aria-hidden="true" />
                        </div>
                        <h2 class="text-base font-semibold text-gray-900 dark:text-white/90">{{ __('grouping.empty') }}</h2>
                        <p class="mt-2">{{ __('grouping.show_help') }}</p>
                    </div>
                @endif
            </div>
        </section>

        @include('pages.games.partials.play-chooser')

        @include('pages.games.partials.image-lightbox')
    </div>
@endsection
