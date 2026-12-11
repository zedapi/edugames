@extends('layouts.app')

@section('content')
    @php
        $hubUrl = route('games.speed-reading.hub', ['locale' => $locale]);
        $cellClass = 'px-4 py-3 align-middle';
    @endphp

    <div class="dashboard-page">
        <div class="space-y-6">
            <x-games.builder-page-header
                :back-href="$hubUrl"
                :back-label="__('speed_reading.actions.back_to_list')"
                :title="__('speed_reading.history_title')"
                :description="__('speed_reading.history.subtitle')"
                :badge="__('speed_reading.hub_title')"
                badge-icon="book-open"
            />

            <x-games.builder-panel body-class="p-3 sm:p-5">
                @if ($probes->isEmpty())
                    <div class="rounded-2xl border border-dashed border-gray-200 px-5 py-12 text-center dark:border-gray-700">
                        <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-200">
                            <x-menu.icon name="clock" class="h-6 w-6" aria-hidden="true" />
                        </div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('speed_reading.history.empty') }}</p>

                        <a href="{{ $hubUrl }}" class="mt-5 inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600">
                            <x-menu.icon name="play" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.back_to_list') }}
                        </a>
                    </div>
                @else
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
                                    </div>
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
                        <table class="w-full min-w-[32rem] text-left text-sm">
                            <thead class="border-b border-gray-100 text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:text-gray-400">
                                <tr>
                                    <th scope="col" class="{{ $cellClass }}">{{ __('speed_reading.history.date') }}</th>
                                    <th scope="col" class="{{ $cellClass }}">{{ __('speed_reading.history.passage') }}</th>
                                    <th scope="col" class="{{ $cellClass }} text-right">{{ __('speed_reading.history.wcpm') }}</th>
                                    <th scope="col" class="{{ $cellClass }} text-right">{{ __('speed_reading.history.accuracy') }}</th>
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
                                        <td class="{{ $cellClass }} text-right font-semibold tabular-nums">{{ $probe->wcpm }}</td>
                                        <td class="{{ $cellClass }} text-right tabular-nums">{{ $probe->accuracy }}%</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-6">{{ $probes->links() }}</div>
                @endif
            </x-games.builder-panel>
        </div>
    </div>
@endsection
