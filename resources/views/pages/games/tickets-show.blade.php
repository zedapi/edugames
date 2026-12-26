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
        $tickets = $board['tickets'] ?? [];
        $ticketCount = (int) ($board['ticketCount'] ?? count($tickets));
        $questionCount = (int) ($board['questionCount'] ?? 0);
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
                <div class="flex flex-col gap-5 xl:flex-row xl:items-start xl:justify-between">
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
                                <h1 class="text-2xl font-semibold text-gray-900 dark:text-white/90">{{ $set->title }}</h1>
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
                                    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium ring-1" :class="isPublic() ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20' : 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700'">
                                        <x-menu.icon name="shield-check" class="h-3.5 w-3.5" />
                                        <span x-text="isPublic() ? @js(__('games.public_label')) : @js(__('games.private_label'))">{{ $set->visibility === GameContentService::VISIBILITY_PUBLIC ? __('games.public_label') : __('games.private_label') }}</span>
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                        {{ __('tickets.meta_tickets', ['count' => $ticketCount]) }}
                                    </span>
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                                        {{ __('tickets.meta_questions', ['count' => $questionCount]) }}
                                    </span>
                                </div>
                                @include('pages.games.partials.set-publish-line')
                                @include('pages.games.partials.author-line')
                            </div>
                        </div>
                    </div>

                    <div class="flex shrink-0 flex-wrap gap-2 xl:justify-end">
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
                @include('pages.games.partials.answers-toggle')

                <section class="rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900 dark:text-white/90">{{ __('tickets.board_title') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('tickets.board_subtitle') }}</p>
                    </div>

                    @if (count($tickets) < 1)
                        <div class="mt-4 rounded-2xl border border-dashed border-gray-300 bg-white/70 px-5 py-12 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-white/[0.02] dark:text-gray-400">
                            <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-200">
                                <x-menu.icon name="game" class="h-7 w-7" aria-hidden="true" />
                            </div>
                            <h3 class="text-base font-semibold text-gray-900 dark:text-white/90">{{ __('games.show_empty_title') }}</h3>
                            <p class="mt-2">{{ __('tickets.board_empty') }}</p>
                        </div>
                    @else
                        <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            @foreach ($tickets as $ticket)
                                <div class="flex h-full flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
                                    <div class="flex items-center gap-3 border-b border-gray-100 bg-gray-50/70 px-4 py-3 dark:border-gray-800 dark:bg-white/[0.02]">
                                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-brand-500 to-brand-600 text-sm font-bold text-white shadow-theme-sm">{{ $ticket['number'] }}</span>
                                        <div class="min-w-0">
                                            <div class="text-sm font-semibold text-gray-800 dark:text-white/90">{{ __('tickets.show_ticket', ['number' => $ticket['number']]) }}</div>
                                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('tickets.play.questions_count', ['count' => count($ticket['questions'])]) }}</div>
                                        </div>
                                    </div>
                                    <div class="flex-1 space-y-3 p-4">
                                        @foreach ($ticket['questions'] as $question)
                                            <div class="rounded-xl border border-gray-100 bg-gray-50/60 p-3 dark:border-gray-800 dark:bg-white/[0.02]">
                                                <div class="flex items-start gap-2">
                                                    <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-md bg-brand-500 text-[11px] font-bold text-white">{{ $question['number'] }}</span>
                                                    <p class="min-w-0 break-words text-sm font-medium leading-6 text-gray-800 dark:text-white/90" data-quiz-rich-text data-display-auto="false">{{ $question["question"] }}</p>
                                                </div>
                                                @if ($canSeeAnswers)
                                                    <div class="mt-2 flex items-start gap-2 rounded-lg bg-success-50/60 px-2.5 py-2 dark:bg-success-500/5" x-show="showAnswers" x-cloak>
                                                        <x-menu.icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-success-600 dark:text-success-300" aria-hidden="true" />
                                                        <p class="min-w-0 break-words text-sm leading-6 text-gray-600 dark:text-gray-300" data-quiz-rich-text data-display-auto="false">{{ $question["answer"] }}</p>
                                                    </div>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            </div>
        </section>

        @include('pages.games.partials.play-chooser')
    </div>
@endsection
