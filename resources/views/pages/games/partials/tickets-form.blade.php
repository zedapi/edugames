@php
    $httpMethod = $httpMethod ?? null;
    $cancelLabel = $cancelLabel ?? __('common.cancel');
    $existingCoverMediaId = (string) ($existingCoverMediaId ?? '');
    $maxQuestionsPerTicket = (int) ($builderBoot['maxQuestionsPerTicket'] ?? 5);

    // Content-set language is decoupled from the UI locale ($languages): a set may
    // be authored in any ISO 639-1 language, with the UI locales promoted to pills.
    $contentLanguages = \App\Support\ContentLanguages::all();
    $quickLanguages = \App\Support\ContentLanguages::quick();
    $quickLanguageCodes = \App\Support\ContentLanguages::quickCodes();
    $builderExtras = [
        'minQuestions' => (int) config('games.questions.min', 5),
        'languageCodes' => \App\Support\ContentLanguages::codes(),
        'serverErrors' => $errors->getMessages(),
        'labels' => [
            'titleRequired' => __('games.validation.title_required'),
            'titleMin' => __('games.validation.title_min'),
            'titleMax' => __('games.validation.title_max', ['max' => 150]),
            'descriptionMax' => __('games.validation.description_max', ['max' => 300]),
            'descriptionMin' => __('games.validation.description_min', ['min' => 20]),
            'descriptionRequired' => __('games.validation.description_required'),
            'languageRequired' => __('games.validation.language_required'),
            'gradeRequired' => __('games.validation.grade_required'),
            'subjectRequired' => __('games.validation.subject_required'),
            'subjectGrade' => __('games.validation.subject_grade'),
            'questionsMin' => __('games.validation.questions_min', ['min' => ':min']),
            'maxTickets' => __('tickets.validation.max_tickets', ['max' => ':max']),
            'maxQuestions' => __('tickets.validation.max_questions', ['ticket' => ':ticket', 'max' => ':max']),
            'ticketIncomplete' => __('tickets.validation.ticket_incomplete'),
            'questionRequired' => __('tickets.validation.question_required'),
            'questionMax' => __('tickets.validation.question_max', ['max' => ':max']),
            'answerRequired' => __('tickets.validation.answer_required'),
            'answerMax' => __('tickets.validation.answer_max', ['max' => ':max']),
            'imageUploading' => __('games.builder.image_uploading'),
        ],
    ];
@endphp

<form
    x-data="ticketsBuilder(@js($builderBoot), @js($builderExtras))"
    method="POST"
    action="{{ $formAction }}"@isset($editing) autocomplete="off"@endisset
    novalidate
    enctype="multipart/form-data"
    class="space-y-6"
    @submit="prepareForSubmit($event)"
    @keydown.enter="guardImplicitSubmit($event)"
    data-consent-yield
>
    @csrf
    @if ($httpMethod)
        @method($httpMethod)
    @endif

    <input type="hidden" name="game_key" value="{{ $gameKey }}">
    <input type="hidden" name="existing_cover_media_uuid" value="{{ $existingCoverMediaId }}">
    @isset($editing)
        <input type="hidden" name="cover_media_uuid" value="{{ $editing['coverMediaUuid'] }}" :value="removeCover ? '' : coverMediaUuid">
    @endisset
    <input type="hidden" name="remove_cover_image" :value="removeCover ? '1' : '0'">
    <input type="hidden" name="grade_id" :value="selectedGrades[0] || ''">
    <input type="hidden" name="visibility" :value="visibility">

    <template x-for="grade in selectedGrades" :key="grade">
        <input type="hidden" name="grade_ids[]" :value="grade">
    </template>
    <input type="hidden" name="grade_other" :value="gradeOtherLabel()">

    @include('pages.games.partials.edit-guard')

    {{-- Reactive submit payload: one flat, contiguous question list grouped by ticket order. --}}
    <template x-for="(entry, index) in flatQuestions" :key="entry.uid">
        <div class="hidden">
            <input type="hidden" :name="`questions[${index}][id]`" :value="entry.persistedId">
            <input type="hidden" :name="`questions[${index}][ticket]`" :value="entry.ticket">
            <input type="hidden" :name="`questions[${index}][question]`" :value="entry.question">
            <input type="hidden" :name="`questions[${index}][answer]`" :value="entry.answer">
            <input type="hidden" :name="`questions[${index}][existing_media_uuid]`" :value="entry.existingMediaUuid">
            <input type="hidden" :name="`questions[${index}][temp_image_uuid]`" :value="entry.tempMediaUuid">
            <input type="hidden" :name="`questions[${index}][remove_image]`" :value="entry.removeImage ? 1 : 0">
        </div>
    </template>

    @php $publicMin = \App\Services\Games\GameContentService::PUBLIC_MIN_ITEMS; @endphp
    <x-games.builder-panel
        body-class="space-y-4 p-3 sm:space-y-5 sm:p-5"
    >
        <div class="grid grid-cols-1 gap-4 sm:gap-5 xl:grid-cols-[minmax(0,1.15fr)_minmax(320px,0.85fr)]">
            <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                <div class="builder-anchor" data-builder-field="title" :data-invalid="isMarked('title') ? 'true' : null">
                    <div class="mb-1.5 flex items-center justify-between gap-2">
                        <label for="ticketsTitle" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.title') }}<span class="text-error-500">*</span></span>
                        </label>
                        <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(title || '').length + '/150'"></span>
                    </div>
                    <input id="ticketsTitle" name="title" x-model="title" maxlength="150" required :aria-invalid="isMarked('title') ? 'true' : null" :aria-describedby="isMarked('title') ? 'builderTitleError' : null" class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('tickets.placeholders.title') }}">
                    <p id="builderTitleError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && titleIssue()" x-text="titleIssue()" x-cloak></p>
                </div>

                <div class="builder-anchor" data-builder-field="description" :data-invalid="isMarked('description') ? 'true' : null">
                    <div class="mb-1.5 flex items-center justify-between gap-2">
                        <label for="ticketsDescription" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.description') }}<span class="text-error-500">*</span></span>
                        </label>
                        <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(description || '').length + '/300'"></span>
                    </div>
                    <textarea id="ticketsDescription" name="description" x-model="description" rows="4" maxlength="300" required :aria-invalid="isMarked('description') ? 'true' : null" :aria-describedby="isMarked('description') ? 'builderDescriptionError' : null" class="w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('tickets.placeholders.description') }}"></textarea>
                    <p id="builderDescriptionError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && descriptionIssue()" x-text="descriptionIssue()" x-cloak></p>
                </div>
            </div>

            <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                <div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="builderGradeLabel" :data-invalid="isMarked('grade') ? 'true' : null" :aria-describedby="isMarked('grade') ? 'builderGradeError' : null">
                    <div id="builderGradeLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                        <span>{{ __('games.fields.grade') }}<span class="text-error-500">*</span></span>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($gradeOptions as $grade)
                            <button type="button" @click="toggleGrade('{{ $grade['id'] }}')" class="h-10 min-w-10 rounded-xl border px-3 text-sm font-medium transition" :class="gradeSelected('{{ $grade['id'] }}') ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                {{ $grade['number'] }}
                            </button>
                        @endforeach
                        @include('pages.games.partials.grade-other-chip')
                    </div>
                    @include('pages.games.partials.grade-other-dialog')
                    <p id="builderGradeError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && gradeIssue()" x-text="gradeIssue()" x-cloak></p>
                </div>

                <div class="builder-anchor" data-builder-field="cover">
                    <div class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="upload" class="h-4 w-4 text-brand-500" />
                        {{ __('games.fields.cover_image') }}
                    </div>

                    <input x-ref="coverInput" type="file" name="cover_image" accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="hidden" @change="onCoverChange($event)">

                    <button
                        type="button"
                        x-show="! hasCover"
                        @click="$refs.coverInput.click()"
                        class="flex h-12 w-full items-center justify-center gap-2 rounded-xl border border-dashed border-gray-300 bg-white/60 px-4 text-sm font-medium text-gray-500 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-400 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300"
                    >
                        <x-menu.icon name="upload" class="h-4 w-4" />
                        {{ __('games.builder.upload_image') }}
                    </button>

                    <div x-show="hasCover" x-cloak class="flex items-center gap-2 rounded-xl border border-gray-200 bg-white p-2 dark:border-gray-700 dark:bg-white/[0.04]">
                        <img :src="coverPreview" :alt="coverName || @js(__('games.cover_selected'))" class="h-11 w-16 shrink-0 rounded-lg object-cover" x-show="coverPreview">
                        <span class="min-w-0 flex-1 truncate text-sm text-gray-700 dark:text-gray-200" x-text="coverName || @js(__('games.cover_selected'))"></span>
                        <button type="button" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-600 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300" :aria-label="@js(__('games.builder.preview_image'))" :title="@js(__('games.builder.preview_image'))" @click.prevent="coverPreview && window.open(coverPreview, '_blank')" x-show="coverPreview">
                            <x-menu.icon name="eye" class="h-5 w-5" />
                        </button>
                        <button type="button" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-error-200 text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10" :aria-label="@js(__('games.clear_cover'))" :title="@js(__('games.clear_cover'))" @click.prevent="clearCover()">
                            <x-menu.icon name="trash-can" class="h-5 w-5" />
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
            <div class="grid grid-cols-1 gap-4 sm:gap-5 sm:grid-cols-2 xl:grid-cols-3">
                <div
                    class="builder-anchor"
                    data-builder-field="language"
                    :data-invalid="isMarked('language') ? 'true' : null"
                    x-data="{
                        languages: @js($contentLanguages),
                        quickCodes: @js($quickLanguageCodes),
                        selectedLanguage() {
                            return this.languages.find((language) => language.code === this.language) || null;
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
                    <div id="ticketsLanguageLabel" data-builder-label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="sparkles" class="h-4 w-4 text-brand-500" />
                        <span>{{ __('games.fields.language') }}<span class="text-error-500" aria-hidden="true">*</span></span>
                    </div>
                    <input type="hidden" name="language" :value="language">
                    <div role="group" aria-labelledby="ticketsLanguageLabel" :aria-describedby="isMarked('language') ? 'builderLanguageError' : null" class="grid grid-cols-5 gap-1.5">
                        @foreach ($quickLanguages as $language)
                            <button type="button" @click="language = @js($language['code'])" :aria-pressed="language === @js($language['code'])" title="{{ $language['english'] }}" class="h-10 min-w-0 rounded-xl border px-1 text-xs font-medium transition sm:text-sm" :class="language === @js($language['code']) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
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
                            selected="language"
                            on-select="language = option.code"
                            trigger-label="dropdownLabel()"
                            trigger-class="selectedLanguage() && ! isQuick(selectedLanguage().code) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : ''"
                            icon="sparkles"
                            :search-placeholder="__('games.language_search_placeholder')"
                            :empty-text="__('games.language_search_empty')"
                        />
                    </div>
                    <p id="builderLanguageError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && languageIssue()" x-text="languageIssue()" x-cloak></p>
                </div>

                <div class="builder-anchor" data-builder-field="subject" :data-invalid="isMarked('subject') ? 'true' : null">
                    <label for="subject_id" data-builder-label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                        <span>{{ __('games.fields.subject') }}<span class="text-error-500">*</span></span>
                    </label>
                    <div x-data="{ open: false, q: '' }" @click.outside="open = false" @keydown.escape="open = false" class="relative">
                        <input type="hidden" name="subject_id" x-model="subjectId">
                        <button
                            type="button"
                            id="subject_id"
                            :aria-invalid="isMarked('subject') ? 'true' : null"
                            :aria-describedby="isMarked('subject') ? 'builderSubjectError' : null"
                            @click="if (selectedGrades.length) { open = !open; if (open) $nextTick(() => $refs.subjSearch?.focus()) }"
                            :disabled="selectedGrades.length === 0 && ! hasGradeOther()"
                            class="flex h-11 w-full items-center justify-between gap-2 rounded-xl border border-gray-200 bg-white px-3 text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-400 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:disabled:bg-gray-950"
                        >
                            <span class="flex min-w-0 items-center gap-2">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon name="book-open" class="h-3.5 w-3.5" /></span>
                                <span class="truncate" x-text="(availableSubjects.find(s => String(s.id) === String(subjectId)) || {}).name || ((selectedGrades.length || hasGradeOther()) ? @js(__('games.select_subject')) : @js(__('games.select_grade_first'))))"></span>
                            </span>
                            <x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-400" />
                        </button>

                        <div x-show="open" x-cloak x-transition.opacity class="absolute inset-x-0 top-full z-30 mt-2 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-theme-xl dark:border-gray-700 dark:bg-gray-900">
                            <div class="border-b border-gray-100 p-2 dark:border-gray-800">
                                <div class="flex items-center gap-2 rounded-lg border border-gray-200 px-2.5 dark:border-gray-700">
                                    <x-menu.icon name="search" class="h-4 w-4 shrink-0 text-gray-400" />
                                    <input x-ref="subjSearch" x-model="q" type="text" @keydown.enter.prevent="const first = availableSubjects.find(s => !q.trim() || String(s.name).toLowerCase().includes(q.trim().toLowerCase())); if (first) { subjectId = String(first.id); open = false; q = '' }" placeholder="{{ __('search.submit') }}" class="h-10 w-full bg-transparent text-base sm:text-sm text-gray-800 outline-none placeholder:text-gray-400 dark:text-white/90">
                                </div>
                            </div>
                            <div class="max-h-64 overflow-y-auto p-1">
                                <template x-for="subject in availableSubjects.filter(s => !q.trim() || String(s.name).toLowerCase().includes(q.trim().toLowerCase()))" :key="subject.id">
                                    <button
                                        type="button"
                                        @click="subjectId = subject.id; open = false; q = ''"
                                        class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm transition hover:bg-gray-50 dark:hover:bg-white/5"
                                        :class="String(subjectId) === String(subject.id) ? 'bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-200' : 'text-gray-700 dark:text-gray-200'"
                                    >
                                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-300"><x-menu.icon name="book-open" class="h-4 w-4" /></span>
                                        <span class="min-w-0 flex-1 truncate" x-text="subject.name"></span>
                                        <x-menu.icon name="check" class="h-4 w-4 shrink-0 text-brand-500" x-show="String(subjectId) === String(subject.id)" />
                                    </button>
                                </template>
                                <div x-show="availableSubjects.filter(s => !q.trim() || String(s.name).toLowerCase().includes(q.trim().toLowerCase())).length === 0" class="px-3 py-6 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('search.empty_title') }}</div>
                            </div>
                        </div>
                    </div>
                    <p id="builderSubjectError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && subjectIssue()" x-text="subjectIssue()" x-cloak></p>
                </div>

                <div class="builder-anchor" data-builder-field="visibility" x-effect="if (questionCount < {{ $publicMin }} && visibility === 'public') visibility = 'private'">
                    <div class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" />
                        {{ __('games.fields.visibility') }}
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" @click="visibility = 'public'" :disabled="questionCount < {{ $publicMin }}" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50" :class="visibility === 'public' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                            {{ __('games.public_label') }}
                        </button>
                        <button type="button" @click="visibility = 'private'" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition" :class="visibility === 'private' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                            {{ __('games.private_label') }}
                        </button>
                    </div>
                    <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="questionCount >= {{ $publicMin }}">{{ __('games.visibility_hint') }}</p>
                    <p class="mt-2 text-xs leading-5 text-amber-600 dark:text-amber-400" x-show="questionCount < {{ $publicMin }}" x-cloak>{{ __('games.public_requires_min', ['min' => $publicMin]) }}</p>
                </div>
            </div>
        </div>
    </x-games.builder-panel>

    <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
        <div class="builder-anchor flex flex-col gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between" data-builder-field="tickets" tabindex="-1" :data-invalid="isMarked('tickets') ? 'true' : null" :aria-describedby="isMarked('tickets') ? 'builderTicketsError' : null">
            <div>
                <h2 data-builder-label class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('tickets.builder.board_title') }}</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('tickets.builder.board_subtitle', ['max' => $maxQuestionsPerTicket]) }}</p>
                <p id="builderTicketsError" class="mt-1 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && ticketsIssue()" x-text="ticketsIssue()" x-cloak></p>
            </div>
            <span class="inline-flex shrink-0 items-center gap-1.5 self-start rounded-full bg-brand-50 px-3 py-1.5 text-xs font-semibold text-brand-600 dark:bg-brand-500/10 dark:text-brand-300 sm:self-auto"
                x-text="@js(__('tickets.builder.summary', ['tickets' => '__T__', 'questions' => '__Q__'])).replace('__T__', tickets.length).replace('__Q__', questionCount)">
            </span>
        </div>

        <div class="space-y-3 p-3 sm:space-y-4 sm:p-4 md:p-5">
            <template x-for="(ticket, ticketIndex) in tickets" :key="ticket.uid">
                <div data-ticket-card :data-builder-item="ticket.uid" tabindex="-1" :data-invalid="isItemMarked(ticket) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(ticket, 'ticket')) ? `${ticket.uid}-ticket-error` : null" class="builder-anchor rounded-2xl border border-gray-200 bg-gray-50/70 p-3 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="mb-3 flex items-center justify-between gap-2 sm:mb-4">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-brand-500 to-brand-600 text-sm font-bold text-white shadow-theme-sm" x-text="ticketIndex + 1"></span>
                            <div>
                                <div class="text-sm font-semibold text-gray-800 dark:text-white/90" x-text="@js(__('tickets.builder.ticket_number', ['number' => '__N__'])).replace('__N__', ticketIndex + 1)"></div>
                                <div class="text-xs text-gray-500 dark:text-gray-400" x-text="@js(__('tickets.builder.max_questions_hint', ['max' => $maxQuestionsPerTicket]))"></div>
                            </div>
                        </div>
                        <button type="button" @click="removeTicket(ticketIndex)" aria-label="{{ __('tickets.builder.remove_ticket') }}" class="inline-flex h-10 min-w-10 shrink-0 items-center justify-center gap-1.5 rounded-lg border border-error-200 bg-error-50 px-2.5 text-xs font-medium text-error-700 transition hover:bg-error-100 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-300">
                            <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                            <span class="hidden sm:inline">{{ __('tickets.builder.remove_ticket') }}</span>
                        </button>
                    </div>

                    <p :id="`${ticket.uid}-ticket-error`" class="builder-anchor mb-3 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && ticketIssue(ticket, ticketIndex)" x-text="ticketIssue(ticket, ticketIndex)" x-cloak></p>
                    <div class="space-y-3 sm:space-y-4">
                        <template x-for="(question, questionIndex) in ticket.questions" :key="question.uid">
                            <div :data-builder-item="question.uid" tabindex="-1" :data-invalid="isItemMarked(question) ? 'true' : null" class="builder-anchor rounded-xl border border-gray-200 bg-white p-3 sm:p-4 dark:border-gray-800 dark:bg-gray-900/40">
                                <div class="mb-2 flex items-center justify-between gap-2 sm:mb-3">
                                    <span class="inline-flex items-center gap-2 text-sm font-semibold text-gray-700 dark:text-gray-200">
                                        <span class="flex h-6 w-6 items-center justify-center rounded-md bg-brand-500 text-xs font-bold text-white" x-text="questionIndex + 1"></span>
                                        <span x-text="@js(__('tickets.builder.question_number', ['number' => '__N__'])).replace('__N__', questionIndex + 1)"></span>
                                    </span>
                                    <button type="button" x-show="ticket.questions.length > 1" @click="removeQuestion(ticket, questionIndex)" aria-label="{{ __('tickets.builder.remove_question') }}" class="inline-flex h-10 min-w-10 shrink-0 items-center justify-center gap-1 rounded-lg px-2 text-xs font-medium text-error-600 transition hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10">
                                        <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                        <span class="hidden sm:inline">{{ __('tickets.builder.remove_question') }}</span>
                                    </button>
                                </div>

                                <label :for="`ticketQuestion-${question.uid}`" class="mb-1.5 block text-xs font-medium" :class="isMarked(itemErrorKey(question, 'question')) ? 'text-error-600 dark:text-error-400' : 'text-gray-600 dark:text-gray-400'">{{ __('tickets.builder.question_field') }}</label>
                                <div data-fx-field>
                                    <textarea :id="`ticketQuestion-${question.uid}`" x-model="question.question" rows="2" maxlength="2000" :aria-invalid="isMarked(itemErrorKey(question, 'question')) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(question, 'question')) ? `${question.uid}-question-error` : null" placeholder="{{ __('tickets.builder.question_placeholder') }}" class="block max-h-64 min-h-20 w-full resize-none rounded-lg border border-gray-200 bg-white px-3 py-2.5 text-base leading-6 text-gray-800 outline-hidden transition field-sizing-content placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 sm:min-h-24 sm:resize-y sm:py-2 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"></textarea>

                                    <div class="mt-2 flex flex-wrap items-center gap-2">
                                        <img
                                            x-show="hasQuestionImage(question)"
                                            x-cloak
                                            :src="question.imageUrl"
                                            :alt="question.imageName || @js(__('tickets.builder.question_image'))"
                                            class="h-10 w-10 shrink-0 rounded-lg border border-gray-200 bg-white object-contain sm:h-14 sm:w-14 dark:border-gray-700 dark:bg-gray-900"
                                        >

                                        <button
                                            type="button"
                                            x-show="hasQuestionImage(question)"
                                            x-cloak
                                            @click="previewQuestionImage(question)"
                                            class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-600 transition hover:border-brand-300 hover:text-brand-600 dark:border-gray-700 dark:text-gray-300"
                                            :aria-label="@js(__('games.builder.preview_image'))"
                                            :title="@js(__('games.builder.preview_image'))"
                                        >
                                            <x-menu.icon name="eye" class="h-4 w-4" />
                                        </button>

                                        <button
                                            type="button"
                                            x-show="hasQuestionImage(question)"
                                            x-cloak
                                            @click="clearQuestionImage(question)"
                                            class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-error-200 text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10"
                                            :aria-label="@js(__('games.builder.remove_image'))"
                                            :title="@js(__('games.builder.remove_image'))"
                                        >
                                            <x-menu.icon name="trash-can" class="h-4 w-4" />
                                        </button>

                                        <label class="relative inline-flex h-10 cursor-pointer items-center gap-2 rounded-lg border border-dashed border-gray-300 bg-white px-3 text-sm font-medium text-gray-600 transition hover:border-brand-300 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:text-brand-300 has-[input:focus-visible]:border-brand-400 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20">
                                            <x-menu.icon name="image" class="h-4 w-4" />
                                            <span :class="hasQuestionImage(question) && !question.uploading ? 'sr-only sm:not-sr-only' : ''" x-text="question.uploading
                                                ? @js(__('games.builder.image_uploading'))
                                                : (hasQuestionImage(question) ? @js(__('tickets.builder.replace_image')) : @js(__('tickets.builder.add_image')))"></span>
                                            <input type="file" data-builder-control="image" accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="sr-only" :disabled="question.uploading" @change="uploadQuestionImage($event, question)">
                                        </label>

                                        <x-games.fx-button class="fx-open ms-auto shrink-0" />

                                        <p x-show="question.imageProcessing" x-cloak x-text="labels.imageProcessing" class="w-full text-xs text-gray-500 dark:text-gray-400" role="status"></p>
                                        <p x-show="question.imageError" x-cloak x-text="question.imageError" class="w-full text-xs font-medium text-error-600 dark:text-error-300" role="status"></p>
                                    </div>
                                </div>
                                <p :id="`${question.uid}-question-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && questionTextIssue(question)" x-text="questionTextIssue(question)" x-cloak></p>

                                <label :for="`ticketAnswer-${question.uid}`" class="mb-1.5 mt-3 block text-xs font-medium" :class="isMarked(itemErrorKey(question, 'answer')) ? 'text-error-600 dark:text-error-400' : 'text-success-700 dark:text-success-300'">{{ __('tickets.builder.answer_field') }}</label>
                                <div data-fx-field>
                                    <textarea :id="`ticketAnswer-${question.uid}`" x-model="question.answer" rows="2" maxlength="5000" :aria-invalid="isMarked(itemErrorKey(question, 'answer')) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(question, 'answer')) ? `${question.uid}-answer-error` : null" placeholder="{{ __('tickets.builder.answer_placeholder') }}" class="block max-h-64 min-h-20 w-full resize-none rounded-lg border border-success-200 bg-success-50/40 px-3 py-2.5 text-base leading-6 text-gray-800 outline-hidden transition field-sizing-content placeholder:text-gray-400 focus:border-success-400 focus:ring-3 focus:ring-success-500/10 sm:min-h-24 sm:resize-y sm:py-2 sm:text-sm dark:border-success-500/30 dark:bg-success-500/5 dark:text-white/90"></textarea>
                                    <div class="mt-2 flex flex-wrap items-center gap-2">
                                        <x-games.fx-button class="fx-open ms-auto shrink-0" />
                                    </div>
                                </div>
                                <p :id="`${question.uid}-answer-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && answerIssue(question)" x-text="answerIssue(question)" x-cloak></p>
                            </div>
                        </template>

                        <button
                            type="button"
                            @click="addQuestion(ticket)"
                            :disabled="!canAddQuestion(ticket)"
                            :aria-disabled="!canAddQuestion(ticket)"
                            :aria-describedby="atQuestionLimit() ? 'ticketsQuestionLimit' : null"
                            class="inline-flex w-full items-center justify-center gap-2 rounded-xl border border-dashed border-brand-200 bg-white px-4 py-2.5 text-sm font-medium text-brand-600 transition hover:border-brand-300 hover:bg-brand-50 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-700 dark:bg-gray-900 dark:text-brand-300 dark:hover:bg-brand-500/10"
                        >
                            <x-menu.icon name="plus" class="h-4 w-4" />
                            {{ __('tickets.builder.add_question') }}
                        </button>
                    </div>
                </div>
            </template>

            <div>
                <button
                    type="button"
                    @click="addTicket()"
                    :disabled="!canAddTicket()"
                    :aria-describedby="atQuestionLimit() ? 'ticketsQuestionLimit' : null"
                    class="inline-flex w-full items-center justify-center gap-2 rounded-2xl border border-dashed border-brand-300 bg-brand-50/50 px-4 py-3.5 text-sm font-semibold text-brand-600 transition hover:bg-brand-50 disabled:cursor-not-allowed disabled:opacity-50 dark:border-brand-500/30 dark:bg-brand-500/5 dark:text-brand-300 dark:hover:bg-brand-500/10"
                >
                    <x-menu.icon name="plus" class="h-5 w-5" />
                    {{ __('tickets.builder.add_ticket') }}
                </button>

                <p
                    id="ticketsQuestionLimit"
                    class="mt-2 text-center text-xs font-medium text-warning-600 dark:text-warning-300"
                    role="status"
                    tabindex="-1"
                    x-ref="questionLimitHint"
                    x-show="atQuestionLimit() && labels.limitReached"
                    x-text="labels.limitReached"
                    x-cloak
                ></p>
            </div>
        </div>
    </section>

    <x-games.builder-footer>
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                <span x-show="submitting" x-cloak>{{ __('games.builder.saving') }}</span>
                <span x-show="isValid && ! submitting" x-cloak class="inline-flex items-center gap-1.5 text-success-600 dark:text-success-300">
                    <x-menu.icon name="check" class="h-4 w-4" />
                    {{ __('tickets.builder.ready_hint') }}
                </span>
                <span x-show="! isValid && ! submitting" class="inline-flex items-center gap-1.5">
                    <x-menu.icon name="info" class="h-4 w-4" />
                    {{ __('tickets.builder.incomplete_hint') }}
                </span>
            </p>

            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-end">
                <a
                    href="{{ $cancelHref }}"
                    class="inline-flex items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                >
                    {{ $cancelLabel }}
                </a>
                <button type="submit" :disabled="submitting" :aria-busy="submitting ? 'true' : 'false'" class="inline-flex min-w-[220px] items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:bg-brand-500">
                    <span x-show="submitting" style="display: none" class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true"></span>
                    <x-menu.icon name="check" class="h-4 w-4" x-show="! submitting" />
                    <span x-text="submitting ? @js(__('games.builder.saving')) : @js($submitLabel)">{{ $submitLabel }}</span>
                </button>
            </div>
        </div>
    </x-games.builder-footer>
</form>

@include('pages.games.partials.image-lightbox')
