@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="clock" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('speed_reading.history_title') }}</h1>
                        </div>
                    </div>
                </div>
            </div>

            @if ($probes->isEmpty())
                <div class="px-1 py-10 text-center">
                    <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-50 text-brand-500 dark:bg-brand-500/10 dark:text-brand-200">
                        <x-menu.icon name="clock" class="h-6 w-6" aria-hidden="true" />
                    </div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('speed_reading.history.empty') }}</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                            <tr>
                                <th scope="col" class="px-3 py-2">{{ __('speed_reading.history.date') }}</th>
                                <th scope="col" class="px-3 py-2">{{ __('speed_reading.history.passage') }}</th>
                                <th scope="col" class="px-3 py-2">{{ __('speed_reading.history.wcpm') }}</th>
                                <th scope="col" class="px-3 py-2">{{ __('speed_reading.history.accuracy') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($probes as $probe)
                                <tr>
                                    <td class="px-3 py-3 text-gray-600 dark:text-gray-300">
                                        {{ $probe->submitted_at?->translatedFormat('d.m.Y H:i') }}
                                    </td>
                                    <td class="px-3 py-3 text-gray-800 dark:text-white/90">
                                        @if ($probe->passage)
                                            <a class="hover:text-brand-500"
                                               href="{{ route('games.speed-reading.play', ['locale' => $locale, 'passage' => $probe->passage->public_id]) }}">
                                                {{ $probe->passage->title }}
                                            </a>
                                        @else
                                            {{ __('speed_reading.history.deleted_passage') }}
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 font-semibold">{{ $probe->wcpm }}</td>
                                    <td class="px-3 py-3">{{ $probe->accuracy }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-6">{{ $probes->links() }}</div>
            @endif
        </section>
    </div>
@endsection
