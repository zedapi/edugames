@extends('layouts.app')

@php
    use App\Support\Localization;
    use Illuminate\Support\Js;
    $sharedView = (bool) ($sharedView ?? false);
    $topicMaxTasks = 100;
    $topicDifficultyOptions = [
        ['key' => 'mixed', 'icon' => 'layout-grid'],
        ['key' => 'easy', 'icon' => 'smile'],
        ['key' => 'medium', 'icon' => 'trending-up'],
        ['key' => 'hard', 'icon' => 'crown'],
    ];
    $topicTaskTypeOptions = [
        ['key' => 'single_choice', 'icon' => 'clipboard-list', 'min' => 3, 'max' => 50],
        ['key' => 'short_answer', 'icon' => 'article', 'min' => 0, 'max' => 25],
        ['key' => 'fill_blank', 'icon' => 'edit', 'min' => 0, 'max' => 25],
    ];
    $labels = [
        'topic' => __('materials.topic_title'),
        'tasks' => __('materials.tasks'),
        'answers' => __('materials.answers'),
        'answer' => __('materials.answer'),
        'answerKey' => __('materials.answer_key'),
        'answerList' => __('materials.answer_list'),
        'enterAnswer' => __('materials.enter_answer'),
        'checking' => __('materials.answer_checking'),
        'correct' => __('materials.answer_correct'),
        'incorrect' => __('materials.answer_incorrect'),
        'correctAnswer' => __('materials.answer_correct_badge'),
        'youChose' => __('materials.answer_you_chose'),
        'tasksWithCount' => trans('materials.tasks_with_count'),
        'preview' => __('materials.preview'),
        'questionsAndAnswers' => __('materials.questions_and_answers'),
        'withoutAnswers' => __('materials.without_answers'),
        'difficulties' => __('materials.difficulties'),
        'difficultyDescriptions' => trans('materials.difficulty_descriptions'),
        'taskTypeLabels' => trans('materials.task_type_labels'),
        'footer' => __('materials.pdf_footer'),
        'studentName' => __('materials.student_name'),
        'grade' => __('materials.grade'),
        'subject' => __('materials.select_subject'),
        'score' => __('materials.score'),
        'date' => __('materials.date'),
        'quarter' => __('materials.quarter'),
        'week' => __('materials.week'),
        'topicRequired' => __('materials.errors.topic_required'),
        'topicNameRequired' => __('materials.errors.topic_name_required'),
        'taskRequired' => __('materials.errors.task_required'),
        'languageRequired' => __('materials.errors.language_required'),
        'redirectMissing' => __('materials.errors.redirect_missing'),
        'generationWaiting' => __('materials.messages.generation_waiting'),
        'aiFailed' => __('materials.errors.ai_failed'),
        'aiWaitEnded' => __('materials.errors.ai_wait_ended'),
        'savedTitle' => __('materials.saved_title'),
        'preparingPdf' => __('materials.preparing_pdf'),
        'confirmDelete' => __('materials.confirm_delete'),
        'generated' => __('materials.messages.generated'),
    ];
    $backUrl = Localization::path($mode === 'view' ? ($sharedView ? $sharedBackPath : '/materials/saved') : '/materials');
@endphp

@section('content')
    <section
        x-data="topicMaterial({
            owner: @js((string) auth()->id()),
            mode: @js($mode),
            savedMaterial: @js($savedMaterial),
            catalog: @js($catalog),
            languages: @js($languages ?? []),
            labels: @js($labels),
            maxTaskCount: @js($topicMaxTasks),
            defaultLanguage: @js(app()->getLocale()),
            routes: {
                generate: @js(route('api.materials.topic.generate')),
                save: @js(route('api.materials.saved.store')),
                destroy: @js(route('api.materials.saved.destroy', ['savedItem' => '__UUID__'])),
                storeTopic: @js(route('api.materials.education-topic.store')),
                savedIndex: @js(Localization::path('/materials/saved')),
            }
        })"
        class="material-page topic-material-page space-y-5"
    >

        <x-materials.outcome-notice />
        <div class="material-print-hide rounded-2xl border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
            <div class="material-toolbar">
                <div class="flex min-w-0 items-start gap-3">
                    <a href="{{ $backUrl }}" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-brand-500/15 dark:border-gray-700 dark:text-gray-200" aria-label="{{ __('materials.back') }}">
                        <x-menu.icon name="chevron-left" class="h-5 w-5" />
                    </a>
                    @if ($mode !== 'view')
                        <div class="min-w-0" x-show="!data" x-cloak>
                            <h1 class="truncate text-xl font-semibold text-gray-950 dark:text-white">{{ __('materials.topic_title') }}</h1>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('materials.topic_official_subtitle') }}</p>
                        </div>
                    @endif
                </div>
                @if ($mode === 'view')
                    <div class="material-toolbar-actions topic-toolbar-actions">
                        <label class="material-switch-chip material-toolbar-item--switch" :class="editing ? 'is-disabled' : ''" title="{{ __('materials.show_answers') }}">
                            <span class="material-switch-chip__meta">
                                <x-menu.icon name="eye" class="h-5 w-5" />
                                <span class="material-switch-chip__label">{{ __('materials.show_answers') }}</span>
                            </span>
                            <input type="checkbox" x-model="showAnswers" :disabled="editing" aria-label="{{ __('materials.show_answers') }}">
                            <span class="material-switch"><span></span></span>
                        </label>
                        <button type="button" @click="openPdfModal()" :disabled="!data || busy || pdfBusy" class="material-action material-action--primary material-toolbar-item--full">
                            <span x-show="!pdfBusy" class="material-action__content">
                                <x-menu.icon name="download" class="h-4 w-4" />
                                {{ __('materials.download_pdf') }}
                            </span>
                            <span x-show="pdfBusy" x-cloak class="material-action__content">
                                <span class="material-action__spinner" aria-hidden="true"></span>
                                <span x-text="labels.preparingPdf"></span>
                            </span>
                        </button>
                        @unless ($sharedView)
                            <button type="button" x-show="!editing" x-cloak @click="toggleEdit()" :disabled="!data || busy" class="material-action"><x-menu.icon name="edit" class="h-4 w-4" />{{ __('materials.edit') }}</button>
                            <button type="button" x-show="editing" x-cloak @click="cancelEdit()" :disabled="busy" class="material-action"><x-menu.icon name="x" class="h-4 w-4" />{{ __('materials.cancel') }}</button>
                            <button type="button" x-show="editing && editingChanged()" x-cloak @click="applyEdits()" :disabled="busy" class="material-action"><x-menu.icon name="refresh" class="h-4 w-4" />{{ __('materials.update') }}</button>
                        @endunless
                        <button type="button" @click="print()" :disabled="!data || busy" class="material-action"><x-menu.icon name="printer" class="h-4 w-4" />{{ __('materials.print') }}</button>
                        @unless ($sharedView)
                            <button type="button" x-show="saved?.uuid" @click="destroy()" class="material-action material-action--danger"><x-menu.icon name="trash" class="h-4 w-4" />{{ __('materials.delete') }}</button>
                        @endunless
                    </div>
                @endif
            </div>
        </div>

        <template x-if="mode === 'create' && !data">
            <div class="topic-create material-print-hide">
                @php
                    $topicStepMeta = [
                        1 => ['label' => __('materials.topic_step_grade'), 'value' => 'form.grade_label || '.Js::from(__('materials.select_grade'))],
                        2 => ['label' => __('materials.topic_step_subject'), 'value' => 'form.subject_name || '.Js::from(__('materials.select_subject'))],
                        3 => ['label' => __('materials.topic_step_topic'), 'value' => 'form.topic_name || '.Js::from(__('materials.select_topic'))],
                        4 => ['label' => __('materials.topic_step_language'), 'value' => 'languageLabel(form.language)'],
                        5 => ['label' => __('materials.topic_step_settings'), 'value' => "totalTasks() + ' ' + ".Js::from(__('materials.tasks'))],
                    ];
                @endphp
                <nav class="topic-steps" aria-label="{{ __('materials.topic_steps') }}">
                    @foreach ($topicStepMeta as $stepNo => $stepMeta)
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
                                <small>{{ $stepMeta['label'] }}</small>
                                <strong x-text="{{ $stepMeta['value'] }}"></strong>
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
                        </div>
                    </section>

                    <section x-ref="step2" x-show="activeStep === 2" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="book-open" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.choose_subject') }}</h2>
                        </div>
                        @php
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
                        </div>
                        <p x-show="filteredSubjects().length === 0" class="topic-empty">{{ __('games.no_subjects_for_grade') }}</p>
                    </section>

                    <section x-ref="step3" x-show="activeStep === 3" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="article" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.choose_topic') }}</h2>
                        </div>
                        <button type="button" @click="openTopicPicker()" class="topic-trigger">
                            <span class="topic-trigger__icon"><x-menu.icon name="search" class="h-5 w-5" /></span>
                            <span class="topic-trigger__value" x-text="form.topic_name || @js(__('materials.open_topic_list'))"></span>
                            <x-menu.icon name="arrow-right" class="topic-trigger__arrow h-4 w-4" />
                        </button>
                        <p x-show="form.topic_name" x-cloak class="topic-trigger__meta" x-text="selectedTopicMeta() || form.subject_name"></p>
                    </section>

                    <section x-ref="step4" x-show="activeStep === 4" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="globe" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.choose_language') }}</h2>
                        </div>
                        <button type="button" @click="openLanguageModal()" class="topic-trigger">
                            <span class="topic-trigger__icon"><x-menu.icon name="globe" class="h-5 w-5" /></span>
                            <span class="topic-trigger__value" x-text="languageLabel(form.language)"></span>
                            <x-menu.icon name="arrow-right" class="topic-trigger__arrow h-4 w-4" />
                        </button>
                        <div class="topic-panel__nav">
                            <button type="button" @click="completeStep(4)" class="topic-btn topic-btn--primary">{{ __('materials.continue') }}</button>
                        </div>
                    </section>

                    <section x-ref="step5" x-show="activeStep === 5" class="topic-panel__step" :class="{ 'is-busy': busy || redirecting }">
                        <div class="topic-panel__head">
                            <span class="topic-panel__icon"><x-menu.icon name="settings" class="h-5 w-5" /></span>
                            <h2 class="topic-panel__title">{{ __('materials.question_settings') }}</h2>
                        </div>

                        <div class="topic-settings">
                            <div class="topic-settings__block">
                                <span class="topic-settings__label">{{ __('materials.difficulty') }}</span>
                                <div class="topic-chip-row">
                                    @foreach ($topicDifficultyOptions as $difficulty)
                                        <button type="button" @click="chooseDifficulty(@js($difficulty['key']))" :disabled="busy || redirecting" class="topic-chip" :class="form.difficulty === @js($difficulty['key']) ? 'is-selected' : ''">
                                            <x-menu.icon :name="$difficulty['icon']" class="h-4 w-4" />
                                            <span>{{ __('materials.difficulties.'.$difficulty['key']) }}</span>
                                        </button>
                                    @endforeach
                                </div>
                                <p class="topic-settings__hint" x-text="difficultyDescription(form.difficulty)"></p>
                            </div>

                            <div class="topic-settings__block">
                                <span class="topic-settings__label">{{ __('materials.task_types') }}</span>
                                <div class="topic-counter-list">
                                    @foreach ($topicTaskTypeOptions as $taskType)
                                        <div class="topic-counter" :class="taskCounts[@js($taskType['key'])] > 0 ? 'is-on' : 'is-off'">
                                            <span class="topic-counter__icon"><x-menu.icon :name="$taskType['icon']" class="h-4 w-4" /></span>
                                            <span class="topic-counter__text">
                                                <span class="topic-counter__label">{{ __('materials.task_type_labels.'.$taskType['key']) }}</span>
                                                <span class="topic-counter__range">{{ $taskType['min'] }}–{{ $taskType['max'] }}</span>
                                            </span>
                                            <div class="topic-counter__stepper">
                                                <button type="button" @click="changeTaskCount(@js($taskType['key']), -1)" :disabled="!canDecreaseTaskCount(@js($taskType['key'])) || busy || redirecting" class="topic-counter__btn" aria-label="{{ __('materials.decrease') }}"><x-menu.icon name="minus" class="h-4 w-4" /></button>
                                                <strong class="topic-counter__value" x-text="taskCounts[@js($taskType['key'])]"></strong>
                                                <button type="button" @click="changeTaskCount(@js($taskType['key']), 1)" :disabled="!canIncreaseTaskCount(@js($taskType['key'])) || busy || redirecting" class="topic-counter__btn" aria-label="{{ __('materials.increase') }}"><x-menu.icon name="plus" class="h-4 w-4" /></button>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>

                        <div class="topic-settings__footer">
                            <div class="topic-settings__total">
                                {{ __('materials.total') }}:
                                <strong x-text="totalTasks()"></strong>
                                <span>/ {{ $topicMaxTasks }}</span>
                            </div>
                            <div class="topic-settings__actions">
                                <button type="button" @click="resetTaskCounts()" :disabled="busy || redirecting" class="topic-btn"><x-menu.icon name="refresh" class="h-4 w-4" />{{ __('materials.reset_defaults') }}</button>
                                <button type="button" @click="generate(true)" :disabled="busy || redirecting || totalTasks() < 3" :aria-busy="(busy || redirecting) ? 'true' : 'false'" class="topic-btn topic-btn--primary">
                                    <span x-show="!(busy || redirecting)" class="topic-btn__content">
                                        <x-menu.icon name="sparkles" class="h-4 w-4" />
                                        {{ __('materials.generate_tasks') }}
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
        </template>

        <div
            x-data="uiModal({ close() { closeTopicModal() } })"
            x-effect="sync(mode === 'create' && !data && topicModalOpen)"
            x-show="mode === 'create' && !data && topicModalOpen"
            x-cloak
            class="material-modal-backdrop print:hidden"
            @keydown.escape.window="requestClose()"
            @keydown.tab="trapFocus($event)"
        >
            <div x-ref="dialog" class="material-modal topic-modal-shell outline-none" role="dialog" aria-modal="true" aria-labelledby="topic-modal-title" tabindex="-1">
                <div class="material-modal-head">
                    <div>
                        <h2 id="topic-modal-title">{{ __('materials.choose_topic') }}</h2>
                        <p>{{ __('materials.choose_topic_hint') }}</p>
                    </div>
                    <button type="button" @click="closeTopicModal()" class="material-modal-close" aria-label="{{ __('navigation.close') }}">
                        <x-menu.icon name="x" class="h-4 w-4" />
                    </button>
                </div>
                <div class="material-modal-body topic-modal-body">
                    <div class="topic-inline-meta">
                        <span class="topic-card-summary" x-text="form.grade_label || @js(__('materials.select_grade'))"></span>
                        <span class="topic-card-summary" x-text="form.subject_name || @js(__('materials.select_subject'))"></span>
                        <span class="topic-card-summary" x-text="`${filteredTopics().length} {{ __('materials.topics') }}`"></span>
                    </div>
                    <div class="topic-inline-toolbar">
                        <div class="topic-modal-search-wrap">
                            <x-menu.icon name="search" class="topic-modal-search-icon h-4 w-4" />
                            <input x-ref="topicSearchInput" x-model="topicSearch" @keydown.enter.prevent="confirmTopicSearch()" type="search" class="topic-modal-search topic-modal-search--with-icon" placeholder="{{ __('materials.search_topic') }}">
                        </div>
                        <button type="button" @click="openTopicCreate(topicSearch)" class="material-action">
                            <x-menu.icon name="plus" class="h-4 w-4" />
                            {{ __('materials.add_custom_topic') }}
                        </button>
                    </div>
                    <div x-show="filteredTopics().length > 0" class="topic-modal-list">
                        <template x-for="topic in filteredTopics()" :key="`${topic.subject_id}-${topic.grade_id}-${topic.slug}`">
                            <button type="button" @click="chooseTopic(topic)" class="topic-modal-item topic-topic-item" :class="Number(form.topic_id) === Number(topic.id) ? 'is-selected' : ''">
                                <span class="topic-modal-item-index" x-text="topic.week || topic.quarter || '-'"></span>
                                <span class="min-w-0">
                                    <strong class="block text-sm" x-text="topic.label"></strong>
                                    <small class="topic-modal-item-meta" x-text="topicTimeline(topic) || form.subject_name"></small>
                                </span>
                            </button>
                        </template>
                    </div>
                    <div x-show="filteredTopics().length === 0 && !topicCreateMode" class="topic-modal-empty">{{ __('materials.topic_picker_empty') }}</div>
                    <div x-show="topicCreateMode" x-cloak class="topic-modal-create">
                        <div class="space-y-4">
                            <div>
                                <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('materials.new_topic_title') }}</h3>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('materials.new_topic_hint') }}</p>
                            </div>
                            <div class="space-y-3">
                                <div>
                                    <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('materials.topic_name') }}<span class="text-error-500">*</span></label>
                                    <input x-ref="topicCreateNameInput" x-model="topicDraft.name" type="text" class="topic-modal-search" placeholder="{{ __('materials.topic_placeholder') }}">
                                </div>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <div>
                                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('materials.quarter') }}</label>
                                        <input x-model.number="topicDraft.quarter" type="number" min="1" max="4" class="topic-modal-search" placeholder="1">
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('materials.week') }}</label>
                                        <input x-model.number="topicDraft.week" type="number" min="1" max="36" class="topic-modal-search" placeholder="1">
                                    </div>
                                </div>
                            </div>
                            <div class="topic-modal-create-actions">
                                <button type="button" @click="cancelTopicCreate()" class="material-action flex-1 justify-center">{{ __('materials.cancel') }}</button>
                                <button type="button" @click="createTopic()" :disabled="topicCreateBusy || !canCreateTopic()" class="material-primary-submit inline-flex min-h-11 flex-1 items-center justify-center rounded-lg bg-brand-500 px-4 text-sm font-semibold text-white disabled:opacity-60">
                                    <span x-show="!topicCreateBusy" class="topic-generate-submit__content">{{ __('materials.save_topic') }}</span>
                                    <span x-show="topicCreateBusy" x-cloak class="topic-generate-submit__content">
                                        <span class="material-action__spinner" aria-hidden="true"></span>
                                        {{ __('materials.generating') }}
                                    </span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div
            x-data="uiModal({ close() { closeLanguageModal() } })"
            x-effect="sync(mode === 'create' && !data && languageModalOpen)"
            x-show="mode === 'create' && !data && languageModalOpen"
            x-cloak
            class="material-modal-backdrop print:hidden"
            @keydown.escape.window="requestClose()"
            @keydown.tab="trapFocus($event)"
        >
            <div x-ref="dialog" class="material-modal topic-modal-shell outline-none" role="dialog" aria-modal="true" aria-labelledby="topic-language-modal-title" tabindex="-1">
                <div class="material-modal-head">
                    <div>
                        <h2 id="topic-language-modal-title">{{ __('materials.choose_language') }}</h2>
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
                            <button type="button" @click="chooseLanguage(language.code)" class="topic-language-item" :class="form.language === language.code ? 'is-selected' : ''">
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

        <template x-if="data || mode !== 'create'">
            <div class="material-workspace topic-preview-workspace">
                <div class="material-workspace-main material-print-shell topic-preview-shell">
                    <template x-if="data">
                        <div class="material-print-area topic-preview-stack" :class="showAnswers ? 'is-review' : ''">
                            <section class="topic-preview-hero">
                                <h1 class="topic-preview-title">
                                    <span x-show="!editing" x-text="data.metadata?.topic || @js(__('materials.topic_title'))"></span>
                                    <input
                                        x-show="editing"
                                        x-cloak
                                        type="text"
                                        :value="data.metadata?.topic || @js(__('materials.topic_title'))"
                                        @input="setEditableTopicTitle($event.target.value)"
                                        class="h-12 w-full max-w-xl rounded-2xl border border-gray-200 bg-white px-4 text-lg font-semibold text-gray-950 outline-none transition focus:border-brand-500 dark:border-gray-700 dark:bg-white/[0.04] dark:text-white"
                                        aria-label="{{ __('materials.topic_title') }}"
                                        placeholder="{{ __('materials.topic_placeholder') }}">
                                </h1>
                                <div class="topic-preview-facts">
                                    <span class="topic-preview-fact">
                                        <x-menu.icon name="book-open" class="h-4 w-4" aria-hidden="true" />
                                        <span x-text="data.config?.subject_name || '-'"></span>
                                    </span>
                                    <span class="topic-preview-fact">
                                        <x-menu.icon name="layout-grid" class="h-4 w-4" aria-hidden="true" />
                                        <span x-text="data.config?.grade_label || '-'"></span>
                                    </span>
                                    <span class="topic-preview-fact">
                                        <x-menu.icon name="globe" class="h-4 w-4" aria-hidden="true" />
                                        <span x-text="languageLabel(data.config?.language)"></span>
                                    </span>
                                    <span class="topic-preview-fact">
                                        <x-menu.icon name="trending-up" class="h-4 w-4" aria-hidden="true" />
                                        <span x-text="difficultyLabel(data.config?.difficulty)"></span>
                                    </span>
                                    <span class="topic-preview-fact">
                                        <x-menu.icon name="clipboard-list" class="h-4 w-4" aria-hidden="true" />
                                        <span x-text="taskCountLabel()"></span>
                                    </span>
                                </div>
                            </section>

                            <section class="topic-task-list">
                                <template x-for="(task, index) in (data.tasks || [])" :key="index">
                                    <article class="topic-task-card">
                                        <div class="topic-task-card__head">
                                            <span class="topic-task-card__index" x-text="String(index + 1).padStart(2, '0')"></span>
                                            <span class="topic-task-type" :class="{
                                                'topic-task-type--choice': task.type === 'single_choice',
                                                'topic-task-type--answer': task.type === 'short_answer',
                                                'topic-task-type--blank': task.type === 'fill_blank',
                                            }">
                                                <span class="topic-task-type__icon" aria-hidden="true">
                                                    <template x-if="task.type === 'single_choice'">
                                                        <x-menu.icon name="check" />
                                                    </template>
                                                    <template x-if="task.type === 'short_answer'">
                                                        <x-menu.icon name="text-lines" />
                                                    </template>
                                                    <template x-if="task.type === 'fill_blank'">
                                                        <x-menu.icon name="blank-line" />
                                                    </template>
                                                </span>
                                                <span x-text="labels.taskTypeLabels?.[task.type] || labels.tasks"></span>
                                            </span>
                                            <span
                                                x-show="!editing && taskVerdict(index)"
                                                x-cloak
                                                class="topic-task-verdict"
                                                :class="taskVerdict(index) === 'correct' ? 'topic-task-verdict--correct' : 'topic-task-verdict--incorrect'"
                                            >
                                                <template x-if="taskVerdict(index) === 'correct'">
                                                    <x-menu.icon name="check" class="h-3.5 w-3.5" aria-hidden="true" />
                                                </template>
                                                <template x-if="taskVerdict(index) === 'incorrect'">
                                                    <x-menu.icon name="x" class="h-3.5 w-3.5" aria-hidden="true" />
                                                </template>
                                                <span x-text="taskVerdict(index) === 'correct' ? labels.correct : labels.incorrect"></span>
                                            </span>
                                            @unless ($sharedView)
                                                <button type="button" x-show="editing" x-cloak @click="removeTask(index)" class="material-print-hide topic-task-card__remove" aria-label="{{ __('materials.delete') }}">
                                                    <x-menu.icon name="trash" class="h-4 w-4" />
                                                </button>
                                            @endunless
                                        </div>

                                        <template x-if="!editing">
                                            <h2 class="topic-task-card__prompt" x-text="task.prompt"></h2>
                                        </template>
                                        <template x-if="editing">
                                            <textarea
                                                x-model="task.prompt"
                                                rows="2"
                                                class="topic-task-card__prompt-input min-h-24 w-full rounded-2xl border border-gray-200 bg-white px-4 py-3 text-sm font-medium text-gray-900 outline-none transition focus:border-brand-500 dark:border-gray-700 dark:bg-white/[0.04] dark:text-white"></textarea>
                                        </template>

                                        <div x-show="task.options?.length" class="topic-task-options">
                                            <template x-for="(option, optionIndex) in task.options" :key="optionIndex">
                                                <div class="topic-task-option-slot">
                                                <template x-if="!editing">
                                                    <button
                                                        type="button"
                                                        @click="selectTaskOption(task, index, option)"
                                                        :disabled="showAnswers"
                                                        class="topic-task-option"
                                                        :class="taskOptionClass(task, index, option)"
                                                    >
                                                        <span class="topic-task-option__index" x-text="String.fromCharCode(65 + optionIndex)"></span>
                                                        <span class="min-w-0" x-text="option"></span>
                                                        <span
                                                            x-show="taskOptionBadge(task, index, option)"
                                                            x-cloak
                                                            class="topic-task-option__state"
                                                            :class="taskOptionBadge(task, index, option) ? `topic-task-option__state--${taskOptionBadge(task, index, option)}` : ''"
                                                        >
                                                            <template x-if="taskOptionBadge(task, index, option) === 'correct'">
                                                                <x-menu.icon name="check" class="h-3.5 w-3.5" aria-hidden="true" />
                                                            </template>
                                                            <template x-if="taskOptionBadge(task, index, option) === 'wrong'">
                                                                <x-menu.icon name="x" class="h-3.5 w-3.5" aria-hidden="true" />
                                                            </template>
                                                            <span x-text="taskOptionBadge(task, index, option) === 'correct' ? labels.correctAnswer : labels.youChose"></span>
                                                        </span>
                                                    </button>
                                                </template>
                                                <template x-if="editing">
                                                    <label class="topic-task-option">
                                                        <span class="topic-task-option__index" x-text="String.fromCharCode(65 + optionIndex)"></span>
                                                        <input
                                                            type="text"
                                                            x-model="task.options[optionIndex]"
                                                            class="min-w-0 flex-1 bg-transparent text-sm font-medium text-gray-900 outline-none dark:text-white">
                                                    </label>
                                                </template>
                                                </div>
                                            </template>
                                        </div>

                                        <template x-if="!editing && !task.options?.length">
                                            <div class="topic-task-response">
                                                <template x-if="task.type === 'short_answer'">
                                                    <textarea
                                                        :value="taskResponseValue(index)"
                                                        rows="3"
                                                        class="topic-task-input topic-task-input--textarea"
                                                        :class="showAnswers ? 'topic-task-input--locked' : ''"
                                                        :readonly="showAnswers"
                                                        :placeholder="showAnswers ? '' : labels.enterAnswer"
                                                        @input="updateTaskResponse(task, index, $event)"
                                                        @blur="handleTaskBlur(task, index)"
                                                    ></textarea>
                                                </template>
                                                <template x-if="task.type !== 'short_answer'">
                                                    <input
                                                        type="text"
                                                        :value="taskResponseValue(index)"
                                                        class="topic-task-input"
                                                        :class="showAnswers ? 'topic-task-input--locked' : ''"
                                                        :readonly="showAnswers"
                                                        :placeholder="showAnswers ? '' : labels.enterAnswer"
                                                        @input="updateTaskResponse(task, index, $event)"
                                                        @blur="handleTaskBlur(task, index)"
                                                    >
                                                </template>
                                            </div>
                                        </template>

                                        <div x-show="editing" x-cloak class="mt-4 rounded-2xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-gray-700 dark:bg-white/[0.03]">
                                            <label class="mb-2 block text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('materials.answer') }}</label>
                                            <input
                                                type="text"
                                                x-model="task.answer"
                                                class="h-11 w-full rounded-xl border border-gray-200 bg-white px-3 text-sm text-gray-900 outline-none transition focus:border-brand-500 dark:border-gray-700 dark:bg-white/[0.04] dark:text-white">
                                        </div>

                                        <p x-show="!editing && !showAnswers && !taskVerdict(index) && taskFeedback(index)" x-cloak class="topic-task-feedback" :class="taskFeedbackClass(index)">
                                            <span x-text="taskFeedback(index)"></span>
                                        </p>

                                        <p x-show="!editing && showAnswers && taskHasAnswer(task) && (!task.options?.length || !task.options.some((option) => answerMatchesOption(task, option)))" x-cloak class="topic-task-answer">
                                            <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                                            <span>{{ __('materials.answer') }}:</span>
                                            <span x-text="task.answer"></span>
                                        </p>
                                    </article>
                                </template>
                            </section>
                        </div>
                    </template>

                    <template x-if="!data && mode !== 'create'">
                        <div>
                            <h1 class="sr-only">{{ __('materials.topic_title') }}</h1>
                            <x-materials.stage-empty icon="book-open" :message="__('materials.topic_subtitle')" />
                        </div>
                    </template>
                </div>
            </div>
        </template>

        @if ($mode === 'view')
            <div x-data="uiModal({ close() { closePdfModal() } })" x-effect="sync(pdfModalOpen)" x-show="pdfModalOpen" x-cloak class="material-modal-backdrop print:hidden" @keydown.escape.window="requestClose()" @keydown.tab="trapFocus($event)">
                <div x-ref="dialog" class="material-modal material-modal--compact outline-none" role="dialog" aria-modal="true" aria-labelledby="topic-pdf-modal-title" tabindex="-1">
                    <div class="material-modal-head">
                        <div>
                            <h2 id="topic-pdf-modal-title">{{ __('materials.pdf_options') }}</h2>
                            <p>{{ __('materials.questions_and_answers') }}</p>
                        </div>
                        <button type="button" @click="closePdfModal()" class="material-modal-close" aria-label="{{ __('navigation.close') }}">
                            <x-menu.icon name="x" class="h-4 w-4" />
                        </button>
                    </div>
                    <div class="material-modal-body">
                        <label class="material-switch-card">
                            <div>
                                <strong>{{ __('materials.download_with_answers') }}</strong>
                                <p x-text="pdfWithAnswers ? labels.answerKey : labels.withoutAnswers"></p>
                            </div>
                            <input type="checkbox" x-model="pdfWithAnswers" aria-label="{{ __('materials.download_with_answers') }}">
                            <span class="material-switch"><span></span></span>
                        </label>
                    </div>
                    <div class="material-modal-actions">
                        <button type="button" @click="closePdfModal()" class="material-action">{{ __('materials.cancel') }}</button>
                        <button type="button" @click="downloadPdf()" :disabled="pdfBusy" class="material-action material-action--primary">
                            <span x-show="!pdfBusy" class="material-action__content">
                                <x-menu.icon name="download" class="h-4 w-4" />
                                {{ __('materials.download_pdf') }}
                            </span>
                            <span x-show="pdfBusy" x-cloak class="material-action__content">
                                <span class="material-action__spinner" aria-hidden="true"></span>
                                <span x-text="labels.preparingPdf"></span>
                            </span>
                        </button>
                    </div>
                </div>
            </div>
        @endif

    </section>
@endsection
