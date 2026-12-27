@extends('layouts.app')

@php
    use App\Support\Localization;
    $sharedView = (bool) ($sharedView ?? false);
    $labels = [
        'crossword' => __('materials.crossword_title'),
        'across' => __('materials.across'),
        'down' => __('materials.down'),
        'answers' => __('materials.answers'),
        'answerKey' => __('materials.answer_key'),
        'words' => __('materials.words'),
        'footer' => __('materials.pdf_footer'),
        'studentName' => __('materials.student_name'),
        'grade' => __('materials.grade'),
        'date' => __('materials.date'),
        'topicRequired' => __('materials.errors.topic_required'),
        'invalidCrossword' => __('materials.errors.invalid_crossword_payload'),
        'editRequired' => __('materials.errors.edit_required'),
        'lengthMismatch' => __('materials.errors.length_mismatch'),
        'intersectionMismatch' => __('materials.errors.intersection_mismatch'),
        'layoutConflict' => __('materials.crossword_layout_conflict'),
        'editsApplied' => __('materials.messages.edits_applied'),
        'noChanges' => __('materials.messages.no_changes'),
        'preparingPdf' => __('materials.preparing_pdf'),
        'confirmDelete' => __('materials.confirm_delete'),
        'redirectMissing' => __('materials.errors.redirect_missing'),
        'generationWaiting' => __('materials.messages.generation_waiting'),
        'aiFailed' => __('materials.errors.ai_failed'),
        'aiWaitEnded' => __('materials.errors.ai_wait_ended'),
        'savedTitle' => __('materials.saved_title'),
    ];
    $backUrl = Localization::path($mode === 'view' ? ($sharedView ? $sharedBackPath : '/materials/saved') : '/materials');
@endphp

@section('content')
    <section
        x-data="crosswordMaterial({
            owner: @js((string) auth()->id()),
            mode: @js($mode),
            savedMaterial: @js($savedMaterial),
            labels: @js($labels),
            routes: {
                generate: @js(route('api.materials.crossword.generate')),
                save: @js(route('api.materials.saved.store')),
                destroy: @js(route('api.materials.saved.destroy', ['savedItem' => '__UUID__'])),
                savedIndex: @js(Localization::path('/materials/saved')),
            }
        })"
        class="material-page space-y-4"
    >

        <x-materials.outcome-notice />
        <div class="material-print-hide rounded-2xl border border-gray-200 bg-white p-3 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
            <div class="material-toolbar">
                <div class="flex min-w-0 items-start gap-3">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading gap-3">
                            <a href="{{ $backUrl }}" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-brand-500/15 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.04]" aria-label="{{ __('materials.back') }}">
                                <x-menu.icon name="chevron-left" class="h-5 w-5" />
                            </a>
                            <div class="dashboard-page-copy">
                                <h1 class="truncate text-xl font-semibold text-gray-950 dark:text-white" x-text="data?.metadata?.topic || @js(__('materials.crossword_title'))"></h1>
                            </div>
                        </div>
                        <p class="dashboard-page-subtitle mt-1 text-sm leading-6">{{ __('materials.crossword_official_subtitle') }}</p>
                    </div>
                </div>
                @if ($mode === 'view')
                    <div class="material-toolbar-actions">
                        <label class="material-switch-chip material-toolbar-item--switch" :class="editing ? 'is-disabled' : ''" title="{{ __('materials.show_answers') }}">
                            <span class="material-switch-chip__meta">
                                <x-menu.icon name="eye" class="h-5 w-5" />
                                <span class="material-switch-chip__label">{{ __('materials.answer_toggle') }}</span>
                            </span>
                            <input type="checkbox" class="peer h-6 w-6" x-model="showAnswers" :disabled="editing" aria-label="{{ __('materials.show_answers') }}">
                            <span class="material-switch peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-brand-500"><span></span></span>
                        </label>
                        <button type="button" @click="openPdfModal()" :disabled="!data || pdfBusy" class="material-action material-action--primary material-toolbar-item--full">
                            <span x-show="!pdfBusy" class="material-action__content">
                                <x-menu.icon name="download" class="h-4 w-4" />
                                {{ __('materials.download_pdf') }}
                            </span>
                            <span x-show="pdfBusy" x-cloak class="material-action__content">
                                <span class="material-action__spinner" aria-hidden="true"></span>
                                <span x-text="labels.preparingPdf"></span>
                            </span>
                        </button>
                        <button type="button" @click="print()" :disabled="!data" class="material-action"><x-menu.icon name="printer" class="h-4 w-4" />{{ __('materials.print') }}</button>
                        @unless ($sharedView)
                            <button type="button" x-show="!editing" x-cloak @click="toggleEdit()" :disabled="!data" class="material-action"><x-menu.icon name="edit" class="h-4 w-4" />{{ __('materials.edit') }}</button>
                            <button type="button" x-show="editing" x-cloak @click="cancelEdit()" class="material-action"><x-menu.icon name="x" class="h-4 w-4" />{{ __('materials.cancel') }}</button>
                            <button type="button" x-show="editing && editingChanged()" x-cloak @click="applyEdits()" class="material-action material-action--primary"><x-menu.icon name="refresh" class="h-4 w-4" />{{ __('materials.update') }}</button>
                            <button type="button" x-show="saved?.uuid" x-cloak @click="destroy()" class="material-action material-action--danger"><x-menu.icon name="trash" class="h-4 w-4" />{{ __('materials.delete') }}</button>
                        @endunless
                    </div>
                @endif
            </div>
        </div>

        <div class="material-workspace" :class="mode === 'create' ? 'material-workspace--split' : ''">
            <aside x-show="mode === 'create'" class="material-workspace-sidebar material-print-hide flex h-full flex-col gap-4">
                <div>
                    <label for="crossword-topic" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('materials.topic') }}<span class="text-error-500">*</span></label>
                    <input id="crossword-topic" x-ref="topicInput" x-model="form.topic" @input="errors.topic = ''" type="text" required :disabled="busy || redirecting" :aria-invalid="Boolean(errors.topic).toString()" aria-describedby="crossword-topic-error" class="h-10 w-full rounded-lg border px-3 text-sm disabled:opacity-60 dark:bg-gray-900 dark:text-white" :class="errors.topic ? 'border-error-500 focus:border-error-500 focus:ring-error-500/10' : 'border-gray-300 dark:border-gray-700'" placeholder="{{ __('materials.topic_placeholder') }}">
                    <p id="crossword-topic-error" x-show="errors.topic" x-text="errors.topic" class="mt-1 text-sm text-error-600"></p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('materials.word_count') }}: <span x-text="form.word_count"></span></label>
                    <input x-model.number="form.word_count" type="range" min="5" max="15" :disabled="busy || redirecting" class="w-full accent-brand-500 disabled:opacity-60">
                </div>
                <div class="space-y-3">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('materials.custom_words') }}</h2>
                    <label class="material-switch-card material-switch-card--compact">
                        <div>
                            <strong>{{ __('materials.custom_words_toggle') }}</strong>
                        </div>
                        <input type="checkbox" class="peer h-6 w-6" x-model="customWordFormOpen" @change="toggleCustomWordForm($event.target.checked)" :disabled="busy || redirecting" aria-label="{{ __('materials.custom_words_toggle') }}">
                        <span class="material-switch peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-brand-500"><span></span></span>
                    </label>
                    <div x-show="customWordFormOpen" x-cloak class="crossword-custom-builder">
                        <input x-ref="customWordInput" x-model="customDraft.word" @keydown.enter.prevent="addCustomWord()" type="text" :disabled="busy || redirecting" class="h-10 w-full rounded-lg border border-gray-300 px-3 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white" placeholder="{{ __('materials.word') }}">
                        <input x-model="customDraft.clue" @keydown.enter.prevent="addCustomWord()" type="text" :disabled="busy || redirecting" class="h-10 w-full rounded-lg border border-gray-300 px-3 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white" placeholder="{{ __('materials.clue') }}">
                        <button type="button" @click="addCustomWord()" :disabled="!customDraft.word.trim() || !customDraft.clue.trim() || busy || redirecting" class="inline-flex h-10 w-full items-center justify-center gap-2 rounded-lg border border-gray-200 px-3 text-sm font-semibold disabled:opacity-60 dark:border-gray-700">
                            <x-menu.icon name="plus" class="h-4 w-4" />
                            {{ __('materials.add') }}
                        </button>
                    </div>
                    <div x-show="form.custom_words.length" x-cloak class="space-y-2">
                        <template x-for="(item, index) in form.custom_words" :key="`${item.word}-${index}`">
                            <div class="crossword-custom-item">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-semibold text-gray-950 dark:text-white" x-text="item.word"></div>
                                    <div class="mt-1 text-sm text-gray-500 dark:text-gray-400" x-text="item.clue"></div>
                                </div>
                                <button type="button" @click="removeCustomWord(index)" :disabled="busy || redirecting" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-error-200 text-error-600 disabled:opacity-60 dark:border-error-500/30" :aria-label="@js(__('common.remove_word')) + ': ' + item.word">
                                    <x-menu.icon name="trash" class="h-4 w-4" aria-hidden="true" />
                                </button>
                            </div>
                        </template>
                    </div>
                </div>
                <button type="button" @click="generate()" :disabled="busy || redirecting" :aria-busy="(busy || redirecting) ? 'true' : 'false'" class="crossword-create-submit mt-auto inline-flex h-11 w-full items-center justify-center rounded-lg bg-brand-500 px-4 text-sm font-semibold text-white disabled:opacity-60">
                    <span x-show="!(busy || redirecting)" class="crossword-create-submit__content">
                        <x-menu.icon name="sparkles" class="h-4 w-4" />
                        {{ __('materials.generate') }}
                    </span>
                    <span x-show="busy || redirecting" x-cloak class="crossword-create-submit__content">
                        <span class="crossword-create-submit__spinner" aria-hidden="true"></span>
                        {{ __('materials.generating') }}
                    </span>
                </button>
                <p x-show="waitingMessage" x-cloak class="mt-2 flex items-start gap-2 text-sm text-gray-500 dark:text-gray-400" role="status" aria-live="polite">
                    <x-menu.icon name="sparkles" class="material-wait__mark mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0" x-text="waitingMessage"></span>
                </p>
            </aside>

            <div class="material-workspace-main material-print-area">
                <div class="crossword-stage rounded-2xl border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
                    <div class="crossword-print-head">
                        <h3 class="crossword-print-title" x-text="data?.metadata?.topic || @js(__('materials.types.crossword'))"></h3>
                        <div class="crossword-print-meta">
                            <div class="crossword-print-line"><span>{{ __('materials.student_name') }}:</span><i aria-hidden="true"></i></div>
                            <div class="crossword-print-line"><span>{{ __('materials.date') }}:</span><i aria-hidden="true"></i></div>
                        </div>
                    </div>
                    <template x-if="!data">
                        <x-materials.stage-empty icon="layout-grid" :message="__('materials.crossword_subtitle')" />
                    </template>

                    <template x-if="data && conflictClues().length">
                        <p class="material-print-hide mb-3 flex items-start gap-2 rounded-xl border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200" role="status">
                            <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                            <span class="min-w-0" x-text="labels.layoutConflict.replace(':clues', conflictClues().join(', '))"></span>
                        </p>
                    </template>

                    <template x-if="data">
                        <div class="crossword-stage-grid">
                            <div class="crossword-stage-board">
                                <div x-ref="boardWrap" class="crossword-board" :style="boardWrapStyle()">
                                    <div class="crossword-grid" dir="ltr" :style="boardStyle()" role="grid" aria-label="{{ __('materials.crossword_view') }}">
                                        <template x-for="(row, rowIndex) in data.grid.cells" :key="rowIndex">
                                            <template x-for="(cell, colIndex) in row" :key="`${rowIndex}-${colIndex}`">
                                                <div :class="cellClasses(rowIndex, colIndex)" :style="cellStyle(rowIndex, colIndex)" role="gridcell" :aria-selected="isCellActive(rowIndex, colIndex) ? 'true' : 'false'">
                                                    <template x-if="cell != null">
                                                        <div class="h-full w-full">
                                                            <span class="crossword-cell-number" :style="numberStyle()" x-text="numberAt(rowIndex, colIndex)"></span>
                                                            <input
                                                                :data-cw-cell="cellKey(rowIndex, colIndex)"
                                                                type="text"
                                                                maxlength="3"
                                                                inputmode="text"
                                                                autocomplete="off"
                                                                autocapitalize="characters"
                                                                spellcheck="false"
                                                                class="crossword-cell-input"
                                                                :readonly="showAnswers || editing"
                                                                :value="displayCellValue(rowIndex, colIndex)"
                                                                :style="letterStyle(rowIndex, colIndex)"
                                                                :aria-label="inputAriaLabel(rowIndex, colIndex)"
                                                                @focus="handleCellFocus(rowIndex, colIndex)"
                                                                @click="handleCellClick(rowIndex, colIndex)"
                                                                @keydown="handleCellKeydown(rowIndex, colIndex, $event)"
                                                                @input="handleCellInput(rowIndex, colIndex, $event)"
                                                                @paste="handleCellPaste(rowIndex, colIndex, $event)">
                                                        </div>
                                                    </template>
                                                </div>
                                            </template>
                                        </template>
                                    </div>
                                </div>
                            </div>
                            <aside class="crossword-stage-clues">
                                <template x-if="activeEntry()">
                                    <div class="crossword-active-clue">
                                        <span class="crossword-direction-badge" :class="activeEntry().direction === 'down' ? 'is-down' : 'is-across'">
                                            <template x-if="activeEntry().direction === 'down'">
                                                <x-menu.icon name="arrow-down" class="h-4 w-4" aria-hidden="true" />
                                            </template>
                                            <template x-if="activeEntry().direction !== 'down'">
                                                <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                            </template>
                                        </span>
                                        <div class="min-w-0">
                                            <div class="text-xs font-semibold uppercase tracking-wide text-brand-600 dark:text-brand-200" x-text="activeEntry().direction === 'down' ? @js(__('materials.down')) : @js(__('materials.across'))"></div>
                                            <div class="mt-1 font-semibold text-brand-900 dark:text-white" x-text="`${activeEntry().number}. ${activeEntry().clue}`"></div>
                                        </div>
                                    </div>
                                </template>
                                <div class="crossword-stage-clue-group">
                                    <div class="crossword-clue-heading">
                                        <span class="crossword-direction-badge is-across">
                                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                        </span>
                                        <div>
                                            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('materials.across') }}</h3>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('materials.crossword_across_hint') }}</p>
                                        </div>
                                    </div>
                                    <div class="mt-3 space-y-2">
                                        <template x-for="item in (data?.clues?.across || [])" :key="`a-${item.number}`">
                                            <button type="button" :class="clueClasses('across', item.number)" @click="selectClue('across', item.number)">
                                                <b class="text-brand-600" x-text="`${item.number}.`"></b>
                                                <span x-text="item.clue"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                                <div class="crossword-stage-clue-group">
                                    <div class="crossword-clue-heading">
                                        <span class="crossword-direction-badge is-down">
                                            <x-menu.icon name="arrow-down" class="h-4 w-4" aria-hidden="true" />
                                        </span>
                                        <div>
                                            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('materials.down') }}</h3>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('materials.crossword_down_hint') }}</p>
                                        </div>
                                    </div>
                                    <div class="mt-3 space-y-2">
                                        <template x-for="item in (data?.clues?.down || [])" :key="`d-${item.number}`">
                                            <button type="button" :class="clueClasses('down', item.number)" @click="selectClue('down', item.number)">
                                                <b class="text-brand-600" x-text="`${item.number}.`"></b>
                                                <span x-text="item.clue"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </aside>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <div x-show="editing" class="material-print-hide rounded-2xl border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
            <div class="mb-3">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('materials.questions_and_answers') }}</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('materials.crossword_edit_hint') }}</p>
            </div>
            <input x-model="editTopic" type="text" class="mb-3 h-10 w-full rounded-lg border border-gray-300 px-3 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white">
            <div class="grid gap-3">
                <template x-for="(row, index) in editRows" :key="`${row.number}-${row.direction}-${index}`">
                    <div class="grid gap-2 rounded-lg border border-gray-200 p-3 dark:border-gray-800 md:grid-cols-[8rem_minmax(0,1fr)_auto]">
                        <input x-model="row.word" type="text" class="h-10 rounded-lg border border-gray-300 px-3 text-sm font-semibold uppercase dark:border-gray-700 dark:bg-gray-900 dark:text-white">
                        <input x-model="row.clue" type="text" class="h-10 rounded-lg border border-gray-300 px-3 text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white">
                        <button type="button" @click="removeEditRow(index)" class="inline-flex items-center gap-2 rounded-lg border border-error-200 px-3 py-2 text-sm font-semibold text-error-600"><x-menu.icon name="trash" class="h-4 w-4" />{{ __('materials.delete') }}</button>
                    </div>
                </template>
            </div>
        </div>

        @if ($mode === 'view')
            <div x-data="uiModal({ close() { closePdfModal() } })" x-effect="sync(pdfModalOpen)" x-show="pdfModalOpen" x-cloak class="material-modal-backdrop print:hidden" @keydown.escape.window="requestClose()" @keydown.tab="trapFocus($event)">
                <div x-ref="dialog" class="material-modal material-modal--compact outline-none" role="dialog" aria-modal="true" aria-labelledby="crossword-pdf-modal-title" tabindex="-1">
                    <div class="material-modal-head">
                        <div>
                            <h2 id="crossword-pdf-modal-title">{{ __('materials.pdf_options') }}</h2>
                            <p>{{ __('materials.crossword_pdf_hint') }}</p>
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
                        <button type="button" @click="confirmPdfDownload()" class="material-action material-action--primary"><x-menu.icon name="download" class="h-4 w-4" />{{ __('materials.download_pdf') }}</button>
                    </div>
                </div>
            </div>
        @endif
    </section>
@endsection
