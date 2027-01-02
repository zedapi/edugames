@php
    $httpMethod = $httpMethod ?? null;
    $cancelLabel = $cancelLabel ?? __('common.cancel');
    $existingCoverMediaId = (string) ($existingCoverMediaId ?? '');
    $coverMediaId = (string) ($coverMediaId ?? '');
    $removeCover = (bool) ($removeCover ?? false);
    $coverPreviewUrl = (string) ($coverPreviewUrl ?? '');
    $coverName = (string) ($coverName ?? '');
    $visibility = $visibility ?? \App\Services\Games\GameContentService::VISIBILITY_PUBLIC;
    $titleValue = (string) ($titleValue ?? '');
    $descriptionValue = (string) ($descriptionValue ?? '');
    $languageValue = (string) ($languageValue ?? app()->getLocale());
    $singleGradeValue = (string) ($gradeValue ?? '');
    $gradeValues = collect($gradeValues ?? ($singleGradeValue !== '' ? [$singleGradeValue] : []))
        ->map(fn ($value): string => trim((string) $value))
        ->filter()
        ->unique()
        ->values();
    $gradeValue = (string) ($gradeValues->first() ?? $singleGradeValue);
    $subjectValue = (string) ($subjectValue ?? '');
    $playUrl = $playUrl ?? null;
    $isEdit = $httpMethod !== null;
    $hasCoverPreview = $coverPreviewUrl !== '' && ! $removeCover;

    // Content-set language is decoupled from the UI locale ($languages): a set may
    // be authored in any ISO 639-1 language, with the UI locales promoted to pills.
    $contentLanguages = \App\Support\ContentLanguages::all();
    $quickLanguages = \App\Support\ContentLanguages::quick();
    $quickLanguageCodes = \App\Support\ContentLanguages::quickCodes();
@endphp

<form id="jeopardyBuilderForm" method="POST" action="{{ $formAction }}" novalidate enctype="multipart/form-data" class="space-y-6"@isset($editing) autocomplete="off"@endisset data-consent-yield>
    @csrf
    @if ($httpMethod)
        @method($httpMethod)
    @endif

    <input type="hidden" name="game_key" value="{{ $gameKey }}">
    <input type="hidden" id="jeopardyCoverMediaInput" name="cover_media_uuid" value="{{ $coverMediaId }}">
    <input type="hidden" id="jeopardyExistingCoverInput" name="existing_cover_media_uuid" value="{{ $existingCoverMediaId }}">
    <input type="hidden" id="jeopardyRemoveCoverInput" name="remove_cover_image" value="{{ $removeCover ? '1' : '0' }}">

    @include('pages.games.partials.edit-guard')

    <x-games.builder-panel
        body-class="space-y-4 p-3 sm:space-y-5 sm:p-5"
    >
            {{-- Top: title + description on the left; grade + cover beside them on the right. --}}
            <div class="grid grid-cols-1 gap-4 sm:gap-5 xl:grid-cols-[minmax(0,1.15fr)_minmax(320px,0.85fr)]">
                <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="builder-anchor" data-builder-field="title">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label for="jeopardyTitle" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('games.fields.title') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span id="jeopardyTitleCount" class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400">0/150</span>
                        </div>
                        <input id="jeopardyTitle" name="title" value="{{ $titleValue }}" maxlength="150" required data-builder-control class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('jeopardy.placeholders.title') }}">
                        <p id="jeopardyTitleError" data-builder-error class="mt-2 text-xs text-error-600 dark:text-error-300" hidden></p>
                    </div>

                    <div class="builder-anchor" data-builder-field="description">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label for="jeopardyDescription" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('games.fields.description') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span id="jeopardyDescCount" class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400">0/300</span>
                        </div>
                        <textarea id="jeopardyDescription" name="description" rows="4" maxlength="300" required data-builder-control class="w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90" placeholder="{{ __('jeopardy.placeholders.description') }}">{{ $descriptionValue }}</textarea>
                        <p id="jeopardyDescriptionError" data-builder-error class="mt-2 text-xs text-error-600 dark:text-error-300" hidden></p>
                    </div>
                </div>

                <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="jeopardyGradeLabel">
                        <div id="jeopardyGradeLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.grade') }}<span class="text-error-500">*</span></span>
                        </div>
                        <input type="hidden" id="jeopardyGradeSelect" name="grade_id" value="{{ $gradeValue }}">
                        <div id="jeopardyGradeFields">
                            @foreach ($gradeValues as $selectedGradeId)
                                <input type="hidden" name="grade_ids[]" value="{{ $selectedGradeId }}">
                            @endforeach
                        </div>
                        <div id="jeopardyGradeGroup" class="flex gap-2 overflow-x-auto pb-1 sm:flex-wrap sm:overflow-visible sm:pb-0">
                            @foreach ($gradeOptions as $grade)
                                @php $isSelectedGrade = $gradeValues->contains((string) $grade['id']); @endphp
                                <button
                                    type="button"
                                    data-grade-option
                                    data-grade-id="{{ $grade['id'] }}"
                                    aria-pressed="{{ $isSelectedGrade ? 'true' : 'false' }}"
                                    class="h-10 min-w-10 rounded-xl border px-3 text-sm font-medium transition {{ $isSelectedGrade ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5' }}"
                                >
                                    {{ $grade['number'] }}
                                </button>
                            @endforeach
                            @include('pages.games.partials.grade-other-island', [
                                'gradeOtherValue' => (string) ($gradeOtherValue ?? ''),
                                'gradeOtherInputId' => 'jeopardyGradeOther',
                            ])
                        </div>
                        <p id="jeopardyGradeError" data-builder-error class="mt-2 text-xs text-error-600 dark:text-error-300" hidden></p>
                    </div>

                    <div class="builder-anchor" data-builder-field="cover">
                        <div data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="upload" class="h-4 w-4 text-brand-500" />
                            {{ __('games.fields.cover_image') }}
                        </div>
                        <div id="jeopardyCoverGrid" class="jeopardy-cover-grid" data-has-cover="{{ $hasCoverPreview ? '1' : '0' }}">
                            <div id="jeopardyCoverChooser" @if ($hasCoverPreview) hidden @endif>
                                <input id="jeopardyCoverInput" type="file" name="cover_image" accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="hidden">
                                <button type="button" id="jeopardyChooseCoverBtn" class="flex h-12 w-full items-center justify-center gap-2 rounded-xl border border-dashed border-gray-300 bg-white/60 px-4 text-sm font-medium text-gray-500 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 focus:outline-hidden focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-400 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300">
                                    <x-menu.icon name="upload" class="h-4 w-4" />
                                    <span id="jeopardyChooseCoverText">{{ $hasCoverPreview ? __('games.update_cover') : __('games.upload_cover') }}</span>
                                    <span id="jeopardyCoverStatus" class="sr-only">{{ $hasCoverPreview ? ($coverName ?: __('games.cover_selected')) : __('games.cover_none') }}</span>
                                </button>
                            </div>

                            <div id="jeopardyCoverPreview" class="flex items-center gap-2 rounded-xl border border-gray-200 bg-white p-2 dark:border-gray-700 dark:bg-white/[0.04]" @if (! $hasCoverPreview) hidden @endif>
                                <img id="jeopardyCoverPreviewImage" src="{{ $coverPreviewUrl }}" alt="{{ $coverName ?: __('games.cover_selected') }}" class="h-11 w-16 shrink-0 rounded-lg object-cover">
                                <span id="jeopardyCoverPreviewName" class="min-w-0 flex-1 truncate text-sm text-gray-700 dark:text-gray-200">{{ $coverName ?: __('games.cover_selected') }}</span>
                                <button type="button" id="jeopardyChangeCoverBtn" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-600 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300" aria-label="{{ __('games.update_cover') }}" title="{{ __('games.update_cover') }}">
                                    <x-menu.icon name="upload" class="h-5 w-5" />
                                </button>
                                <button type="button" id="jeopardyRemoveCoverBtn" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-error-200 text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10" aria-label="{{ __('games.clear_cover') }}" title="{{ __('games.clear_cover') }}">
                                    <x-menu.icon name="trash-can" class="h-5 w-5" />
                                </button>
                            </div>
                        </div>
                        <p id="jeopardyCoverError" data-builder-error class="mt-2 text-xs text-error-600 dark:text-error-300" hidden></p>
                    </div>
                </div>
            </div>

            <div class="rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                <div class="grid grid-cols-1 gap-4 sm:gap-5 sm:grid-cols-2 xl:grid-cols-3">
                    <div
                        class="builder-anchor"
                        data-builder-field="language"
                        x-data="{
                            language: @js($languageValue),
                            languages: @js($contentLanguages),
                            quickCodes: @js($quickLanguageCodes),
                            selectedLanguage() {
                                return this.languages.find((language) => language.code === this.language) || null;
                            },
                            isQuick(code) {
                                return this.quickCodes.includes(code);
                            },
                            chooseLanguage(code) {
                                if (this.language === code) {
                                    return;
                                }

                                this.language = code;
                                this.$nextTick(() => this.$refs.languageInput.dispatchEvent(new Event('change', { bubbles: true })));
                            },
                            dropdownLabel() {
                                const selected = this.selectedLanguage();

                                return selected && ! this.isQuick(selected.code)
                                    ? selected.native
                                    : @js(__('games.language_other'));
                            },
                        }"
                        x-on:jeopardy-language-restore="language = $event.detail"
                    >
                        <div data-builder-label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="sparkles" class="h-4 w-4 text-brand-500" />
                            <span id="jeopardyLanguageLabel">{{ __('games.fields.language') }}<span class="text-error-500" aria-hidden="true">*</span></span>
                        </div>
                        <input type="hidden" id="jeopardyLanguage" name="language" value="{{ $languageValue }}" :value="language" x-ref="languageInput">
                        <div class="grid grid-cols-5 gap-1.5" role="group" aria-labelledby="jeopardyLanguageLabel" data-builder-control>
                            @foreach ($quickLanguages as $language)
                                <button type="button" @click="chooseLanguage(@js($language['code']))" :aria-pressed="language === @js($language['code']) ? 'true' : 'false'" title="{{ $language['english'] }}" class="h-10 min-w-0 rounded-xl border px-1 text-xs font-medium transition sm:text-sm" :class="language === @js($language['code']) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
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
                                on-select="chooseLanguage(option.code)"
                                trigger-label="dropdownLabel()"
                                trigger-class="selectedLanguage() && ! isQuick(selectedLanguage().code) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : ''"
                                icon="sparkles"
                                :search-placeholder="__('games.language_search_placeholder')"
                                :empty-text="__('games.language_search_empty')"
                            />
                        </div>
                        <p id="jeopardyLanguageError" data-builder-error class="mt-2 text-xs text-error-600 dark:text-error-300" hidden></p>
                    </div>

                    <div class="builder-anchor" data-builder-field="subject" tabindex="-1">
                        <label for="jeopardySubjectSelect" data-builder-label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.subject') }}<span class="text-error-500">*</span></span>
                        </label>
                        <select id="jeopardySubjectSelect" name="subject_id" required data-builder-control class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-400 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:disabled:bg-gray-950">
                            <option value="">{{ $gradeValue !== '' ? __('games.select_subject') : __('games.select_grade_first') }}</option>
                            @foreach ($subjectOptions as $subject)
                                <option value="{{ $subject['id'] }}" @selected($subjectValue === (string) $subject['id'])>{{ $subject['name'] }}</option>
                            @endforeach
                        </select>
                        <p id="jeopardySubjectError" data-builder-error class="mt-2 text-xs text-error-600 dark:text-error-300" hidden></p>
                    </div>

                    <div class="builder-anchor" data-builder-field="visibility" role="group" aria-labelledby="jeopardyVisibilityLabel">
                        <div id="jeopardyVisibilityLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" />
                            {{ __('games.fields.visibility') }}
                        </div>
                        <div id="jeopardyVisibilityGroup" class="grid grid-cols-2 gap-2">
                            <label
                                data-visibility-card="public"
                                class="flex cursor-pointer items-center justify-center rounded-xl border px-4 py-2.5 text-sm font-medium transition-all duration-200 {{ $visibility === \App\Services\Games\GameContentService::VISIBILITY_PUBLIC ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5' }}"
                            >
                                <input
                                    id="jeopardyVisibilityPublic"
                                    type="radio"
                                    name="visibility"
                                    value="public"
                                    data-visibility-input
                                    class="sr-only"
                                    @checked($visibility === \App\Services\Games\GameContentService::VISIBILITY_PUBLIC)
                                >
                                {{ __('games.public_label') }}
                            </label>
                            <label
                                data-visibility-card="private"
                                class="flex cursor-pointer items-center justify-center rounded-xl border px-4 py-2.5 text-sm font-medium transition-all duration-200 {{ $visibility === \App\Services\Games\GameContentService::VISIBILITY_PRIVATE ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5' }}"
                            >
                                <input
                                    id="jeopardyVisibilityPrivate"
                                    type="radio"
                                    name="visibility"
                                    value="private"
                                    required
                                    data-visibility-input
                                    class="sr-only"
                                    @checked($visibility === \App\Services\Games\GameContentService::VISIBILITY_PRIVATE)
                                >
                                {{ __('games.private_label') }}
                            </label>
                        </div>
                        <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ __('games.visibility_hint') }}</p>
                        <p id="jeopardyVisibilityError" data-builder-error class="mt-2 text-xs text-error-600 dark:text-error-300" hidden></p>
                    </div>
                </div>
            </div>
    </x-games.builder-panel>

    <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
        <div class="px-5 py-5">
            <div class="qb-head builder-anchor" data-builder-field="board" tabindex="-1">
                <div class="qb-title-wrap">
                    <div>
                        <h2 class="qb-title" data-builder-label>{{ __('jeopardy.builder.board_title') }}</h2>
                        <p class="qb-subtitle">{{ __('jeopardy.builder.board_subtitle') }}</p>
                        <p id="jeopardyBoardError" data-builder-error class="mt-1 text-xs text-error-600 dark:text-error-300" hidden></p>
                    </div>
                </div>
            </div>

            <div class="qb-toolbar">
                <div class="qb-toolbar-left">
                    <button class="btn action-btn action-create" type="button" id="qbAddColumnBtn">
                        <x-menu.icon name="column-insert" class="h-4 w-4" aria-hidden="true" />
                        <span>{{ __('jeopardy.builder.add_column') }}</span>
                    </button>
                    <button class="btn action-btn action-row" type="button" id="qbAddRowBtn">
                        <x-menu.icon name="row-insert" class="h-4 w-4" aria-hidden="true" />
                        <span>{{ __('jeopardy.builder.add_row') }}</span>
                    </button>
                    <button class="btn action-btn action-row-alt" type="button" id="qbRemoveRowBtn">
                        <x-menu.icon name="row-remove" class="h-4 w-4" aria-hidden="true" />
                        <span>{{ __('jeopardy.builder.remove_row') }}</span>
                    </button>
                </div>

            </div>

            <div class="qb-readiness" id="qbReadiness">
                <div class="qb-readiness-text" id="qbReadinessText"></div>
                <div class="qb-readiness-sub" id="qbReadinessSub"></div>
                <div class="qb-readiness-bar">
                    <span id="qbReadinessBar"></span>
                </div>
            </div>

            <div class="qb-board-shell">
                <div class="qb-board-scroll">
                    <div id="qbBoard" class="qb-board" role="group" aria-label="{{ __('jeopardy.builder.board_title') }}"></div>
                </div>
            </div>
        </div>
    </section>

    <x-games.builder-footer>
        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-end">
            <a
                href="{{ $cancelHref }}"
                class="inline-flex items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
            >
                {{ $cancelLabel }}
            </a>

            <button id="jeopardyBuilderSubmitBtn" type="submit" disabled aria-busy="false" class="inline-flex min-w-[220px] items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:bg-brand-500">
                <span data-submit-busy hidden class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true"></span>
                <x-menu.icon name="check" class="h-4 w-4" data-submit-idle />
                <span data-submit-idle>{{ $submitLabel }}</span>
                <span data-submit-busy hidden>{{ __('games.builder.saving') }}</span>
            </button>
        </div>
    </x-games.builder-footer>

    <div id="jeopardyBuilderSubmitFields"></div>

    <div id="qbModal" class="qb-modal" data-modal-layer="question" hidden>
        <div class="qb-modal-overlay" data-modal-close></div>
        <div class="qb-modal-card" role="dialog" aria-modal="true" aria-labelledby="qbModalTitle" tabindex="-1">
            <button type="button" class="qb-modal-close" data-modal-close aria-label="{{ __('navigation.close') }}">
                <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
            </button>

            <div class="qb-modal-head">
                <h3 id="qbModalTitle" data-add-title="{{ __('jeopardy.builder.modal_title_add') }}" data-edit-title="{{ __('jeopardy.builder.modal_title_edit') }}">{{ __('jeopardy.builder.modal_title_add') }}</h3>
                <span class="qb-modal-sep" aria-hidden="true">&middot;</span>
                <span class="qb-modal-meta-value" id="qbModalCategory">{{ __('jeopardy.builder.category_label') }}</span>
                <span class="qb-modal-sep" aria-hidden="true">&middot;</span>
                <span class="qb-modal-meta-value" id="qbModalPoints">100</span>
            </div>

            <div class="qb-modal-form" id="qbModalForm">
                <input type="hidden" id="qbModalQuestionId" value="">
                <input type="hidden" id="qbModalCellCategory" value="">
                <input type="hidden" id="qbModalCellPoints" value="">
                <input type="hidden" id="qbContentType" value="text">

                <div class="qb-type-tabs" role="tablist" aria-label="{{ __('jeopardy.builder.content_type') }}">
                    <button type="button" id="qbTypeTabText" class="qb-type-tab is-active" role="tab" aria-selected="true" aria-controls="qbTextBlock" data-content-type="text">
                        <x-menu.icon name="article" />
                        <span>{{ __('jeopardy.builder.type_text') }}</span>
                    </button>
                    <button type="button" id="qbTypeTabImage" class="qb-type-tab" role="tab" aria-selected="false" aria-controls="qbImageBlock" data-content-type="image">
                        <x-menu.icon name="image" />
                        <span>{{ __('jeopardy.builder.type_image') }}</span>
                    </button>
                </div>

                <div id="qbTextBlock" class="qb-field" role="tabpanel" aria-labelledby="qbTypeTabText">
                    <div class="qb-field-head">
                        <label for="qbQuestionText">{{ __('jeopardy.builder.question_text') }}</label>
                        <x-games.fx-button class="fx-open qb-fx" tabindex="0" target="#qbQuestionText" :label="__('jeopardy.builder.question_text')" />
                    </div>
                    <textarea id="qbQuestionText" rows="4" maxlength="2000" placeholder="{{ __('jeopardy.builder.question_placeholder') }}"></textarea>
                </div>

                <div id="qbImageBlock" class="qb-field" role="tabpanel" aria-labelledby="qbTypeTabImage" style="display:none;">
                    <label>{{ __('jeopardy.builder.type_image') }}</label>

                    <div class="qb-image-row">
                        <div class="qb-image-frame">
                            <div id="qbImagePreview" class="qb-image-thumb" style="display:none;"></div>
                            <div class="qb-image-actions">
                                <button type="button" class="qb-image-action" id="qbImageViewBtn" hidden aria-label="{{ __('games.builder.preview_image') }}" title="{{ __('games.builder.preview_image') }}">
                                    <x-menu.icon name="eye" />
                                </button>
                                <button type="button" class="qb-image-action qb-image-action--danger" id="qbImageRemoveBtn" hidden aria-label="{{ __('games.builder.remove_image') }}" title="{{ __('games.builder.remove_image') }}">
                                    <x-menu.icon name="trash" />
                                </button>
                            </div>
                        </div>

                        <button type="button" class="btn action-btn action-create" id="qbUploadBtn">{{ __('jeopardy.builder.upload_image') }}</button>
                    </div>

                    <p id="qbImageStatus" class="qb-image-status" role="status" aria-live="polite" hidden></p>

                    <input type="file" id="qbFileInput" accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" style="display:none;">
                    <input type="hidden" id="qbImageUrl" value="">

                    <div class="qb-field-head" style="margin-top:10px;">
                        <label for="qbImageCaption">{{ __('jeopardy.builder.image_caption') }}</label>
                        <x-games.fx-button class="fx-open qb-fx" tabindex="0" target="#qbImageCaption" :label="__('jeopardy.builder.image_caption')" />
                    </div>
                    <input type="text" id="qbImageCaption" maxlength="255" placeholder="{{ __('jeopardy.builder.image_caption_placeholder') }}">
                </div>

                <div class="qb-field">
                    <div class="qb-field-head">
                        <label for="qbAnswerText">{{ __('jeopardy.builder.answer_text') }}</label>
                        <x-games.fx-button class="fx-open qb-fx" tabindex="0" target="#qbAnswerText" :label="__('jeopardy.builder.answer_text')" />
                    </div>
                    <textarea id="qbAnswerText" rows="3" maxlength="2000" placeholder="{{ __('jeopardy.builder.answer_placeholder') }}"></textarea>
                </div>

                <div class="qb-modal-actions">
                    <button type="button" class="btn action-btn action-danger" id="qbDeleteQuestionBtn" style="display:none;">{{ __('jeopardy.builder.delete_question') }}</button>
                    <button type="button" class="btn action-btn action-cancel" data-modal-close>{{ __('common.cancel') }}</button>
                    <button type="button" id="qbSaveQuestionBtn" class="btn action-btn action-save">{{ __('common.save') }}</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Formula input is handled by the shared AsciiMath editor
         (resources/js/lib/formula-editor.js), booted via games-formula.js. --}}

    <div id="qbDialog" class="qb-modal" data-modal-layer="dialog" hidden>
        <div class="qb-modal-overlay" data-dialog-close></div>
        <div class="qb-modal-card qb-dialog-card" role="alertdialog" aria-modal="true" aria-labelledby="qbDialogTitle" aria-describedby="qbDialogMessage" tabindex="-1">
            <button type="button" class="qb-modal-close" data-dialog-close aria-label="{{ __('navigation.close') }}">
                <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
            </button>
            <h3 id="qbDialogTitle">{{ __('jeopardy.builder.confirm_title') }}</h3>
            <p id="qbDialogMessage" class="qb-dialog-message"></p>
            <div class="qb-modal-actions">
                <button type="button" class="btn action-btn action-cancel" id="qbDialogCancel">{{ __('common.cancel') }}</button>
                <button type="button" class="btn action-btn action-save" id="qbDialogOk">{{ __('common.continue') }}</button>
            </div>
        </div>
    </div>

    <div id="qbCategoryModal" class="qb-modal" data-modal-layer="category" hidden>
        <div class="qb-modal-overlay" data-category-modal-close></div>
        <div class="qb-modal-card qb-dialog-card" role="dialog" aria-modal="true" aria-labelledby="qbCategoryModalTitle" tabindex="-1">
            <button type="button" class="qb-modal-close" data-category-modal-close aria-label="{{ __('navigation.close') }}">
                <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
            </button>

            <h3 id="qbCategoryModalTitle">{{ __('jeopardy.builder.rename_category') }}</h3>

            <div id="qbCategoryModalForm" class="qb-category-modal-form">
                <input type="hidden" id="qbCategoryOldName" value="">
                <div class="qb-field">
                    <label for="qbCategoryNameInput">{{ __('jeopardy.builder.category_name') }}</label>
                    <input type="text" id="qbCategoryNameInput" maxlength="120" placeholder="{{ __('jeopardy.builder.category_placeholder') }}">
                    <small class="qb-category-help">{{ __('jeopardy.builder.category_help') }}</small>
                    <p id="qbCategoryModalError" class="qb-category-error" hidden></p>
                </div>

                <div class="qb-modal-actions">
                    <button type="button" class="btn action-btn action-cancel" data-category-modal-close>{{ __('common.cancel') }}</button>
                    <button type="button" id="qbCategorySaveBtn" class="btn action-btn action-save">{{ __('common.save') }}</button>
                </div>
            </div>
        </div>
    </div>

    {{-- The preview opens from inside the question modal, so it has to sit on
         the layer above it rather than behind. --}}
    @include('pages.games.partials.image-lightbox', ['layer' => 'z-[100190]'])

    <script nonce="{{ $cspNonce }}">
        (function () {
            function bindCounter(inputId, countId, max) {
                var input = document.getElementById(inputId);
                var count = document.getElementById(countId);
                if (!input || !count) {
                    return;
                }
                var update = function () {
                    count.textContent = (input.value ? input.value.length : 0) + '/' + max;
                };
                input.addEventListener('input', update);
                update();
            }
            function init() {
                bindCounter('jeopardyTitle', 'jeopardyTitleCount', 150);
                bindCounter('jeopardyDescription', 'jeopardyDescCount', 300);
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', init);
            } else {
                init();
            }
        })();
    </script>
</form>
