@props([
    'id' => 'global-search',
    'size' => null,
    'label' => null,
    'placeholder' => null,
    'debounce' => 300,
])

@php
    $locale = app()->getLocale();
    $isLarge = $size === 'large';
    $suggestions = [
        ['title' => __('navigation.games'), 'url' => \App\Support\Localization::path('/games')],
        ['title' => __('games.online_quiz_title'), 'url' => \App\Support\GameCatalogRoutes::path('online_quiz', $locale, auth()->check())],
        ['title' => __('materials.crossword_title'), 'url' => \App\Support\Localization::path('/materials/crossword/create')],
    ];
    if (\App\Support\VideoLessonSupport::hasPublished()) {
        $suggestions[] = ['title' => __('navigation.videos'), 'url' => \App\Support\Localization::path('/videos')];
    }
    $lessonsOpen = $locale === \App\Services\Lessons\LessonCatalog::LANGUAGE && app(\App\Services\Lessons\LessonCatalog::class)->opensSection();
    if ($lessonsOpen) {
        $suggestions[] = ['title' => __('search.types.lessons'), 'url' => \App\Support\Localization::path('/lessons')];
    }
    if (\App\Support\LibrarySupport::isEnabled()) {
        $suggestions[] = ['title' => __('search.types.library'), 'url' => \App\Support\Localization::path('/library')];
    }
@endphp

<div
    class="header-global-search min-w-0 w-full md:relative"
    x-data="headerGlobalSearch({
        id: @js($id),
        endpoint: @js(route('api.search')),
        searchUrl: @js(route('search.index', ['locale' => $locale])),
        locale: @js($locale),
        limit: 8,
        debounceMs: {{ (int) $debounce }},@if ($isLarge) fitsPage: true,@endif

        minQueryLength: 2,
        cacheTtlMs: 30000,
        recentSearchLimit: 5,
        canPersistRecentSearches: @js(auth()->check()),
        historyCacheNamespace: @js(auth()->check() ? hash('sha256', 'user:'.auth()->id()) : null),
        historyEndpoint: @js(auth()->check() ? route('api.me.search-history.index') : null),
        historyStoreUrl: @js(auth()->check() ? route('api.me.search-history.store') : null),
        historyDeleteUrl: @js(auth()->check() ? route('api.me.search-history.destroy') : null),
        errorMessage: @js(__('search.error')),
        tooManyMessage: @js(__('search.too_many')),
        suggestions: @js($suggestions),
    })"
    @resize.window="syncPanelPosition()"
    @scroll.window.passive="syncPanelPosition()"
    @focusin="handleFocusIn()"
    @focusout="handleFocusOut($event)"
    @click.outside="closeFromOutside($event)"
>
    <form class="header-global-search__form relative" role="search"@if ($isLarge) action="{{ route('search.index', ['locale' => $locale]) }}" aria-label="{{ $label }}"@endif @submit.prevent="submit()">
        <label for="{{ $id }}-input" class="sr-only">{{ $label ?? __('search.label') }}</label>
        <x-menu.icon name="search" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-500 dark:text-gray-400" />
        <input
            id="{{ $id }}-input"
            type="text"
            x-ref="input"
            x-model="query"
            @click="handleFocusIn(){{ $isLarge ? '; makeRoom()' : '' }}"@if ($isLarge) name="q"@endif

            @input="handleInput()"
            @keydown="handleKeydown($event)"
            class="header-global-search__input h-11 min-w-0 w-full rounded-2xl border border-gray-200 bg-gray-50/80 py-2.5 pl-11 pr-11 text-sm text-gray-800 max-md:text-base max-md:placeholder-shown:pr-3 max-md:placeholder:text-sm max-md:text-ellipsis outline-none transition placeholder:text-gray-400 focus:border-brand-300 focus:bg-white focus:ring-4 focus:ring-brand-500/10 dark:border-gray-800 dark:bg-white/[0.03] dark:text-white/90 dark:placeholder:text-gray-500 dark:focus:border-brand-500/40 dark:focus:bg-gray-900"
            placeholder="{{ $placeholder ?? __('search.placeholder') }}"@if ($isLarge) data-short-placeholder="{{ __('search.submit') }}..."@endif

            autocomplete="off"
            inputmode="search"
            enterkeyhint="search"
            maxlength="100"
            role="combobox"
            aria-autocomplete="list"
            aria-haspopup="listbox"
            :aria-expanded="isPanelOpen.toString()"
            :aria-controls="isPanelOpen ? listboxId : null"
            :aria-activedescendant="activeDescendant"
            :aria-describedby="showHelperText ? helperTextId : null"
        >
        <button
            type="button"
            x-cloak
            x-show="hasInputText"
            @click.prevent="clear()"
            class="absolute right-2 top-1/2 inline-flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-full max-md:right-0 max-md:h-11 max-md:w-11 text-gray-400 transition hover:bg-gray-100 hover:text-gray-600 focus:outline-none focus:ring-2 focus:ring-brand-500/10 dark:text-gray-500 dark:hover:bg-white/[0.05] dark:hover:text-gray-300"
            aria-label="{{ __('search.clear') }}"
        >
            <x-menu.icon name="x" class="h-4 w-4" />
        </button>@if ($isLarge)

        <button type="submit" class="header-global-search__submit" aria-label="{{ __('search.submit') }}">
            <x-menu.icon name="search" aria-hidden="true" />
            <span>{{ __('search.submit') }}</span>
        </button>@endif

    </form>

    <p
        x-cloak
        x-show="showHelperText"
        :id="helperTextId"
        class="mt-2 px-1 text-xs text-gray-500 max-md:absolute max-md:inset-x-0 max-md:top-full max-md:rounded-2xl max-md:border max-md:border-gray-200 max-md:bg-white max-md:p-4 max-md:text-sm max-md:shadow-theme-lg dark:text-gray-400 max-md:dark:border-gray-800 max-md:dark:bg-gray-900"
    >
        {{ __('search.min_hint') }}
    </p>

    <template x-if="isPanelOpen">
        <div
            x-transition.opacity.duration.150ms
            x-bind:style="panelStyle"
            class="header-global-search__panel absolute left-0 right-0 top-full z-[100030] mt-2 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-lg dark:border-gray-800 dark:bg-gray-900"
        >
            <div class="max-h-[min(26rem,70vh)] overflow-y-auto max-md:max-h-[min(26rem,var(--header-search-panel-max-height,70vh))] max-md:overscroll-contain p-2 custom-scrollbar">
            <template x-if="panelState === 'loading'">
                <div class="space-y-2 px-2 py-2" role="status" aria-live="polite">
                    <template x-for="index in 3" :key="`loading-${index}`">
                        <div class="animate-pulse rounded-2xl border border-gray-100 px-3 py-3 dark:border-gray-800">
                            <div class="flex items-start gap-3">
                                <span class="h-9 w-9 shrink-0 rounded-xl bg-gray-100 dark:bg-white/[0.06]"></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block h-3.5 w-1/2 rounded-full bg-gray-100 dark:bg-white/[0.06]"></span>
                                    <span class="mt-2 block h-3 w-5/6 rounded-full bg-gray-100 dark:bg-white/[0.06]"></span>
                                </span>
                            </div>
                        </div>
                    </template>
                </div>
            </template>

            <template x-if="panelState === 'error'">
                <div class="rounded-2xl bg-error-50 p-3 text-sm dark:bg-error-500/10">
                    <p class="font-medium text-error-700 dark:text-error-200" x-text="error"></p>
                    <button
                        type="button"
                        @click="retry()"
                        class="mt-3 inline-flex items-center gap-2 rounded-xl border max-md:min-h-11 border-error-200 px-3 py-1.5 text-xs font-semibold text-error-700 transition hover:bg-white/70 focus:outline-none focus:ring-2 focus:ring-error-500/10 dark:border-error-500/30 dark:text-error-200 dark:hover:bg-error-500/10"
                    >
                        <x-menu.icon name="refresh" class="h-3.5 w-3.5" />
                        {{ __('search.retry') }}
                    </button>
                </div>
            </template>

            <template x-if="panelState === 'results'">
                <div>
                    <div :id="listboxId" role="listbox" class="space-y-1">
                    <template x-for="(result, index) in results" :key="result.url + result.title">
                        <a
                            :id="optionId(index)"
                            :href="result.url"
                            role="option"
                            tabindex="-1"
                            :aria-selected="isActiveIndex(index).toString()"
                            @mousemove="setActiveIndex(index)"
                            @click.prevent="selectResult(result)"
                            class="group flex gap-3 rounded-2xl px-3 py-3 transition focus:outline-none dark:hover:bg-white/[0.04]"
                            :class="isActiveIndex(index) ? 'bg-gray-50 dark:bg-white/[0.05]' : 'hover:bg-gray-50'"
                        >
                            <span x-data="{ imageFailed: false }" class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-500 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                                <template x-if="result.image && !imageFailed"><img :src="result.image" x-on:error="imageFailed = true" alt="" width="36" height="36" loading="lazy" decoding="async" class="h-full w-full rounded-xl object-cover"></template>
                                <span x-show="!result.image || imageFailed" aria-hidden="true">
                                    <span x-show="result.type === 'library'"><x-menu.icon name="library" class="h-4 w-4" /></span>
                                    <span x-show="result.type === 'games'"><x-menu.icon name="game" class="h-4 w-4" /></span>
                                    <span x-show="['materials', 'quizzes'].includes(result.type)"><x-menu.icon name="book-open" class="h-4 w-4" /></span>
                                    <span x-show="result.type === 'blog'"><x-menu.icon name="article" class="h-4 w-4" /></span>
                                    <span x-show="result.type === 'videos'"><x-menu.icon name="play-circle" class="h-4 w-4" /></span>@if ($lessonsOpen)<span x-show="result.type === 'lessons'"><x-menu.icon name="presentation" class="h-4 w-4" /></span>@endif

                                    <span x-show="result.type === 'pricing'"><x-menu.icon name="credit-card" class="h-4 w-4" /></span>
                                </span>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="flex items-start gap-2">
                                    <span class="min-w-0 flex-1 truncate text-sm font-semibold text-gray-800 dark:text-white/90" x-text="result.title"></span>
                                    <span class="shrink-0 rounded-lg bg-gray-100 px-2 py-0.5 text-[11px] font-semibold text-gray-500 dark:bg-white/[0.06] dark:text-gray-400" x-text="result.type_label"></span>
                                </span>
                                <span class="mt-1 line-clamp-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="result.description" x-text="result.description"></span>
                            </span>
                        </a>
                    </template>
                    </div>
                    <a :href="buildSearchPath(normalizedQuery)" class="flex min-h-10 items-center justify-center max-md:min-h-11 gap-2 text-sm font-semibold text-brand-600" x-text="@js(__('search.see_all', ['count' => '{count}'])).replace('{count}', String(total))"></a>
                </div>
            </template>

            <template x-if="panelState === 'empty'">
                <div class="rounded-2xl px-3 py-4" role="status" aria-live="polite">
                    <p class="text-sm font-semibold text-gray-800 dark:text-white/90">{{ __('search.empty_title') }}</p>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('search.empty_hint') }}</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <template x-for="suggestion in popularSuggestions" :key="suggestion.url"><a :href="suggestion.url" class="rounded-xl border border-gray-200 px-3 py-2 text-sm max-md:inline-flex max-md:min-h-11 max-md:items-center dark:border-gray-700" x-text="suggestion.title"></a></template>
                    </div>
                </div>
            </template>

            <template x-if="panelState === 'suggestions'">
                <div :id="listboxId" role="listbox" class="space-y-4 px-1 py-1">
                    <template x-if="recentSuggestionItems.length > 0">
                        <div>
                            <p class="px-2 pt-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">{{ __('search.recent') }}</p>
                            <div class="mt-2 space-y-1">
                                <template x-for="(suggestion, index) in recentSuggestionItems" :key="`recent-${suggestion.url}`">
                                    <div
                                        class="group flex items-center gap-2 rounded-2xl px-3 py-2.5 transition max-md:gap-0 max-md:py-1 max-md:pr-0 dark:hover:bg-white/[0.04]"
                                        :class="isActiveIndex(recentOptionIndex(index)) ? 'bg-gray-50 dark:bg-white/[0.05]' : 'hover:bg-gray-50'"
                                    >
                                        <a
                                            :id="optionId(recentOptionIndex(index))"
                                            :href="suggestion.url"
                                            role="option"
                                            tabindex="-1"
                                            :aria-selected="isActiveIndex(recentOptionIndex(index)).toString()"
                                            @mousemove="setActiveIndex(recentOptionIndex(index))"
                                            @click.prevent="selectSuggestion(suggestion)"
                                            class="flex min-w-0 flex-1 items-center gap-3 focus:outline-none max-md:min-h-11"
                                        >
                                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-500 dark:bg-white/[0.06] dark:text-gray-400">
                                                <x-menu.icon name="clock" class="h-4 w-4" />
                                            </span>
                                            <span class="min-w-0 flex-1 truncate text-sm font-medium text-gray-700 dark:text-gray-200" x-text="suggestion.title"></span>
                                        </a>

                                        <button
                                            type="button"
                                            @click.stop.prevent="fillQuery(suggestion.title)"
                                            class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full max-md:h-11 max-md:w-11 text-gray-400 transition hover:bg-gray-100 hover:text-gray-600 focus:outline-none focus:ring-2 focus:ring-brand-500/10 dark:text-gray-500 dark:hover:bg-white/[0.05] dark:hover:text-gray-300"
                                            aria-label="{{ __('search.insert') }}"
                                            title="{{ __('search.insert') }}"
                                        >
                                            <x-menu.icon name="arrow-up-left" class="h-4 w-4" />
                                        </button>

                                        <button
                                            type="button"
                                            @click.stop.prevent="removeRecentSearch(suggestion.query)"
                                            class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full max-md:h-11 max-md:w-11 text-gray-400 transition hover:bg-gray-100 hover:text-gray-600 focus:outline-none focus:ring-2 focus:ring-brand-500/10 dark:text-gray-500 dark:hover:bg-white/[0.05] dark:hover:text-gray-300"
                                            aria-label="{{ __('search.clear') }}"
                                            title="{{ __('search.clear') }}"
                                        >
                                            <x-menu.icon name="x" class="h-4 w-4" />
                                        </button>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>

                    <template x-if="popularSuggestionItems.length > 0">
                        <div>
                            <p class="px-2 pt-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">{{ __('search.popular') }}</p>
                            <div class="mt-2 space-y-1">
                                <template x-for="(suggestion, index) in popularSuggestionItems" :key="`popular-${suggestion.url}`">
                                    <div
                                        class="group flex items-center gap-2 rounded-2xl px-3 py-2.5 transition max-md:gap-0 max-md:py-1 max-md:pr-0 dark:hover:bg-white/[0.04]"
                                        :class="isActiveIndex(popularOptionIndex(index)) ? 'bg-gray-50 dark:bg-white/[0.05]' : 'hover:bg-gray-50'"
                                    >
                                        <a
                                            :id="optionId(popularOptionIndex(index))"
                                            :href="suggestion.url"
                                            role="option"
                                            tabindex="-1"
                                            :aria-selected="isActiveIndex(popularOptionIndex(index)).toString()"
                                            @mousemove="setActiveIndex(popularOptionIndex(index))"
                                            @click.prevent="selectSuggestion(suggestion)"
                                            class="flex min-w-0 flex-1 items-center gap-3 focus:outline-none max-md:min-h-11"
                                        >
                                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300">
                                                <x-menu.icon name="search" class="h-4 w-4" />
                                            </span>
                                            <span class="min-w-0 flex-1 truncate text-sm font-medium text-gray-700 dark:text-gray-200" x-text="suggestion.title"></span>
                                        </a>

                                        <button
                                            type="button"
                                            @click.stop.prevent="fillQuery(suggestion.title)"
                                            class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full max-md:h-11 max-md:w-11 text-gray-400 transition hover:bg-gray-100 hover:text-gray-600 focus:outline-none focus:ring-2 focus:ring-brand-500/10 dark:text-gray-500 dark:hover:bg-white/[0.05] dark:hover:text-gray-300"
                                            aria-label="{{ __('search.insert') }}"
                                            title="{{ __('search.insert') }}"
                                        >
                                            <x-menu.icon name="arrow-up-left" class="h-4 w-4" />
                                        </button>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </template>
            </div>
        </div>
    </template>
</div>
