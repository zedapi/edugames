@extends('layouts.app')

@php
    use App\Support\Localization;
@endphp

@section('content')
    <div
        class="dashboard-page space-y-6"
        @if ($dashboardCountryPrompt)
            x-data="dashboardCountryPrompt(@js($dashboardCountryPrompt))"
        @endif
    >
        @if ($dashboardAnnouncement)
            <x-dashboard.announcement :announcement="$dashboardAnnouncement" />
        @endif

        @error('seats')
            <div role="alert" tabindex="-1" @if (! $dashboardCountryPrompt) x-data x-init="$nextTick(() => $el.focus())" @endif class="flex items-start gap-3 rounded-2xl border border-error-200 bg-error-50 p-4 text-sm text-error-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-error-500/40 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
                <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                <span class="min-w-0">{{ $message }}@if (session('ask_school_administrator')) {{ __('organization.teacher.ask_administrator') }}@endif</span>
            </div>
        @enderror

        @if ($dashboardOrganizationSeat && $dashboardOrganizationSeat['status'] === 'pending_personal_expiry')
            <div class="flex flex-col gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 sm:flex-row sm:items-center dark:border-warning-500/30 dark:bg-warning-500/10">
                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-warning-100 text-warning-700 dark:bg-warning-500/20 dark:text-warning-200">
                    <x-menu.icon name="clock" class="h-5 w-5" aria-hidden="true" />
                </span>
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold text-warning-800 dark:text-warning-100">{{ __('organization.teacher.reserved_title') }}</p>
                    <p class="mt-0.5 text-sm text-warning-700 dark:text-warning-200">
                        {{ __('organization.teacher.reserved_description', ['date' => $dashboardOrganizationSeat['reserved_until'] ?? '—']) }}
                    </p>
                </div>
                <div x-data="{ activateOpen: false }" class="w-full sm:w-auto">
                    <button type="button" x-on:click="activateOpen = true" class="inline-flex h-10 w-full shrink-0 items-center justify-center gap-2 rounded-xl bg-warning-600 px-4 text-sm font-semibold text-white transition hover:bg-warning-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-warning-500 focus-visible:ring-offset-2 sm:w-auto dark:focus-visible:ring-offset-gray-900">
                        <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                        {{ __('organization.teacher.reserved_action') }}
                    </button>

                    <x-ui.confirm-modal
                        open="activateOpen"
                        cancel="activateOpen = false"
                        :title="__('organization.teacher.reserved_action')"
                        :description="__('organization.teacher.reserved_confirm')"
                        icon="clock"
                        tone="danger"
                        title-id="organization-seat-activate-title"
                    >
                        <x-slot:actions>
                            <button
                                type="button"
                                data-modal-cancel
                                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                                x-on:click="activateOpen = false"
                            >
                                <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                                {{ __('profile.cancel') }}
                            </button>

                            <form method="POST" action="{{ Localization::path('/organizations/seat/activate') }}" class="w-full">
                                @csrf
                                <input type="hidden" name="member" value="{{ $dashboardOrganizationSeat['id'] }}">
                                <button
                                    type="submit"
                                    class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-warning-600 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-warning-700"
                                >
                                    <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('organization.teacher.reserved_action') }}
                                </button>
                            </form>
                        </x-slot:actions>
                    </x-ui.confirm-modal>
                </div>
            </div>
        @endif

        <section class="dashboard-surface">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="shield-check" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title text-[1.5rem] font-bold leading-tight sm:text-[1.75rem]">{{ $dashboardGreeting }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('dashboard.subtitle') }}</p>
                </div>

                <div class="dashboard-page-actions">
                    @if ($dashboardOrganizationSeat)
                        <a href="{{ Localization::path('/dashboard/organization').'?organization='.$dashboardOrganizationSeat['organization'] }}" class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-xl border border-brand-500 px-5 py-2 text-sm font-semibold text-brand-600 transition hover:bg-brand-50 sm:w-auto dark:text-brand-300 dark:hover:bg-brand-500/10">
                            <x-menu.icon name="users" class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span class="min-w-0 break-words">{{ __('organization.teacher.badge', ['name' => $dashboardOrganizationSeat['name']]) }}</span>
                        </a>

                        @if ($dashboardOrganizationSeat['can_leave'])
                            <div x-data="{ leaveOpen: false }" class="w-full sm:w-auto">
                                <button type="button" x-on:click="leaveOpen = true" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 px-5 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 sm:w-auto dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.06]">
                                    <x-menu.icon name="logout" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('organization.teacher.leave') }}
                                </button>

                                <x-ui.confirm-modal
                                    open="leaveOpen"
                                    cancel="leaveOpen = false"
                                    :title="__('organization.teacher.leave')"
                                    :description="__('organization.teacher.leave_confirm')"
                                    icon="logout"
                                    tone="danger"
                                    title-id="organization-leave-title"
                                >
                                    <x-slot:actions>
                                        <button
                                            type="button"
                                            data-modal-cancel
                                            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/5"
                                            x-on:click="leaveOpen = false"
                                        >
                                            <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                                            {{ __('profile.cancel') }}
                                        </button>

                                        <form method="POST" action="{{ Localization::path('/organizations/leave') }}" class="w-full">
                                            @csrf
                                            <input type="hidden" name="member" value="{{ $dashboardOrganizationSeat['id'] }}">
                                            <button
                                                type="submit"
                                                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-error-600"
                                            >
                                                <x-menu.icon name="logout" class="h-4 w-4" aria-hidden="true" />
                                                {{ __('organization.teacher.leave') }}
                                            </button>
                                        </form>
                                    </x-slot:actions>
                                </x-ui.confirm-modal>
                            </div>
                        @endif
                    @elseif ($dashboardUpgradePlanName)
                        <a href="{{ Localization::path('/pricing#plan-'.$dashboardUpgradePlanCode) }}" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 sm:w-auto">
                            <x-menu.icon name="trending-up" class="h-4 w-4" aria-hidden="true" />
                            {{ __('dashboard.upgrade_to', ['plan' => $dashboardUpgradePlanName]) }}
                        </a>
                    @else
                        <button type="button" x-data x-on:click="$dispatch('checkout:open')" class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 sm:w-auto">
                            <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                            {{ __('dashboard.renew') }}
                        </button>
                        <x-billing.checkout-modal />
                    @endif
                </div>
            </div>

            <div class="dashboard-surface-body pt-5">
                <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
                    @foreach ($dashboardOverviewCards as $card)
                        <{{ isset($card['href']) ? 'a' : 'div' }} @isset($card['href']) href="{{ $card['href'] }}" @endisset @class([
                            'flex min-w-0 flex-col items-start gap-2 rounded-2xl border border-gray-200/80 bg-gray-50/60 p-4 xsm:flex-row xsm:items-center xsm:gap-3 dark:border-gray-800 dark:bg-white/[0.03]',
                            'relative pr-9 transition hover:border-brand-200 hover:bg-white focus:outline-none focus-visible:ring-3 focus-visible:ring-brand-500/20 dark:hover:border-brand-500/30 dark:hover:bg-white/[0.05]' => isset($card['href']),
                        ])>
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl ring-1 {{ $card['tone'] }}">
                                <x-menu.icon :name="$card['icon']" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <div class="min-w-0">
                                <p class="break-words text-xl font-bold leading-tight text-gray-950 dark:text-white">{{ $card['value'] }}</p>
                                <p class="mt-0.5 break-words text-xs font-medium leading-tight text-gray-500 dark:text-gray-400">{{ $card['label'] }}</p>
                            </div>
                            @isset($card['href'])
                                <x-menu.icon name="chevron-right" class="absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" aria-hidden="true" />
                            @endisset
                        </{{ isset($card['href']) ? 'a' : 'div' }}>
                    @endforeach
                </div>

                <div class="mt-5 border-t border-gray-100 pt-5 dark:border-gray-800">
                    <div class="mb-2 flex min-w-0 items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-200">
                        <x-menu.icon name="shield-check" class="h-4 w-4 shrink-0 text-brand-500 dark:text-brand-300" aria-hidden="true" />
                        <span class="shrink-0">{{ __('dashboard.subscription') }}</span>
                        @unless ($dashboardSubscriptionCard['hasActive'])
                            <span class="text-gray-300 dark:text-gray-600" aria-hidden="true">·</span>
                            <span class="min-w-0 truncate font-normal text-gray-500 dark:text-gray-400">{{ $dashboardSubscriptionCard['validUntilText'] }}</span>
                        @endunless
                    </div>
                    @if ($dashboardSubscriptionCard['hasActive'])
                        <div class="h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/[0.08]">
                            <div class="h-full rounded-full bg-brand-500" style="width: {{ $dashboardSubscriptionCard['periodProgress'] }}%"></div>
                        </div>
                        <div class="mt-1.5 flex items-center justify-between text-xs font-medium text-gray-500 dark:text-gray-400">
                            <span>{{ $dashboardSubscriptionCard['periodStartText'] }}</span>
                            <span>{{ $dashboardSubscriptionCard['periodEndText'] }}</span>
                        </div>
                    @endif
                    @if ($dashboardSubscriptionCard['nextPeriodText'])
                        <p class="mt-2 flex min-w-0 items-center gap-1.5 text-xs font-medium text-gray-600 dark:text-gray-300">
                            <x-menu.icon name="calendar" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            <span class="min-w-0 break-words">{{ $dashboardSubscriptionCard['nextPeriodText'] }}</span>
                        </p>
                    @endif
                </div>
            </div>
        </section>

        <section class="dashboard-surface">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="dashboard" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h2 class="dashboard-page-title">{{ __('dashboard.limits_title') }}</h2>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('dashboard.limits_subtitle') }}</p>
                </div>
            </div>

            <div class="dashboard-surface-body pt-0">
            @if (count($dashboardFeatureCards) > 0)
                <div class="overflow-hidden rounded-2xl border border-gray-200 dark:border-gray-800">
                    {{-- Desktop: jadval --}}
                    <div class="hidden overflow-x-auto lg:block">
                        <table class="min-w-full table-fixed divide-y divide-gray-200 text-sm dark:divide-gray-800">
                            <colgroup>
                                <col class="w-1/2">
                                <col class="w-[35%]">
                                <col class="w-[15%]">
                            </colgroup>
                            <thead class="bg-gray-50/80 dark:bg-gray-950/30">
                                <tr>
                                    <th scope="col" class="px-4 py-2.5 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('dashboard.limits_col_feature') }}</th>
                                    <th scope="col" class="px-4 py-2.5 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('dashboard.limits_col_usage') }}</th>
                                    <th scope="col" class="px-4 py-2.5 text-right text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ __('dashboard.limits_col_status') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($dashboardFeatureCards as $featureCard)
                                    <tr class="transition hover:bg-gray-50/70 dark:hover:bg-white/[0.03]">
                                        <td class="px-4 py-2.5">
                                            <div class="flex min-w-0 items-center gap-3">
                                                <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-brand-600 ring-1 ring-gray-200 dark:bg-white/[0.05] dark:text-brand-300 dark:ring-gray-700">
                                                    <x-menu.icon :name="$featureCard['icon']" class="h-4 w-4" />
                                                </span>
                                                <span class="min-w-0">
                                                    <span class="block truncate font-semibold text-gray-900 dark:text-white">{{ $featureCard['title'] }}</span>
                                                    @if ($featureCard['detail'])
                                                        <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $featureCard['detail'] }}</span>
                                                    @endif
                                                </span>
                                            </div>
                                        </td>
                                        <td class="px-4 py-2.5">
                                            @if ($featureCard['access'])
                                                <div class="flex items-center gap-1.5 text-gray-700 dark:text-gray-200">
                                                    <x-menu.icon name="check" class="h-4 w-4 shrink-0 text-success-600 dark:text-success-400" aria-hidden="true" />
                                                    <span class="font-medium">{{ $featureCard['accessLabel'] }}</span>
                                                </div>
                                            @elseif ($featureCard['unlimited'])
                                                <div class="flex items-center gap-1.5">
                                                    <span class="inline-flex items-center text-gray-500 dark:text-gray-400" title="{{ $featureCard['unlimitedLabel'] }}">
                                                        <x-menu.icon name="infinity" class="h-4 w-4" aria-hidden="true" />
                                                        <span class="sr-only">{{ $featureCard['unlimitedLabel'] }}</span>
                                                    </span>
                                                </div>
                                            @else
                                                <div class="flex items-center gap-1.5">
                                                    <span class="font-semibold text-gray-900 dark:text-white">{{ $featureCard['used'] }}</span>
                                                    <span class="text-gray-500 dark:text-gray-400">/</span>
                                                    <span class="font-medium text-gray-700 dark:text-gray-200">{{ $featureCard['limit'] }}</span>
                                                </div>
                                                <div class="mt-1.5 h-1.5 max-w-[16rem] overflow-hidden rounded-full bg-gray-100 dark:bg-white/[0.08]">
                                                    <div class="h-full rounded-full {{ $featureCard['progressClass'] }}" style="width: {{ $featureCard['barPercent'] }}%"></div>
                                                </div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2.5 text-right">
                                            <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold {{ $featureCard['statusClass'] }}">
                                                {{ $featureCard['statusLabel'] }}
                                            </span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    {{-- Mobil: stacked qatorlar --}}
                    <div class="divide-y divide-gray-100 dark:divide-gray-800 lg:hidden">
                        @foreach ($dashboardFeatureCards as $featureCard)
                            <div class="p-4">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="flex min-w-0 items-center gap-3">
                                        <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-brand-600 ring-1 ring-gray-200 dark:bg-white/[0.05] dark:text-brand-300 dark:ring-gray-700">
                                            <x-menu.icon :name="$featureCard['icon']" class="h-4 w-4" />
                                        </span>
                                        <span class="min-w-0">
                                            <span class="block break-words font-semibold text-gray-900 dark:text-white">{{ $featureCard['title'] }}</span>
                                            @if ($featureCard['detail'])
                                                <span class="mt-0.5 block break-words text-xs text-gray-500 dark:text-gray-400">{{ $featureCard['detail'] }}</span>
                                            @endif
                                        </span>
                                    </div>
                                    <span class="inline-flex shrink-0 items-center rounded-full px-2.5 py-1 text-xs font-semibold {{ $featureCard['statusClass'] }}">
                                        {{ $featureCard['statusLabel'] }}
                                    </span>
                                </div>
                                @if ($featureCard['access'])
                                    <div class="mt-3 flex items-center gap-1.5 text-sm text-gray-700 dark:text-gray-200">
                                        <x-menu.icon name="check" class="h-4 w-4 shrink-0 text-success-600 dark:text-success-400" aria-hidden="true" />
                                        <span class="font-medium">{{ $featureCard['accessLabel'] }}</span>
                                    </div>
                                @elseif ($featureCard['unlimited'])
                                    <div class="mt-3 flex items-center gap-1.5 text-sm">
                                        <span class="inline-flex items-center text-gray-500 dark:text-gray-400" title="{{ $featureCard['unlimitedLabel'] }}">
                                            <x-menu.icon name="infinity" class="h-4 w-4" aria-hidden="true" />
                                            <span class="sr-only">{{ $featureCard['unlimitedLabel'] }}</span>
                                        </span>
                                    </div>
                                @else
                                    <div class="mt-3 flex items-center gap-1.5 text-sm">
                                        <span class="font-semibold text-gray-900 dark:text-white">{{ $featureCard['used'] }}</span>
                                        <span class="text-gray-500 dark:text-gray-400">/</span>
                                        <span class="font-medium text-gray-700 dark:text-gray-200">{{ $featureCard['limit'] }}</span>
                                    </div>
                                    <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-gray-100 dark:bg-white/[0.08]">
                                        <div class="h-full rounded-full {{ $featureCard['progressClass'] }}" style="width: {{ $featureCard['barPercent'] }}%"></div>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @else
                <div class="rounded-2xl border border-dashed border-gray-200 p-8 text-center text-sm text-gray-500 dark:border-gray-800 dark:text-gray-400">
                    {{ __('dashboard.no_limits') }}
                </div>
            @endif
            </div>
        </section>

        @if ($dashboardOrganizationJoinPending)
            <div class="flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 dark:border-warning-500/30 dark:bg-warning-500/10">
                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-warning-100 text-warning-700 dark:bg-warning-500/20 dark:text-warning-200">
                    <x-menu.icon name="clock" class="h-5 w-5" aria-hidden="true" />
                </span>
                <div class="min-w-0">
                    <p class="text-sm font-semibold text-warning-800 dark:text-warning-100">{{ __('organization.teacher.join_pending_title') }}</p>
                    <p class="mt-0.5 text-sm text-warning-700 dark:text-warning-200">{{ __('organization.teacher.join_pending_description') }}</p>
                </div>
            </div>
        @endif

        @if ($dashboardOrganizationJoinOpen)
            <section class="dashboard-surface">
                <div class="dashboard-surface-header">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="dashboard-page-icon">
                                <x-menu.icon name="users" class="h-6 w-6" />
                            </span>
                            <div class="dashboard-page-copy">
                                <h2 class="dashboard-page-title">{{ __('organization.teacher.join_title') }}</h2>
                            </div>
                        </div>
                        <p class="dashboard-page-subtitle">{{ __('organization.teacher.join_description') }}</p>
                    </div>
                </div>

                <div class="dashboard-surface-body pt-5">
                    @php
                        $joinRefused = $errors->has('join_code');
                        $codeIsWrong = $joinRefused && ! session('join_code_wait');
                    @endphp

                    <form method="POST" action="{{ Localization::path('/organizations/join') }}" class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end"
                        @if ($codeIsWrong) x-data="{ refused: true }" @endif>
                        @csrf
                        <div class="min-w-0 flex-1">
                            <label for="dashboard-join-code" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">
                                {{ __('organization.teacher.join_code') }}<span class="text-error-500">*</span>
                            </label>
                            <input id="dashboard-join-code" name="join_code" type="text" required minlength="6" maxlength="12"
                                autocomplete="off" spellcheck="false" value="{{ is_string(old('join_code')) ? old('join_code') : '' }}"
                                @if ($joinRefused) autofocus aria-describedby="dashboard-join-code-error" @endif
                                @if ($codeIsWrong) aria-invalid="true" x-bind:aria-invalid="refused" x-on:input="refused = false" @endif
                                class="h-11 w-full rounded-xl border bg-white px-3 font-mono text-base uppercase tracking-widest text-gray-900 focus:border-brand-500 focus:ring-2 focus:ring-brand-500/30 dark:bg-white/[0.03] dark:text-white {{ $codeIsWrong ? 'border-error-300 dark:border-error-500/50' : 'border-gray-300 dark:border-gray-700' }}" />
                        </div>
                        @error('join_code')
                            <p id="dashboard-join-code-error" @if ($codeIsWrong) x-show="refused" @endif class="flex w-full items-start gap-1.5 text-sm text-error-600 dark:text-error-400 sm:order-last">
                                <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="min-w-0">{{ $message }}</span>
                            </p>
                        @enderror
                        <button type="submit" class="inline-flex h-11 w-full shrink-0 items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600 sm:w-auto">
                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                            {{ __('organization.teacher.join_submit') }}
                        </button>
                    </form>
                </div>
            </section>
        @endif

        @if ($dashboardCountryPrompt)
            @include('pages.dashboard.partials.country-prompt-modal')
        @endif
    </div>
@endsection
