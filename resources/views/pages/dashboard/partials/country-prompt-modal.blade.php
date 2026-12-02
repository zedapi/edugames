<div
    x-show="open"
    x-cloak
    data-dashboard-country-prompt="1"
    class="fixed inset-0 z-[100140] p-0 print:hidden sm:p-4 md:p-6"
    x-on:keydown.escape.window="dismiss()"
>
    <div class="absolute inset-0 bg-gray-950/55 backdrop-blur-sm" aria-hidden="true"></div>

    <section
        x-ref="dialogPanel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="dashboard-country-prompt-title"
        aria-describedby="dashboard-country-prompt-description"
        tabindex="-1"
        class="relative flex h-[100dvh] w-full flex-col overflow-hidden bg-white shadow-theme-xl outline-none dark:bg-gray-900 sm:mx-auto sm:h-auto sm:max-h-[calc(100dvh-2rem)] sm:w-[min(92vw,48rem)] sm:rounded-2xl md:h-[38rem] md:max-h-[38rem]"
        x-on:click.stop
        x-on:keydown.tab="handleTabKeydown($event)"
    >
        <header class="shrink-0 border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:px-6">
            <div class="flex items-start gap-4">
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2">
                        <h2
                            id="dashboard-country-prompt-title"
                            class="text-[22px] font-semibold tracking-tight text-gray-950 dark:text-white"
                            x-text="labels.title"
                        ></h2>

                        <button
                            type="button"
                            x-on:click="toggleHelp()"
                            :aria-expanded="helpOpen ? 'true' : 'false'"
                            :aria-label="labels.helpTitle"
                            class="inline-flex h-9 w-9 items-center justify-center rounded-full bg-gray-100 text-gray-500 transition hover:bg-gray-200 hover:text-gray-700 focus:outline-hidden focus:ring-2 focus:ring-brand-300/40 dark:bg-white/[0.06] dark:text-gray-300 dark:hover:bg-white/[0.12] dark:hover:text-white"
                        >
                            <x-menu.icon name="info" class="h-4 w-4" />
                        </button>
                    </div>

                    <p
                        id="dashboard-country-prompt-description"
                        class="mt-2 max-w-xl text-sm leading-6 text-gray-500 dark:text-gray-400"
                        x-text="labels.subtitle"
                    ></p>

                    <div
                        x-show="helpOpen"
                        x-cloak
                        x-transition.opacity
                        class="mt-3 inline-flex max-w-xl items-start gap-3 rounded-2xl bg-gray-50 px-4 py-3 text-sm text-gray-600 dark:bg-white/[0.05] dark:text-gray-300"
                    >
                        <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-white text-brand-500 shadow-theme-xs dark:bg-white/[0.08] dark:text-brand-300">
                            <x-menu.icon name="info" class="h-4 w-4" />
                        </span>
                        <p class="leading-6" x-text="labels.helper"></p>
                    </div>
                </div>

                @if (! ($dashboardCountryPrompt['required'] ?? false))
                    <button
                        type="button"
                        data-country-prompt-close
                        x-on:click="dismiss()"
                        :aria-label="labels.close"
                        class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-500 transition hover:bg-gray-200 hover:text-gray-700 focus:outline-hidden focus:ring-2 focus:ring-brand-300/40 dark:bg-white/[0.06] dark:text-gray-300 dark:hover:bg-white/[0.12] dark:hover:text-white"
                    >
                        <x-menu.icon name="x" class="h-4 w-4" />
                    </button>
                @endif
            </div>
        </header>

        <div class="shrink-0 border-b border-gray-100 bg-white/95 px-5 py-4 backdrop-blur-sm dark:border-gray-800 dark:bg-gray-900/95 sm:px-6">
            <label class="sr-only" for="dashboard-country-search" x-text="labels.searchPlaceholder"></label>

            <div class="relative">
                <x-menu.icon name="search" class="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-brand-500" />
                <input
                    id="dashboard-country-search"
                    x-ref="countrySearch"
                    type="search"
                    x-model.trim="search"
                    x-on:keydown="handleSearchKeydown($event)"
                    :placeholder="labels.searchPlaceholder"
                    :aria-label="labels.searchPlaceholder"
                    :aria-activedescendant="activeOptionId()"
                    aria-controls="dashboard-country-listbox"
                    aria-expanded="true"
                    role="combobox"
                    autocomplete="off"
                    class="h-12 w-full rounded-2xl border-0 bg-gray-100 px-11 text-sm text-gray-900 shadow-[inset_0_0_0_1px_rgba(148,163,184,0.18)] outline-hidden transition focus:bg-white focus:shadow-[inset_0_0_0_2px_rgba(79,70,229,0.42)] dark:bg-white/[0.06] dark:text-white dark:shadow-[inset_0_0_0_1px_rgba(148,163,184,0.16)] dark:focus:bg-white/[0.08]"
                />
            </div>

            <div class="mt-3 min-h-8">
                <template x-if="selectedCountry()">
                    <div class="inline-flex min-h-8 max-w-full items-center gap-2 rounded-full bg-brand-50 px-3 py-1.5 text-sm font-medium text-brand-700 dark:bg-brand-500/10 dark:text-brand-200">
                        <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center overflow-hidden rounded-full bg-white ring-1 ring-brand-100 dark:bg-white/[0.08] dark:ring-brand-500/20">
                            <img
                                x-bind:src="selectedCountry().flagUrl || ''"
                                alt=""
                                aria-hidden="true"
                                loading="lazy"
                                decoding="async"
                                class="h-4 w-4 rounded-sm object-cover"
                                x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                            />
                            <span class="hidden text-[10px] font-semibold uppercase tracking-[0.14em]" x-text="selectedCountry().code"></span>
                        </span>
                        <span class="truncate" x-text="selectedCountry().name"></span>
                        <span class="text-xs font-semibold uppercase tracking-[0.14em] text-brand-500/80 dark:text-brand-300/80" x-text="selectedCountry().code"></span>
                        <span
                            x-show="isSuggestedCountry(selectedCountry())"
                            x-cloak
                            class="inline-flex min-w-0 items-center gap-1 border-l border-brand-200 pl-2 text-xs font-medium text-brand-600 dark:border-brand-500/30 dark:text-brand-300"
                        >
                            <x-menu.icon name="globe" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            <span class="truncate" x-text="labels.suggested"></span>
                        </span>
                    </div>
                </template>
            </div>
        </div>

        <div x-ref="countryScrollArea" class="min-h-0 flex-1 overflow-y-auto px-3 py-3 sm:px-4 sm:py-4">
            <div
                id="dashboard-country-listbox"
                role="listbox"
                :aria-label="labels.title"
                :aria-activedescendant="activeOptionId()"
                class="space-y-4"
            >
                <template x-if="filteredCountries().length === 0">
                    <div class="flex min-h-48 flex-col items-center justify-center rounded-[10px] bg-gray-50 px-6 text-center dark:bg-white/[0.04]">
                        <p class="text-sm font-semibold text-gray-900 dark:text-white" x-text="labels.emptyTitle"></p>
                        <p class="mt-2 max-w-xs text-sm leading-6 text-gray-500 dark:text-gray-400" x-text="labels.emptyHint"></p>
                    </div>
                </template>

                <template x-if="!hasQuery() && popularCountries().length > 0">
                    <section class="space-y-2">
                        <p class="px-2 text-xs font-semibold uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400" x-text="labels.popularTitle"></p>

                        <div class="space-y-2">
                            <template x-for="country in popularCountries()" :key="`popular-${country.id}`">
                                <button
                                    type="button"
                                    role="option"
                                    tabindex="-1"
                                    :id="optionId(country)"
                                    :aria-selected="isSelectedCountry(country) ? 'true' : 'false'"
                                    x-on:click="selectCountry(country)"
                                    x-on:focus="setActiveCountryById(country.id)"
                                    class="flex min-h-14 w-full items-center gap-3 rounded-[10px] border border-transparent px-3 py-3 text-left transition focus:outline-hidden focus:ring-2 focus:ring-brand-300/40"
                                    :class="isSelectedCountry(country)
                                        ? 'bg-brand-50 text-brand-700 shadow-[inset_0_0_0_1px_rgba(99,102,241,0.18)] dark:bg-brand-500/10 dark:text-brand-200'
                                        : isActiveCountry(country)
                                            ? 'bg-gray-100 text-gray-900 shadow-[inset_0_0_0_1px_rgba(203,213,225,0.7)] dark:bg-white/[0.08] dark:text-white'
                                            : 'bg-white text-gray-700 shadow-[inset_0_0_0_1px_rgba(226,232,240,0.9)] hover:bg-gray-50 dark:bg-transparent dark:text-gray-200 dark:shadow-[inset_0_0_0_1px_rgba(71,85,105,0.55)] dark:hover:bg-white/[0.05]'"
                                >
                                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full bg-white shadow-theme-xs ring-1 ring-gray-200 dark:bg-white/[0.08] dark:ring-white/10">
                                        <img
                                            x-bind:src="country.flagUrl || ''"
                                            alt=""
                                            aria-hidden="true"
                                            loading="lazy"
                                            decoding="async"
                                            class="h-6 w-6 rounded-sm object-cover"
                                            x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                                        />
                                        <span class="hidden text-[11px] font-semibold uppercase tracking-[0.14em]" x-text="country.code"></span>
                                    </span>

                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium" x-text="country.name"></span>
                                        <span class="mt-0.5 block text-xs font-semibold uppercase tracking-[0.16em]" :class="isSelectedCountry(country) ? 'text-brand-500 dark:text-brand-300' : 'text-gray-500 dark:text-gray-400'" x-text="country.code"></span>
                                    </span>

                                    <span
                                        class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full border transition"
                                        :class="isSelectedCountry(country)
                                            ? 'border-brand-500 bg-brand-500 text-white'
                                            : 'border-gray-300 bg-white text-transparent dark:border-gray-600 dark:bg-transparent'"
                                    >
                                        <x-menu.icon name="check" class="h-3.5 w-3.5" />
                                    </span>
                                </button>
                            </template>
                        </div>
                    </section>
                </template>

                <template x-if="!hasQuery() && remainingCountries().length > 0">
                    <section class="space-y-2">
                        <p class="px-2 text-xs font-semibold uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400" x-text="labels.allTitle"></p>

                        <div class="space-y-2">
                            <template x-for="country in remainingCountries()" :key="`all-${country.id}`">
                                <button
                                    type="button"
                                    role="option"
                                    tabindex="-1"
                                    :id="optionId(country)"
                                    :aria-selected="isSelectedCountry(country) ? 'true' : 'false'"
                                    x-on:click="selectCountry(country)"
                                    x-on:focus="setActiveCountryById(country.id)"
                                    class="flex min-h-14 w-full items-center gap-3 rounded-[10px] border border-transparent px-3 py-3 text-left transition focus:outline-hidden focus:ring-2 focus:ring-brand-300/40"
                                    :class="isSelectedCountry(country)
                                        ? 'bg-brand-50 text-brand-700 shadow-[inset_0_0_0_1px_rgba(99,102,241,0.18)] dark:bg-brand-500/10 dark:text-brand-200'
                                        : isActiveCountry(country)
                                            ? 'bg-gray-100 text-gray-900 shadow-[inset_0_0_0_1px_rgba(203,213,225,0.7)] dark:bg-white/[0.08] dark:text-white'
                                            : 'bg-white text-gray-700 shadow-[inset_0_0_0_1px_rgba(226,232,240,0.9)] hover:bg-gray-50 dark:bg-transparent dark:text-gray-200 dark:shadow-[inset_0_0_0_1px_rgba(71,85,105,0.55)] dark:hover:bg-white/[0.05]'"
                                >
                                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full bg-white shadow-theme-xs ring-1 ring-gray-200 dark:bg-white/[0.08] dark:ring-white/10">
                                        <img
                                            x-bind:src="country.flagUrl || ''"
                                            alt=""
                                            aria-hidden="true"
                                            loading="lazy"
                                            decoding="async"
                                            class="h-6 w-6 rounded-sm object-cover"
                                            x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                                        />
                                        <span class="hidden text-[11px] font-semibold uppercase tracking-[0.14em]" x-text="country.code"></span>
                                    </span>

                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium" x-text="country.name"></span>
                                        <span class="mt-0.5 block text-xs font-semibold uppercase tracking-[0.16em]" :class="isSelectedCountry(country) ? 'text-brand-500 dark:text-brand-300' : 'text-gray-500 dark:text-gray-400'" x-text="country.code"></span>
                                    </span>

                                    <span
                                        class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full border transition"
                                        :class="isSelectedCountry(country)
                                            ? 'border-brand-500 bg-brand-500 text-white'
                                            : 'border-gray-300 bg-white text-transparent dark:border-gray-600 dark:bg-transparent'"
                                    >
                                        <x-menu.icon name="check" class="h-3.5 w-3.5" />
                                    </span>
                                </button>
                            </template>
                        </div>
                    </section>
                </template>

                <template x-if="hasQuery() && filteredCountries().length > 0">
                    <section class="space-y-2">
                        <div class="space-y-2">
                            <template x-for="country in filteredCountries()" :key="`search-${country.id}`">
                                <button
                                    type="button"
                                    role="option"
                                    tabindex="-1"
                                    :id="optionId(country)"
                                    :aria-selected="isSelectedCountry(country) ? 'true' : 'false'"
                                    x-on:click="selectCountry(country)"
                                    x-on:focus="setActiveCountryById(country.id)"
                                    class="flex min-h-14 w-full items-center gap-3 rounded-[10px] border border-transparent px-3 py-3 text-left transition focus:outline-hidden focus:ring-2 focus:ring-brand-300/40"
                                    :class="isSelectedCountry(country)
                                        ? 'bg-brand-50 text-brand-700 shadow-[inset_0_0_0_1px_rgba(99,102,241,0.18)] dark:bg-brand-500/10 dark:text-brand-200'
                                        : isActiveCountry(country)
                                            ? 'bg-gray-100 text-gray-900 shadow-[inset_0_0_0_1px_rgba(203,213,225,0.7)] dark:bg-white/[0.08] dark:text-white'
                                            : 'bg-white text-gray-700 shadow-[inset_0_0_0_1px_rgba(226,232,240,0.9)] hover:bg-gray-50 dark:bg-transparent dark:text-gray-200 dark:shadow-[inset_0_0_0_1px_rgba(71,85,105,0.55)] dark:hover:bg-white/[0.05]'"
                                >
                                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full bg-white shadow-theme-xs ring-1 ring-gray-200 dark:bg-white/[0.08] dark:ring-white/10">
                                        <img
                                            x-bind:src="country.flagUrl || ''"
                                            alt=""
                                            aria-hidden="true"
                                            loading="lazy"
                                            decoding="async"
                                            class="h-6 w-6 rounded-sm object-cover"
                                            x-on:error="$el.classList.add('hidden'); $el.nextElementSibling?.classList.remove('hidden')"
                                        />
                                        <span class="hidden text-[11px] font-semibold uppercase tracking-[0.14em]" x-text="country.code"></span>
                                    </span>

                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium" x-text="country.name"></span>
                                        <span class="mt-0.5 block text-xs font-semibold uppercase tracking-[0.16em]" :class="isSelectedCountry(country) ? 'text-brand-500 dark:text-brand-300' : 'text-gray-500 dark:text-gray-400'" x-text="country.code"></span>
                                    </span>

                                    <span
                                        class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full border transition"
                                        :class="isSelectedCountry(country)
                                            ? 'border-brand-500 bg-brand-500 text-white'
                                            : 'border-gray-300 bg-white text-transparent dark:border-gray-600 dark:bg-transparent'"
                                    >
                                        <x-menu.icon name="check" class="h-3.5 w-3.5" />
                                    </span>
                                </button>
                            </template>
                        </div>
                    </section>
                </template>
            </div>

            <template x-if="error">
                <div class="mt-4 rounded-[10px] bg-error-50 px-4 py-3 text-sm text-error-700 dark:bg-error-500/10 dark:text-error-200" x-text="error"></div>
            </template>
        </div>

        <footer class="shrink-0 border-t border-gray-100 bg-white/95 px-5 py-4 backdrop-blur-sm dark:border-gray-800 dark:bg-gray-900/95 sm:px-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                @if (! ($dashboardCountryPrompt['required'] ?? false))
                    <button
                        type="button"
                        x-on:click="dismiss()"
                        class="inline-flex min-h-11 items-center justify-center rounded-xl px-1 text-sm font-medium text-gray-500 transition hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200"
                    >
                        {{ __('dashboard.country_prompt_later') }}
                    </button>
                @else
                    <span class="hidden sm:inline"></span>
                @endif

                <button
                    type="button"
                    x-on:click="saveCountry()"
                    x-bind:disabled="saveDisabled()"
                    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50"
                >
                    <span
                        x-show="saving"
                        x-cloak
                        class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-white/80 border-t-transparent"
                    ></span>
                    <span x-text="saving ? labels.saving : labels.save"></span>
                </button>
            </div>
        </footer>
    </section>
</div>
