@extends('layouts.app')

@php
    use App\Support\Localization;
    $sharedView = (bool) ($sharedView ?? false);

    $operationOptions = [
        ['key' => 'addition', 'label' => __('materials.operations.addition'), 'symbol' => '+'],
        ['key' => 'subtraction', 'label' => __('materials.operations.subtraction'), 'symbol' => '-'],
        ['key' => 'multiplication', 'label' => __('materials.operations.multiplication'), 'symbol' => '×'],
        ['key' => 'division', 'label' => __('materials.operations.division'), 'symbol' => '÷'],
    ];
    $digitOptions = [1, 2, 3];
    $questionOptions = [15, 20, 25, 30];
    $hideModeOptions = [
        ['key' => 'random', 'label' => __('materials.hide_modes.random')],
        ['key' => 'all', 'label' => __('materials.hide_modes.all')],
    ];
    $labels = [
        'title' => __('materials.math_crossword_title'),
        'across' => __('materials.across'),
        'down' => __('materials.down'),
        'answers' => __('materials.answers'),
        'answerKey' => __('materials.answer_key'),
        'footer' => __('materials.pdf_footer'),
        'studentName' => __('materials.student_name'),
        'date' => __('materials.date'),
        'confirmDelete' => __('materials.confirm_delete'),
        'redirectMissing' => __('materials.errors.redirect_missing'),
        'preparingPdf' => __('materials.preparing_pdf'),
        'preview' => __('materials.preview'),
        'solved' => __('materials.crossword_solved'),
        'examplesCount' => __('materials.examples_count', ['count' => ':count']),
    ];
    $backUrl = Localization::path($mode === 'view' ? ($sharedView ? $sharedBackPath : '/materials/saved') : '/materials');
@endphp

@section('content')
    <section
        x-data="mathCrosswordMaterial({
            mode: @js($mode),
            savedMaterial: @js($savedMaterial),
            labels: @js($labels),
            routes: {
                generate: @js(route('api.materials.math-crossword.generate')),
                destroy: @js(route('api.materials.saved.destroy', ['savedItem' => '__UUID__'])),
                savedIndex: @js(Localization::path('/materials/saved')),
            }
        })"
        x-init="init()"
        class="material-page space-y-4"
    >
        <div class="material-print-hide rounded-2xl border border-gray-200 bg-white p-3 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
            <div class="material-toolbar">
                <div class="flex min-w-0 items-start gap-3">
                    <a href="{{ $backUrl }}" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-brand-500/15 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.04]" aria-label="{{ __('materials.back') }}">
                        <x-menu.icon name="chevron-left" class="h-5 w-5" />
                    </a>
                    <div class="min-w-0">
                        <h1 class="truncate text-xl font-semibold text-gray-950 dark:text-white" x-text="data?.metadata?.topic || labels.title"></h1>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('materials.math_crossword_official_subtitle') }}</p>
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
                            <button type="button" x-show="saved?.uuid" x-cloak @click="destroy()" class="material-action material-action--danger"><x-menu.icon name="trash" class="h-4 w-4" />{{ __('materials.delete') }}</button>
                        @endunless
                    </div>
                @endif
            </div>
        </div>

        <div class="material-workspace" :class="mode === 'create' ? 'material-workspace--split' : ''">
            <aside x-show="mode === 'create'" class="material-workspace-sidebar material-print-hide flex h-full flex-col gap-4">
                <div class="space-y-4 rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                    <div>
                        <h2 class="mb-2 inline-flex items-center gap-1.5 text-sm font-semibold text-gray-950 dark:text-white">
                            <x-menu.icon name="calculator" class="h-4 w-4 text-brand-500" />{{ __('materials.operation') }}
                        </h2>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach ($operationOptions as $operation)
                                <button
                                    type="button"
                                    @click="toggleOperation(@js($operation['key']))"
                                    class="material-operation-chip"
                                    :class="isOperationSelected(@js($operation['key'])) ? 'is-selected' : ''"
                                    :aria-pressed="isOperationSelected(@js($operation['key'])) ? 'true' : 'false'"
                                >
                                    <span class="material-operation-chip__symbol">{{ $operation['symbol'] }}</span>
                                    <span>{{ $operation['label'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <div class="border-t border-gray-100 pt-4 dark:border-gray-800">
                        <h2 class="mb-2 inline-flex items-center gap-1.5 text-sm font-semibold text-gray-950 dark:text-white">
                            <x-menu.icon name="keyboard" class="h-4 w-4 text-brand-500" />{{ __('materials.digits') }}
                        </h2>
                        <div class="grid grid-cols-3 gap-2">
                            @foreach ($digitOptions as $digits)
                                <button type="button" @click="form.digits = {{ $digits }}" class="material-operation-chip" :class="form.digits === {{ $digits }} ? 'is-selected' : ''">
                                    <span>{{ $digits }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <div class="border-t border-gray-100 pt-4 dark:border-gray-800">
                        <h2 class="mb-2 inline-flex items-center gap-1.5 text-sm font-semibold text-gray-950 dark:text-white">
                            <x-menu.icon name="clipboard-list" class="h-4 w-4 text-brand-500" />{{ __('materials.question_count') }}
                        </h2>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach ($questionOptions as $questionCount)
                                <button type="button" @click="form.question_count = {{ $questionCount }}" class="material-operation-chip" :class="form.question_count === {{ $questionCount }} ? 'is-selected' : ''">
                                    <span>{{ $questionCount }}</span>
                                </button>
                            @endforeach
                        </div>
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
            </aside>

            <div class="material-workspace-main material-print-area">
                <div class="crossword-stage math-crossword-stage rounded-2xl border border-gray-200 bg-white p-3 dark:border-gray-800 dark:bg-white/[0.03] sm:p-4">
                    <div class="crossword-print-head">
                        <h3 class="crossword-print-title" x-text="data?.metadata?.topic || @js(__('materials.types.math-crossword'))"></h3>
                        <div class="crossword-print-meta">
                            <div class="crossword-print-line"><span>{{ __('materials.student_name') }}:</span><i aria-hidden="true"></i></div>
                            <div class="crossword-print-line"><span>{{ __('materials.date') }}:</span><i aria-hidden="true"></i></div>
                        </div>
                    </div>
                    <template x-if="!data">
                        <x-materials.stage-empty icon="calculator" :message="__('materials.math_crossword_empty_state')" />
                    </template>

                    <template x-if="data">
                        <div class="crossword-stage-grid">
                            <div class="crossword-stage-board">
                                <div x-ref="boardWrap" class="crossword-board" :style="boardWrapStyle()">
                                    <div class="crossword-grid" dir="ltr" :style="boardStyle()" role="grid" aria-label="{{ __('materials.math_crossword_view') }}">
                                        <template x-for="(row, rowIndex) in data.grid.cells" :key="rowIndex">
                                            <template x-for="(cell, colIndex) in row" :key="`${rowIndex}-${colIndex}`">
                                                <div :class="cellClasses(rowIndex, colIndex)" :style="cellStyle(rowIndex, colIndex)" role="gridcell" @click="handleCellClick(rowIndex, colIndex)">
                                                    <template x-if="cell != null">
                                                        <div class="h-full w-full">
                                                            <template x-if="isEditableCell(rowIndex, colIndex) && !showAnswers">
                                                                <input
                                                                    :data-cw-cell="cellKey(rowIndex, colIndex)"
                                                                    type="text"
                                                                    :maxlength="cellMaxLength(rowIndex, colIndex)"
                                                                    :placeholder="cellPlaceholder(rowIndex, colIndex)"
                                                                    inputmode="numeric"
                                                                    autocomplete="off"
                                                                    spellcheck="false"
                                                                    class="crossword-cell-input crossword-cell-input--math"
                                                                    :value="displayCellValue(rowIndex, colIndex)"
                                                                    :style="letterStyle(rowIndex, colIndex)"
                                                                    :aria-label="inputAriaLabel(rowIndex, colIndex)"
                                                                    @focus="handleCellFocus(rowIndex, colIndex)"
                                                                    @keydown="handleCellKeydown(rowIndex, colIndex, $event)"
                                                                    @input="handleCellInput(rowIndex, colIndex, $event)"
                                                                    @paste="handleCellPaste(rowIndex, colIndex, $event)">
                                                            </template>
                                                            <template x-if="!isEditableCell(rowIndex, colIndex) || showAnswers">
                                                                <span class="math-crossword-cell-token" :style="letterStyle(rowIndex, colIndex)" x-text="displayCellValue(rowIndex, colIndex)"></span>
                                                            </template>
                                                        </div>
                                                    </template>
                                                </div>
                                            </template>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        @if ($mode === 'view')
            <div x-data="uiModal({ close() { closePdfModal() } })" x-effect="sync(pdfModalOpen)" x-show="pdfModalOpen" x-cloak class="material-modal-backdrop print:hidden" @keydown.escape.window="requestClose()" @keydown.tab="trapFocus($event)">
                <div x-ref="dialog" class="material-modal material-modal--compact outline-none" role="dialog" aria-modal="true" aria-labelledby="math-crossword-pdf-modal-title" tabindex="-1">
                    <div class="material-modal-head">
                        <div>
                            <h2 id="math-crossword-pdf-modal-title">{{ __('materials.pdf_options') }}</h2>
                            <p>{{ __('materials.math_crossword_pdf_hint') }}</p>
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

        <x-ui.confirm-modal
            open="deleteModalOpen"
            cancel="closeDeleteModal()"
            :title="__('materials.crossword_delete_title')"
            :description="__('materials.confirm_delete')"
            icon="trash-can"
            tone="danger"
            title-id="math-crossword-delete-modal-title"
        >
            <x-slot:actions>
                <button
                    type="button"
                    data-modal-cancel
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/[0.03]"
                    @click="closeDeleteModal()"
                >
                    <x-menu.icon name="chevron-left" class="h-4 w-4" />
                    {{ __('materials.cancel') }}
                </button>
                <button
                    type="button"
                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600"
                    @click="confirmDestroy()"
                >
                    <x-menu.icon name="trash-can" class="h-4 w-4" />
                    {{ __('materials.delete') }}
                </button>
            </x-slot:actions>
        </x-ui.confirm-modal>
    </section>
@endsection
