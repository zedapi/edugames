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

    @php $publicMin = app(\App\Services\Games\GameContentService::class)->publicMinItems((string) $gameKey); @endphp
    <x-games.builder-panel
        body-class="space-y-4 p-3 sm:space-y-5 sm:p-5"
    >
            @if (filled($panelIntro ?? null))
                <p class="max-w-3xl break-words text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $panelIntro }}</p>
            @endif

            {{-- Top: title + description on the left; grade + cover beside them on the right. --}}
            <div class="grid grid-cols-1 gap-4 sm:gap-5 xl:grid-cols-[minmax(0,1.15fr)_minmax(320px,0.85fr)]">
                <div class="min-w-0 space-y-4 sm:space-y-5">
                    <div class="builder-anchor" data-builder-field="title" :data-invalid="isMarked('title') ? 'true' : null">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label for="title" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('games.fields.title') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(form.title || '').length + '/150'"></span>
                        </div>
                        <input id="title" name="title" x-model="form.title" @blur="markFieldTouched('title')" maxlength="150" required :aria-invalid="isMarked('title') ? 'true' : null" :aria-describedby="isMarked('title') ? 'builderTitleError' : null" data-builder-control class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('games.placeholders.title') }}">
                        <p id="builderTitleError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowFieldError('title') && (titleError() || titleMaxError())" x-text="titleError() || titleMaxError()" x-cloak></p>
                    </div>

                    <div class="builder-anchor" data-builder-field="description" :data-invalid="isMarked('description') ? 'true' : null">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label for="description" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('games.fields.description') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(form.description || '').length + '/300'"></span>
                        </div>
                        <textarea id="description" name="description" x-model="form.description" @blur="markFieldTouched('description')" rows="4" maxlength="300" required :aria-invalid="isMarked('description') ? 'true' : null" :aria-describedby="isMarked('description') ? 'builderDescriptionError' : null" data-builder-control class="w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('games.placeholders.description') }}"></textarea>
                        <p id="builderDescriptionError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowFieldError('description') && (descriptionError() || descriptionMaxError())" x-text="descriptionError() || descriptionMaxError()" x-cloak></p>
                    </div>
                </div>

                <div class="min-w-0 space-y-4 sm:space-y-5">
                    <div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="builderGradeLabel" :data-invalid="isMarked('grade') ? 'true' : null" :aria-describedby="isMarked('grade') ? 'builderGradeError' : null">
                        <div id="builderGradeLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.grade') }}<span class="text-error-500">*</span></span>
                        </div>
                        <input type="hidden" name="grade_id" :value="primaryGradeId()">
                        <template x-for="gradeId in selectedGradeIds()" :key="`grade-${gradeId}`">
                            <input type="hidden" name="grade_ids[]" :value="gradeId">
                        </template>
                        {{-- The dialog teleports its body out of the form, so the value
                             is mirrored into this input, which stays inside it. --}}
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
            <div class="grid grid-cols-1 gap-4 sm:gap-5 md:grid-cols-2 xl:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,1fr)]">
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
                    <input type="hidden" name="subject_id" x-model="form.subject_id">
                    {{-- The label is resolved here rather than inline on the component:
                         a Blade directive with quoted arguments inside a component
                         attribute is escaped on expansion, which breaks Livewire's
                         morph-aware Blade compilation. --}}
                    <div
                        x-data="{
                            subjectTriggerLabel() {
                                const selected = this.availableSubjects().find((s) => String(s.id) === String(this.form.subject_id));

                                if (selected) {
                                    return selected.name;
                                }

                                return this.selectedGradeIds().length || this.hasGradeOther()
                                    ? @js(__('games.select_subject'))
                                    : @js(__('games.select_grade_first'));
                            },
                        }"
                    >
                        <x-games.searchable-select
                            options="availableSubjects()"
                            option-key="option.id"
                            option-value="option.id"
                            option-label="option.name"
                            selected="form.subject_id"
                            on-select="form.subject_id = option.id; markFieldTouched('subject')"
                            trigger-label="subjectTriggerLabel()"
                            disabled="selectedGradeIds().length === 0 && ! hasGradeOther()"
                            icon="book-open"
                            trigger-id="subject_id"
                            invalid="isMarked('subject')"
                            error-id="builderSubjectError"
                        />
                    </div>
                    <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="selectedGradeIds().length > 0 && realAvailableSubjects().length === 0" x-cloak>{{ __('games.no_subjects_for_grade') }}</p>
                    <p id="builderSubjectError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowFieldError('subject') && (subjectError() || subjectGradeError())" x-text="subjectError() || subjectGradeError()" x-cloak></p>
                </div>

                <div class="builder-anchor" data-builder-field="visibility" x-effect="if (questions.length < {{ $publicMin }} && form.visibility === 'public') form.visibility = 'private'">
                    <div class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" />
                        {{ __('games.fields.visibility') }}
                    </div>
                    <input type="hidden" name="visibility" x-model="form.visibility">
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" @click="form.visibility = 'public'; persistDraft()" :disabled="questions.length < {{ $publicMin }}" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50" :class="form.visibility === 'public' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                            {{ __('games.public_label') }}
                        </button>
                        <button type="button" @click="form.visibility = 'private'; persistDraft()" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition" :class="form.visibility === 'private' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                            {{ __('games.private_label') }}
                        </button>
                    </div>
                    <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="questions.length >= {{ $publicMin }}">{{ __('games.visibility_hint') }}</p>
                    <p class="mt-2 text-xs leading-5 text-amber-600 dark:text-amber-400" x-show="questions.length < {{ $publicMin }}" x-cloak>{{ __('games.public_requires_min', ['min' => $publicMin]) }}</p>
                </div>
                </div>
    </x-games.builder-panel>

    <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
        <div class="builder-anchor border-b border-gray-100 px-5 py-4 dark:border-gray-800" data-builder-field="questions" tabindex="-1" :data-invalid="isMarked('questions') ? 'true' : null" :aria-describedby="isMarked('questions') ? 'builderQuestionsError' : null">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <h2 data-builder-label class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('games.fields.questions') }}</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('games.min_max_hint', ['min' => $limits['min'], 'max' => $limits['max']]) }}</p>
                    {{-- The builder opens with one slot (O-370), so the save floor is
                         stated as progress from the first row onward. --}}
                    <p class="mt-1 text-sm font-medium text-gray-600 dark:text-gray-300" x-text="@js(__('games.questions_progress', ['count' => ':count', 'min' => $limits['min']])).replace(':count', String(effectiveQuestions().length))"></p>
                    <p id="builderQuestionsError" class="mt-1 text-xs text-error-600 dark:text-error-300" x-show="isMarked('questions')" x-text="collectErrors().find((entry) => entry.key === 'questions')?.message || ''" x-cloak></p>
                </div>
                <div class="inline-flex items-center gap-2 self-start rounded-full bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">
                    <x-menu.icon name="game" class="h-4 w-4 text-brand-500" />
                    <span x-text="activeType === 'yes_no' ? @js(__('games.tabs.yes_no')) : @js(__('games.tabs.test'))"></span>
                </div>
            </div>

            {{-- A true/false set is boolean-only and an odd-one-out set is test-only, so
                 both drop the type switch; every other game key keeps the shared tab bar. --}}
            <div class="mt-4 flex gap-2 overflow-x-auto rounded-xl bg-gray-100 p-1 dark:bg-white/5" x-show="! booleanOnly() && ! testOnly()" x-cloak>
                <button type="button" @click="setActiveType('test')" class="inline-flex min-h-10 shrink-0 items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium transition" :class="activeType === 'test' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-white'">
                    <x-menu.icon name="article" class="h-4 w-4" />
                    {{ __('games.tabs.test') }}
                </button>
                <button type="button" @click="setActiveType('yes_no')" class="inline-flex min-h-10 shrink-0 items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium transition" :class="activeType === 'yes_no' ? 'bg-white text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white' : 'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-white'">
                    <x-menu.icon name="check" class="h-4 w-4" />
                    {{ __('games.tabs.yes_no') }}
                </button>
            </div>
        </div>

        <div class="space-y-3 p-3 sm:space-y-4 sm:p-4 md:p-5">
            {{-- Legacy multiple-choice items in a true/false set are never silently
                 dropped or rewritten: they are listed here and the teacher decides. --}}
            <div
                x-show="legacyTestQuestions().length > 0"
                x-cloak
                data-builder-field="legacy"
                tabindex="-1"
                class="builder-anchor rounded-2xl border border-amber-300 bg-amber-50 p-4 dark:border-amber-500/30 dark:bg-amber-500/10"
            >
                <div class="flex items-start gap-3">
                    <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0 text-amber-600 dark:text-amber-300" />
                    <div class="min-w-0">
                        <h3 class="text-sm font-semibold text-amber-900 dark:text-amber-100">{{ __('games.builder.legacy_test_title') }}</h3>
                        <p class="mt-1 text-sm text-amber-800 dark:text-amber-200" x-text="@js(__('games.builder.legacy_test_text', ['count' => '__COUNT__'])).replace('__COUNT__', legacyTestQuestions().length)"></p>
                    </div>
                </div>

                <ul class="mt-3 space-y-2">
                    <template x-for="legacy in legacyTestQuestions()" :key="`legacy-${legacy.id}`">
                        <li class="flex flex-wrap items-center gap-2 rounded-xl border border-amber-200 bg-white px-3 py-2 dark:border-amber-500/20 dark:bg-gray-900">
                            <span class="min-w-0 flex-1 truncate text-sm text-gray-700 dark:text-gray-200" x-text="legacy.prompt || @js(__('games.builder.question'))"></span>
                            <button type="button" @click="convertLegacyTestQuestion(legacy)" class="inline-flex min-h-10 items-center gap-1.5 rounded-lg border border-brand-200 bg-brand-50 px-3 py-2 text-xs font-medium text-brand-700 transition hover:bg-brand-100 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-300">
                                <x-menu.icon name="refresh" class="h-3.5 w-3.5" />
                                {{ __('games.builder.legacy_test_convert') }}
                            </button>
                            <button type="button" @click="removeQuestion(questions.indexOf(legacy))" class="inline-flex min-h-10 items-center gap-1.5 rounded-lg border border-error-200 bg-error-50 px-3 py-2 text-xs font-medium text-error-700 transition hover:bg-error-100 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-300">
                                <x-menu.icon name="trash-can" class="h-3.5 w-3.5" />
                                {{ __('games.builder.remove_question') }}
                            </button>
                        </li>
                    </template>
                </ul>
            </div>

            <div
                x-show="!hasQuestionsForType()"
                x-cloak
                class="rounded-2xl border border-dashed border-gray-300 bg-white/70 px-5 py-10 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-white/[0.02] dark:text-gray-400"
            >
                {{ __('games.builder.add_question') }}
            </div>

            <template x-for="(question, index) in questions" :key="question.id">
                <template x-if="question.type === activeType">
                    <article class="builder-anchor rounded-2xl border border-gray-200 bg-white p-3 shadow-theme-xs sm:p-4 dark:border-gray-800 dark:bg-white/[0.03]" :data-builder-item="question.id" tabindex="-1" :data-invalid="isQuestionMarked(question) ? 'true' : null">
                        <input type="hidden" :name="questionField(index, 'id')" :value="questionIdValue(question)">
                        <input type="hidden" :name="questionField(index, 'type')" x-model="question.type">
                        <input type="hidden" :name="questionField(index, questionExistingMediaField(question))" :value="questionExistingMediaValue(question)">
                        <input type="hidden" :name="questionField(index, questionTempMediaField(question))" :value="questionTempMediaValue(question)">
                        <input type="hidden" :name="questionField(index, 'remove_image')" :value="questionRemoveImageValue(question)">

                        <div class="mb-2 flex items-center justify-between gap-2 sm:mb-3">
                            <div class="text-sm font-semibold text-gray-500 dark:text-gray-400">
                                <span x-text="questionTitle(question, index)"></span>
                            </div>
                            <button
                                type="button"
                                @click="removeQuestion(index)"
                                :disabled="questions.length <= removeFloor"
                                class="inline-flex h-10 w-10 items-center justify-center rounded-lg text-gray-500 transition hover:bg-error-50 hover:text-error-600 disabled:cursor-not-allowed disabled:opacity-40 dark:text-gray-400 dark:hover:bg-error-500/10 dark:hover:text-error-300"
                                aria-label="{{ __('games.builder.remove_question') }}"
                            >
                                <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                            </button>
                        </div>

                        <div data-fx-field>
                            <textarea
                                :name="questionField(index, 'prompt')"
                                x-model="question.prompt"
                                @blur="markQuestionTouched(question, 'prompt')"
                                rows="2"
                                :aria-label="questionTitle(question, index)"
                                maxlength="1000"
                                data-builder-prompt
                                :aria-invalid="isMarked(questionErrorKey(question, 'prompt')) ? 'true' : null"
                                :aria-describedby="isMarked(questionErrorKey(question, 'prompt')) ? `q-${question.id}-prompt-error` : null"
                                class="block max-h-64 min-h-20 w-full resize-none rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-base leading-6 text-gray-800 outline-hidden transition field-sizing-content placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 sm:min-h-24 sm:resize-y sm:px-4 sm:py-3 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-gray-500"
                                placeholder="{{ __('games.builder.prompt_placeholder') }}"
                                required
                            ></textarea>

                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <img
                                    x-show="questionHasImage(question) && question.imagePreviewUrl"
                                    x-cloak
                                    :src="question.imagePreviewUrl"
                                    :alt="imagePreviewAlt(question, index)"
                                    class="h-10 w-10 shrink-0 rounded-lg border border-gray-200 bg-white object-cover sm:h-14 sm:w-14 dark:border-gray-700 dark:bg-gray-900"
                                >

                                <button
                                    type="button"
                                    x-show="questionHasImage(question) && question.imagePreviewUrl"
                                    x-cloak
                                    @click="openPreview(question.imagePreviewUrl, question.imageName)"
                                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-600 transition hover:border-brand-300 hover:text-brand-600 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:text-brand-300"
                                    :aria-label="@js(__('games.builder.preview_image'))"
                                    :title="@js(__('games.builder.preview_image'))"
                                >
                                    <x-menu.icon name="eye" class="h-4 w-4" />
                                </button>

                                <button
                                    type="button"
                                    x-show="questionHasImage(question)"
                                    x-cloak
                                    @click="clearQuestionImage(question)"
                                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-error-200 text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10"
                                    :aria-label="@js(__('games.builder.clear_image'))"
                                    :title="@js(__('games.builder.clear_image'))"
                                >
                                    <x-menu.icon name="trash-can" class="h-4 w-4" />
                                </button>

                                @if ($imageReuseEnabled ?? false)
                                    <button
                                        type="button"
                                        x-show="canReuseImage(question)"
                                        x-cloak
                                        @click="openImageReuse(question)"
                                        aria-haspopup="dialog"
                                        class="inline-flex h-10 min-w-10 shrink-0 items-center justify-center gap-2 rounded-lg border border-gray-200 px-2.5 text-sm font-medium text-gray-600 transition hover:border-brand-300 hover:text-brand-600 sm:px-3 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:text-brand-300"
                                        title="{{ __('games.builder.reuse_image') }}"
                                    >
                                        <x-menu.icon name="copy" class="h-4 w-4" aria-hidden="true" />
                                        <span class="sr-only sm:not-sr-only">{{ __('games.builder.reuse_image') }}</span>
                                    </button>
                                @endif

                                <label class="relative inline-flex h-10 cursor-pointer items-center gap-2 rounded-lg border border-dashed border-gray-300 bg-white px-3 text-sm font-medium text-gray-600 transition hover:border-brand-300 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:text-brand-300 has-[input:focus-visible]:border-brand-400 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20">
                                    <x-menu.icon name="image" class="h-4 w-4" />
                                    <span :class="questionHasImage(question) && !question.imageUploading ? 'sr-only sm:not-sr-only' : ''" x-text="question.imageUploading
                                        ? labels.imageUploading
                                        : (questionHasImage(question) ? @js(__('games.builder.replace_image')) : @js(__('games.builder.upload_image')))">{{ __('games.builder.upload_image') }}</span>
                                    <input type="file" data-builder-image accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="sr-only" @change="uploadQuestionImage(question, $event)">
                                </label>

                                <x-games.fx-button class="fx-open ms-auto shrink-0" />

                                @if ($imageReuseEnabled ?? false)
                                    <p class="inline-flex w-full items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400" x-show="imageSharedCount(question) > 0" x-cloak>
                                        <x-menu.icon name="copy" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        <span x-text="@js(__('games.builder.image_shared_count', ['count' => '__COUNT__'])).replace('__COUNT__', imageSharedCount(question))"></span>
                                    </p>
                                @endif
                                <p class="w-full text-xs text-gray-500 dark:text-gray-400" role="status" x-show="question.imageProcessing" x-text="labels.imageProcessing" x-cloak></p>
                                <p class="w-full text-xs text-error-600 dark:text-error-300" x-show="question.imageError" x-text="question.imageError" x-cloak></p>
                            </div>
                        </div>
                        <p :id="`q-${question.id}-prompt-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowQuestionError(question, 'prompt') && questionPromptError(question)" x-text="questionPromptError(question)" x-cloak></p>

                        <div class="mt-3" x-show="question.type === 'test'">
                            <input type="hidden" :name="questionField(index, 'correct_option')" :value="question.correct_option">
                            <div class="grid grid-cols-1 gap-2 md:grid-cols-2 md:gap-3">
                                <template x-for="optionIndex in 4" :key="optionIndex">
                                    <div class="flex min-h-12 flex-wrap items-center gap-1 rounded-xl border px-1 transition" :class="optionCardClass(question, optionIndex - 1)" data-fx-field>
                                        <input type="hidden" :name="optionField(index, optionIndex - 1, 'is_correct')" :value="question.correct_option === optionIndex - 1 ? 1 : 0">
                                        <button
                                            type="button"
                                            data-builder-correct
                                            :aria-invalid="isMarked(questionErrorKey(question, 'correct')) ? 'true' : null"
                                            :aria-describedby="isMarked(questionErrorKey(question, 'correct')) ? `q-${question.id}-correct-error` : null"
                                            class="tap-target mx-2 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full border transition"
                                            :class="question.correct_option === optionIndex - 1 && optionSelectable(question, optionIndex - 1) ? 'border-success-500 bg-success-500 text-white' : 'border-gray-300 bg-white text-transparent dark:border-gray-600 dark:bg-gray-900'"
                                            @click="setCorrectOption(question, optionIndex - 1)"
                                            :aria-pressed="question.correct_option === optionIndex - 1 ? 'true' : 'false'"
                                            aria-label="{{ __('common.mark_correct') }}"
                                        >
                                            <x-menu.icon name="check" class="h-3.5 w-3.5" aria-hidden="true" />
                                        </button>
                                        <input
                                            type="text"
                                            :name="optionField(index, optionIndex - 1, 'text')"
                                            x-model="question.options[optionIndex - 1].text"
                                            @blur="markQuestionTouched(question, 'options')"
                                            :aria-label="optionPlaceholder(optionIndex - 1)"
                                            maxlength="500"
                                            enterkeyhint="next"
                                            :data-builder-option="optionIndex - 1"
                                            :aria-invalid="isMarked(questionErrorKey(question, 'options')) ? 'true' : null"
                                            :aria-describedby="isMarked(questionErrorKey(question, 'options')) ? `q-${question.id}-options-error` : null"
                                            class="h-10 min-w-0 flex-1 bg-transparent px-1 text-base text-current outline-hidden placeholder:text-gray-400 sm:text-sm"
                                            :placeholder="optionPlaceholder(optionIndex - 1, optionIndex > 2 && ! testOnly())"
                                            :disabled="question.type !== 'test'"
                                            :required="question.type === 'test' && (optionIndex <= 2 || testOnly()) && ! optionHasImage(question.options[optionIndex - 1])"
                                        >
                                        <x-games.fx-button class="fx-open shrink-0" x-show="question.type === 'test'" />
                                        <template x-if="testOnly()">
                                            <div class="flex w-full min-w-0 flex-wrap items-center gap-2 pb-2 ps-10 pe-1">
                                                <input type="hidden" :name="optionField(index, optionIndex - 1, 'temp_image_uuid')" :value="question.options[optionIndex - 1].temp_image_id || ''">
                                                <input type="hidden" :name="optionField(index, optionIndex - 1, 'existing_media_uuid')" :value="question.options[optionIndex - 1].existing_media_id || ''">
                                                <input type="hidden" :name="optionField(index, optionIndex - 1, 'remove_image')" :value="question.options[optionIndex - 1].remove_image ? 1 : 0">

                                                <button
                                                    type="button"
                                                    x-show="optionHasImage(question.options[optionIndex - 1]) && question.options[optionIndex - 1].imagePreviewUrl"
                                                    x-cloak
                                                    @click="openPreview(question.options[optionIndex - 1].imagePreviewUrl, question.options[optionIndex - 1].imageName)"
                                                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-gray-200 bg-white transition hover:border-brand-300 dark:border-gray-700 dark:bg-gray-900 dark:hover:border-brand-500/40"
                                                    :aria-label="@js(__('games.builder.preview_image'))"
                                                    :title="@js(__('games.builder.preview_image'))"
                                                >
                                                    <img :src="question.options[optionIndex - 1].imagePreviewUrl" alt="" class="h-full w-full object-cover">
                                                </button>

                                                <label class="relative inline-flex h-10 min-w-10 max-w-full cursor-pointer items-center justify-center gap-2 rounded-lg border border-dashed border-gray-300 bg-white px-2.5 text-sm font-medium text-gray-600 transition hover:border-brand-300 hover:text-brand-600 sm:px-3 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:text-brand-300 has-[input:focus-visible]:border-brand-400 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20">
                                                    <x-menu.icon name="image" class="h-4 w-4" aria-hidden="true" />
                                                    <span :class="optionHasImage(question.options[optionIndex - 1]) && ! question.options[optionIndex - 1].imageUploading ? 'sr-only sm:not-sr-only' : 'min-w-0 truncate'" x-text="question.options[optionIndex - 1].imageUploading
                                                        ? labels.imageUploading
                                                        : (optionHasImage(question.options[optionIndex - 1]) ? @js(__('games.builder.replace_image')) : @js(__('games.builder.upload_image')))">{{ __('games.builder.upload_image') }}</span>
                                                    <input
                                                        type="file"
                                                        accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}"
                                                        class="sr-only"
                                                        :aria-label="@js(__('games.builder.option_image', ['letter' => ':letter'])).replace(':letter', letters[optionIndex - 1])"
                                                        :disabled="question.options[optionIndex - 1].imageUploading"
                                                        @change="uploadOptionImage(question, question.options[optionIndex - 1], $event)"
                                                    >
                                                </label>

                                                <button
                                                    type="button"
                                                    x-show="optionHasImage(question.options[optionIndex - 1])"
                                                    x-cloak
                                                    @click="clearOptionImage(question, question.options[optionIndex - 1])"
                                                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-error-200 text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10"
                                                    :aria-label="@js(__('games.builder.remove_image'))"
                                                    :title="@js(__('games.builder.remove_image'))"
                                                >
                                                    <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                                                </button>

                                                <p class="w-full text-xs text-gray-500 dark:text-gray-400" role="status" x-show="question.options[optionIndex - 1].imageProcessing" x-text="labels.imageProcessing" x-cloak></p>
                                                <p class="w-full text-xs text-error-600 dark:text-error-300" x-show="question.options[optionIndex - 1].imageError" x-text="question.options[optionIndex - 1].imageError" x-cloak></p>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                            <p :id="`q-${question.id}-options-error`" class="mt-3 text-xs text-error-600 dark:text-error-300" x-show="shouldShowQuestionError(question, 'options') && questionOptionsError(question)" x-text="questionOptionsError(question)" x-cloak></p>
                            <p :id="`q-${question.id}-correct-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="shouldShowQuestionError(question, 'correct_option') && correctOptionError(question)" x-text="correctOptionError(question)" x-cloak></p>
                        </div>

                        <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2" x-show="question.type === 'yes_no'">
                            <input type="hidden" :name="questionField(index, 'correct_bool')" :value="questionCorrectBoolValue(question)" :disabled="question.type !== 'yes_no'">
                            <button type="button" data-builder-correct-bool :aria-invalid="isMarked(questionErrorKey(question, 'correct')) ? 'true' : null" :aria-describedby="isMarked(questionErrorKey(question, 'correct')) ? `q-${question.id}-correct-bool-error` : null" @click="setCorrectBool(question, true)" class="min-h-[46px] rounded-xl border px-4 text-sm font-semibold transition" :class="question.correct_bool === true && promptReady(question) ? 'border-success-400 bg-success-50 text-success-700 ring-3 ring-success-500/10 dark:bg-success-500/10 dark:text-success-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'" :disabled="!promptReady(question)">
                                {{ __('games.builder.true') }}
                            </button>
                            <button type="button" data-builder-correct-bool :aria-invalid="isMarked(questionErrorKey(question, 'correct')) ? 'true' : null" :aria-describedby="isMarked(questionErrorKey(question, 'correct')) ? `q-${question.id}-correct-bool-error` : null" @click="setCorrectBool(question, false)" class="min-h-[46px] rounded-xl border px-4 text-sm font-semibold transition" :class="question.correct_bool === false && promptReady(question) ? 'border-success-400 bg-success-50 text-success-700 ring-3 ring-success-500/10 dark:bg-success-500/10 dark:text-success-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'" :disabled="!promptReady(question)">
                                {{ __('games.builder.false') }}
                            </button>
                        </div>
                        <p :id="`q-${question.id}-correct-bool-error`" class="mt-3 text-xs text-error-600 dark:text-error-300" x-show="shouldShowQuestionError(question, 'correct_bool') && correctBoolError(question)" x-text="correctBoolError(question)" x-cloak></p>
                    </article>
                </template>
            </template>

            <template x-for="(question, index) in questions" :key="`hidden-${question.id}`">
                <template x-if="question.type !== activeType">
                    <div class="hidden">
                        <input type="hidden" :name="questionField(index, 'id')" :value="questionIdValue(question)">
                        <input type="hidden" :name="questionField(index, 'type')" :value="question.type">
                        <input type="hidden" :name="questionField(index, 'prompt')" :value="question.prompt">
                        <input type="hidden" :name="questionField(index, questionExistingMediaField(question))" :value="questionExistingMediaValue(question)">
                        <input type="hidden" :name="questionField(index, questionTempMediaField(question))" :value="questionTempMediaValue(question)">
                        <input type="hidden" :name="questionField(index, 'remove_image')" :value="questionRemoveImageValue(question)">
                        <input type="hidden" :name="questionField(index, 'correct_option')" :value="question.correct_option">
                        <input type="hidden" :name="questionField(index, 'correct_bool')" :value="questionCorrectBoolValue(question)">

                        <template x-for="(option, optionIndex) in question.options" :key="`${question.id}-hidden-${optionIndex}`">
                            <div>
                                <input type="hidden" :name="optionField(index, optionIndex, 'text')" :value="option.text">
                                <input type="hidden" :name="optionField(index, optionIndex, 'is_correct')" :value="option.is_correct ? 1 : 0">
                                <template x-if="testOnly()">
                                    <div>
                                        <input type="hidden" :name="optionField(index, optionIndex, 'temp_image_uuid')" :value="option.temp_image_id || ''">
                                        <input type="hidden" :name="optionField(index, optionIndex, 'existing_media_uuid')" :value="option.existing_media_id || ''">
                                        <input type="hidden" :name="optionField(index, optionIndex, 'remove_image')" :value="option.remove_image ? 1 : 0">
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </template>
            </template>

            <button
                type="button"
                @click="addQuestion()"
                :disabled="atQuestionLimit()"
                :aria-describedby="atQuestionLimit() ? 'gameContentQuestionLimit' : null"
                class="flex min-h-[54px] w-full items-center justify-center gap-2 rounded-2xl border border-dashed border-gray-300 bg-white px-4 py-3 text-sm font-medium text-gray-600 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300"
            >
                <x-menu.icon name="plus" class="h-4 w-4" />
                <span x-text="atQuestionLimit() ? labels.maxReached : @js(__('games.builder.add_question'))"></span>
            </button>

            <p
                id="gameContentQuestionLimit"
                class="mt-2 text-center text-xs font-medium text-warning-600 dark:text-warning-300"
                role="status"
                tabindex="-1"
                x-ref="questionLimitHint"
                x-show="atQuestionLimit() && questionLimitMessage()"
                x-text="questionLimitMessage()"
                x-cloak
            ></p>
        </div>
    </section>

    <x-games.builder-footer>
        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            <div>
                <div class="inline-flex items-center gap-2 rounded-full bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">
                    <x-menu.icon name="check" class="h-4 w-4 text-brand-500" />
                    <span x-text="activeQuestionsCountLabel()"></span>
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
