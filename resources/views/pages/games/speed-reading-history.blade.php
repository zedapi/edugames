@extends('layouts.app')

@section('content')
    @php
        $hubUrl = route('games.speed-reading.hub', ['locale' => $locale]);
        $cellClass = 'px-4 py-3 align-middle';
        $deleteButtonClass = 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-error-200 text-error-600 transition hover:bg-error-50 dark:border-error-500/30 dark:text-error-300 dark:hover:bg-error-500/10';
        $deleteUrl = static fn (\App\Models\ReadingProbe $probe): string => route('games.speed-reading.history.destroy', array_filter([
            'locale' => $locale,
            'probe' => $probe->public_id,
            'page' => $probes->currentPage() > 1 ? $probes->currentPage() : null,
        ]));
        $deleteLabel = static fn (\App\Models\ReadingProbe $probe): string => implode(' · ', array_filter([
            $probe->passage->title ?? __('speed_reading.history.deleted_passage'),
            $probe->reader_name,
            $probe->submitted_at?->translatedFormat('d.m.Y H:i'),
        ]));
    @endphp

    @include('partials.form-feedback')

    <div
        class="dashboard-page"
        x-data="{
            deleteModalOpen: false,
            deleteAction: '',
            deleteTitle: '',
            openDeleteModal(action, title) {
                this.deleteAction = action;
                this.deleteTitle = title;
                this.deleteModalOpen = true;
            },
            closeDeleteModal() {
                this.deleteModalOpen = false;
            },
        }"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                {{-- A second-level page: the header tile is the one route back to the
                     passage list, as the page-header standard requires. --}}
                <x-page-header
                    :title="__('speed_reading.history_title')"
                    :description="__('speed_reading.history.subtitle')"
                    :back-url="$hubUrl"
                    :back-label="__('speed_reading.actions.back_to_list')"
                />
            </div>

            @if ($probes->isEmpty())
                <div class="dashboard-empty-state">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                        <x-menu.icon name="clock" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">{{ __('speed_reading.history.empty_title') }}</h2>
                    <p class="mt-2 max-w-md text-sm text-gray-600 dark:text-gray-400">{{ __('speed_reading.history.empty') }}</p>
                </div>
            @else
                <div class="dashboard-surface-body">
                    {{-- A four-column table is unreadable under 640px, so the same rows
                         are rendered as cards there and the table takes over at sm. --}}
                    <ul class="space-y-3 sm:hidden">
                        @foreach ($probes as $probe)
                            <li class="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-white/[0.03]">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="break-words text-sm font-semibold text-gray-800 dark:text-white/90">
                                            @if ($probe->passage)
                                                <a class="transition hover:text-brand-500" href="{{ route('games.speed-reading.play', ['locale' => $locale, 'passage' => $probe->passage->public_id]) }}">
                                                    {{ $probe->passage->title }}
                                                </a>
                                            @else
                                                {{ __('speed_reading.history.deleted_passage') }}
                                            @endif
                                        </p>
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $probe->submitted_at?->translatedFormat('d.m.Y H:i') }}</p>
                                        @if ($readAloudMarker && $probe->marking_mode === \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD)
                                            <p class="mt-1 inline-flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-300" title="{{ __('speed_reading.history.read_aloud_hint') }}">
                                                <x-menu.icon name="microphone" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />
                                                <span>{{ __('speed_reading.history.read_aloud') }}</span>
                                            </p>
                                        @endif
                                        @if ($probe->reader_name)
                                            <p class="mt-1 inline-flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-300">
                                                <x-menu.icon name="user" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />
                                                <span class="min-w-0 break-words">{{ $probe->reader_name }}</span>
                                            </p>
                                        @endif
                                    </div>
                                    <button
                                        type="button"
                                        class="{{ $deleteButtonClass }}"
                                        aria-label="{{ __('speed_reading.history.delete_action') }}: {{ $deleteLabel($probe) }}"
                                        title="{{ __('speed_reading.history.delete_action') }}"
                                        x-on:click="openDeleteModal(@js($deleteUrl($probe)), @js($deleteLabel($probe)))"
                                    >
                                        <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                                    </button>
                                </div>

                                <div class="mt-3 grid grid-cols-2 gap-2">
                                    <div class="rounded-xl bg-gray-50 px-3 py-2 dark:bg-white/5">
                                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('speed_reading.history.wcpm') }}</div>
                                        <div class="text-lg font-semibold tabular-nums text-gray-800 dark:text-white/90">{{ $probe->wcpm }}</div>
                                    </div>
                                    <div class="rounded-xl bg-gray-50 px-3 py-2 dark:bg-white/5">
                                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('speed_reading.history.accuracy') }}</div>
                                        <div class="text-lg font-semibold tabular-nums text-gray-800 dark:text-white/90">{{ $probe->accuracy }}%</div>
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>

                    <div class="hidden overflow-x-auto sm:block">
                        <table class="w-full min-w-[40rem] text-left text-sm">
                            <thead class="border-b border-gray-100 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:text-gray-400">
                                <tr>
                                    <th scope="col" class="{{ $cellClass }}">{{ __('speed_reading.history.date') }}</th>
                                    <th scope="col" class="{{ $cellClass }}">{{ __('speed_reading.history.passage') }}</th>
                                    <th scope="col" class="{{ $cellClass }}">{{ __('speed_reading.history.reader') }}</th>
                                    @if ($readAloudMarker)
                                        <th scope="col" class="{{ $cellClass }}">{{ __('speed_reading.history.read_aloud') }}</th>
                                    @endif
                                    <th scope="col" class="{{ $cellClass }} text-right">{{ __('speed_reading.history.wcpm') }}</th>
                                    <th scope="col" class="{{ $cellClass }} text-right">{{ __('speed_reading.history.accuracy') }}</th>
                                    <th scope="col" class="{{ $cellClass }}"><span class="sr-only">{{ __('speed_reading.history.delete_action') }}</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($probes as $probe)
                                    <tr class="transition hover:bg-gray-50 dark:hover:bg-white/5">
                                        <td class="{{ $cellClass }} whitespace-nowrap text-gray-600 dark:text-gray-300">
                                            {{ $probe->submitted_at?->translatedFormat('d.m.Y H:i') }}
                                        </td>
                                        <td class="{{ $cellClass }} text-gray-800 dark:text-white/90">
                                            @if ($probe->passage)
                                                <a class="transition hover:text-brand-500"
                                                   href="{{ route('games.speed-reading.play', ['locale' => $locale, 'passage' => $probe->passage->public_id]) }}">
                                                    {{ $probe->passage->title }}
                                                </a>
                                            @else
                                                {{ __('speed_reading.history.deleted_passage') }}
                                            @endif
                                        </td>
                                        <td class="{{ $cellClass }} text-gray-600 dark:text-gray-300">
                                            {{ $probe->reader_name ?: '—' }}
                                        </td>
                                        @if ($readAloudMarker)
                                            <td class="{{ $cellClass }} text-gray-600 dark:text-gray-300">
                                                @if ($probe->marking_mode === \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD)
                                                    <span class="inline-flex items-center gap-1.5" title="{{ __('speed_reading.history.read_aloud_hint') }}">
                                                        <x-menu.icon name="microphone" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />
                                                        <span>{{ __('speed_reading.history.read_aloud') }}</span>
                                                    </span>
                                                @else
                                                    —
                                                @endif
                                            </td>
                                        @endif
                                        <td class="{{ $cellClass }} text-right font-semibold tabular-nums">{{ $probe->wcpm }}</td>
                                        <td class="{{ $cellClass }} text-right tabular-nums">{{ $probe->accuracy }}%</td>
                                        <td class="{{ $cellClass }} text-right">
                                            <button
                                                type="button"
                                                class="{{ $deleteButtonClass }}"
                                                aria-label="{{ __('speed_reading.history.delete_action') }}: {{ $deleteLabel($probe) }}"
                                                title="{{ __('speed_reading.history.delete_action') }}"
                                                x-on:click="openDeleteModal(@js($deleteUrl($probe)), @js($deleteLabel($probe)))"
                                            >
                                                <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                </div>

                @if ($probes->hasPages())
                    <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800">
                        {{ $probes->links() }}
                    </div>
                @endif
            @endif
        </section>

        @if ($probes->isNotEmpty())
            @include('pages.games.partials.hub-delete-modal', [
                'titleId' => 'delete-reading-modal-title',
                'modalTitle' => __('speed_reading.history.delete_title'),
                'modalDescription' => __('speed_reading.history.delete_body'),
                'confirmLabel' => __('speed_reading.actions.delete'),
            ])
        @endif
    </div>
@endsection
