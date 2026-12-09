@extends('layouts.app')

@php
    use App\Support\Localization;
    use Illuminate\Support\Js;

    $slideCounts = [6, 8, 10, 15];
    $levels = [
        ['key' => 'school', 'icon' => 'book-open'],
        ['key' => 'college', 'icon' => 'article'],
        ['key' => 'university', 'icon' => 'crown'],
    ];
    $labels = [
        'selectGrade' => __('materials.select_grade'),
        'selectSubject' => __('materials.select_subject'),
        'selectTopic' => __('materials.select_topic'),
        'otherEntry' => __('materials.other_entry'),
        'templateAuto' => __('materials.template_auto'),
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
    ];
    $subjectIcons = [
        'math' => 'calculator',
        'language' => 'book-open',
        'history' => 'clock',
        'technology' => 'code',
        'science' => 'flask',
        'geography' => 'globe',
        'economics' => 'trending-up',
        'music' => 'music',
        'art' => 'feather',
        'education' => 'users',
        'subject' => 'article',
    ];
@endphp

@section('content')
    <section
        x-data="presentationMaterial({
            owner: @js((string) auth()->id()),
            catalog: @js($catalog),
            quickLanguages: @js($quickLanguages),
            languages: @js($languages),
            templates: @js($templates),
            usage: @js($usage),
            labels: @js($labels),
            defaultLanguage: @js(app()->getLocale()),
            gated: @js((bool) $gate),
            routes: {
                generate: @js(route('api.presentation.deck.generate')),
                savedIndex: @js(Localization::path('/materials/saved')),
            }
        })"
        class="material-page topic-material-page space-y-5"
    >
        <x-materials.outcome-notice />
        <p x-show="outcome && attemptId" x-cloak class="material-print-hide text-xs text-gray-500 dark:text-gray-400" data-presentation-attempt>
            {{ __('materials.presentation_attempt_id') }} <code x-text="attemptId"></code>
        </p>

        <div class="material-print-hide rounded-2xl border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
            <div class="material-toolbar">
                <div class="flex min-w-0 items-start gap-3">
                    <a href="{{ Localization::path('/materials') }}" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-brand-500/15 dark:border-gray-700 dark:text-gray-200" aria-label="{{ __('materials.back') }}">
                        <x-menu.icon name="chevron-left" class="h-5 w-5" />
                    </a>
                    <div class="min-w-0">
                        <h1 class="truncate text-xl font-semibold text-gray-950 dark:text-white">{{ __('materials.presentation_title') }}</h1>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('materials.presentation_official_subtitle') }}</p>
                    </div>
                </div>
                <p class="text-sm font-medium text-gray-600 dark:text-gray-300" data-presentation-meter x-text="meterText()"></p>
            </div>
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
            <div class="topic-create material-print-hide">
                @php
                    $stepMeta = [
                        1 => ['label' => __('materials.presentation_step_grade'), 'value' => 'form.grade_label || '.Js::from(__('materials.select_grade'))],
                        2 => ['label' => __('materials.presentation_step_subject'), 'value' => 'form.subject_name || '.Js::from(__('materials.select_subject'))],
                        3 => ['label' => __('materials.presentation_step_topic'), 'value' => 'form.topic || '.Js::from(__('materials.select_topic'))],
                        4 => ['label' => __('materials.presentation_step_language'), 'value' => 'languageLabel(form.lang)'],
                        5 => ['label' => __('materials.presentation_step_template'), 'value' => 'templateLabel(form.theme)'],
                        6 => ['label' => __('materials.presentation_step_settings'), 'value' => "form.slide_count + ' ' + ".Js::from(__('materials.slides'))],
                    ];
                @endphp

                <nav class="topic-steps" aria-label="{{ __('materials.presentation_steps') }}">
                    @foreach ($stepMeta as $stepNo => $meta)
                        <button
                            type="button"
                            @click="openStep({{ $stepNo }})"
                            class="topic-step"
                            :class="stepStatus({{ $stepNo }})"
                            :disabled="!canOpenStep({{ $stepNo }})"
                            :aria-current="activeStep === {{ $stepNo }} ? 'step' : null">
                            <span class="topic-step__badge">
                                <span x-show="stepStatus({{ $stepNo }}) !== 'complete'">{{ $stepNo }}</span>
                                <x-menu.icon name="check" class="topic-step__check" x-show="stepStatus({{ $stepNo }}) === 'complete'" x-cloak aria-hidden="true" />
                            </span>
                            <span class="topic-step__text">
                                <small>{{ $meta['label'] }}</small>
                                <strong x-text="{{ $meta['value'] }}"></strong>
                            </span>
                        </button>
                    @endforeach
                </nav>

                <div class="topic-panel">
                    <section x-ref="step1" x-show="activeStep === 1" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="layout-grid" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.choose_grade') }}</h2>
                        </div>
                        <div class="topic-grade-grid">
                            <template x-for="grade in catalog.grades" :key="grade.id">
                                <button type="button" @click="chooseGrade(grade)" :disabled="busy || redirecting" class="topic-grade-pill" :class="Number(form.grade_id) === Number(grade.id) ? 'is-selected' : ''" x-text="gradeButtonLabel(grade)"></button>
                            </template>
                            <button type="button" @click="openOther('grade')" :disabled="busy || redirecting" class="topic-grade-pill topic-grade-pill--other" :class="otherField === 'grade' || (!form.grade_id && form.grade_label) ? 'is-selected' : ''">{{ __('materials.other_entry') }}</button>
                        </div>
                        <div x-show="otherField === 'grade'" x-cloak class="topic-panel__nav">
                            <label class="sr-only" for="presentation-other-grade">{{ __('materials.other_grade') }}</label>
                            <input id="presentation-other-grade" x-ref="otherGradeInput" x-model="otherGrade" type="text" maxlength="80" class="topic-modal-search" placeholder="{{ __('materials.other_grade') }}">
                            <button type="button" @click="confirmOther('grade')" :disabled="!otherGrade.trim()" class="topic-btn topic-btn--primary">{{ __('materials.continue') }}</button>
                        </div>
                    </section>

                    <section x-ref="step2" x-show="activeStep === 2" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="book-open" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.choose_subject') }}</h2>
                        </div>

                        @foreach ($subjectIcons as $subjectKey => $iconName)
                            <template id="subject-icon-{{ $subjectKey }}">
                                <x-menu.icon :name="$iconName" class="h-5 w-5" aria-hidden="true" />
                            </template>
                        @endforeach

                        <div class="topic-subject-grid">
                            <template x-for="subject in filteredSubjects()" :key="subject.id">
                                <button type="button" @click="chooseSubject(subject)" class="topic-subject-tile" :class="Number(form.subject_id) === Number(subject.id) ? 'is-selected' : ''">
                                    <span class="topic-subject-tile__icon" x-init="renderSubjectIcon($el, subject.icon_key)"></span>
                                    <span class="topic-subject-tile__label" x-text="subject.label"></span>
                                </button>
                            </template>
                            <button type="button" @click="openOther('subject')" class="topic-subject-tile" :class="otherField === 'subject' || (!form.subject_id && form.subject_name) ? 'is-selected' : ''">
                                <span class="topic-subject-tile__icon"><x-menu.icon name="plus" class="h-5 w-5" aria-hidden="true" /></span>
                                <span class="topic-subject-tile__label">{{ __('materials.other_entry') }}</span>
                            </button>
                        </div>
                        <div x-show="otherField === 'subject'" x-cloak class="topic-panel__nav">
                            <label class="sr-only" for="presentation-other-subject">{{ __('materials.other_subject') }}</label>
                            <input id="presentation-other-subject" x-ref="otherSubjectInput" x-model="otherSubject" type="text" maxlength="100" class="topic-modal-search" placeholder="{{ __('materials.other_subject') }}">
                            <button type="button" @click="confirmOther('subject')" :disabled="!otherSubject.trim()" class="topic-btn topic-btn--primary">{{ __('materials.continue') }}</button>
                        </div>
                    </section>

                    <section x-ref="step3" x-show="activeStep === 3" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="article" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.presentation_topic_label') }}</h2>
                        </div>
                        <label class="sr-only" for="presentation-topic">{{ __('materials.presentation_topic_label') }}</label>
                        <input
                            id="presentation-topic"
                            x-model="form.topic"
                            @input="fieldErrors.topic = ''"
                            type="text"
                            maxlength="200"
                            class="topic-modal-search"
                            :aria-invalid="fieldErrors.topic ? 'true' : 'false'"
                            placeholder="{{ __('materials.presentation_topic_placeholder') }}">
                        <p x-show="fieldErrors.topic" x-cloak class="mt-2 text-sm text-error-500" x-text="fieldErrors.topic" role="alert"></p>
                        <button type="button" @click="openTopicPicker()" class="topic-trigger mt-3" data-topic-picker-open>
                            <span class="topic-trigger__icon"><x-menu.icon name="search" class="h-5 w-5" /></span>
                            <span class="topic-trigger__value">{{ __('materials.open_topic_list') }}</span>
                            <x-menu.icon name="arrow-right" class="topic-trigger__arrow h-4 w-4" />
                        </button>
                        <div class="topic-panel__nav">
                            <button type="button" @click="confirmTopic()" class="topic-btn topic-btn--primary">{{ __('materials.continue') }}</button>
                        </div>
                    </section>

                    <section x-ref="step4" x-show="activeStep === 4" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="globe" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.choose_language') }}</h2>
                        </div>
                        <div class="topic-chip-row">
                            <template x-for="language in quickLanguages" :key="language.code">
                                <button type="button" @click="chooseLanguage(language.code)" class="topic-chip" :class="form.lang === language.code ? 'is-selected' : ''" x-text="language.native"></button>
                            </template>
                        </div>
                        <button type="button" @click="openLanguageModal()" class="topic-trigger mt-3" data-language-modal-open>
                            <span class="topic-trigger__icon"><x-menu.icon name="globe" class="h-5 w-5" /></span>
                            <span class="topic-trigger__value" x-text="languageLabel(form.lang)"></span>
                            <x-menu.icon name="arrow-right" class="topic-trigger__arrow h-4 w-4" />
                        </button>
                        <div class="topic-panel__nav">
                            <button type="button" @click="completeStep(4)" class="topic-btn topic-btn--primary">{{ __('materials.continue') }}</button>
                        </div>
                    </section>

                    <section x-ref="step5" x-show="activeStep === 5" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="layout-grid" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.choose_template') }}</h2>
                        </div>
                        <p class="topic-settings__hint">{{ __('materials.choose_template_hint') }}</p>
                        <p class="topic-settings__hint" data-template-count x-text="templateCountLabel()"></p>
                        <div class="presentation-template-grid">
                            <button type="button" @click="chooseTemplate('auto')" class="presentation-template" :class="form.theme === 'auto' ? 'is-selected' : ''">
                                <span class="presentation-template__preview presentation-template__preview--auto">
                                    <x-menu.icon name="sparkles" class="h-7 w-7" aria-hidden="true" />
                                </span>
                                <span class="presentation-template__label">{{ __('materials.template_auto') }}</span>
                            </button>
                            <template x-for="template in templates" :key="template.id">
                                <button type="button" @click="chooseTemplate(template.id)" class="presentation-template" :class="form.theme === template.id ? 'is-selected' : ''">
                                    <img class="presentation-template__preview" :src="template.preview" :alt="template.label" width="320" height="180" loading="lazy">
                                    <span class="presentation-template__label" x-text="template.label"></span>
                                </button>
                            </template>
                        </div>
                    </section>

                    <section x-ref="step6" x-show="activeStep === 6" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="settings" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.question_settings') }}</h2>
                        </div>

                        <div class="topic-settings">
                            <div class="topic-settings__block">
                                <span class="topic-settings__label">{{ __('materials.presentation_slide_count') }}</span>
                                <div class="topic-chip-row">
                                    @foreach ($slideCounts as $count)
                                        <button type="button" @click="form.slide_count = {{ $count }}" :disabled="busy || redirecting" class="topic-chip" :class="form.slide_count === {{ $count }} ? 'is-selected' : ''">{{ $count }}</button>
                                    @endforeach
                                </div>
                            </div>

                            <div class="topic-settings__block">
                                <span class="topic-settings__label">{{ __('materials.presentation_level') }}</span>
                                <div class="topic-chip-row">
                                    @foreach ($levels as $level)
                                        <button type="button" @click="form.level = @js($level['key'])" :disabled="busy || redirecting" class="topic-chip" :class="form.level === @js($level['key']) ? 'is-selected' : ''">
                                            <x-menu.icon :name="$level['icon']" class="h-4 w-4" />
                                            <span>{{ __('materials.'.$level['key']) }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>

                            <div class="topic-settings__block">
                                <label class="topic-settings__label" for="presentation-brief">{{ __('materials.presentation_brief_label') }}</label>
                                <input id="presentation-brief" x-model="form.brief" type="text" maxlength="600" class="topic-modal-search">
                                <p class="topic-settings__hint">{{ __('materials.presentation_brief_hint') }}</p>
                            </div>
                        </div>

                        <div class="topic-settings__footer">
                            <div class="topic-settings__total" x-text="meterText()"></div>
                            <div class="topic-settings__actions">
                                <button type="button" @click="generate()" :disabled="busy || redirecting || !canSubmit()" :aria-busy="(busy || redirecting) ? 'true' : 'false'" class="topic-btn topic-btn--primary" data-presentation-submit>
                                    <span x-show="!(busy || redirecting)" class="topic-btn__content">
                                        <x-menu.icon name="sparkles" class="h-4 w-4" />
                                        {{ __('materials.presentation_generate') }}
                                    </span>
                                    <span x-show="busy || redirecting" x-cloak class="topic-btn__content">
                                        <span class="material-action__spinner" aria-hidden="true"></span>
                                        {{ __('materials.generating') }}
                                    </span>
                                </button>
                            </div>
                        </div>
                    </section>

                    <div x-show="busy || redirecting" x-cloak class="topic-panel__busy" role="status" aria-live="polite">
                        <x-menu.icon name="sparkles" class="material-wait__mark h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        <span x-text="waitingMessage || @js(__('materials.generating'))"></span>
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
                <div x-ref="dialog" class="material-modal topic-modal-shell outline-none" role="dialog" aria-modal="true" aria-labelledby="presentation-topic-modal-title" tabindex="-1">
                    <div class="material-modal-head">
                        <div>
                            <h2 id="presentation-topic-modal-title">{{ __('materials.choose_topic') }}</h2>
                            <p>{{ __('materials.choose_topic_hint') }}</p>
                        </div>
                        <button type="button" @click="closeTopicPicker()" class="material-modal-close" aria-label="{{ __('navigation.close') }}">
                            <x-menu.icon name="x" class="h-4 w-4" />
                        </button>
                    </div>
                    <div class="material-modal-body topic-modal-body">
                        <div class="topic-modal-search-wrap">
                            <x-menu.icon name="search" class="topic-modal-search-icon h-4 w-4" />
                            <input x-ref="topicSearchInput" x-model="topicSearch" type="search" class="topic-modal-search topic-modal-search--with-icon" placeholder="{{ __('materials.search_topic') }}">
                        </div>
                        <div x-show="filteredTopics().length > 0" class="topic-modal-list">
                            <template x-for="topic in filteredTopics()" :key="`${topic.subject_id}-${topic.grade_id}-${topic.slug}`">
                                <button type="button" @click="chooseCatalogTopic(topic)" class="topic-modal-item topic-topic-item">
                                    <span class="topic-modal-item-index" x-text="topic.week || topic.quarter || '-'"></span>
                                    <span class="min-w-0">
                                        <strong class="block text-sm" x-text="topic.label"></strong>
                                        <small class="topic-modal-item-meta" x-text="topicTimeline(topic) || form.subject_name"></small>
                                    </span>
                                </button>
                            </template>
                        </div>
                        <div x-show="filteredTopics().length === 0" class="topic-modal-empty">{{ __('materials.topic_picker_empty') }}</div>
                    </div>
                </div>
            </div>

            <div
                x-data="uiModal({ close() { closeLanguageModal() } })"
                x-effect="sync(languageModalOpen)"
                x-show="languageModalOpen"
                x-cloak
                class="material-modal-backdrop print:hidden"
                @keydown.escape.window="requestClose()"
                @keydown.tab="trapFocus($event)"
            >
                <div x-ref="dialog" class="material-modal topic-modal-shell outline-none" role="dialog" aria-modal="true" aria-labelledby="presentation-language-modal-title" tabindex="-1">
                    <div class="material-modal-head">
                        <div>
                            <h2 id="presentation-language-modal-title">{{ __('materials.choose_language') }}</h2>
                            <p>{{ __('materials.choose_language_hint') }}</p>
                        </div>
                        <button type="button" @click="closeLanguageModal()" class="material-modal-close" aria-label="{{ __('navigation.close') }}">
                            <x-menu.icon name="x" class="h-4 w-4" />
                        </button>
                    </div>
                    <div class="material-modal-body topic-modal-body">
                        <div class="topic-modal-search-wrap">
                            <x-menu.icon name="search" class="topic-modal-search-icon h-4 w-4" />
                            <input x-ref="languageSearchInput" x-model="languageSearch" type="search" class="topic-modal-search topic-modal-search--with-icon" placeholder="{{ __('materials.language_search') }}">
                        </div>
                        <div x-show="filteredLanguages().length > 0" class="topic-language-list">
                            <template x-for="language in filteredLanguages()" :key="language.code">
                                <button type="button" @click="chooseLanguage(language.code)" class="topic-language-item" :class="form.lang === language.code ? 'is-selected' : ''">
                                    <span class="topic-language-item__code" x-text="language.code.toUpperCase()"></span>
                                    <span class="min-w-0">
                                        <strong class="topic-language-item__name" x-text="language.native"></strong>
                                        <small class="topic-language-item__sub" x-text="language.english"></small>
                                    </span>
                                </button>
                            </template>
                        </div>
                        <div x-show="filteredLanguages().length === 0" class="topic-modal-empty">{{ __('materials.language_empty') }}</div>
                    </div>
                </div>
            </div>
        @endif
    </section>
@endsection
