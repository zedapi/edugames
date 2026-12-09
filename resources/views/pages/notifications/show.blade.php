@extends('layouts.app')

@section('content')
    @php
        $messageSurfaceClass = match ($notification['type']) {
            'success' => 'border-success-200/80 bg-success-50/80 text-success-900 dark:border-success-500/25 dark:bg-success-500/10 dark:text-success-50',
            'warning' => 'border-warning-200/80 bg-warning-50/80 text-warning-900 dark:border-warning-500/25 dark:bg-warning-500/10 dark:text-warning-50',
            'error' => 'border-error-200/80 bg-error-50/80 text-error-900 dark:border-error-500/25 dark:bg-error-500/10 dark:text-error-50',
            default => 'border-gray-200 bg-gray-50 text-gray-700 dark:border-gray-700/80 dark:bg-gray-900/80 dark:text-gray-200',
        };

        $senderIconClass = match ($notification['senderKind'] ?? 'system') {
            'user' => 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-white/[0.04] dark:text-gray-300 dark:ring-gray-700',
            'admin' => 'bg-indigo-50 text-indigo-600 ring-indigo-100 dark:bg-indigo-500/10 dark:text-indigo-300 dark:ring-indigo-500/20',
            'operator' => 'bg-emerald-50 text-emerald-600 ring-emerald-100 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/20',
            default => match ($notification['type']) {
                'success' => 'bg-emerald-50 text-emerald-600 ring-emerald-100 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/20',
                'warning' => 'bg-orange-50 text-orange-600 ring-orange-100 dark:bg-orange-500/10 dark:text-orange-300 dark:ring-orange-500/20',
                'error' => 'bg-red-50 text-red-600 ring-red-100 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/20',
                default => 'bg-sky-50 text-sky-600 ring-sky-100 dark:bg-sky-500/10 dark:text-sky-300 dark:ring-sky-500/20',
            },
        };
    @endphp

    <div
        class="dashboard-page w-full"
        x-data="{
            deleteConfirmOpen: false,
            deleteConfirmSubmitting: false,
            requestDeleteNotification() {
                this.deleteConfirmOpen = true;
            },
            cancelDeleteNotification() {
                if (!this.deleteConfirmSubmitting) {
                    this.deleteConfirmOpen = false;
                }
            },
            async confirmDeleteNotification() {
                this.deleteConfirmSubmitting = true;

                try {
                    await window.deleteNotificationByUrl(this.$refs.deleteForm.action);
                    window.location.assign(@js(\App\Support\Localization::path('/notifications')));
                } catch (_) {
                    this.$refs.deleteForm.submit();
                }
            },
        }"
    >
        <div class="dashboard-surface">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-copy">
                        <a
                            href="{{ \App\Support\Localization::path('/notifications') }}"
                            class="inline-flex min-h-10 items-center gap-2 text-sm font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300"
                        >
                            <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                            {{ __('notifications.back_to_notifications') }}
                        </a>
                    </div>
                </div>

                <div class="dashboard-page-actions">
                    <span class="inline-flex rounded-full px-3 py-1 text-xs font-medium {{ $notification['isRead'] ? 'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-300' : 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-300' }}">
                        {{ $notification['isRead'] ? __('notifications.read') : __('notifications.unread') }}
                    </span>

                    <form
                        x-ref="deleteForm"
                        method="post"
                        action="{{ \App\Support\Localization::path('/notifications/' . $notification['uuid']) }}"
                        x-on:submit.prevent="requestDeleteNotification()"
                    >
                        @csrf
                        @method('DELETE')
                        <button
                            type="submit"
                            class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-error-100 bg-error-50 text-error-500 shadow-theme-xs transition hover:border-error-200 hover:bg-error-100 hover:text-error-600 dark:border-error-500/20 dark:bg-error-500/10 dark:text-error-300 dark:hover:bg-error-500/15"
                            title="{{ __('notifications.delete') }}"
                            aria-label="{{ __('notifications.delete') }}"
                        >
                            <x-menu.icon name="trash-can" class="h-5 w-5" />
                        </button>
                    </form>
                </div>
            </div>

            <div class="dashboard-surface-body">
                <div class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-4 sm:items-start sm:gap-x-5">
                    <div class="h-12 w-12 overflow-hidden rounded-full sm:row-span-3 sm:h-16 sm:w-16">
                        @if ($notification['senderAvatarUrl'])
                            <img src="{{ $notification['senderAvatarUrl'] }}" alt="{{ $notification['senderName'] }}" class="h-full w-full object-cover" />
                        @else
                            <span class="flex h-full w-full items-center justify-center ring-1 {{ $senderIconClass }}">
                                <x-menu.icon :name="$notification['senderIcon']" class="h-6 w-6 sm:h-7 sm:w-7" />
                            </span>
                        @endif
                    </div>

                    <h1 class="col-start-2 row-start-1 min-w-0 text-xl font-semibold text-gray-800 sm:row-start-2 sm:mt-3 sm:text-2xl dark:text-white/90">
                        {{ $notification['title'] }}
                    </h1>

                    <div class="col-span-2 row-start-2 mt-3 flex min-w-0 flex-wrap items-center gap-2 text-sm text-gray-500 sm:col-start-2 sm:col-end-3 sm:row-start-1 sm:mt-0 dark:text-gray-400">
                        <span class="inline-flex items-center gap-1 font-medium text-gray-700 dark:text-gray-300">
                            {{ $notification['senderName'] }}
                            @if ($notification['senderIsVerified'])
                                <img src="{{ asset('images/icons/verified.svg') }}" alt="{{ __('profile.verified_user') }}" class="h-4 w-4" draggable="false" />
                            @endif
                        </span>
                        <span class="h-1 w-1 rounded-full bg-gray-400"></span>
                        <span>{{ $notification['typeLabel'] }}</span>
                        <span class="h-1 w-1 rounded-full bg-gray-400"></span>
                        <time datetime="{{ $notification['createdAt']?->toIso8601String() }}">{{ $notification['createdAtFull'] }}</time>
                    </div>

                    @if ($notification['linkUrl'] && ! $notification['highlight'])
                        <a
                            href="{{ $notification['linkUrl'] }}"
                            class="col-span-2 row-start-3 mt-4 inline-flex w-fit items-center gap-2 justify-self-start rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 hover:text-gray-900 sm:col-start-2 sm:col-end-3 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-300 dark:hover:bg-white/[0.06]"
                        >
                            <x-menu.icon name="external-link" class="h-4 w-4" aria-hidden="true" />
                            {{ $notification['linkLabel'] }}
                        </a>
                    @endif
                </div>

                @if ($notification['highlight'])
                    <div class="mt-6 flex flex-col gap-5 rounded-2xl border border-brand-200 bg-brand-50 p-5 ring-1 ring-brand-100 sm:flex-row sm:items-center sm:justify-between sm:gap-6 dark:border-brand-500/30 dark:bg-brand-500/15 dark:ring-brand-500/20">
                        <div class="flex min-w-0 items-center gap-4">
                            <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-brand-600 text-white ring-4 ring-brand-700/10 dark:bg-brand-500 dark:ring-brand-300/20">
                                <x-menu.icon name="crown" class="h-6 w-6" aria-hidden="true" />
                            </span>

                            <div class="min-w-0">
                                <p class="text-xs font-semibold tracking-wide text-brand-700 uppercase dark:text-brand-200">
                                    {{ $notification['highlight']['eyebrow'] }}
                                </p>
                                <p class="truncate text-xl font-semibold text-brand-950 sm:text-2xl dark:text-brand-50">
                                    {{ $notification['highlight']['plan'] }}
                                </p>
                                @if ($notification['highlight']['validUntil'])
                                    <p class="mt-1 flex items-center gap-1.5 text-sm text-brand-800 dark:text-brand-100">
                                        <x-menu.icon name="calendar" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                        {{ $notification['highlight']['validUntil'] }}
                                    </p>
                                @endif
                            </div>
                        </div>

                        <div class="flex w-full flex-col gap-2 sm:w-auto sm:shrink-0 sm:flex-row sm:items-center">
                            <a
                                href="{{ $notification['highlight']['ctaUrl'] }}"
                                class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 sm:w-auto dark:bg-brand-500 dark:hover:bg-brand-600"
                            >
                                <x-menu.icon name="sparkles" class="h-4 w-4" aria-hidden="true" />
                                {{ $notification['highlight']['ctaLabel'] }}
                            </a>

                            @if ($notification['linkUrl'])
                                <a
                                    href="{{ $notification['linkUrl'] }}"
                                    class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-lg border border-brand-200 bg-white px-4 py-2.5 text-sm font-medium text-brand-800 shadow-theme-xs transition hover:bg-brand-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 sm:w-auto dark:border-brand-500/30 dark:bg-white/[0.03] dark:text-brand-100 dark:hover:bg-white/[0.06]"
                                >
                                    <x-menu.icon name="external-link" class="h-4 w-4" aria-hidden="true" />
                                    {{ $notification['linkLabel'] }}
                                </a>
                            @endif
                        </div>
                    </div>
                @endif

                <div
                    class="notification-rich-body mt-6 rounded-2xl border p-4 text-sm leading-7 sm:p-5 lg:p-6 {{ $messageSurfaceClass }} [&_a]:font-semibold [&_a]:text-brand-600 [&_a]:underline [&_a]:underline-offset-2 dark:[&_a]:text-sky-300 [&_code]:rounded-md [&_code]:bg-white/70 [&_code]:px-1.5 [&_code]:py-0.5 [&_code]:font-semibold [&_code]:text-success-950 [&_code]:ring-1 [&_code]:ring-black/5 dark:[&_code]:bg-white/10 dark:[&_code]:text-emerald-100 dark:[&_code]:ring-white/10 [&_p]:mb-4 [&_p:last-child]:mb-0"
                    data-notification-code-copy
                    data-copy-title="{{ __('profile.copy_to_clipboard') }}"
                    data-copy-success-prefix="{{ __('support.copy_action') }}"
                    data-copy-error="{{ __('games.copy_failed') }}"
                >
                    {!! $notification['messageHtml'] ?: e(__('notifications.empty_message')) !!}
                </div>
            </div>
        </div>

        <x-notifications.delete-confirmation />
    </div>
@endsection
