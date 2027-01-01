@extends('layouts.app')

@section('content')
    <div class="dashboard-page space-y-6">
        <x-organization.console
            :organization="$organization"
            active="usage"
            icon="bar-chart"
            :heading="__('organization.console.usage.title')"
            :description="__('organization.console.usage.description')"
            :can-manage="true"
        >
            @if ($summary['rows'] === [])
                <div class="flex flex-col items-center gap-3 rounded-2xl border border-dashed border-gray-300 px-6 py-12 text-center dark:border-gray-700">
                    <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-white/[0.06] dark:text-gray-300">
                        <x-menu.icon name="bar-chart" class="h-7 w-7" aria-hidden="true" />
                    </span>
                    <h2 class="text-base font-semibold text-gray-900 dark:text-white">{{ __('organization.console.usage.empty') }}</h2>
                    <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">{{ __('organization.console.usage.empty_description') }}</p>
                </div>
            @else
                <div class="mb-4 flex justify-end">
                    <a href="{{ route('organization.usage.export', ['locale' => app()->getLocale(), 'organization' => $organization->uuid]) }}"
                       class="inline-flex items-center gap-2 rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.04]">
                        <x-menu.icon name="download" class="h-4 w-4" aria-hidden="true" />
                        {{ __('organization.console.usage.export') }}
                    </a>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[44rem] text-left text-sm">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th scope="col" class="px-3 py-2 font-semibold">{{ __('organization.console.usage.member') }}</th>
                                @foreach ($summary['features'] as $feature)
                                    <th scope="col" class="px-3 py-2 font-semibold">
                                        {{ __('pricing.feature_names.'.$feature) }}
                                        <span class="block text-[11px] font-normal normal-case text-gray-400">
                                            {{ $summary['limits'][$feature] === null
                                                ? __('organization.console.usage.unlimited')
                                                : __('organization.console.usage.limit', ['value' => $summary['limits'][$feature]]) }}
                                        </span>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($summary['rows'] as $row)
                                <tr>
                                    <td class="px-3 py-3">
                                        <span class="flex items-center gap-1.5 font-medium text-gray-900 dark:text-white">
                                            <span class="truncate">{{ $row['name'] }}</span>
                                            <x-verified-badge :verified="$row['is_verified']" size="xs" />
                                        </span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('organization.seat_statuses.'.$row['seat_status']) }}</span>
                                    </td>
                                    @foreach ($summary['features'] as $feature)
                                        <td class="px-3 py-3 text-gray-700 dark:text-gray-200">{{ $row['usage'][$feature] }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-organization.console>
    </div>
@endsection
