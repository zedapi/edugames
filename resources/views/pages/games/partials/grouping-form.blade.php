@php
    use App\Support\GameBackground;
    use App\Support\GroupPicture;
    use App\Support\UploadPolicy;

    $isEdit = $formMethod === 'PUT';
    $builderInitial = [
        'metadata' => $metadata,
        'groups' => $initialData['groups'] ?? [],
        'elements' => $initialData['elements'] ?? [],
    ];

    // Content-set language is decoupled from the UI locale ($languages): a set may
    // be authored in any ISO 639-1 language, with the UI locales promoted to pills.
    $contentLanguages = \App\Support\ContentLanguages::all();
    $quickLanguages = \App\Support\ContentLanguages::quick();
    $quickLanguageCodes = \App\Support\ContentLanguages::quickCodes();
    $pictureCatalogue = GroupPicture::catalogue();
    $pictureTabs = GroupPicture::tabs();
@endphp

<div
    x-data="groupingBuilder({
        initial: @js($builderInitial),
        subjects: @js($subjectOptions),
        limits: @js($limits),
        pictures: @js($pictureCatalogue),
        pictureTabs: @js($pictureTabs),
        grounds: @js(GameBackground::ids()),
        imageUploadUrl: @js($imageUploadUrl),
        mediaStateUrlTemplate: @js(route('games.temp-media.state', ['locale' => app()->getLocale(), 'mediaAsset' => '__MEDIA__'], false)),
        coverUploadUrl: @js($coverUploadUrl),
        imageMaxKb: @js((int) config('games.questions.image_max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB)),
        coverMaxKb: @js((int) config('games.cover.max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB)),
        draftKey: @js($draftKey ?? ($isEdit ? '' : 'edugames:builder:grouping:draft')),
        draftSyncUrl: @js(app(\App\Services\Games\GameBuilderDraftService::class)->syncUrl(app()->getLocale())),
        draftLoadUrl: @js(route('games.drafts.show', ['locale' => app()->getLocale()])),
        draftClearUrl: @js(route('games.drafts.destroy', ['locale' => app()->getLocale()])),
        draftServerDebounceMs: @js((int) config('games.drafts.server_debounce_ms', 7000)),
        contentSetUuid: @js($isEdit ? $set->uuid : null),
        restoreDraft: @js($editing['restoreDraft'] ?? ! session()->hasOldInput()),
        @isset($editing)
        revision: @js($editing['revision']),
        draftRevision: @js($editing['draftRevision']),
        savedVersion: @js($editing['savedVersion']),
        @endisset
        allowDraftRestoreOnSeed: @js($isEdit),
        labels: {
            imageTooLarge: @js(__('uploads.image_too_large', ['max' => ':max'])),
            imageInvalid: @js(__('uploads.image_invalid_type')),
            uploadFailed: @js(__('uploads.image_upload_failed')),
            imageProcessing: @js(__('uploads.image_processing')),
            draftSuperseded: @js(__('games.draft_superseded')),
            colors: @js(__('grouping.colors')),
            group: @js(__('grouping.group')),
            limitReached: @js(__('games.errors.question_limit_reached', ['max' => (int) ($limits['max_elements'] ?? 100)])),
            titleRequired: @js(__('games.validation.title_required')),
            titleMin: @js(__('games.validation.title_min')),
            titleMax: @js(__('games.validation.title_max', ['max' => 150])),
            descriptionMax: @js(__('games.validation.description_max', ['max' => 300])),
            descriptionMin: @js(__('games.validation.description_min', ['min' => 20])),
            descriptionRequired: @js(__('games.validation.description_required')),
            languageRequired: @js(__('games.validation.language_required')),
            gradeRequired: @js(__('games.validation.grade_required')),
            subjectRequired: @js(__('games.validation.subject_required')),
            subjectGrade: @js(__('games.validation.subject_grade')),
            imageUploading: @js(__('grouping.builder.uploading')),
            groupsMin: @js(__('grouping.validation.groups_min', ['min' => ':min'])),
            groupsMax: @js(__('grouping.validation.groups_max', ['max' => ':max'])),
            groupNameRequired: @js(__('grouping.validation.group_name_required')),
            groupNameMax: @js(__('grouping.validation.group_name_max', ['max' => ':max'])),
            groupUnique: @js(__('grouping.validation.group_unique')),
            elementsMin: @js(__('grouping.validation.elements_min', ['min' => ':min'])),
            textRequired: @js(__('grouping.validation.text_required')),
            textMax: @js(__('grouping.validation.text_max', ['max' => ':max'])),
            imageRequired: @js(__('grouping.validation.image_required')),
            groupInvalid: @js(__('grouping.validation.group_invalid')),
        },
        serverErrors: @js($errors->getMessages()),
    })"
    x-effect="draftEffect()"
    x-on:input="userInteractedSinceInit = true"
    x-on:change="userInteractedSinceInit = true"
    class="space-y-6"
>
    <x-games.builder-page-header
        :back-href="$gameMeta['hub_url']"
        :back-label="__('games.back_to_hub')"
        :title="$isEdit ? __('grouping.edit_title', ['title' => $metadata['title']]) : __('grouping.create_title')"
        :description="__('grouping.description')"
    />

    @include('pages.games.partials.creation-gate-notice')

    <form method="POST" action="{{ $formAction }}"@isset($editing) autocomplete="off"@endisset novalidate enctype="multipart/form-data" @submit="prepareForSubmit($event)" @keydown.enter="guardImplicitSubmit($event)" class="space-y-6" data-consent-yield>
        @csrf
        @if ($formMethod !== 'POST')
            @method($formMethod)
        @endif
        <input type="hidden" name="game_key" value="grouping">
        <input type="hidden" :name="coverMediaField()" :value="cover.mediaId">
        <input type="hidden" :name="existingCoverMediaField()" :value="cover.existingId">
        <input type="hidden" name="remove_cover_image" :value="cover.remove ? 1 : 0">

        @include('pages.games.partials.edit-guard', ['bound' => true])

        <section class="overflow-hidden rounded-3xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
            <header class="border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:px-6">
                <h2 class="inline-flex items-center gap-2 text-lg font-semibold text-gray-900 dark:text-white"><x-menu.icon name="settings" class="h-5 w-5 text-brand-500" />{{ __('grouping.builder.details') }}</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('grouping.builder.details_help') }}</p>
            </header>
            <div class="space-y-4 p-3 sm:space-y-5 sm:p-6">
                @php $publicMin = \App\Services\Games\GameContentService::PUBLIC_MIN_ITEMS; @endphp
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
                            <input id="title" name="title" x-model="form.title" @blur="markFieldTouched('title')" maxlength="150" required :aria-invalid="isMarked('title') ? 'true' : null" :aria-describedby="isMarked('title') ? 'builderTitleError' : null" class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('grouping.create_title') }}">
                            <p id="builderTitleError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="showFieldError('title') && titleIssue()" x-text="titleIssue()" x-cloak></p>
                        </div>

                        <div class="builder-anchor" data-builder-field="description" :data-invalid="isMarked('description') ? 'true' : null">
                            <div class="mb-1.5 flex items-center justify-between gap-2">
                                <label for="description" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                    <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                                    <span>{{ __('games.fields.description') }}<span class="text-error-500">*</span></span>
                                </label>
                                <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(form.description || '').length + '/300'"></span>
                            </div>
                            <textarea id="description" name="description" x-model="form.description" rows="4" maxlength="300" required :aria-invalid="isMarked('description') ? 'true' : null" :aria-describedby="isMarked('description') ? 'builderDescriptionError' : null" class="w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('grouping.description') }}"></textarea>
                            <p id="builderDescriptionError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && descriptionIssue()" x-text="descriptionIssue()" x-cloak></p>
                        </div>
                    </div>

                    <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                        <div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="builderGradeLabel" :data-invalid="isMarked('grade') ? 'true' : null" :aria-describedby="isMarked('grade') ? 'builderGradeError' : null">
                            <div id="builderGradeLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('games.fields.grade') }}<span class="text-error-500">*</span></span>
                            </div>
                            <input type="hidden" name="grade_id" :value="primaryGradeId()">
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
                            <p id="builderGradeError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="showFieldError('grade') && gradeIssue()" x-text="gradeIssue()" x-cloak></p>
                        </div>

                        <div class="builder-anchor" data-builder-field="cover">
                            <div class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="upload" class="h-4 w-4 text-brand-500" />
                                {{ __('games.fields.cover_image') }}
                            </div>
                            <div class="flex items-center gap-3 rounded-xl border border-dashed border-gray-300 bg-white/60 p-3 dark:border-gray-700 dark:bg-white/[0.03]">
                                <div class="flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-white text-gray-400 shadow-theme-xs dark:bg-gray-900">
                                    <img x-show="cover.url" :src="cover.url" alt="" class="h-full w-full object-cover">
                                    <x-menu.icon name="upload" class="h-5 w-5" x-show="!cover.url" />
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium text-gray-700 dark:text-gray-200" x-text="cover.nameOfFile || @js(__('games.cover_none'))"></p>
                                    <div class="mt-1.5 flex flex-wrap gap-2">
                                        <label class="relative inline-flex min-h-10 cursor-pointer items-center gap-1.5 rounded-lg bg-brand-500 px-3 py-1.5 text-sm font-medium text-white hover:bg-brand-600 sm:text-xs has-[input:focus-visible]:border-brand-400 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20">
                                            <x-menu.icon name="upload" class="h-3.5 w-3.5" />
                                            <span x-text="cover.uploading ? @js(__('grouping.builder.uploading')) : @js(__('games.upload_cover'))"></span>
                                            <input type="file" accept="{{ implode(',', UploadPolicy::displayImageAccept()) }}" class="sr-only" :disabled="cover.uploading" @change="upload($event, cover, 'cover')">
                                        </label>
                                        <button type="button" x-show="cover.url" @click="clearMedia(cover, 'cover')" class="inline-flex min-h-10 items-center gap-1.5 rounded-lg border border-gray-200 px-3 py-1.5 text-sm font-medium sm:text-xs text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5"><x-menu.icon name="trash-can" class="h-3.5 w-3.5" />{{ __('games.remove_cover') }}</button>
                                    </div>
                                </div>
                            </div>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400" role="status" x-show="cover.processing" x-cloak x-text="labels.imageProcessing"></p>
                            <p class="mt-2 text-xs text-error-600" x-show="cover.error" x-text="cover.error"></p>
                        </div>
                    </div>
                </div>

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
                                <x-menu.icon name="globe" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('games.fields.language') }}<span class="text-error-500">*</span></span>
                            </div>
                            <input type="hidden" name="language" x-model="form.language">
                            <div class="grid grid-cols-5 gap-1.5">
                                @foreach ($quickLanguages as $language)
                                    <button type="button" @click="markFieldTouched('language'); form.language = @js($language['code'])" title="{{ $language['english'] }}" class="h-10 min-w-0 rounded-xl border px-1 text-xs font-medium transition sm:text-sm" :class="form.language === @js($language['code']) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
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
                                    on-select="markFieldTouched('language'); form.language = option.code"
                                    trigger-label="dropdownLabel()"
                                    trigger-class="selectedLanguage() && ! isQuick(selectedLanguage().code) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : ''"
                                    icon="globe"
                                    :search-placeholder="__('games.language_search_placeholder')"
                                    :empty-text="__('games.language_search_empty')"
                                />
                            </div>
                            <p id="builderLanguageError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="showFieldError('language') && languageIssue()" x-text="languageIssue()" x-cloak></p>
                        </div>

                        <div class="builder-anchor" data-builder-field="subject" :data-invalid="isMarked('subject') ? 'true' : null">
                            <label for="subject_id" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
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
                                        <span class="truncate" x-text="(availableSubjects().find(s => String(s.id) === String(form.subject_id)) || {}).name || ((selectedGradeIds().length || hasGradeOther()) ? @js(__('games.select_subject')) : @js(__('games.select_grade_first')))"></span>
                                    </span>
                                    <x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-400" />
                                </button>

                                <div x-show="open" x-cloak x-transition.opacity class="absolute inset-x-0 top-full z-30 mt-2 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-theme-xl dark:border-gray-700 dark:bg-gray-900">
                                    <div class="border-b border-gray-100 p-2 dark:border-gray-800">
                                        <div class="flex items-center gap-2 rounded-lg border border-gray-200 px-2.5 dark:border-gray-700">
                                            <x-menu.icon name="search" class="h-4 w-4 shrink-0 text-gray-400" />
                                            <input x-ref="subjSearch" x-model="q" type="text" @keydown.enter.prevent="const first = availableSubjects().find(s => !q.trim() || String(s.name).toLowerCase().includes(q.trim().toLowerCase())); if (first) { form.subject_id = String(first.id); markFieldTouched('subject'); open = false; q = '' }" placeholder="{{ __('search.submit') }}" class="h-10 w-full bg-transparent text-base sm:text-sm text-gray-800 outline-none placeholder:text-gray-400 dark:text-white/90">
                                        </div>
                                    </div>
                                    <div class="max-h-64 overflow-y-auto p-1">
                                        <template x-for="subject in availableSubjects().filter(s => !q.trim() || String(s.name).toLowerCase().includes(q.trim().toLowerCase()))" :key="subject.id">
                                            <button
                                                type="button"
                                                @click="form.subject_id = String(subject.id); markFieldTouched('subject'); open = false; q = ''"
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
                            <p id="builderSubjectError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="showFieldError('subject') && subjectIssue()" x-text="subjectIssue()" x-cloak></p>
                        </div>

                        <div class="builder-anchor" data-builder-field="visibility" x-effect="if (elements.length < {{ $publicMin }} && form.visibility === 'public') form.visibility = 'private'">
                            <div class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" />
                                {{ __('games.fields.visibility') }}
                            </div>
                            <input type="hidden" name="visibility" x-model="form.visibility">
                            <div class="grid grid-cols-2 gap-2">
                                <button type="button" @click="form.visibility = 'public'" :disabled="elements.length < {{ $publicMin }}" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50" :class="form.visibility === 'public' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                    {{ __('games.public_label') }}
                                </button>
                                <button type="button" @click="form.visibility = 'private'" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition" :class="form.visibility === 'private' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                    {{ __('games.private_label') }}
                                </button>
                            </div>
                            <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="elements.length >= {{ $publicMin }}">{{ __('games.visibility_hint') }}</p>
                            <p class="mt-2 text-xs leading-5 text-amber-600 dark:text-amber-400" x-show="elements.length < {{ $publicMin }}" x-cloak>{{ __('games.public_requires_min', ['min' => $publicMin]) }}</p>
                        </div>
                    </div>
                </div>

                @include('pages.games.partials.grouping-ground')
            </div>
        </section>

        <section class="overflow-hidden rounded-3xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
            <header class="builder-anchor flex flex-col gap-3 border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between sm:px-6" data-builder-field="groups" tabindex="-1" :data-invalid="isMarked('groups') ? 'true' : null" :aria-describedby="isMarked('groups') ? 'builderGroupsError' : null">
                <div><h2 data-builder-label class="inline-flex items-center gap-2 text-lg font-semibold text-gray-900 dark:text-white"><x-menu.icon name="layout-grid" class="h-5 w-5 text-brand-500" />{{ __('grouping.groups') }}</h2><p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('grouping.builder.groups_help') }}</p><p id="builderGroupsError" class="mt-1 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && groupsIssue()" x-text="groupsIssue()" x-cloak></p></div>
                <button type="button" @click="addGroup()" :disabled="groups.length >= maxGroups" class="inline-flex items-center justify-center gap-2 rounded-xl border border-brand-200 bg-brand-50 px-4 py-2.5 text-sm font-semibold text-brand-700 transition hover:bg-brand-100 disabled:opacity-50 dark:border-brand-500/20 dark:bg-brand-500/10 dark:text-brand-200">
                    <x-menu.icon name="plus" class="h-4 w-4" /> {{ __('grouping.builder.add_group') }}
                </button>
            </header>
            <div class="grid gap-3 p-3 sm:gap-4 sm:p-6 xl:grid-cols-2">
                <template x-for="(group, index) in groups" :key="group.clientId">
                    <article class="builder-anchor rounded-2xl border border-gray-200 bg-gray-50/60 p-3 sm:p-4 dark:border-gray-700 dark:bg-white/[0.03]" :data-builder-item="group.clientId" tabindex="-1" :data-invalid="isItemMarked(group) ? 'true' : null">
                        <input type="hidden" :name="'groups['+index+'][id]'" :value="group.id">
                        <input type="hidden" :name="'groups['+index+'][key]'" :value="group.key">
                        <input type="hidden" :name="groupBackgroundField(index, group, 'temp_background')" :value="group.tempId">
                        <input type="hidden" :name="groupBackgroundField(index, group, 'existing_background')" :value="group.existingId">
                        <input type="hidden" :name="'groups['+index+'][remove_background]'" :value="group.remove ? 1 : 0">
                        <input type="hidden" :name="'groups['+index+'][picture]'" :value="group.picture">
                        <div class="flex items-start gap-3">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-sm font-bold text-brand-600 dark:bg-brand-500/10 dark:text-brand-300" x-text="index + 1"></span>
                            <label class="relative min-w-0 flex-1" data-fx-field><span class="sr-only">{{ __('grouping.group_name') }}</span><input :name="'groups['+index+'][name]'" x-model="group.name" maxlength="120" required data-builder-control="name" :aria-invalid="isMarked(itemErrorKey(group, 'name')) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(group, 'name')) ? `${group.clientId}-name-error` : null" class="h-11 w-full rounded-xl border border-gray-200 bg-white px-3 pr-12 text-base text-gray-800 sm:text-sm outline-none focus:border-brand-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white" placeholder="{{ __('grouping.builder.group_placeholder') }}"><x-games.fx-button class="fx-open absolute right-1.5 top-1/2 -translate-y-1/2" /></label>
                            <button type="button" @click="removeGroup(index)" :disabled="groups.length <= minGroups" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-gray-400 hover:bg-error-50 hover:text-error-600 disabled:opacity-30 dark:hover:bg-error-500/10" aria-label="{{ __('grouping.builder.remove_group') }}"><x-menu.icon name="trash-can" class="h-4 w-4" /></button>
                        </div>
                        <p :id="`${group.clientId}-name-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && groupNameIssue(group)" x-text="groupNameIssue(group)" x-cloak></p>
                        <div class="mt-3 grid gap-3 sm:mt-4 sm:grid-cols-[11rem_minmax(0,1fr)] sm:gap-4">
                            <div
                                data-group-preview
                                :style="{ '--tone': groupTone(group) }"
                                class="relative aspect-video overflow-hidden rounded-xl bg-[color-mix(in_srgb,var(--tone)_18%,white)] ring-1 ring-gray-900/10 ring-inset sm:aspect-[4/3] dark:bg-[color-mix(in_srgb,var(--tone)_38%,#101828)] dark:ring-white/15"
                            >
                                <template x-if="groupPictureUrl(group)">
                                    <img :src="groupPictureUrl(group)" alt="" class="absolute inset-0 h-full w-full object-cover">
                                </template>
                                <span
                                    aria-hidden="true"
                                    class="absolute inset-x-2 top-2 truncate rounded-lg px-2.5 py-1.5 text-sm font-semibold"
                                    :class="groupPictureUrl(group) ? 'bg-white text-gray-900 shadow-theme-xs' : 'bg-(--tone) text-white'"
                                    x-text="group.name || @js(__('grouping.group')) + ' ' + (index + 1)"
                                ></span>
                                <span x-show="group.uploading" x-cloak class="absolute inset-0 grid place-items-center bg-gray-950/45" aria-hidden="true">
                                    <span class="h-8 w-8 animate-spin rounded-full border-3 border-white border-t-transparent motion-reduce:animate-none"></span>
                                </span>
                                <button
                                    type="button"
                                    data-group-picture-remove
                                    x-show="groupPictureUrl(group) || group.uploading || group.tempId"
                                    x-cloak
                                    @click="setGroupPicture(group, ''); $nextTick(() => $el.closest('[data-builder-item]').querySelector('[data-group-pictures]')?.focus())"
                                    class="absolute bottom-2 right-2 inline-flex h-11 w-11 items-center justify-center rounded-full bg-white text-error-600 shadow-theme-md transition hover:bg-error-50 focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:bg-gray-900 dark:text-error-400 dark:hover:bg-gray-800"
                                    aria-label="{{ __('grouping.builder.remove_background') }}"
                                    title="{{ __('grouping.builder.remove_background') }}"
                                ><x-menu.icon name="trash-can" class="h-5 w-5" aria-hidden="true" /></button>
                            </div>
                            <div class="min-w-0 space-y-3">
                                <label class="block"><span class="mb-1.5 inline-flex items-center gap-1.5 text-sm font-medium text-gray-600 dark:text-gray-300"><x-menu.icon name="sparkles" class="h-4 w-4" aria-hidden="true" />{{ __('grouping.builder.color') }}</span><select :name="'groups['+index+'][color]'" x-model="group.color" class="h-11 w-full rounded-xl border border-gray-200 bg-white px-2 text-base sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white"><template x-for="color in palette" :key="color"><option :value="color" :selected="color === group.color" x-text="colorLabel(color)"></option></template></select></label>
                                <div role="group" :aria-label="@js(__('grouping.builder.background')) + (group.name ? ': ' + group.name : '')">
                                    <span class="mb-1.5 flex min-w-0 items-center gap-1.5 text-sm font-medium text-gray-600 dark:text-gray-300"><x-menu.icon name="image" class="h-4 w-4 shrink-0" aria-hidden="true" /><span class="shrink-0">{{ __('grouping.builder.background') }}</span><span data-group-picture-name role="status" class="ms-auto min-w-0 truncate ps-2 font-normal text-gray-500 dark:text-gray-400" x-text="group.uploading ? @js(__('grouping.builder.uploading')) : groupPictureName(group)"></span></span>
                                    <div class="flex flex-wrap gap-2">
                                        @if ($pictureTabs !== [])
                                            <button
                                                type="button"
                                                data-group-pictures
                                                @click="openPicturePicker(group)"
                                                aria-haspopup="dialog"
                                                class="inline-flex min-h-11 flex-1 items-center justify-center gap-2 whitespace-nowrap rounded-xl border px-3 text-sm font-semibold transition focus-visible:outline-3 focus-visible:outline-offset-2 focus-visible:outline-brand-500"
                                                :class="group.picture ? 'border-brand-400 bg-brand-50 text-brand-700 dark:bg-brand-500/20 dark:text-white' : 'border-gray-300 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50 hover:text-brand-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:border-brand-500/50 dark:hover:bg-brand-500/10'"
                                            ><x-menu.icon name="layout-grid" class="h-4 w-4 shrink-0" aria-hidden="true" />{{ __('grouping.material.our_pictures') }}</button>
                                        @endif
                                        <label
                                            data-group-upload
                                            class="relative inline-flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 whitespace-nowrap rounded-xl border px-3 text-sm font-semibold transition has-[input:focus-visible]:outline-3 has-[input:focus-visible]:outline-offset-2 has-[input:focus-visible]:outline-brand-500"
                                            :class="group.url ? 'border-brand-400 bg-brand-50 text-brand-700 dark:bg-brand-500/20 dark:text-white' : 'border-gray-300 bg-white text-gray-700 hover:border-brand-300 hover:bg-brand-50 hover:text-brand-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:border-brand-500/50 dark:hover:bg-brand-500/10'"
                                        ><x-menu.icon name="upload" class="h-4 w-4 shrink-0" aria-hidden="true" />{{ __('grouping.material.own_picture') }}<input type="file" data-builder-control="background" accept="{{ implode(',', UploadPolicy::displayImageAccept()) }}" class="sr-only" :aria-label="group.url ? @js(__('games.builder.replace_image')) : @js(__('grouping.builder.upload_background'))" @change="upload($event, group, 'group')"></label>
                                    </div>
                                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300" role="status" x-show="group.processing" x-cloak x-text="labels.imageProcessing"></p>
                                    <p class="mt-2 text-sm text-error-600 dark:text-error-300" role="alert" data-group-picture-error x-show="group.error" x-cloak x-text="group.error"></p>
                                </div>
                            </div>
                        </div>
                    </article>
                </template>
            </div>
        </section>

        <section class="overflow-hidden rounded-3xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
            <header class="builder-anchor flex flex-col gap-3 border-b border-gray-100 px-5 py-5 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between sm:px-6" data-builder-field="elements" tabindex="-1" :data-invalid="isMarked('elements') ? 'true' : null" :aria-describedby="isMarked('elements') ? 'builderElementsError' : null">
                <div><h2 data-builder-label class="inline-flex items-center gap-2 text-lg font-semibold text-gray-900 dark:text-white"><x-menu.icon name="clipboard-list" class="h-5 w-5 text-brand-500" />{{ __('grouping.elements') }}</h2><p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('grouping.builder.elements_help') }}</p><p id="builderElementsError" class="mt-1 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && elementsIssue()" x-text="elementsIssue()" x-cloak></p></div>
                <div class="flex flex-col gap-2 sm:items-end">
                    <button type="button" @click="addElement()" :disabled="atElementLimit()" :aria-describedby="atElementLimit() ? 'groupingElementLimit' : null" class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50"><x-menu.icon name="plus" class="h-4 w-4" /> {{ __('grouping.builder.add_element') }}</button>
                    <p id="groupingElementLimit" class="text-xs font-medium text-warning-600 dark:text-warning-300 sm:text-right" role="status" tabindex="-1" x-ref="elementLimitHint" x-show="atElementLimit() && labels.limitReached" x-text="labels.limitReached" x-cloak></p>
                </div>
            </header>
            <div class="grid gap-3 p-3 sm:gap-4 sm:p-6 lg:grid-cols-2 2xl:grid-cols-3" x-effect="markSameCards()">
                <template x-for="(element, index) in elements" :key="element.clientId">
                    <article class="builder-anchor flex flex-col rounded-2xl border border-gray-200 p-3 sm:p-4 dark:border-gray-700" :data-builder-item="element.clientId" tabindex="-1" :data-invalid="isItemMarked(element) ? 'true' : null">
                        <input type="hidden" :name="'questions['+index+'][id]'" :value="element.id">
                        <input type="hidden" :name="'questions['+index+'][type]'" :value="element.type">
                        <input type="hidden" :name="elementMediaField(index, element, 'temp_image')" :value="element.tempId">
                        <input type="hidden" :name="elementMediaField(index, element, 'existing_media')" :value="element.existingId">
                        <input type="hidden" :name="'questions['+index+'][remove_image]'" :value="element.remove ? 1 : 0">
                        <div class="flex items-center justify-between gap-3"><span class="text-sm font-semibold text-gray-800 dark:text-white" x-text="@js(__('grouping.element_content')) + ' ' + (index + 1)"></span><button type="button" @click="removeElement(index)" :disabled="elements.length <= minElements" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-gray-400 hover:bg-error-50 hover:text-error-600 disabled:opacity-30 dark:hover:bg-error-500/10" aria-label="{{ __('grouping.builder.remove_element') }}"><x-menu.icon name="trash-can" class="h-4 w-4" /></button></div>
                        <div class="mt-3 grid grid-cols-2 gap-2 rounded-xl bg-gray-100 p-1 dark:bg-white/5"><button type="button" @click="setElementType(element, 'text')" :class="element.type === 'text' ? 'bg-white text-brand-600 shadow-theme-xs dark:bg-gray-800 dark:text-brand-300' : 'text-gray-500'" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold sm:text-xs"><x-menu.icon name="keyboard" class="h-4 w-4" />{{ __('grouping.builder.text') }}</button><button type="button" @click="setElementType(element, 'image')" :class="element.type === 'image' ? 'bg-white text-brand-600 shadow-theme-xs dark:bg-gray-800 dark:text-brand-300' : 'text-gray-500'" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold sm:text-xs"><x-menu.icon name="upload" class="h-4 w-4" />{{ __('grouping.builder.image') }}</button></div>
                        <div class="mt-3" x-show="element.type === 'text'"><div data-fx-field><textarea :name="'questions['+index+'][text]'" x-model="element.text" rows="2" maxlength="500" :data-builder-control="element.type === 'text' ? 'content' : null" :aria-invalid="isMarked(itemErrorKey(element, 'content')) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(element, 'content')) ? `${element.clientId}-content-error` : null" class="block max-h-64 min-h-20 w-full resize-none rounded-xl border border-gray-200 bg-transparent px-3 py-2.5 text-base leading-6 text-gray-800 outline-none field-sizing-content focus:border-brand-500 sm:min-h-24 sm:resize-y sm:text-sm dark:border-gray-700 dark:text-white" placeholder="{{ __('grouping.builder.text_placeholder') }}"></textarea><div class="mt-2 flex flex-wrap items-center gap-2"><x-games.fx-button class="fx-open ms-auto shrink-0" /></div></div></div>
                        <p :id="`${element.clientId}-content-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && (element.type === 'image' ? elementImageIssue(element) : elementTextIssue(element))" x-text="element.type === 'image' ? elementImageIssue(element) : elementTextIssue(element)" x-cloak></p>
                        <div class="mt-3" x-show="element.type === 'image'">
                            <label class="relative flex min-h-32 cursor-pointer flex-col items-center justify-center overflow-hidden rounded-xl border border-dashed border-gray-300 bg-gray-50 text-center text-sm text-gray-500 hover:border-brand-300 dark:border-gray-700 dark:bg-white/[0.03] has-[input:focus-visible]:border-brand-400 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20"><img x-show="element.url" :src="element.url" alt="" class="h-32 w-full object-cover"><span x-show="!element.url" class="flex flex-col items-center gap-2 p-4"><x-menu.icon name="upload" class="h-5 w-5 text-brand-500" /><span x-text="element.uploading ? @js(__('grouping.builder.uploading')) : @js(__('grouping.builder.upload_image'))"></span></span><input type="file" :data-builder-control="element.type === 'image' ? 'content' : null" :aria-invalid="isMarked(itemErrorKey(element, 'content')) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(element, 'content')) ? `${element.clientId}-content-error` : null" accept="{{ implode(',', UploadPolicy::displayImageAccept()) }}" class="sr-only" :aria-label="element.url ? @js(__('games.builder.replace_image')) : @js(__('grouping.builder.upload_image'))" @change="upload($event, element, 'element')"></label>
                            <input :name="'questions['+index+'][text]'" x-model="element.text" maxlength="500" data-builder-control="caption" :aria-invalid="isMarked(itemErrorKey(element, 'caption')) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(element, 'caption')) ? `${element.clientId}-caption-error` : null" class="mt-2 h-11 w-full rounded-xl border border-gray-200 bg-transparent px-3 text-base sm:text-sm dark:border-gray-700 dark:text-white" placeholder="{{ __('grouping.builder.optional_caption') }}">
                            <button type="button" x-show="element.url" @click="clearMedia(element)" class="mt-2 inline-flex h-10 items-center gap-2 rounded-lg border border-error-200 px-3 text-sm font-medium text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10"><x-menu.icon name="trash-can" class="h-4 w-4" />{{ __('games.builder.clear_image') }}</button>
                            <p :id="`${element.clientId}-caption-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && element.type === 'image' && elementTextIssue(element)" x-text="elementTextIssue(element)" x-cloak></p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400" role="status" x-show="element.processing" x-cloak x-text="labels.imageProcessing"></p>
                            <p class="mt-2 text-xs text-error-600" x-show="element.error" x-text="element.error"></p>
                        </div>
                        <label class="mt-auto pt-3"><span class="mb-1.5 inline-flex items-center gap-1.5 text-xs font-medium" :class="isMarked(itemErrorKey(element, 'group')) ? 'text-error-600 dark:text-error-400' : 'text-gray-500'"><x-menu.icon name="layout-grid" class="h-3.5 w-3.5" />{{ __('grouping.group') }}</span><select :name="'questions['+index+'][group_key]'" x-model="element.groupKey" required data-builder-control="group" :aria-invalid="isMarked(itemErrorKey(element, 'group')) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(element, 'group')) ? `${element.clientId}-group-error` : null" class="h-11 w-full rounded-xl border border-gray-200 bg-transparent px-2 text-base text-gray-800 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white"><template x-for="group in groups" :key="group.key"><option :value="group.key" :selected="group.key === element.groupKey" x-text="group.name || @js(__('grouping.group'))"></option></template></select></label>
                        <p class="mt-2 flex items-start gap-2 rounded-xl bg-warning-50 px-3 py-2 text-sm font-medium text-warning-700 dark:bg-warning-500/10 dark:text-warning-300" role="status" data-same-card x-show="sameCards[element.clientId]" x-cloak><x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" /><span x-text="sameCards[element.clientId] ? @js(__('grouping.material.same_cards')).replace(':numbers', sameCards[element.clientId]) : ''"></span></p>
                        <p :id="`${element.clientId}-group-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="submissionAttempted && elementGroupIssue(element)" x-text="elementGroupIssue(element)" x-cloak></p>
                    </article>
                </template>
            </div>
        </section>

        <x-games.builder-footer>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex flex-wrap gap-2 text-xs font-medium text-gray-500 dark:text-gray-400"><span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-3 py-1.5 dark:bg-white/5"><x-menu.icon name="layout-grid" class="h-3.5 w-3.5" /><span x-text="groups.length + ' · ' + @js(__('grouping.groups'))"></span></span><span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-3 py-1.5 dark:bg-white/5"><x-menu.icon name="clipboard-list" class="h-3.5 w-3.5" /><span x-text="elements.length + ' · ' + @js(__('grouping.elements'))"></span></span></div>
                <div class="flex flex-col-reverse gap-2 sm:flex-row"><a href="{{ $gameMeta['hub_url'] }}" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-gray-300 px-5 text-sm font-medium text-gray-700 dark:border-gray-700 dark:text-gray-300"><x-menu.icon name="chevron-left" class="h-4 w-4" />{{ __('grouping.builder.cancel') }}</a><button type="submit" :disabled="isSaving()" :aria-busy="isSaving() ? 'true' : 'false'" class="inline-flex h-11 min-w-48 items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500 dark:disabled:bg-gray-700 dark:disabled:text-gray-400"><span x-show="isSaving()" style="display: none" class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true"></span><x-menu.icon name="check" class="h-4 w-4" x-show="!isSaving()" /> <span x-text="isSaving() ? @js(__('games.builder.saving')) : @js($submitLabel)">{{ $submitLabel }}</span></button></div>
            </div>
        </x-games.builder-footer>
    </form>

    @includeWhen($pictureTabs !== [], 'pages.games.partials.grouping-picture-dialog')
</div>
