@php
    $httpMethod = $httpMethod ?? null;
    $secondaryType = $secondaryType ?? 'button';
    $secondaryLabel = $secondaryLabel ?? null;
    $secondaryHref = $secondaryHref ?? null;
    $secondaryClick = $secondaryClick ?? null;
    $secondaryIcon = $secondaryIcon ?? null;

    // Content-set language is decoupled from the UI locale ($languages): a set may
    // be authored in any ISO 639-1 language, with the UI locales promoted to pills.
    $contentLanguages = \App\Support\ContentLanguages::all();
    $quickLanguages = \App\Support\ContentLanguages::quick();
    $quickLanguageCodes = \App\Support\ContentLanguages::quickCodes();
@endphp

<form method="POST" action="{{ $formAction }}"@isset($editing) autocomplete="off"@endisset novalidate enctype="multipart/form-data" @submit="prepareForSubmit($event)" @keydown.enter="guardImplicitSubmit($event)" class="space-y-6" data-consent-yield>
    @csrf
    @if ($httpMethod)
        @method($httpMethod)
    @endif

    <input type="hidden" name="game_key" x-model="form.game_key">
    <input type="hidden" :name="coverMediaField()" :value="coverMediaValue()">
    <input type="hidden" :name="existingCoverMediaField()" :value="existingCoverMediaValue()">
    <input type="hidden" name="remove_cover_image" :value="removeCover ? 1 : 0">

    @include('pages.games.partials.edit-guard', ['bound' => true])

    @php $publicMin = \App\Services\Games\GameContentService::PUBLIC_MIN_ITEMS; @endphp
    <x-games.builder-panel
        body-class="space-y-4 p-3 sm:space-y-5 sm:p-5"
    >
            {{-- Top: title + description on the left; grade + cover beside them on the right. --}}
            <div class="grid grid-cols-1 gap-4 sm:gap-5 xl:grid-cols-[minmax(0,1.15fr)_minmax(320px,0.85fr)]">
                <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="builder-anchor" data-builder-field="title" :data-invalid="isMarked('title') ? 'true' : null">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label for="title" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('games.fields.title') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(form.title || '').length + '/150'"></span>
                        </div>
                        <input id="title" name="title" x-model="form.title" @blur="markFieldTouched('title')" maxlength="150" required :aria-invalid="isMarked('title') ? 'true' : null" :aria-describedby="isMarked('title') ? 'builderTitleError' : null" class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('games.placeholders.title') }}">
                        <p id="builderTitleError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowFieldError('title') && titleError()" x-text="titleError()" x-cloak></p>
                    </div>

                    <div class="builder-anchor" data-builder-field="description" :data-invalid="isMarked('description') ? 'true' : null">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label for="description" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('games.fields.description') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(form.description || '').length + '/300'"></span>
                        </div>
                        <textarea id="description" name="description" x-model="form.description" rows="4" maxlength="300" required :aria-invalid="isMarked('description') ? 'true' : null" :aria-describedby="isMarked('description') ? 'builderDescriptionError' : null" class="w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('games.placeholders.description') }}"></textarea>
                        <p id="builderDescriptionError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="descriptionError()" x-text="descriptionError()" x-cloak></p>
                    </div>
                </div>

                <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="builderGradeLabel" :data-invalid="isMarked('grade') ? 'true' : null" :aria-describedby="isMarked('grade') ? 'builderGradeError' : null">
                        <div id="builderGradeLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.grade') }}<span class="text-error-500">*</span></span>
                        </div>
                        <input type="hidden" name="grade_id" x-model="form.grade_id">
                        <template x-for="gradeId in selectedGradeIds()" :key="`grade-${gradeId}`">
                            <input type="hidden" name="grade_ids[]" :value="gradeId">
                        </template>
                        <input type="hidden" name="grade_other" :value="gradeOtherLabel()">
                        <div class="flex flex-wrap gap-2">
                            @foreach ($gradeOptions as $grade)
                                <button type="button" @click="toggleGrade(String(@js($grade['id'])))" class="h-10 min-w-10 rounded-xl border px-3 text-sm font-medium transition" :class="gradeSelected(String(@js($grade['id']))) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                    {{ $grade['number'] }}
                                </button>
                            @endforeach
                            @include('pages.games.partials.grade-other-chip')
                        </div>
                        @include('pages.games.partials.grade-other-dialog')
                        <p id="builderGradeError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowFieldError('grade') && gradeError()" x-text="gradeError()" x-cloak></p>
                    </div>

                    <div class="builder-anchor" data-builder-field="cover">
                        <div class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="upload" class="h-4 w-4 text-brand-500" />
                            {{ __('games.fields.cover_image') }}
                        </div>

                        <input id="cover_image" x-ref="coverInput" type="file" accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="hidden" @change="uploadCoverImage($event)">

                        {{-- Empty state: a minimal single-line dashed dropzone. --}}
                        <button
                            type="button"
                            x-show="!hasCoverImage()"
                            @click="$refs.coverInput.click()"
                            class="flex h-12 w-full items-center justify-center gap-2 rounded-xl border border-dashed border-gray-300 bg-white/60 px-4 text-sm font-medium text-gray-500 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-400 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300"
                        >
                            <x-menu.icon name="upload" class="h-4 w-4" />
                            {{ __('games.builder.upload_image') }}
                        </button>

                        {{-- Filled state: a compact preview row (thumbnail + name + actions). --}}
                        <div x-show="hasCoverImage()" x-cloak class="flex items-center gap-2 rounded-xl border border-gray-200 bg-white p-2 dark:border-gray-700 dark:bg-white/[0.04]">
                            <img :src="coverPreviewUrl" :alt="coverStatusLabel()" class="h-11 w-16 shrink-0 rounded-lg object-cover" x-show="coverPreviewUrl">
                            <span class="min-w-0 flex-1 truncate text-sm text-gray-700 dark:text-gray-200" x-text="coverStatusLabel()"></span>
                            <button type="button" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-600 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300" :aria-label="@js(__('games.builder.preview_image'))" :title="@js(__('games.builder.preview_image'))" @click.prevent="openPreview(coverPreviewUrl, coverStatusLabel())" x-show="coverPreviewUrl">
                                <x-menu.icon name="eye" class="h-5 w-5" />
                            </button>
                            <button type="button" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-error-200 text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10" :aria-label="@js(__('games.clear_cover'))" :title="@js(__('games.clear_cover'))" @click.prevent="clearCoverImage()">
                                <x-menu.icon name="trash-can" class="h-5 w-5" />
                            </button>
                        </div>

                        <p class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="coverError" x-text="coverError" x-cloak></p>
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400" role="status" x-show="coverProcessing" x-text="labels.imageProcessing" x-cloak></p>
                    </div>
                </div>
            </div>

            {{-- Bottom: language / subject / visibility in an auto-responsive row. --}}
            <div class="rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                <div class="grid grid-cols-1 gap-4 sm:gap-5 sm:grid-cols-2 xl:grid-cols-3">
                <div
                    class="builder-anchor"
                    data-builder-field="language"
                    role="group"
                    aria-labelledby="builderLanguageLabel"
                    :data-invalid="isMarked('language') ? 'true' : null"
                    :aria-describedby="isMarked('language') ? 'builderLanguageError' : null"
                    x-data="{
                        languages: @js($contentLanguages),
                        quickCodes: @js($quickLanguageCodes),
                        selectedLanguage() {
                            return this.languages.find((language) => language.code === this.form.language) || null;
                        },
                        isQuick(code) {
                            return this.quickCodes.includes(code);
                        },
                        dropdownLabel() {
                            const selected = this.selectedLanguage();

                            return selected && ! this.isQuick(selected.code)
                                ? selected.native
                                : @js(__('games.language_other'));
                        },
                    }"
                >
                    <div id="builderLanguageLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="sparkles" class="h-4 w-4 text-brand-500" />
                        <span>{{ __('games.fields.language') }}<span class="text-error-500">*</span></span>
                    </div>
                    <input type="hidden" name="language" x-model="form.language">
                    {{-- Quick pills share one row at every width; the other ~180
                         ISO 639-1 languages live behind the search below. --}}
                    <div class="grid grid-cols-5 gap-1.5">
                        @foreach ($quickLanguages as $language)
                            <button type="button" @click="markFieldTouched('language'); form.language = @js($language['code']); persistDraft()" title="{{ $language['english'] }}" class="h-10 min-w-0 rounded-xl border px-1 text-xs font-medium transition sm:text-sm" :class="form.language === @js($language['code']) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                <span class="block truncate">{{ $language['native'] }}</span>
                            </button>
                        @endforeach
                    </div>
                    <div class="mt-2">
                        <x-games.searchable-select
                            options="languages"
                            option-key="option.code"
                            option-value="option.code"
                            option-label="option.native"
                            option-search="option.native + ' ' + option.english + ' ' + option.code"
                            selected="form.language"
                            on-select="markFieldTouched('language'); form.language = option.code; persistDraft()"
                            trigger-label="dropdownLabel()"
                            trigger-class="selectedLanguage() && ! isQuick(selectedLanguage().code) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : ''"
                            icon="sparkles"
                            :search-placeholder="__('games.language_search_placeholder')"
                            :empty-text="__('games.language_search_empty')"
                        />
                    </div>
                    <p id="builderLanguageError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowFieldError('language') && languageError()" x-text="languageError()" x-cloak></p>
                </div>

                <div class="builder-anchor" data-builder-field="subject" :data-invalid="isMarked('subject') ? 'true' : null">
                    <label for="subject_id" data-builder-label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                        <span>{{ __('games.fields.subject') }}<span class="text-error-500">*</span></span>
                    </label>
                    <div x-data="{ open: false, q: '' }" @click.outside="open = false" @keydown.escape="open = false" class="relative">
                        <input type="hidden" name="subject_id" x-model="form.subject_id">
                        <button
                            type="button"
                            id="subject_id"
                            :aria-invalid="isMarked('subject') ? 'true' : null"
                            :aria-describedby="isMarked('subject') ? 'builderSubjectError' : null"
                            @click="if (selectedGradeIds().length) { open = !open; if (open) $nextTick(() => $refs.subjSearch?.focus()) }"
                            :disabled="selectedGradeIds().length === 0 && ! hasGradeOther()"
                            class="flex h-11 w-full items-center justify-between gap-2 rounded-xl border border-gray-200 bg-white px-3 text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-400 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:disabled:bg-gray-950"
                        >
                            <span class="flex min-w-0 items-center gap-2">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon name="book-open" class="h-3.5 w-3.5" /></span>
                                <span class="truncate" x-text="(availableSubjects().find(s => String(s.id) === String(form.subject_id)) || {}).name || ((selectedGradeIds().length || hasGradeOther()) ? @js(__('games.select_subject')) : @js(__('games.select_grade_first'))))"></span>
                            </span>
                            <x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-400" />
                        </button>

                        <div x-show="open" x-cloak x-transition.opacity class="absolute inset-x-0 top-full z-30 mt-2 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-theme-xl dark:border-gray-700 dark:bg-gray-900">
                            <div class="border-b border-gray-100 p-2 dark:border-gray-800">
                                <div class="flex items-center gap-2 rounded-lg border border-gray-200 px-2.5 dark:border-gray-700">
                                    <x-menu.icon name="search" class="h-4 w-4 shrink-0 text-gray-400" />
                                    <input x-ref="subjSearch" x-model="q" type="text" @keydown.enter.prevent="const first = availableSubjects().find(s => !q.trim() || String(s.name).toLowerCase().includes(q.trim().toLowerCase())); if (first) { form.subject_id = first.id; markFieldTouched('subject'); open = false; q = '' }" placeholder="{{ __('search.submit') }}" class="h-10 w-full bg-transparent text-base sm:text-sm text-gray-800 outline-none placeholder:text-gray-400 dark:text-white/90">
                                </div>
                            </div>
                            <div class="max-h-64 overflow-y-auto p-1">
                                <template x-for="subject in availableSubjects().filter(s => !q.trim() || String(s.name).toLowerCase().includes(q.trim().toLowerCase()))" :key="subject.id">
                                    <button
                                        type="button"
                                        @click="form.subject_id = subject.id; markFieldTouched('subject'); open = false; q = ''"
                                        class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm transition hover:bg-gray-50 dark:hover:bg-white/5"
                                        :class="String(form.subject_id) === String(subject.id) ? 'bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-200' : 'text-gray-700 dark:text-gray-200'"
                                    >
                                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon name="book-open" class="h-4 w-4" /></span>
                                        <span class="min-w-0 flex-1 truncate" x-text="subject.name"></span>
                                        <x-menu.icon name="check" class="h-4 w-4 shrink-0 text-brand-500" x-show="String(form.subject_id) === String(subject.id)" />
                                    </button>
                                </template>
                                <div x-show="availableSubjects().filter(s => !q.trim() || String(s.name).toLowerCase().includes(q.trim().toLowerCase())).length === 0" class="px-3 py-6 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('search.empty_title') }}</div>
                            </div>
                        </div>
                    </div>
                    <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="selectedGradeIds().length > 0 && realAvailableSubjects().length === 0" x-cloak>{{ __('games.no_subjects_for_grade') }}</p>
                    <p id="builderSubjectError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowFieldError('subject') && subjectError()" x-text="subjectError()" x-cloak></p>
                </div>

                <div class="builder-anchor" data-builder-field="visibility" x-effect="if (pairs.length < {{ $publicMin }} && form.visibility === 'public') form.visibility = 'private'">
                    <div class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" />
                        {{ __('games.fields.visibility') }}
                    </div>
                    <input type="hidden" name="visibility" x-model="form.visibility">
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" @click="form.visibility = 'public'; persistDraft()" :disabled="pairs.length < {{ $publicMin }}" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50" :class="form.visibility === 'public' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                            {{ __('games.public_label') }}
                        </button>
                        <button type="button" @click="form.visibility = 'private'; persistDraft()" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition" :class="form.visibility === 'private' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                            {{ __('games.private_label') }}
                        </button>
                    </div>
                    <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="pairs.length >= {{ $publicMin }}">{{ __('games.visibility_hint') }}</p>
                    <p class="mt-2 text-xs leading-5 text-amber-600 dark:text-amber-400" x-show="pairs.length < {{ $publicMin }}" x-cloak>{{ __('games.public_requires_min', ['min' => $publicMin]) }}</p>
                </div>
                </div>
            </div>
    </x-games.builder-panel>

    <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
        <div class="builder-anchor border-b border-gray-100 px-5 py-4 dark:border-gray-800" data-builder-field="pairs" tabindex="-1" :data-invalid="isMarked('pairs') ? 'true' : null" :aria-describedby="isMarked('pairs') ? 'builderPairsError' : null">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <h2 data-builder-label class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('games.match_pairs.show_title') }}</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('games.min_max_hint', ['min' => $limits['min'], 'max' => $limits['max']]) }}</p>
                </div>
                <button type="button" @click="addPair()" :disabled="pairs.length >= max" class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500 dark:disabled:bg-gray-700 dark:disabled:text-gray-400">
                    <x-menu.icon name="plus" class="h-4 w-4" />
                    {{ __('games.match_pairs.builder.add_pair') }}
                </button>
            </div>
            <p id="builderPairsError" class="mt-3 text-xs text-error-600 dark:text-error-300" x-show="pairsError()" x-text="pairsError()" x-cloak></p>
        </div>

        <div class="space-y-3 p-3 sm:space-y-4 sm:p-4 md:p-5">
            <template x-for="(pair, index) in pairs" :key="pair.id">
                <article class="builder-anchor rounded-2xl border border-gray-200 bg-white p-3 shadow-theme-xs sm:p-4 dark:border-gray-800 dark:bg-white/[0.03]" :data-builder-item="pair.id" tabindex="-1" :data-invalid="isPairMarked(pair) ? 'true' : null">
                    <input type="hidden" :name="pairField(index, 'id')" :value="pair.persistedId">

                    <div class="mb-2 flex items-center justify-between gap-2 sm:mb-3">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex h-10 w-10 items-center justify-center rounded-2xl bg-brand-50 text-sm font-semibold text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20" x-text="index + 1"></span>
                            <div>
                                <div class="text-sm font-semibold text-gray-800 dark:text-white/90">{{ __('games.match_pairs.builder.pair') }}</div>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('games.match_pairs.builder.preview_help') }}</p>
                            </div>
                        </div>
                        <button type="button" @click="removePair(index)" :disabled="pairs.length <= min" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-gray-400 transition hover:bg-error-50 hover:text-error-600 disabled:cursor-not-allowed disabled:opacity-40 dark:hover:bg-error-500/10 dark:hover:text-error-300" aria-label="{{ __('games.match_pairs.builder.remove_pair') }}">
                            <x-menu.icon name="trash-can" class="h-4 w-4" />
                        </button>
                    </div>

                    <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
                        <section class="min-w-0 sm:rounded-2xl sm:border sm:border-gray-200 sm:bg-gray-50/70 sm:p-4 sm:dark:border-gray-700 sm:dark:bg-white/[0.04]">
                            <input type="hidden" :name="pairField(index, 'left_type')" x-model="pair.left_type">
                            <input type="hidden" :name="sideExistingMediaField(index, pair, 'left')" :value="sideExistingMediaValue(pair, 'left')">
                            <input type="hidden" :name="sideTempMediaField(index, pair, 'left')" :value="sideTempMediaValue(pair, 'left')">
                            <input type="hidden" :name="pairField(index, 'left_remove_image')" :value="pair.left_remove_image ? 1 : 0">

                            <div class="flex items-start justify-between gap-2 sm:flex-wrap sm:gap-3">
                                <div class="min-w-0">
                                    <div class="text-sm font-semibold text-gray-800 dark:text-white/90">{{ __('games.match_pairs.builder.side_a') }}</div>
                                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('games.match_pairs.left_side') }}</div>
                                </div>
                                <div class="inline-flex shrink-0 gap-1 rounded-xl bg-white p-1 ring-1 ring-gray-200 sm:gap-2 dark:bg-gray-900 dark:ring-gray-700">
                                    <button type="button" @click="setSideType(pair, 'left', 'text')" class="min-h-10 rounded-lg px-2.5 text-sm font-semibold transition sm:px-3 sm:text-xs" :class="pair.left_type === 'text' ? 'bg-brand-500 text-white shadow-theme-xs' : 'text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5'">{{ __('games.match_pairs.builder.text') }}</button>
                                    <button type="button" @click="setSideType(pair, 'left', 'image')" class="min-h-10 rounded-lg px-2.5 text-sm font-semibold transition sm:px-3 sm:text-xs" :class="pair.left_type === 'image' ? 'bg-brand-500 text-white shadow-theme-xs' : 'text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5'">{{ __('games.match_pairs.builder.image') }}</button>
                                </div>
                            </div>

                            <div class="mt-3 sm:mt-4" x-show="pair.left_type === 'text'">
                                <div data-fx-field>
                                    <textarea :name="pairField(index, 'left_text')" x-model="pair.left_text" @blur="markPairTouched(pair, 'left_text')" rows="2" maxlength="1000" data-builder-side="left_text" :aria-invalid="isMarked(pairErrorKey(pair, 'left_text')) ? 'true' : null" :aria-describedby="isMarked(pairErrorKey(pair, 'left_text')) ? `p-${pair.id}-left-text-error` : null" class="block max-h-64 min-h-20 w-full resize-none rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-base leading-6 text-gray-800 outline-hidden transition field-sizing-content placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 sm:min-h-24 sm:resize-y sm:px-4 sm:py-3 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('games.match_pairs.builder.text_placeholder_a') }}"></textarea>
                                    <div class="mt-2 flex flex-wrap items-center gap-2">
                                        <x-games.fx-button class="fx-open ms-auto shrink-0" />
                                    </div>
                                </div>
                                <p :id="`p-${pair.id}-left-text-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="pairTextError(pair, 'left')" x-text="pairTextError(pair, 'left')" x-cloak></p>
                            </div>

                            <div class="mt-3 space-y-3 sm:mt-4" x-show="pair.left_type === 'image'">
                                <label
                                    class="group relative flex h-32 cursor-pointer overflow-hidden rounded-2xl border transition sm:h-40 has-[input:focus-visible]:border-brand-400 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20"
                                    :class="sideHasImage(pair, 'left')
                                        ? 'border-gray-200 bg-white shadow-theme-xs dark:border-gray-700 dark:bg-white/[0.04]'
                                        : 'border-dashed border-brand-200 bg-gradient-to-br from-white to-brand-50/70 text-gray-600 hover:border-brand-300 hover:text-brand-600 dark:border-gray-700 dark:bg-none dark:bg-white/[0.03] dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300'"
                                >
                                    <input type="file" data-builder-side="left_image" :aria-invalid="isMarked(pairErrorKey(pair, 'left_image')) ? 'true' : null" :aria-describedby="isMarked(pairErrorKey(pair, 'left_image')) ? `p-${pair.id}-left-image-error` : null" accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="sr-only" :aria-label="sideHasImage(pair, 'left') ? @js(__('games.builder.replace_image')) : @js(__('games.match_pairs.fields.left_image'))" @change="uploadSideImage(pair, 'left', $event)">
                                    <template x-if="sideHasImage(pair, 'left')">
                                        <div class="relative h-full w-full">
                                            <img :src="pair.left_imagePreviewUrl" :alt="pair.left_imageName || @js(__('games.match_pairs.fields.left_image'))" class="h-full w-full object-cover">
                                            <div class="absolute inset-x-0 bottom-0 bg-linear-to-t from-gray-950/80 via-gray-950/10 to-transparent px-3 py-3 text-white">
                                                <div class="truncate text-xs font-semibold" x-text="sideImageStatusLabel(pair, 'left')"></div>
                                            </div>
                                            <div class="absolute right-2 top-2 flex items-center gap-2">
                                                <button type="button" class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-white/95 text-gray-700 shadow-theme-xs transition hover:bg-white" :aria-label="@js(__('games.builder.preview_image'))" :title="@js(__('games.builder.preview_image'))" @click.stop.prevent="openPreview(pair.left_imagePreviewUrl, pair.left_imageName)" x-show="pair.left_imagePreviewUrl">
                                                    <x-menu.icon name="eye" class="h-4 w-4" />
                                                </button>
                                                <button type="button" class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-error-500/90 text-white shadow-theme-xs transition hover:bg-error-500" :aria-label="@js(__('games.builder.clear_image'))" :title="@js(__('games.builder.clear_image'))" @click.stop.prevent="clearSideImage(pair, 'left')">
                                                    <x-menu.icon name="trash-can" class="h-4 w-4" />
                                                </button>
                                            </div>
                                        </div>
                                    </template>

                                    <template x-if="!sideHasImage(pair, 'left')">
                                        <span class="flex h-full w-full flex-col items-center justify-center gap-3 px-4 py-5 text-center text-sm font-medium">
                                            <span class="flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-50 text-brand-500 shadow-theme-xs dark:bg-gray-900">
                                                <x-menu.icon name="upload" class="h-5 w-5" />
                                            </span>
                                            <span>{{ __('games.match_pairs.fields.left_image') }}</span>
                                        </span>
                                    </template>
                                </label>
                                <p class="text-xs text-error-600 dark:text-error-300" x-show="pair.left_imageError" x-text="pair.left_imageError" x-cloak></p>
                                <p :id="`p-${pair.id}-left-image-error`" class="text-xs text-error-600 dark:text-error-300" x-show="pairImageError(pair, 'left')" x-text="pairImageError(pair, 'left')" x-cloak></p>
                            </div>
                        </section>

                        <section class="min-w-0 sm:rounded-2xl sm:border sm:border-gray-200 sm:bg-gray-50/70 sm:p-4 sm:dark:border-gray-700 sm:dark:bg-white/[0.04]">
                            <input type="hidden" :name="pairField(index, 'right_type')" x-model="pair.right_type">
                            <input type="hidden" :name="sideExistingMediaField(index, pair, 'right')" :value="sideExistingMediaValue(pair, 'right')">
                            <input type="hidden" :name="sideTempMediaField(index, pair, 'right')" :value="sideTempMediaValue(pair, 'right')">
                            <input type="hidden" :name="pairField(index, 'right_remove_image')" :value="pair.right_remove_image ? 1 : 0">

                            <div class="flex items-start justify-between gap-2 sm:flex-wrap sm:gap-3">
                                <div class="min-w-0">
                                    <div class="text-sm font-semibold text-gray-800 dark:text-white/90">{{ __('games.match_pairs.builder.side_b') }}</div>
                                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('games.match_pairs.right_side') }}</div>
                                </div>
                                <div class="inline-flex shrink-0 gap-1 rounded-xl bg-white p-1 ring-1 ring-gray-200 sm:gap-2 dark:bg-gray-900 dark:ring-gray-700">
                                    <button type="button" @click="setSideType(pair, 'right', 'text')" class="min-h-10 rounded-lg px-2.5 text-sm font-semibold transition sm:px-3 sm:text-xs" :class="pair.right_type === 'text' ? 'bg-brand-500 text-white shadow-theme-xs' : 'text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5'">{{ __('games.match_pairs.builder.text') }}</button>
                                    <button type="button" @click="setSideType(pair, 'right', 'image')" class="min-h-10 rounded-lg px-2.5 text-sm font-semibold transition sm:px-3 sm:text-xs" :class="pair.right_type === 'image' ? 'bg-brand-500 text-white shadow-theme-xs' : 'text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5'">{{ __('games.match_pairs.builder.image') }}</button>
                                </div>
                            </div>

                            <div class="mt-3 sm:mt-4" x-show="pair.right_type === 'text'">
                                <div data-fx-field>
                                    <textarea :name="pairField(index, 'right_text')" x-model="pair.right_text" @blur="markPairTouched(pair, 'right_text')" rows="2" maxlength="1000" data-builder-side="right_text" :aria-invalid="isMarked(pairErrorKey(pair, 'right_text')) ? 'true' : null" :aria-describedby="isMarked(pairErrorKey(pair, 'right_text')) ? `p-${pair.id}-right-text-error` : null" class="block max-h-64 min-h-20 w-full resize-none rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-base leading-6 text-gray-800 outline-hidden transition field-sizing-content placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 sm:min-h-24 sm:resize-y sm:px-4 sm:py-3 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('games.match_pairs.builder.text_placeholder_b') }}"></textarea>
                                    <div class="mt-2 flex flex-wrap items-center gap-2">
                                        <x-games.fx-button class="fx-open ms-auto shrink-0" />
                                    </div>
                                </div>
                                <p :id="`p-${pair.id}-right-text-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="pairTextError(pair, 'right')" x-text="pairTextError(pair, 'right')" x-cloak></p>
                            </div>

                            <div class="mt-3 space-y-3 sm:mt-4" x-show="pair.right_type === 'image'">
                                <label
                                    class="group relative flex h-32 cursor-pointer overflow-hidden rounded-2xl border transition sm:h-40 has-[input:focus-visible]:border-brand-400 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20"
                                    :class="sideHasImage(pair, 'right')
                                        ? 'border-gray-200 bg-white shadow-theme-xs dark:border-gray-700 dark:bg-white/[0.04]'
                                        : 'border-dashed border-brand-200 bg-gradient-to-br from-white to-brand-50/70 text-gray-600 hover:border-brand-300 hover:text-brand-600 dark:border-gray-700 dark:bg-none dark:bg-white/[0.03] dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300'"
                                >
                                    <input type="file" data-builder-side="right_image" :aria-invalid="isMarked(pairErrorKey(pair, 'right_image')) ? 'true' : null" :aria-describedby="isMarked(pairErrorKey(pair, 'right_image')) ? `p-${pair.id}-right-image-error` : null" accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="sr-only" :aria-label="sideHasImage(pair, 'right') ? @js(__('games.builder.replace_image')) : @js(__('games.match_pairs.fields.right_image'))" @change="uploadSideImage(pair, 'right', $event)">
                                    <template x-if="sideHasImage(pair, 'right')">
                                        <div class="relative h-full w-full">
                                            <img :src="pair.right_imagePreviewUrl" :alt="pair.right_imageName || @js(__('games.match_pairs.fields.right_image'))" class="h-full w-full object-cover">
                                            <div class="absolute inset-x-0 bottom-0 bg-linear-to-t from-gray-950/80 via-gray-950/10 to-transparent px-3 py-3 text-white">
                                                <div class="truncate text-xs font-semibold" x-text="sideImageStatusLabel(pair, 'right')"></div>
                                            </div>
                                            <div class="absolute right-2 top-2 flex items-center gap-2">
                                                <button type="button" class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-white/95 text-gray-700 shadow-theme-xs transition hover:bg-white" :aria-label="@js(__('games.builder.preview_image'))" :title="@js(__('games.builder.preview_image'))" @click.stop.prevent="openPreview(pair.right_imagePreviewUrl, pair.right_imageName)" x-show="pair.right_imagePreviewUrl">
                                                    <x-menu.icon name="eye" class="h-4 w-4" />
                                                </button>
                                                <button type="button" class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-error-500/90 text-white shadow-theme-xs transition hover:bg-error-500" :aria-label="@js(__('games.builder.clear_image'))" :title="@js(__('games.builder.clear_image'))" @click.stop.prevent="clearSideImage(pair, 'right')">
                                                    <x-menu.icon name="trash-can" class="h-4 w-4" />
                                                </button>
                                            </div>
                                        </div>
                                    </template>

                                    <template x-if="!sideHasImage(pair, 'right')">
                                        <span class="flex h-full w-full flex-col items-center justify-center gap-3 px-4 py-5 text-center text-sm font-medium">
                                            <span class="flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-50 text-brand-500 shadow-theme-xs dark:bg-gray-900">
                                                <x-menu.icon name="upload" class="h-5 w-5" />
                                            </span>
                                            <span>{{ __('games.match_pairs.fields.right_image') }}</span>
                                        </span>
                                    </template>
                                </label>
                                <p class="text-xs text-error-600 dark:text-error-300" x-show="pair.right_imageError" x-text="pair.right_imageError" x-cloak></p>
                                <p :id="`p-${pair.id}-right-image-error`" class="text-xs text-error-600 dark:text-error-300" x-show="pairImageError(pair, 'right')" x-text="pairImageError(pair, 'right')" x-cloak></p>
                            </div>
                        </section>
                    </div>
                </article>
            </template>

            <button
                type="button"
                @click="addPair()"
                :disabled="pairs.length >= max"
                class="flex min-h-[54px] w-full items-center justify-center gap-2 rounded-2xl border border-dashed border-gray-300 bg-white px-4 py-3 text-sm font-medium text-gray-600 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300"
            >
                <x-menu.icon name="plus" class="h-4 w-4" />
                {{ __('games.match_pairs.builder.add_pair') }}
            </button>
        </div>
    </section>

    <x-games.builder-footer>
        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="inline-flex items-center gap-2 rounded-full bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">
                        <x-menu.icon name="check" class="h-4 w-4 text-brand-500" />
                        <span x-text="activePairsCountLabel()"></span>
                    </div>
                    <div class="inline-flex items-center gap-2 rounded-full bg-brand-50 px-3 py-1.5 text-xs font-medium text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20" x-show="savedLabel" x-cloak>
                        <x-menu.icon name="check" class="h-4 w-4" />
                        <span x-text="savedLabel"></span>
                    </div>
                </div>
            </div>

            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center">
                @if ($secondaryType === 'link' && $secondaryHref)
                    <a
                        href="{{ $secondaryHref }}"
                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                    >
                        @if ($secondaryIcon)
                            <x-menu.icon :name="$secondaryIcon" class="h-4 w-4" />
                        @endif
                        {{ $secondaryLabel ?? __('common.cancel') }}
                    </a>
                @else
                    {{-- Nothing entered yet → return to the hub; once there is content → clear the draft. --}}
                    @if (! empty($secondaryBackHref))
                        <a
                            href="{{ $secondaryBackHref }}"
                            x-show="!hasSeedContent()"
                            x-cloak
                            class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                        >
                            <x-menu.icon name="chevron-left" class="h-4 w-4" />
                            {{ $secondaryBackLabel ?? __('games.back_to_hub') }}
                        </a>
                    @endif

                    <button
                        type="button"
                        x-show="hasSeedContent()"
                        x-cloak
                        @if ($secondaryClick)
                            x-on:click="{{ $secondaryClick }}"
                        @endif
                        class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                    >
                        @if ($secondaryIcon)
                            <x-menu.icon :name="$secondaryIcon" class="h-4 w-4" />
                        @endif
                        {{ $secondaryLabel ?? __('games.clear_short') }}
                    </button>
                @endif

                <button type="submit" :disabled="isSaving()" :aria-busy="isSaving() ? 'true' : 'false'" class="inline-flex min-w-[220px] items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500 disabled:shadow-none dark:disabled:bg-gray-700 dark:disabled:text-gray-400">
                    <span x-show="isSaving()" style="display: none" class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true"></span>
                    <x-menu.icon name="check" class="h-4 w-4" x-show="!isSaving()" />
                    <span x-text="isSaving() ? @js(__('games.builder.saving')) : @js($submitLabel)">{{ $submitLabel }}</span>
                </button>
            </div>
        </div>
    </x-games.builder-footer>
</form>
