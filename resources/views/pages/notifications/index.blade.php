@extends('layouts.app')

@section('content')
    @php
        $pageConfig = [
            'notifications' => $notifications->items(),
            'totalCount' => $totalCount,
            'unreadCount' => $unreadCount,
            'currentDeviceId' => $currentDeviceId,
            'perPage' => $notifications->perPage(),
            'currentPage' => $notifications->currentPage(),
            'channelName' => 'users.'.auth()->id().'.notifications',
            'markAllReadUrl' => \App\Support\Localization::path('/notifications/mark-all-read'),
            'browserPush' => $browserPushConfig,
            'summary' => __('notifications.summary', ['total' => ':total', 'unread' => ':unread']),
            'summaryNoUnread' => __('notifications.summary_no_unread', ['total' => ':total']),
            'emptyTitle' => __('notifications.empty_title'),
            'emptyText' => __('notifications.empty_text'),
            'emptyMessage' => __('notifications.empty_message'),
            'allLabel' => __('support.tabs.all'),
            'readLabel' => __('notifications.read'),
            'unreadLabel' => __('notifications.unread'),
        ];
    @endphp

    @include('partials.form-feedback')

    <div class="dashboard-page" x-data="notificationPage({{ \Illuminate\Support\Js::from($pageConfig) }})">
        <section class="dashboard-surface dashboard-surface--viewport notification-stream">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="notification" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('notifications.page_title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('notifications.page_subtitle') }}</p>

                    <div x-show="notifications.length > 0" x-cloak class="no-scrollbar mt-4 flex w-full min-w-0 overflow-x-auto rounded-xl bg-gray-100 p-1 dark:bg-white/[0.06] sm:inline-flex sm:w-auto sm:overflow-x-visible">
                        @php
                            $notifTabActive = 'inline-flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg bg-white px-3.5 py-1.5 text-sm font-semibold text-gray-900 shadow-theme-xs dark:bg-gray-900 dark:text-white sm:flex-none';
                            $notifTabIdle = 'inline-flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg px-3.5 py-1.5 text-sm font-medium text-gray-500 transition hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200 sm:flex-none';
                            $notifBadgeActive = 'rounded-full bg-gray-100 px-1.5 py-0.5 text-[11px] font-semibold text-gray-600 dark:bg-white/10 dark:text-gray-200';
                            $notifBadgeIdle = 'rounded-full bg-gray-200/70 px-1.5 py-0.5 text-[11px] font-semibold text-gray-500 dark:bg-white/10 dark:text-gray-300';
                        @endphp
                        <button type="button" x-on:click="setFilter('all')" :class="activeFilter === 'all' ? @js($notifTabActive) : @js($notifTabIdle)">
                            <span x-text="labels.allLabel"></span>
                            <span :class="activeFilter === 'all' ? @js($notifBadgeActive) : @js($notifBadgeIdle)" x-text="filterCount('all')"></span>
                        </button>
                        <button type="button" x-on:click="setFilter('unread')" :class="activeFilter === 'unread' ? @js($notifTabActive) : @js($notifTabIdle)">
                            <span x-text="labels.unreadLabel"></span>
                            <span :class="activeFilter === 'unread' ? @js($notifBadgeActive) : @js($notifBadgeIdle)" x-text="filterCount('unread')"></span>
                        </button>
                        <button type="button" x-on:click="setFilter('read')" :class="activeFilter === 'read' ? @js($notifTabActive) : @js($notifTabIdle)">
                            <span x-text="labels.readLabel"></span>
                            <span :class="activeFilter === 'read' ? @js($notifBadgeActive) : @js($notifBadgeIdle)" x-text="filterCount('read')"></span>
                        </button>
                    </div>
                </div>

                <div class="dashboard-page-actions" x-show="unreadCount > 0" x-cloak>
                    <button
                        type="button"
                        x-on:click="markAllRead()"
                        x-bind:disabled="markingAllRead"
                        class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600"
                    >
                        <x-menu.icon name="check" class="h-4 w-4" x-bind:class="markingAllRead ? 'animate-pulse' : ''" />
                        {{ __('notifications.mark_all_read') }}
                    </button>
                </div>
            </div>

            <div class="dashboard-surface-body notification-stream__body">
                <div class="notification-stream__content">
                    <template x-if="browserPush.serverEnabled">
                        <div class="mb-6 rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03] md:p-5">
                            <div class="flex items-center justify-between gap-3">
                                <div class="flex min-w-0 items-center gap-3.5">
                                    <span class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 dark:bg-brand-500/10 dark:text-brand-300">
                                        <x-menu.icon name="notification" class="h-5 w-5" aria-hidden="true" />
                                    </span>

                                    <p id="browser-push-title" class="min-w-0 text-sm font-semibold text-gray-800 dark:text-white/90" x-text="browserPush.labels.title"></p>
                                </div>

                                <button
                                    type="button"
                                    role="switch"
                                    :aria-checked="browserPushSubscribed ? 'true' : 'false'"
                                    :aria-busy="browserPushBusy ? 'true' : 'false'"
                                    :aria-disabled="(browserPushBusy || !browserPushSupported || browserPushPermission === 'denied') ? 'true' : 'false'"
                                    aria-labelledby="browser-push-title"
                                    aria-describedby="browser-push-status"
                                    :title="browserPushToggleLabel()"
                                    @click="toggleBrowserPush()"
                                    class="group inline-flex h-10 w-13 shrink-0 items-center justify-center rounded-full focus-visible:outline-none"
                                    :class="(browserPushBusy || !browserPushSupported || browserPushPermission === 'denied') ? 'cursor-not-allowed' : ''"
                                >
                                    <span
                                        aria-hidden="true"
                                        class="pointer-events-none flex h-8 w-[3.25rem] items-center rounded-full p-1 transition-colors group-focus-visible:ring-2 group-focus-visible:ring-brand-500 group-focus-visible:ring-offset-2 dark:group-focus-visible:ring-offset-gray-900"
                                        :class="[
                                            browserPushSubscribed ? 'bg-brand-500' : 'bg-gray-300 dark:bg-gray-600',
                                            (browserPushBusy || !browserPushSupported || browserPushPermission === 'denied') ? 'opacity-50' : '',
                                        ]"
                                    >
                                        <span
                                            class="h-6 w-6 rounded-full bg-white shadow-theme-sm transition-transform duration-200 ease-out"
                                            :class="browserPushSubscribed ? 'translate-x-[1.25rem]' : 'translate-x-0'"></span>
                                    </span>
                                </button>
                            </div>

                            <p class="mt-3 text-sm leading-6 text-gray-500 dark:text-gray-400" x-text="browserPush.labels.description"></p>
                            <p
                                id="browser-push-status"
                                aria-live="polite"
                                class="mt-2 text-sm font-medium"
                                :class="browserPushStatusClass()"
                                x-text="browserPushStatusText()"></p>
                        </div>
                    </template>

                    <template x-if="notifications.length === 0">
                        <div class="dashboard-empty-state">
                            <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                                <x-menu.icon name="notification" class="h-8 w-8" aria-hidden="true" />
                            </div>
                            <h2 class="text-base font-semibold text-gray-800 dark:text-white/90" x-text="labels.emptyTitle"></h2>
                            <p class="mt-2 max-w-md text-sm text-gray-500 dark:text-gray-400" x-text="labels.emptyText"></p>
                        </div>
                    </template>

                    <template x-if="notifications.length > 0 && filteredNotifications().length === 0">
                        <div class="dashboard-empty-state">
                            <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                                <x-menu.icon name="filter" class="h-7 w-7" />
                            </div>
                            <h2 class="text-base font-semibold text-gray-800 dark:text-white/90" x-text="labels.emptyTitle"></h2>
                            <p class="mt-2 max-w-md text-sm text-gray-500 dark:text-gray-400" x-text="labels.emptyText"></p>
                        </div>
                    </template>

                    <template x-if="filteredNotifications().length > 0">
                        <div class="notification-feed">
                            <template x-for="notification in filteredNotifications()" :key="notification.uuid">
                                <div
                                    class="notification-feed-item dashboard-list-item flex items-start gap-3 transition"
                                    :class="notification.isRead
                                        ? 'border-gray-200/80 bg-white/90 hover:bg-gray-50 dark:border-gray-800 dark:bg-white/[0.03] dark:hover:bg-white/[0.05]'
                                        : 'border-brand-200 bg-brand-50/60 dark:border-brand-500/20 dark:bg-brand-500/10'"
                                >
                                    <div class="flex min-w-0 flex-1 items-start gap-4">
                                        <div class="relative h-12 w-12 shrink-0 overflow-hidden rounded-full ring-1 ring-gray-200 dark:ring-gray-700">
                                            <template x-if="notification.senderAvatarUrl">
                                                <img
                                                    :src="notification.senderAvatarUrl"
                                                    :alt="notification.senderName"
                                                    class="h-full w-full object-cover"
                                                    x-on:error="handleNotificationAvatarError(notification)"
                                                />
                                            </template>
                                            <template x-if="!notification.senderAvatarUrl">
                                                <span class="flex h-full w-full items-center justify-center ring-1" :class="senderIconClass(notification)">
                                                    <template x-if="notification.senderIcon === 'admin-panel'">
                                                        <x-menu.icon name="admin-panel" class="h-5 w-5" />
                                                    </template>
                                                    <template x-if="notification.senderIcon === 'shield-check'">
                                                        <x-menu.icon name="shield-check" class="h-5 w-5" />
                                                    </template>
                                                    <template x-if="notification.senderIcon === 'notification'">
                                                        <x-menu.icon name="notification" class="h-5 w-5" />
                                                    </template>
                                                    <template x-if="notification.senderIcon === 'user-profile'">
                                                        <x-menu.icon name="user-profile" class="h-5 w-5" />
                                                    </template>
                                                </span>
                                            </template>
                                            <template x-if="!notification.isRead">
                                                <span class="absolute bottom-0 right-0 h-3 w-3 rounded-full border-2 border-white bg-brand-500 dark:border-gray-900"></span>
                                            </template>
                                        </div>

                                        <div class="min-w-0 flex-1">
                                            <a :href="notification.detailUrl" class="block">
                                                <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
                                                    <div class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                                        <span class="inline-flex min-w-0 max-w-full items-center gap-1 truncate font-medium text-gray-700 dark:text-gray-300">
                                                            <span class="truncate" x-text="notification.senderName"></span>
                                                            <template x-if="notification.senderIsVerified">
                                                                <img src="{{ asset('images/icons/verified.svg') }}" alt="{{ __('profile.verified_user') }}" class="h-4 w-4 shrink-0" draggable="false" />
                                                            </template>
                                                        </span>
                                                        <span class="h-1 w-1 shrink-0 rounded-full bg-gray-400"></span>
                                                        <span class="inline-flex min-w-0 max-w-full items-center truncate rounded-full border border-gray-200 bg-white/70 px-2.5 py-0.5 font-medium text-gray-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-300" x-text="notification.typeLabel"></span>
                                                    </div>
                                                    <p class="shrink-0 whitespace-nowrap text-xs font-medium text-gray-500 dark:text-gray-400" x-text="notification.createdAtHuman"></p>
                                                </div>

                                                <div class="mt-1.5 flex items-center gap-2">
                                                    <h4 class="min-w-0 truncate text-base font-semibold text-gray-800 dark:text-white/90" x-text="notification.title"></h4>
                                                    <template x-if="notification.unreadCount > 1 && !notification.isRead">
                                                        <span class="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-brand-500 px-1.5 text-[11px] font-semibold text-white" x-text="notification.unreadCount"></span>
                                                    </template>
                                                </div>

                                            </a>

                                            {{-- Outside the card anchor on purpose: the sanitizer keeps
                                                 <a href> in the message, and an anchor cannot nest inside
                                                 another one — the browser reparents it and the card click
                                                 stops working. --}}
                                            <p
                                                class="notification-preview-html mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400 [&_a]:font-medium [&_a]:text-brand-600 dark:[&_a]:text-sky-300 [&_code]:rounded [&_code]:bg-gray-100 [&_code]:px-1 [&_code]:font-medium [&_code]:text-gray-700 dark:[&_code]:bg-white/10 dark:[&_code]:text-emerald-100 [&_strong]:font-semibold [&_b]:font-semibold"
                                                x-html="notification.previewHtml || labels.emptyMessage"
                                            ></p>
                                        </div>
                                    </div>

                                    <form
                                        method="post"
                                        :action="notification.deleteUrl"
                                        class="shrink-0"
                                        x-on:submit.prevent="requestDeleteNotification(notification, $event)"
                                    >
                                        @csrf
                                        @method('DELETE')
                                        <button
                                            type="submit"
                                            class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-error-100 bg-error-50 text-error-500 shadow-theme-xs transition hover:border-error-200 hover:bg-error-100 hover:text-error-600 disabled:cursor-not-allowed disabled:opacity-60 dark:border-error-500/20 dark:bg-error-500/10 dark:text-error-300 dark:hover:bg-error-500/15"
                                            :disabled="isDeletingNotification(notification)"
                                            title="{{ __('notifications.delete') }}"
                                            aria-label="{{ __('notifications.delete') }}"
                                        >
                                            <x-menu.icon name="trash-can" class="h-5 w-5" x-bind:class="isDeletingNotification(notification) ? 'animate-pulse' : ''" />
                                        </button>
                                    </form>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>
            </div>

            @if ($notifications->hasPages())
                <div class="dashboard-surface-footer">
                    <div class="notification-stream__content">
                        {{ $notifications->links() }}
                    </div>
                </div>
            @endif
        </section>

        <x-notifications.delete-confirmation />
    </div>
@endsection
