@extends('layouts.app')

@php
    use App\Support\Localization;

    $slideCounts = [6, 8, 10, 15];
    $levels = [
        ['key' => 'school', 'icon' => 'book-open'],
        ['key' => 'college', 'icon' => 'article'],
        ['key' => 'university', 'icon' => 'crown'],
    ];
    $labels = [
        'templateAuto' => __('materials.template_auto'),
        'selectGrade' => __('materials.select_grade'),
        'selectSubject' => __('materials.select_subject'),
        'otherSubject' => __('materials.other_subject'),
        'topicFound' => trans('materials.presentation_topic_found'),
        'topicUseTyped' => trans('materials.presentation_topic_use'),
        'topicUseEmpty' => trans('materials.presentation_topic_use_empty'),
        'topicRequired' => __('materials.errors.presentation_topic_required'),
        'gradeRequired' => __('materials.errors.presentation_grade_required'),
        'subjectRequired' => __('materials.errors.presentation_subject_required'),
        'templateRequired' => __('materials.errors.presentation_template_required'),
        'languageRequired' => __('materials.errors.language_required'),
        'redirectMissing' => __('materials.errors.redirect_missing'),
        'generationWaiting' => __('materials.messages.generation_waiting'),
        'aiFailed' => __('materials.errors.ai_failed'),
        'aiWaitEnded' => __('materials.errors.ai_wait_ended'),
        'savedTitle' => __('materials.saved_title'),
        'quarter' => __('materials.quarter'),
        'week' => __('materials.week'),
        'meter' => trans('materials.presentation_meter'),
        'templateCount' => trans('materials.template_count'),
        'meterUnlimited' => trans('materials.presentation_meter_unlimited'),
        'previewPlaceholder' => trans('materials.presentation_topic_label'),
    ];
@endphp

@section('content')
    <section
        x-data="presentationMaterial({
            owner: @js((string) auth()->id()),
            catalog: @js($catalog),
            quickLanguages: @js($quickLanguages),
            restLanguages: @js($restLanguages),
            templates: @js($templates),
            templateFallback: @js($templateFallback),
            usage: @js($usage),
            labels: @js($labels),
            defaultLanguage: @js(app()->getLocale()),
            gated: @js((bool) $gate),
            routes: {
                generate: @js(route('api.presentation.deck.generate')),
                savedIndex: @js(Localization::path('/materials/saved')),
                preview: '/presentation-edu/deck-viewer/preview.html',
            }
        })"
        class="material-page space-y-4"
    >

        <div class="material-print-hide pres-head">
            <a href="{{ Localization::path('/materials') }}" class="pres-head__back" aria-label="{{ __('materials.back') }}">
                <x-menu.icon name="chevron-left" class="h-5 w-5" />
            </a>
            <div class="pres-head__copy">
                <h1 class="pres-head__title">{{ __('materials.presentation_title') }}</h1>
                <p class="pres-head__subtitle">{{ __('materials.presentation_official_subtitle') }}</p>
            </div>
            <p class="pres-head__meter" data-presentation-meter x-text="meterText()"></p>
        </div>

        @if ($gate)
            <section
                role="alert"
                aria-labelledby="presentation-gate-title"
                data-presentation-gate="{{ $gate['reason'] }}"
                class="overflow-hidden rounded-2xl border border-warning-200 bg-warning-50 dark:border-warning-500/30 dark:bg-warning-500/10"
            >
                <div class="flex flex-col gap-4 p-4 sm:flex-row sm:items-start sm:gap-5 sm:p-6">
                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-warning-600 text-white shadow-theme-xs dark:bg-warning-500">
                        <x-menu.icon name="warning" class="h-5 w-5" aria-hidden="true" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <h2 id="presentation-gate-title" class="break-words text-lg font-semibold text-warning-950 dark:text-warning-50">{{ $gate['title'] }}</h2>
                        <p class="mt-1.5 break-words text-sm leading-6 text-warning-800 dark:text-warning-100">{{ $gate['message'] }}</p>
                        @if ($gate['renewal'])
                            <p class="mt-2 flex items-start gap-1.5 text-sm font-medium text-warning-900 dark:text-warning-50" data-presentation-gate-renewal>
                                <x-menu.icon name="calendar" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="min-w-0">{{ $gate['renewal'] }}</span>
                            </p>
                        @endif
                        <div class="mt-5 flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                            <a href="{{ $gate['action']['url'] }}" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-center text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600" data-presentation-gate-action>
                                <x-menu.icon :name="$gate['action']['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="min-w-0">{{ $gate['action']['label'] }}</span>
                            </a>
                        </div>
                    </div>
                </div>
            </section>
        @else
            <div class="pres-grid material-print-hide" :class="{ 'is-busy': busy || redirecting }">
                <div class="pres-card">
                    <h2 class="pres-card__title">{{ __('materials.presentation_details') }}</h2>

                    <div class="pres-field">
                        <span class="pres-label" id="presentation-grade-label">{{ __('materials.presentation_field_grade') }}</span>
                        <div id="presentation-grade-group" class="pres-grades" role="radiogroup" aria-labelledby="presentation-grade-label" @keydown="moveRadio($event)">
                            <template x-for="(grade, index) in catalog.grades" :key="grade.id">
                                <button
                                    type="button"
                                    role="radio"
                                    @click="chooseGrade(grade)"
                                    :aria-checked="Number(form.grade_id) === Number(grade.id) ? 'true' : 'false'"
                                    :tabindex="radioTabIndex(Number(form.grade_id) === Number(grade.id), index === 0, hasGrade())"
                                    :disabled="busy || redirecting"
                                    class="pres-grade"
                                    :class="Number(form.grade_id) === Number(grade.id) ? 'is-selected' : ''"
                                    x-text="gradeButtonLabel(grade)"></button>
                            </template>
                            <button
                                type="button"
                                role="radio"
                                @click="openOther('grade')"
                                :aria-checked="otherField === 'grade' || customGrade() ? 'true' : 'false'"
                                :tabindex="radioTabIndex(otherField === 'grade' || customGrade(), false, hasGrade())"
                                :disabled="busy || redirecting"
                                class="pres-grade pres-grade--other"
                                :class="otherField === 'grade' || customGrade() ? 'is-selected' : ''"
                                data-presentation-other-grade
                            >{{ __('materials.other_entry') }}</button>
                        </div>
                        <div x-show="otherField === 'grade' || customGrade()" x-cloak class="pres-other">
                            <label class="sr-only" for="presentation-other-grade">{{ __('materials.other_grade') }}</label>
                            <input id="presentation-other-grade" x-ref="otherGradeInput" x-model="otherGrade" @input="applyOtherGrade()" type="text" maxlength="80" class="pres-input" placeholder="{{ __('materials.other_grade') }}">
                        </div>
                        <p id="presentation-grade-error" x-show="fieldErrors.grade" x-cloak class="pres-error" x-text="fieldErrors.grade" role="alert"></p>
                    </div>

                    <div class="pres-field">
                        <label class="pres-label" for="presentation-subject">{{ __('materials.presentation_field_subject') }}</label>
                        <x-games.searchable-select
                            options="subjectOptions()"
                            option-key="option.id"
                            option-value="option.id"
                            option-label="option.label"
                            selected="subjectChoice"
                            on-select="pickSubject(option)"
                            trigger-label="subjectTriggerLabel()"
                            disabled="busy || redirecting || !hasGrade()"
                            icon="book-open"
                            trigger-id="presentation-subject"
                            invalid="Boolean(fieldErrors.subject)"
                            error-id="presentation-subject-error"
                            :search-placeholder="__('materials.presentation_subject_search')"
                            :empty-text="__('materials.presentation_subject_empty')"
                        />
                        <div x-show="subjectChoice === 'other'" x-cloak class="pres-other">
                            <label class="sr-only" for="presentation-other-subject">{{ __('materials.other_subject') }}</label>
                            <input id="presentation-other-subject" x-ref="otherSubjectInput" x-model="otherSubject" @input="applyOtherSubject()" type="text" maxlength="100" class="pres-input" placeholder="{{ __('materials.other_subject') }}">
                        </div>
                        <p id="presentation-subject-error" x-show="fieldErrors.subject" x-cloak class="pres-error" x-text="fieldErrors.subject" role="alert"></p>
                    </div>

                    <div class="pres-field">
                        <label class="pres-label" for="presentation-topic">{{ __('materials.presentation_field_topic') }}</label>
                        <div class="pres-topic">
                            <textarea
                                id="presentation-topic"
                                x-model="form.topic"
                                @input="fieldErrors.topic = ''"
                                rows="2"
                                maxlength="200"
                                class="pres-input pres-topic__input"
                                :aria-invalid="fieldErrors.topic ? 'true' : 'false'"
                                :aria-describedby="fieldErrors.topic ? 'presentation-topic-error presentation-topic-hint' : 'presentation-topic-hint'"
                                placeholder="{{ __('materials.presentation_topic_placeholder') }}"></textarea>
                            <div class="pres-topic__foot">
                                <p id="presentation-topic-hint" class="pres-hint">{{ __('materials.presentation_topic_hint') }}</p>
                                <button type="button" @click="openTopicPicker()" class="pres-topic__pick" data-topic-picker-open>
                                    <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                                    <span>{{ __('materials.open_topic_list') }}</span>
                                </button>
                            </div>
                        </div>
                        <p id="presentation-topic-error" x-show="fieldErrors.topic" x-cloak class="pres-error" x-text="fieldErrors.topic" role="alert"></p>
                    </div>

                    <div class="pres-row">
                        <div class="pres-field">
                            <label class="pres-label" for="presentation-language">{{ __('materials.presentation_field_language') }}</label>
                            <x-games.searchable-select
                                options="languageOptions()"
                                option-key="option.code"
                                option-value="option.code"
                                option-label="option.native"
                                option-search="option.native + ' ' + option.english + ' ' + option.code"
                                selected="form.lang"
                                on-select="form.lang = option.code"
                                trigger-label="languageTriggerLabel()"
                                disabled="busy || redirecting"
                                icon="globe"
                                trigger-id="presentation-language"
                                :search-placeholder="__('materials.language_search')"
                                :empty-text="__('materials.language_empty')"
                            />
                        </div>

                        <div class="pres-field">
                            <span class="pres-label" id="presentation-slides-label">{{ __('materials.presentation_slide_count') }}</span>
                            <div class="pres-segment" role="radiogroup" aria-labelledby="presentation-slides-label" @keydown="moveRadio($event)">
                                @foreach ($slideCounts as $count)
                                    <button
                                        type="button"
                                        role="radio"
                                        @click="form.slide_count = {{ $count }}"
                                        :aria-checked="form.slide_count === {{ $count }} ? 'true' : 'false'"
                                        :tabindex="radioTabIndex(form.slide_count === {{ $count }}, false, true)"
                                        :disabled="busy || redirecting"
                                        class="pres-segment__item"
                                        :class="form.slide_count === {{ $count }} ? 'is-selected' : ''"
                                    >{{ $count }}</button>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <div class="pres-advanced">
                        <button
                            type="button"
                            @click="advancedOpen = !advancedOpen"
                            :aria-expanded="advancedOpen ? 'true' : 'false'"
                            aria-controls="presentation-advanced"
                            class="pres-advanced__toggle"
                            data-presentation-advanced
                        >
                            <span>{{ __('materials.presentation_field_settings') }}</span>
                            <x-menu.icon name="chevron-down" class="pres-advanced__arrow h-4 w-4" aria-hidden="true" />
                        </button>
                        <div id="presentation-advanced" x-show="advancedOpen" x-cloak class="pres-advanced__body">
                            <div class="pres-field">
                                <span class="pres-label" id="presentation-level-label">{{ __('materials.presentation_level') }}</span>
                                <div class="pres-segment pres-segment--level" role="radiogroup" aria-labelledby="presentation-level-label" @keydown="moveRadio($event)">
                                    @foreach ($levels as $level)
                                        <button
                                            type="button"
                                            role="radio"
                                            @click="form.level = @js($level['key'])"
                                            :aria-checked="form.level === @js($level['key']) ? 'true' : 'false'"
                                            :tabindex="radioTabIndex(form.level === @js($level['key']), false, true)"
                                            :disabled="busy || redirecting"
                                            class="pres-segment__item"
                                            :class="form.level === @js($level['key']) ? 'is-selected' : ''"
                                        >{{ __('materials.'.$level['key']) }}</button>
                                    @endforeach
                                </div>
                            </div>
                            <div class="pres-field">
                                <label class="pres-label" for="presentation-brief">{{ __('materials.presentation_brief_label') }}</label>
                                <input id="presentation-brief" x-model="form.brief" type="text" maxlength="600" class="pres-input" :disabled="busy || redirecting" aria-describedby="presentation-brief-hint">
                                <p id="presentation-brief-hint" class="pres-hint">{{ __('materials.presentation_brief_hint') }}</p>
                            </div>
                        </div>
                    </div>

                    <div class="pres-submit">
                        <button
                            type="button"
                            @click="generate()"
                            :disabled="busy || redirecting"
                            :aria-busy="(busy || redirecting) ? 'true' : 'false'"
                            class="pres-generate"
                            data-presentation-submit
                        >
                            <span x-show="!(busy || redirecting)" class="pres-generate__content">
                                <x-menu.icon name="sparkles" class="h-4 w-4" aria-hidden="true" />
                                {{ __('materials.presentation_generate') }}
                            </span>
                            <span x-show="busy || redirecting" x-cloak class="pres-generate__content">
                                <span class="material-action__spinner" aria-hidden="true"></span>
                                {{ __('materials.generating') }}
                            </span>
                        </button>
                        <p x-show="busy || redirecting" x-cloak class="pres-waiting" role="status" aria-live="polite" x-text="waitingMessage || @js(__('materials.generating'))"></p>
                    </div>
                </div>

                <div class="pres-card pres-card--design">
                    <h2 class="pres-card__title">{{ __('materials.presentation_design') }}</h2>

                    <div class="pres-preview">
                        <iframe
                            x-ref="preview"
                            class="pres-preview__frame"
                            :src="routes.preview"
                            title="{{ __('materials.presentation_preview_label') }}"
                            tabindex="-1"
                            @load="previewReady = true; pushPreview()"
                            data-presentation-preview
                        ></iframe>
                    </div>
                    <p class="pres-preview__caption">{{ __('materials.presentation_preview_caption') }}</p>
                    <p x-show="form.theme === 'auto'" x-cloak class="pres-preview__note">{{ __('materials.presentation_preview_auto') }}</p>

                    <div class="pres-field">
                        <span class="pres-label" id="presentation-gallery-label">{{ __('materials.presentation_templates_label') }}</span>
                        <p class="pres-hint" data-template-count x-text="templateCountLabel()"></p>
                        <div class="presentation-template-grid" role="radiogroup" aria-labelledby="presentation-gallery-label" @keydown="moveRadio($event)">
                            <button
                                type="button"
                                role="radio"
                                @click="chooseTemplate('auto')"
                                :aria-checked="form.theme === 'auto' ? 'true' : 'false'"
                                :tabindex="radioTabIndex(form.theme === 'auto', false, true)"
                                class="presentation-template"
                                :class="form.theme === 'auto' ? 'is-selected' : ''"
                            >
                                <span class="presentation-template__preview presentation-template__preview--auto">
                                    <x-menu.icon name="sparkles" class="h-6 w-6" aria-hidden="true" />
                                </span>
                                <span class="presentation-template__label">{{ __('materials.template_auto') }}</span>
                            </button>
                            <template x-for="template in templates" :key="template.id">
                                <button
                                    type="button"
                                    role="radio"
                                    @click="chooseTemplate(template.id)"
                                    :aria-checked="form.theme === template.id ? 'true' : 'false'"
                                    :tabindex="radioTabIndex(form.theme === template.id, false, true)"
                                    class="presentation-template"
                                    :class="form.theme === template.id ? 'is-selected' : ''"
                                >
                                    <img class="presentation-template__preview" :src="template.preview" :alt="template.label" width="320" height="180" loading="lazy">
                                    <span class="presentation-template__label" x-text="template.label"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>
            </div>

            <div
                x-data="uiModal({ close() { outcome = null } })"
                x-effect="sync(Boolean(outcome))"
                x-show="Boolean(outcome)"
                x-cloak
                class="material-modal-backdrop print:hidden"
                @keydown.escape.window="requestClose()"
                @keydown.tab="trapFocus($event)"
            >
                <div x-ref="dialog" class="material-modal pres-failure outline-none" role="alertdialog" aria-modal="true" aria-labelledby="presentation-failure-title" tabindex="-1" data-presentation-failure>
                    <div class="pres-failure__body">
                        <span class="pres-failure__mark" aria-hidden="true">
                            <x-menu.icon name="warning" class="h-6 w-6" />
                        </span>
                        <h2 id="presentation-failure-title" class="pres-failure__title">{{ __('materials.presentation_failed_title') }}</h2>
                        <p class="pres-failure__text">
                            <span x-text="outcome ? outcome.before : ''"></span><a
                                x-show="outcome && outcome.label"
                                class="pres-failure__link"
                                :href="outcome && outcome.url ? outcome.url : '#'"
                                x-text="outcome ? outcome.label : ''"></a><span x-text="outcome ? outcome.after : ''"></span>
                        </p>
                        <p x-show="attemptId" x-cloak class="pres-failure__id" data-presentation-attempt>
                            {{ __('materials.presentation_attempt_id') }} <code x-text="attemptId"></code>
                        </p>
                    </div>
                    <div class="pres-failure__actions">
                        <button type="button" @click="outcome = null" class="pres-failure__close">{{ __('materials.presentation_failed_close') }}</button>
                        <button type="button" @click="outcome = null; generate()" :disabled="busy || redirecting" class="pres-failure__retry" data-presentation-retry>
                            <x-menu.icon name="sparkles" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('materials.presentation_failed_retry') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <div
                x-data="uiModal({ close() { closeTopicPicker() } })"
                x-effect="sync(topicModalOpen)"
                x-show="topicModalOpen"
                x-cloak
                class="material-modal-backdrop print:hidden"
                @keydown.escape.window="requestClose()"
                @keydown.tab="trapFocus($event)"
            >
                <div x-ref="dialog" class="material-modal pres-picker outline-none" role="dialog" aria-modal="true" aria-labelledby="presentation-topic-modal-title" tabindex="-1">
                    <div class="pres-picker__head">
                        <div class="min-w-0">
                            <h2 id="presentation-topic-modal-title" class="pres-picker__title">{{ __('materials.choose_topic') }}</h2>
                            <p class="pres-picker__sub" x-text="topicPickerSubtitle()"></p>
                        </div>
                        <button type="button" @click="closeTopicPicker()" class="material-modal-close" aria-label="{{ __('navigation.close') }}">
                            <x-menu.icon name="x" class="h-4 w-4" />
                        </button>
                    </div>

                    <div class="pres-picker__search">
                        <x-menu.icon name="search" class="pres-picker__search-icon h-4 w-4" aria-hidden="true" />
                        <input
                            x-ref="topicSearchInput"
                            x-model="topicSearch"
                            @input="topicHighlight = 0"
                            @keydown.arrow-down.prevent="moveTopic(1)"
                            @keydown.arrow-up.prevent="moveTopic(-1)"
                            @keydown.enter.prevent="commitTopicPick()"
                            type="search"
                            class="pres-picker__input"
                            role="combobox"
                            aria-controls="presentation-topic-list"
                            :aria-expanded="filteredTopics().length > 0 ? 'true' : 'false'"
                            placeholder="{{ __('materials.search_topic') }}">
                        <button type="button" x-show="topicSearch" x-cloak @click="topicSearch = ''; $refs.topicSearchInput.focus()" class="pres-picker__clear" aria-label="{{ __('navigation.close') }}">
                            <x-menu.icon name="x" class="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                    </div>

                    <div id="presentation-topic-list" class="pres-picker__list" role="listbox" x-show="filteredTopics().length > 0">
                        <template x-for="(topic, index) in filteredTopics()" :key="`${topic.subject_id}-${topic.grade_id}-${topic.slug}`">
                            <button
                                type="button"
                                role="option"
                                @click="chooseCatalogTopic(topic)"
                                @mousemove="topicHighlight = index"
                                :aria-selected="index === topicHighlight ? 'true' : 'false'"
                                class="pres-picker__item"
                                :class="index === topicHighlight ? 'is-active' : ''"
                            >
                                <span class="pres-picker__index" x-text="topic.week || topic.quarter || '·'"></span>
                                <span class="pres-picker__text">
                                    <strong x-text="topic.label"></strong>
                                    <small x-text="topicTimeline(topic) || form.subject_name"></small>
                                </span>
                                <x-menu.icon name="arrow-right" class="pres-picker__go h-4 w-4" aria-hidden="true" />
                            </button>
                        </template>
                    </div>

                    <div x-show="filteredTopics().length === 0" class="pres-picker__empty">
                        <p x-text="catalog.topics.length === 0 || !form.subject_id ? @js(__('materials.topic_picker_empty')) : @js(__('materials.presentation_topic_search_empty'))"></p>
                    </div>

                    <div class="pres-picker__foot">
                        <button type="button" @click="useTypedTopic()" :disabled="!typedTopicIsUsable()" class="pres-picker__use" data-topic-use-typed>
                            <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                            <span x-text="typedTopicLabel()"></span>
                        </button>
                    </div>
                </div>
            </div>
        @endif
    </section>
@endsection
