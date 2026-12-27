@extends('layouts.app')

@php
    use App\Support\Localization;
    $sharedView = (bool) ($sharedView ?? false);
    $operationOptions = [
        ['key' => 'addition', 'label' => __('materials.operations.addition'), 'symbol' => '+'],
        ['key' => 'subtraction', 'label' => __('materials.operations.subtraction'), 'symbol' => '-'],
        ['key' => 'multiplication', 'label' => __('materials.operations.multiplication'), 'symbol' => '×'],
        ['key' => 'division', 'label' => __('materials.operations.division'), 'symbol' => '÷'],
        ['key' => 'compare', 'label' => __('materials.operations.compare'), 'symbol' => '<=>'],
        ['key' => 'fraction', 'label' => __('materials.operations.fraction'), 'symbol' => '1/2'],
    ];
    $digitLimits = [
        'default' => App\Services\Materials\WorksheetGeneratorService::MAX_DIGITS,
        'fraction' => App\Services\Materials\WorksheetGeneratorService::MAX_FRACTION_DIGITS,
    ];
    $labels = [
        'worksheet' => __('materials.worksheet_title'),
        'digits' => __('materials.digits'),
        'denominatorDigits' => __('materials.denominator_digits'),
        'examples' => __('materials.examples'),
        'answers' => __('materials.answers'),
        'answerKey' => __('materials.answer_key'),
        'withoutAnswers' => __('materials.without_answers'),
        'footer' => __('materials.pdf_footer'),
        'studentName' => __('materials.student_name'),
        'date' => __('materials.date'),
        'enterAnswer' => __('materials.enter_answer'),
        'generating' => __('materials.generating'),
        'numerator' => __('materials.answer_numerator'),
        'denominator' => __('materials.answer_denominator'),
        'checking' => __('materials.answer_checking'),
        'correct' => __('materials.answer_correct'),
        'incorrect' => __('materials.answer_incorrect'),
        'preparingPdf' => __('materials.preparing_pdf'),
        'confirmDelete' => __('materials.confirm_delete'),
        'redirectMissing' => __('materials.errors.redirect_missing'),
    ];
    $backUrl = Localization::path($mode === 'view' ? ($sharedView ? $sharedBackPath : '/materials/saved') : '/materials');
@endphp

@section('content')
    <section
        x-data="worksheetMaterial({
            mode: @js($mode),
            savedMaterial: @js($savedMaterial),
            labels: @js($labels),
            operationOptions: @js($operationOptions),
            digitLimits: @js($digitLimits),
            routes: {
                generate: @js(route('api.materials.worksheet.generate')),
                save: @js(route('api.materials.saved.store')),
                destroy: @js(route('api.materials.saved.destroy', ['savedItem' => '__UUID__'])),
                savedIndex: @js(Localization::path('/materials/saved')),
            }
        })"
        x-init="init()"
        class="material-page space-y-4"
    >
        <div class="material-print-hide rounded-2xl border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
            <div class="material-toolbar">
                <div class="flex min-w-0 items-start gap-3">
                    <a href="{{ $backUrl }}" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-brand-500/15 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.04]" aria-label="{{ __('materials.back') }}">
                        <x-menu.icon name="chevron-left" class="h-5 w-5" />
                    </a>
                    <div class="min-w-0">
                        <h1 class="truncate text-xl font-semibold text-gray-950 dark:text-white" x-text="data?.metadata?.topic || @js(__('materials.worksheet_title'))"></h1>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('materials.worksheet_official_subtitle') }}</p>
                    </div>
                </div>
                @if ($mode === 'view')
                    <div class="material-toolbar-actions">
                        <label class="material-switch-chip material-toolbar-item--switch" title="{{ __('materials.show_answers') }}">
                            <span class="material-switch-chip__meta">
                                <x-menu.icon name="eye" class="h-5 w-5" />
                                <span class="material-switch-chip__label">{{ __('materials.answer_toggle') }}</span>
                            </span>
                            <input type="checkbox" x-model="showAnswers" aria-label="{{ __('materials.show_answers') }}">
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
                        <button type="button" @click="print()" :disabled="!data || busy" class="material-action"><x-menu.icon name="printer" class="h-4 w-4" />{{ __('materials.print') }}</button>
                        @unless ($sharedView)
                            <button type="button" x-show="saved?.uuid" @click="destroy()" class="material-action material-action--danger"><x-menu.icon name="trash" class="h-4 w-4" />{{ __('materials.delete') }}</button>
                        @endunless
                    </div>
                @endif
            </div>
        </div>

        <div class="material-workspace" :class="mode === 'create' ? 'material-workspace--split' : ''">
            <aside x-show="mode === 'create'" class="material-workspace-sidebar material-print-hide space-y-4">
                <div>
                    <h2 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">{{ __('materials.operation') }}</h2>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach ($operationOptions as $operation)
                            <button
                                type="button"
                                @click="toggleOperation(@js($operation['key']))"
                                class="material-operation-chip"
                                :class="isOperationSelected(@js($operation['key'])) ? 'is-selected' : ''"
                                :aria-pressed="isOperationSelected(@js($operation['key'])) ? 'true' : 'false'"
                            >
                                <span class="material-operation-chip__symbol {{ $operation['key'] === 'compare' ? 'material-operation-chip__symbol--compare' : '' }}">{{ $operation['symbol'] }}</span>
                                <span>{{ $operation['label'] }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
                <div>
                    <h2 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white" x-text="digitsLabel()">{{ __('materials.digits') }}</h2>
                    <div class="space-y-3">
                        <label for="worksheet-first-digits" class="block text-sm text-gray-600 dark:text-gray-300">{{ __('materials.first_number') }}: <span x-text="form.first_digits"></span></label>
                        <input id="worksheet-first-digits" type="range" x-model.number="form.first_digits" min="1" :max="digitLimit()" class="w-full accent-brand-500">
                        <label for="worksheet-second-digits" class="block text-sm text-gray-600 dark:text-gray-300">{{ __('materials.second_number') }}: <span x-text="form.second_digits"></span></label>
                        <input id="worksheet-second-digits" type="range" x-model.number="form.second_digits" min="1" :max="digitLimit()" class="w-full accent-brand-500">
                    </div>
                </div>
                <div>
                    <label for="worksheet-problem-count" class="block text-sm font-semibold text-gray-950 dark:text-white">{{ __('materials.problem_count') }}: <span x-text="form.problem_count"></span></label>
                    <input id="worksheet-problem-count" type="range" x-model.number="form.problem_count" min="12" max="25" class="mt-2 w-full accent-brand-500">
                </div>
                <button type="button" @click="generate(true)" :disabled="busy" :aria-busy="busy ? 'true' : 'false'" class="material-primary-submit inline-flex h-11 w-full items-center justify-center gap-2 rounded-lg bg-brand-500 text-sm font-semibold text-white disabled:opacity-60">
                    <span x-show="!busy" class="material-action__content"><x-menu.icon name="sparkles" class="h-4 w-4" />{{ __('materials.generate') }}</span>
                    <span x-show="busy" x-cloak class="material-action__content">
                        <span class="material-action__spinner" aria-hidden="true"></span>
                        <span x-text="generatingLabel()"></span>
                    </span>
                </button>
            </aside>

            <div class="material-workspace-main material-print-shell rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
                <div class="material-print-hide mb-4 flex items-center justify-between">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('materials.preview') }}</h2>
                    <span x-show="(data?.problems?.length || 0) > 0" x-cloak class="text-sm text-gray-500" x-text="`${data?.problems?.length || 0} {{ __('materials.examples') }}`"></span>
                </div>
                <template x-if="!hasProblems()">
                    <x-materials.stage-empty icon="clipboard-list" :message="__('materials.worksheet_empty_state')" />
                </template>
                <template x-if="hasProblems()">
                    <div class="material-print-area worksheet-a4-page mx-auto" :style="a4GridStyle()">
                        <div class="worksheet-page-head">
                            <h3 class="worksheet-page-title" x-text="data?.metadata?.topic || labels.worksheet"></h3>
                            <div class="worksheet-page-meta">
                                <div class="worksheet-page-line">
                                    <span>{{ __('materials.student_name') }}:</span>
                                    <i aria-hidden="true"></i>
                                </div>
                                <div class="worksheet-page-line">
                                    <span>{{ __('materials.date') }}:</span>
                                    <i aria-hidden="true"></i>
                                </div>
                            </div>
                        </div>
                        <div class="worksheet-a4-grid">
                        <template x-for="problem in (data?.problems || [])" :key="problem.number">
                            <div class="worksheet-problem rounded-lg border border-gray-200 p-3" :class="problemCardClass(problem)">
                                <div class="worksheet-problem-index" x-text="`${problem.number})`"></div>
                                <template x-if="problem.operation === 'fraction'">
                                    <div class="worksheet-fraction-expression font-mono font-bold text-gray-950">
                                        <span class="worksheet-fraction">
                                            <span class="worksheet-fraction-num" x-text="fractionPart(problem, 'left', 'numerator')"></span>
                                            <span class="worksheet-fraction-bar"></span>
                                            <span class="worksheet-fraction-den" x-text="fractionPart(problem, 'left', 'denominator')"></span>
                                        </span>
                                        <span class="worksheet-fraction-operator text-brand-600" x-text="problem.operator"></span>
                                        <span class="worksheet-fraction">
                                            <span class="worksheet-fraction-num" x-text="fractionPart(problem, 'right', 'numerator')"></span>
                                            <span class="worksheet-fraction-bar"></span>
                                            <span class="worksheet-fraction-den" x-text="fractionPart(problem, 'right', 'denominator')"></span>
                                        </span>
                                        <span class="worksheet-fraction-equals">=</span>
                                        <div class="worksheet-fraction-answer text-success-600" x-show="showAnswers">
                                            <template x-if="!fractionAnswerStacks(problem)">
                                                <span x-text="problemAnswer(problem)"></span>
                                            </template>
                                            <template x-if="fractionAnswerStacks(problem)">
                                                <span class="worksheet-fraction">
                                                    <span class="worksheet-fraction-num" x-text="fractionPart(problem, 'answer', 'numerator')"></span>
                                                    <span class="worksheet-fraction-bar"></span>
                                                    <span class="worksheet-fraction-den" x-text="fractionPart(problem, 'answer', 'denominator')"></span>
                                                </span>
                                            </template>
                                        </div>
                                        <template x-if="mode === 'view' && !showAnswers">
                                            <div class="worksheet-answer-entry worksheet-fraction-entry">
                                                <span class="worksheet-fraction">
                                                    <input
                                                        type="text"
                                                        inputmode="numeric"
                                                        autocomplete="off"
                                                        class="worksheet-answer-input worksheet-fraction-input worksheet-fraction-input--numerator"
                                                        :maxlength="fractionPartLength(problem, 'numerator')"
                                                        :value="fractionInputValue(problem.number, 'numerator')"
                                                        :aria-label="`${numeratorLabel()} ${problem.number}`"
                                                        @input="updateFractionPart(problem, 'numerator', $event)"
                                                        @blur="handleFractionBlur(problem, $event)">
                                                    <span class="worksheet-fraction-bar"></span>
                                                    <input
                                                        type="text"
                                                        inputmode="numeric"
                                                        autocomplete="off"
                                                        class="worksheet-answer-input worksheet-fraction-input worksheet-fraction-input--denominator"
                                                        :maxlength="fractionPartLength(problem, 'denominator')"
                                                        :value="fractionInputValue(problem.number, 'denominator')"
                                                        :aria-label="`${denominatorLabel()} ${problem.number}`"
                                                        @input="updateFractionPart(problem, 'denominator', $event)"
                                                        @blur="handleFractionBlur(problem, $event)">
                                                </span>
                                                <span class="worksheet-answer-feedback" :class="answerFeedbackClass(problem.number)" x-text="answerFeedback(problem.number)"></span>
                                            </div>
                                        </template>
                                        <span class="worksheet-fraction worksheet-fraction--blank" x-show="mode !== 'view' && !showAnswers">
                                            <span class="worksheet-fraction-num"></span>
                                            <span class="worksheet-fraction-bar"></span>
                                            <span class="worksheet-fraction-den"></span>
                                        </span>
                                    </div>
                                </template>
                                <template x-if="problem.operation !== 'compare' && problem.operation !== 'fraction'">
                                    <div class="worksheet-stack mx-auto font-mono font-bold text-gray-950">
                                        <div class="worksheet-integer-stack">
                                            <div class="worksheet-number-top"><span x-text="problem.a"></span></div>
                                            <div class="worksheet-number-bottom"><span x-text="problem.b"></span></div>
                                        </div>
                                        <div class="worksheet-operator-cell"><span class="text-brand-600" x-text="problem.operator"></span></div>
                                        <div class="worksheet-line"></div>
                                        {{-- One element per state, kept in flow in both, so revealing an
                                             answer writes on the line instead of resizing the card. --}}
                                        <template x-if="mode === 'view'">
                                            <div class="worksheet-answer-entry">
                                                <input
                                                    type="text"
                                                    inputmode="numeric"
                                                    autocomplete="off"
                                                    class="worksheet-answer-input"
                                                    :class="showAnswers ? 'worksheet-answer-input--revealed' : ''"
                                                    :readonly="showAnswers"
                                                    :maxlength="problemAnswerLength(problem)"
                                                    :value="showAnswers ? problemAnswer(problem) : problemInputValue(problem.number)"
                                                    :aria-label="`${enterAnswerLabel()} ${problem.number}`"
                                                    @input="updateProblemAnswer(problem, $event)"
                                                    @blur="handleProblemBlur(problem)">
                                                <span class="worksheet-answer-feedback" :class="answerFeedbackClass(problem.number)" x-text="showAnswers ? '' : answerFeedback(problem.number)"></span>
                                            </div>
                                        </template>
                                        <div
                                            class="worksheet-answer text-success-600"
                                            x-show="mode !== 'view'"
                                            :class="showAnswers ? '' : 'invisible'"
                                            x-text="problemAnswer(problem)"></div>
                                        <div class="worksheet-answer-line" x-show="mode !== 'view'"></div>
                                    </div>
                                </template>
                                <template x-if="problem.operation === 'compare'">
                                    <div class="worksheet-compare-shell">
                                        <div class="worksheet-compare-number" x-text="problem.a"></div>
                                        <div class="worksheet-compare-middle">
                                            <div class="worksheet-compare-answer text-success-600" x-show="showAnswers" x-text="problemAnswer(problem)"></div>
                                            <template x-if="mode === 'view' && !showAnswers">
                                                <div class="worksheet-compare-entry">
                                                    <input
                                                        type="text"
                                                        inputmode="text"
                                                        autocomplete="off"
                                                        class="worksheet-compare-input"
                                                        maxlength="1"
                                                        :value="problemInputValue(problem.number)"
                                                        :aria-label="`${enterAnswerLabel()} ${problem.number}`"
                                                        @input="updateProblemAnswer(problem, $event)"
                                                        @blur="handleProblemBlur(problem)">
                                                    <span class="worksheet-answer-feedback worksheet-answer-feedback--center" :class="answerFeedbackClass(problem.number)" x-text="answerFeedback(problem.number)"></span>
                                                </div>
                                            </template>
                                            <div class="worksheet-compare-blank" x-show="mode !== 'view' && !showAnswers"></div>
                                        </div>
                                        <div class="worksheet-compare-number" x-text="problem.b"></div>
                                    </div>
                                </template>
                            </div>
                        </template>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        @if ($mode === 'view')
            <div x-data="uiModal({ close() { closePdfModal() } })" x-effect="sync(pdfModalOpen)" x-show="pdfModalOpen" x-cloak class="material-modal-backdrop print:hidden" @keydown.escape.window="requestClose()" @keydown.tab="trapFocus($event)">
                <div x-ref="dialog" class="material-modal material-modal--compact outline-none" role="dialog" aria-modal="true" aria-labelledby="worksheet-pdf-modal-title" tabindex="-1">
                    <div class="material-modal-head">
                        <div>
                            <h2 id="worksheet-pdf-modal-title">{{ __('materials.pdf_options') }}</h2>
                            <p>{{ __('materials.worksheet_pdf_hint') }}</p>
                        </div>
                        <button type="button" @click="closePdfModal()" class="material-modal-close" aria-label="{{ __('navigation.close') }}">
                            <x-menu.icon name="x" class="h-4 w-4" />
                        </button>
                    </div>
                    <div class="material-modal-body">
                        <label class="material-switch-card">
                            <div>
                                <strong>{{ __('materials.include_answers_pdf') }}</strong>
                                <p>{{ __('materials.include_answers_pdf_hint') }}</p>
                            </div>
                            <input type="checkbox" x-model="pdfAnswersIncluded" checked aria-label="{{ __('materials.include_answers_pdf') }}">
                            <span class="material-switch"><span></span></span>
                        </label>
                    </div>
                    <div class="material-modal-actions">
                        <button type="button" @click="closePdfModal()" class="material-action">{{ __('materials.cancel') }}</button>
                        <button type="button" @click="confirmPdfDownload()" :disabled="pdfBusy" class="material-action material-action--primary"><x-menu.icon name="download" class="h-4 w-4" />{{ __('materials.download_pdf') }}</button>
                    </div>
                </div>
            </div>
        @endif
    </section>
@endsection
