@php
    $dropdownConfig = [
        'notifications' => $notifications,
        'unreadCount' => $unreadCount,
        'channelName' => $notificationChannel,
        'audioUrl' => $notificationAudioUrl,
        'currentDeviceId' => $currentDeviceId,
        'maxItems' => 5,
        'browserPush' => $browserPushConfig,
        'emptyTitle' => __('notifications.empty_title'),
        'emptyText' => __('notifications.empty_text'),
        'emptyMessage' => __('notifications.empty_message'),
    ];
@endphp

<div
    class="relative shrink-0"
    x-data="notificationDropdown({{ \Illuminate\Support\Js::from($dropdownConfig) }})"
    @click.away="closeDropdown()"
    @resize.window="repositionIfOpen()"
    @scroll.window="repositionIfOpen()"
>
    <button
        x-ref="trigger"
        class="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-500 transition-colors hover:bg-gray-100 hover:text-dark-900 hover:text-gray-700 sm:h-11 sm:w-11 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-white"
        @click="toggleDropdown()"
        type="button"
        aria-label="{{ __('notifications.title') }}"
    >
        <span
            x-show="unreadCount > 0"
            class="absolute right-0 top-0.5 z-10 h-2 w-2 rounded-full bg-orange-400"
            style="display: none;"
        >
            <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-orange-400 opacity-75"></span>
        </span>

        <x-menu.icon name="notification" class="h-5 w-5" aria-hidden="true" />
    </button>

    <div
        x-ref="panel"
        x-show="dropdownOpen"
        x-transition:enter="transition ease-out duration-100"
        x-transition:enter-start="transform opacity-0 scale-95"
        x-transition:enter-end="transform opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-75"
        x-transition:leave-start="transform opacity-100 scale-100"
        x-transition:leave-end="transform opacity-0 scale-95"
        class="fixed z-[100000] flex min-h-0 w-[min(30rem,calc(100vw-1rem))] max-w-[calc(100vw-1rem)] flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white p-3 shadow-theme-lg sm:w-[min(30rem,calc(100vw-1.5rem))] sm:max-w-[calc(100vw-1.5rem)] dark:border-gray-800 dark:bg-gray-dark"
        style="display: none;"
        x-bind:style="panelStyle"
    >
        <div class="mb-3 flex items-center justify-between border-b border-gray-100 pb-3 dark:border-gray-800">
            <div class="flex min-w-0 items-center gap-2">
                <h5 class="truncate text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('notifications.title') }}</h5>
                <span
                    x-show="unreadCount > 0"
                    style="display: none;"
                    class="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-brand-500 px-1.5 text-[11px] font-semibold text-white"
                    x-text="unreadCount > 99 ? '99+' : unreadCount"
                ></span>
            </div>

            <div class="flex items-center gap-2">
                <form x-show="unreadCount > 0" method="post" action="{{ $markAllReadUrl }}" x-on:submit.prevent="markAllRead($event)" style="display: none;">
                    @csrf
                    <button
                        type="submit"
                        x-bind:disabled="markingAllRead"
                        class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-gray-200 text-gray-500 transition hover:bg-gray-100 hover:text-gray-700 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-200"
                        title="{{ __('notifications.mark_all_read') }}"
                    >
                        <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                    </button>
                </form>

                <button
                    @click="closeDropdown()"
                    class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-gray-200 text-gray-500 transition hover:bg-gray-100 hover:text-gray-700 dark:border-gray-700 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-200"
                    type="button"
                    aria-label="{{ __('navigation.close') }}"
                >
                    <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                </button>
            </div>
        </div>

        <template x-if="notifications.length === 0">
            <div class="flex flex-1 flex-col items-center justify-center rounded-xl border border-dashed border-gray-200 px-6 py-8 text-center dark:border-gray-700">
                <span class="mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                    <x-menu.icon name="notification" class="h-5 w-5" aria-hidden="true" />
                </span>
                <p class="text-sm font-medium text-gray-800 dark:text-white/90" x-text="labels.emptyTitle"></p>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400" x-text="labels.emptyText"></p>
            </div>
        </template>

        <template x-if="notifications.length > 0">
            <ul class="custom-scrollbar flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto pr-1">
                <template x-for="notification in notifications" :key="notification.uuid">
                    <li
                        class="flex items-start gap-2 rounded-xl border border-gray-100 transition hover:bg-gray-100 dark:border-gray-800 dark:hover:bg-white/5"
                        :class="notification.isRead ? 'bg-gray-50/80 dark:bg-white/[0.02]' : surfaceClass(notification.type)"
                    >
                        <div class="flex min-w-0 flex-1 gap-3 px-3 py-3">
                            <span class="relative mt-0.5 block h-10 w-10 shrink-0 overflow-hidden rounded-full">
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
                                    <span class="absolute bottom-0 right-0 z-10 h-2.5 w-2.5 rounded-full border-[1.5px] border-white bg-brand-500 dark:border-gray-900"></span>
                                </template>
                            </span>

                            <div class="min-w-0 flex-1">
                                <a :href="notification.detailUrl" class="block">
                                    <div class="flex items-center gap-2">
                                        <span class="block min-w-0 truncate text-[15px] font-semibold leading-5 text-gray-800 dark:text-white/90" x-text="notification.title"></span>
                                        <template x-if="notification.unreadCount > 1 && !notification.isRead">
                                            <span class="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-brand-500 px-1.5 text-[11px] font-semibold text-white" x-text="notification.unreadCount"></span>
                                        </template>
                                    </div>

                                    <span
                                        class="notification-preview-html mt-1 block overflow-hidden text-sm leading-6 text-gray-500 dark:text-gray-400 [&_a]:font-medium [&_a]:text-brand-600 dark:[&_a]:text-sky-300 [&_code]:rounded [&_code]:bg-gray-100 [&_code]:px-1 [&_code]:font-medium [&_code]:text-gray-700 dark:[&_code]:bg-white/10 dark:[&_code]:text-emerald-100 [&_strong]:font-semibold [&_b]:font-semibold"
                                        style="display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;"
                                        x-html="notification.dropdownPreviewHtml || labels.emptyMessage"
                                    ></span>

                                    <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-theme-xs text-gray-500 dark:text-gray-400">
                                        <span class="inline-flex items-center gap-1.5">
                                            <template x-if="notification.senderIcon === 'user-profile'">
                                                <span class="text-gray-500 dark:text-gray-400">
                                                    <x-menu.icon name="user-profile" class="h-4 w-4" />
                                                </span>
                                            </template>
                                            <template x-if="notification.senderIcon !== 'user-profile'">
                                                <span class="text-gray-500 dark:text-gray-400">
                                                    <template x-if="notification.senderIcon === 'admin-panel'">
                                                        <x-menu.icon name="admin-panel" class="h-4 w-4" />
                                                    </template>
                                                    <template x-if="notification.senderIcon === 'shield-check'">
                                                        <x-menu.icon name="shield-check" class="h-4 w-4" />
                                                    </template>
                                                    <template x-if="notification.senderIcon === 'notification'">
                                                        <x-menu.icon name="notification" class="h-4 w-4" />
                                                    </template>
                                                </span>
                                            </template>
                                            <span class="inline-flex min-w-0 max-w-full items-center gap-1 font-medium text-gray-700 dark:text-gray-300">
                                                <span class="truncate" x-text="notification.senderName"></span>
                                                <template x-if="notification.senderIsVerified">
                                                    <img src="{{ asset('images/icons/verified.svg') }}" alt="{{ __('profile.verified_user') }}" class="h-4 w-4 shrink-0" draggable="false" />
                                                </template>
                                            </span>
                                        </span>

                                        <span class="inline-flex h-1 w-1 rounded-full bg-gray-300 dark:bg-gray-600"></span>

                                        <span class="inline-flex items-center gap-1.5 whitespace-nowrap">
                                            <span class="text-gray-500 dark:text-gray-400">
                                                <x-menu.icon name="clock" class="h-4 w-4" />
                                            </span>
                                            <span x-text="notification.createdAtHuman"></span>
                                        </span>
                                    </div>
                                </a>

                                <template x-if="notification.linkUrl">
                                    <a
                                        :href="notification.linkUrl"
                                        x-on:click.stop
                                        rel="noopener noreferrer"
                                        class="mt-3 inline-flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs font-semibold text-gray-700 shadow-theme-xs transition hover:bg-gray-50 hover:text-gray-900 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]"
                                    >
                                        <x-menu.icon name="arrow-right" class="h-4 w-4" />
                                        <span x-text="notification.linkLabel || @js(__('notifications.open_link'))"></span>
                                    </a>
                                </template>
                            </div>
                        </div>

                        <form
                            method="post"
                            :action="notification.deleteUrl"
                            class="shrink-0 self-start pr-2 pt-2"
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
                    </li>
                </template>
            </ul>
        </template>

        <a
            href="{{ $notificationsUrl }}"
            class="mt-3 flex items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white p-3 text-theme-sm font-medium text-gray-700 shadow-theme-xs hover:bg-gray-50 hover:text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-white/[0.03] dark:hover:text-gray-200"
        >
            <x-menu.icon name="list" class="h-4 w-4" aria-hidden="true" />
            {{ __('notifications.view_all') }}
        </a>

        <x-notifications.delete-confirmation />
    </div>
</div>
