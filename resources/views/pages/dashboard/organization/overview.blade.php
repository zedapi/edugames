@extends('layouts.app')

@php
    use App\Support\Localization;

    $daysLeft = $licence?->current_period_ends_at
        ? (int) ceil(max(0, $licence->current_period_ends_at->getTimestamp() - now()->getTimestamp()) / 86400)
        : null;
@endphp

@section('content')
    <div class="dashboard-page space-y-6">
        <x-organization.console
            :organization="$organization"
            active="overview"
            icon="users"
            :heading="__('organization.console.overview.title')"
            :description="__('organization.console.overview.description')"
            :can-manage="$canManage"
        >
            @if (! $licence && $renewalAwaitsReview)
                    <div role="status" class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                        <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('organization.console.renewal_awaiting_review') }}</span>
                    </div>
            @elseif (! $licence)
                <div class="flex flex-col items-center gap-3 rounded-2xl border border-dashed border-gray-300 px-6 py-12 text-center dark:border-gray-700">
                    <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-white/[0.06] dark:text-gray-300">
                        <x-menu.icon name="users" class="h-7 w-7" aria-hidden="true" />
                    </span>
                    <h2 class="text-base font-semibold text-gray-900 dark:text-white">{{ __('organization.console.overview.no_licence') }}</h2>
                    <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">{{ __('organization.console.overview.no_licence_description') }}</p>
                    <a href="{{ Localization::path('/pricing').'?for=team' }}" class="mt-1 inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600">
                        <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                        {{ __('organization.pricing.buy') }}
                    </a>
                </div>
            @else
                @if ($renewalAwaitsReview)
                    <div role="status" class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                        <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('organization.console.renewal_awaiting_review') }}</span>
                    </div>
                @endif

                @if ($canManage)
                    <x-organization.over-used :summary="$seatSummary" :billing-url="Localization::path('/dashboard/organization/billing').'?organization='.$organization->uuid" />
                @endif

                @if ($daysLeft !== null && $daysLeft <= 30)
                    <div class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                        <x-menu.icon name="clock" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('organization.console.overview.licence_ending_soon', ['days' => $daysLeft]) }}</span>
                    </div>
                @endif

                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div class="rounded-2xl border border-gray-200 bg-gray-50/60 p-4 dark:border-gray-800 dark:bg-white/[0.03]">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 dark:bg-brand-500/10 dark:text-brand-300">
                                <x-menu.icon name="users" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <div class="min-w-0">
                                <p class="text-xl font-bold leading-tight text-gray-950 dark:text-white">{{ $seatSummary['used'] }} / {{ $seatSummary['paid'] }}</p>
                                <p class="mt-0.5 text-xs font-medium text-gray-500 dark:text-gray-400">
                                    {{ __('organization.console.overview.seats', ['used' => $seatSummary['used'], 'paid' => $seatSummary['paid']]) }}
                                </p>
                            </div>
                        </div>
                        <div class="mt-3 h-2 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-white/[0.08]">
                            <div class="h-full rounded-full bg-brand-500" style="width: {{ $seatSummary['percent'] }}%"></div>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-gray-200 bg-gray-50/60 p-4 dark:border-gray-800 dark:bg-white/[0.03]">
                        <div class="flex items-center gap-3">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-blue-light-50 text-blue-light-600 dark:bg-blue-light-500/10 dark:text-blue-light-300">
                                <x-menu.icon name="calendar" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ __('organization.console.overview.licence_ends', ['date' => $licence->current_period_ends_at?->format('d.m.Y') ?: '—']) }}
                                </p>
                                <p class="mt-0.5 text-xs font-medium text-gray-500 dark:text-gray-400">
                                    {{ __('organization.licence_statuses.'.$licence->status->value) }}
                                </p>
                            </div>
                        </div>
                        <x-organization.next-period :term="$nextTerm" class="mt-3" />
                    </div>

                    @if ($canManage && $organization->join_code)
                        <div class="rounded-2xl border border-gray-200 bg-gray-50/60 p-4 dark:border-gray-800 dark:bg-white/[0.03]">
                            <div class="flex items-center gap-3">
                                <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-success-50 text-success-600 dark:bg-success-500/10 dark:text-success-300">
                                    <x-menu.icon name="qr-code" class="h-5 w-5" aria-hidden="true" />
                                </span>
                                <div class="min-w-0">
                                    <p class="font-mono text-lg font-bold tracking-widest text-gray-950 dark:text-white">{{ $organization->join_code }}</p>
                                    <p class="mt-0.5 text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('organization.console.overview.join_code') }}</p>
                                </div>
                            </div>
                            <p class="mt-2 text-xs leading-relaxed text-gray-500 dark:text-gray-400">{{ __('organization.console.overview.join_code_hint') }}</p>
                            <form method="POST" action="{{ Localization::path('/dashboard/organization/join-code/rotate') }}" class="mt-3">
                                @csrf
                                <input type="hidden" name="organization" value="{{ $organization->uuid }}" />
                                <button type="submit" class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-300 px-3 text-xs font-semibold text-gray-700 transition hover:bg-white dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.06]">
                                    <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('organization.console.overview.rotate_code') }}
                                </button>
                            </form>
                        </div>
                    @endif
                </div>

                @if ($canManage)
                    <div class="mt-6">
                        <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('organization.console.overview.recent_activity') }}</h2>

                        @if ($recentAudit->isEmpty())
                            <p class="mt-3 flex items-center gap-2 text-sm text-gray-500 dark:text-gray-400">
                                <x-menu.icon name="info" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                {{ __('organization.console.overview.empty_activity') }}
                            </p>
                        @else
                            <ul class="mt-3 space-y-2">
                                @foreach ($recentAudit as $entry)
                                    @php
                                        // Action codes carry a dot, which Laravel would read as a
                                        // nested lookup, so the label keys use underscores.
                                        $auditKey = 'organization.audit.'.str_replace('.', '_', $entry->action);
                                        $auditLabel = __($auditKey);
                                    @endphp
                                    <li class="flex items-start gap-3 rounded-xl border border-gray-200 px-4 py-3 text-sm dark:border-gray-800">
                                        <x-menu.icon name="clock" class="mt-0.5 h-4 w-4 shrink-0 text-gray-400" aria-hidden="true" />
                                        <span class="min-w-0 flex-1 text-gray-700 dark:text-gray-200">
                                            {{ $auditLabel === $auditKey ? __('organization.audit.unknown') : $auditLabel }}
                                        </span>
                                        <span class="shrink-0 text-xs text-gray-400">{{ $entry->created_at?->format('d.m.Y H:i') }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endif
            @endif
        </x-organization.console>
    </div>
@endsection
