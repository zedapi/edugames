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

        // For match pairs the correspondence between the two sides is itself the
        // answer key, so hiding a cell would not help: a shared row would still
        // spell out the pairing. An unprivileged viewer instead gets the sides as
        // two independent lists, each shuffled on its own, so neither DOM
        // position nor stored order can be joined back into a pair.
        $unpairedSides = $canSeeAnswers ? null : [
            'left' => collect($pairs)->pluck('left')->shuffle()->all(),
            'right' => collect($pairs)->pluck('right')->shuffle()->all(),
        ];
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
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="sparkles" class="h-3.5 w-3.5 text-brand-500" />{{ strtoupper((string) $set->language) }}</span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300"><x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />{{ trans_choice('games.match_pairs.pair_count', count($pairs), ['count' => count($pairs)]) }}</span>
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

            <div class="p-4 sm:p-5">
                @if ($pairs !== [])
                    @if ($canSeeAnswers)
                        @include('pages.games.partials.answers-toggle')

                        <div class="overflow-x-auto rounded-2xl border border-gray-200 dark:border-gray-800">
                            <table class="min-w-full text-left text-sm">
                                <thead class="border-b border-gray-100 bg-gray-50/80 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:bg-white/[0.03] dark:text-gray-400">
                                    <tr>
                                        <th scope="col" class="w-14 px-4 py-3">#</th>
                                        <th scope="col" class="px-4 py-3">{{ __('games.match_pairs.left_side') }}</th>
                                        <th scope="col" class="w-12 px-2 py-3"></th>
                                        <th scope="col" class="px-4 py-3">{{ __('games.match_pairs.right_side') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($pairs as $pair)
                                        <tr class="align-middle transition hover:bg-gray-50/70 dark:hover:bg-white/[0.02]">
                                            <td class="px-4 py-3">
                                                <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-gray-100 text-sm font-semibold text-brand-600 dark:bg-white/5 dark:text-brand-300">{{ $loop->iteration }}</span>
                                            </td>
                                            @foreach (['left', 'right'] as $side)
                                                <td class="px-4 py-3">
                                                    @if ($side === 'right')
                                                        <div x-show="showAnswers" x-cloak>
                                                            @include('pages.games.partials.match-pair-entry', ['entry' => $pair[$side]])
                                                        </div>
                                                        <span class="text-xs text-gray-500 dark:text-gray-400" x-show="! showAnswers">—</span>
                                                    @else
                                                        @include('pages.games.partials.match-pair-entry', ['entry' => $pair[$side]])
                                                    @endif
                                                </td>
                                                @if ($side === 'left')
                                                    <td class="w-12 px-2 py-3 text-center text-gray-500 dark:text-gray-400">
                                                        <x-menu.icon name="arrow-right" class="mx-auto h-4 w-4" aria-hidden="true" />
                                                    </td>
                                                @endif
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="grid gap-4 rounded-2xl border border-gray-200 p-4 sm:grid-cols-2 dark:border-gray-800">
                            @foreach (['left', 'right'] as $side)
                                <div class="min-w-0">
                                    <h2 class="mb-3 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        {{ $side === 'left' ? __('games.match_pairs.left_side') : __('games.match_pairs.right_side') }}
                                    </h2>
                                    <ul class="space-y-2">
                                        @foreach ($unpairedSides[$side] as $entry)
                                            <li class="flex min-w-0 items-center rounded-xl border border-gray-200 bg-white px-3 py-2 dark:border-gray-800 dark:bg-gray-900/40">
                                                @include('pages.games.partials.match-pair-entry', ['entry' => $entry])
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endforeach
                        </div>
                    @endif
                @else
                    <div class="rounded-2xl border border-dashed border-gray-300 bg-white/70 px-5 py-12 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-white/[0.02] dark:text-gray-400">
                        <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-200">
                            <x-menu.icon name="game" class="h-7 w-7" aria-hidden="true" />
                        </div>
                        <h2 class="text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.match_pairs.no_pairs') }}</h2>
                        <p class="mt-2">{{ __('games.match_pairs.show_subtitle') }}</p>
                    </div>
                @endif
            </div>
        </section>

        @include('pages.games.partials.play-chooser')

        @include('pages.games.partials.image-lightbox')
    </div>
@endsection
