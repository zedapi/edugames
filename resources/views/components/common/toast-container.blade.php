<div
    x-data
    x-show="$store.toasts && $store.toasts.items.length > 0"
    style="display: none; padding-top: calc(env(safe-area-inset-top) + var(--app-toast-offset, 0px) + 0.75rem); padding-right: max(0.75rem, env(safe-area-inset-right)); padding-bottom: max(0.75rem, env(safe-area-inset-bottom)); padding-left: max(0.75rem, env(safe-area-inset-left));"
    class="pointer-events-none fixed inset-0 z-[999999] flex justify-end overflow-x-hidden"
    aria-live="polite"
    aria-atomic="true"
>
    <div
        class="edugames-toast-viewport flex w-full max-w-full flex-col gap-3 overflow-x-hidden overflow-y-auto sm:w-[28rem] sm:max-w-[min(28rem,calc(100vw-2rem))]"
        style="max-height: calc(100dvh - env(safe-area-inset-top) - env(safe-area-inset-bottom) - var(--app-toast-offset, 0px) - 1.5rem);"
    >
        <template x-for="toast in $store.toasts.items" :key="toast.id">
            <div
                x-show="toast.visible"
                x-transition:enter="transform transition ease-out duration-300"
                x-transition:enter-start="translate-x-full opacity-0"
                x-transition:enter-end="translate-x-0 opacity-100"
                x-transition:leave="transform transition ease-in duration-300"
                x-transition:leave-start="translate-x-0 opacity-100"
                x-transition:leave-end="translate-x-full opacity-0"
                class="pointer-events-auto w-full max-w-full overflow-hidden rounded-2xl border shadow-theme-xl ring-1 backdrop-blur-sm"
                :class="$store.toasts.cardClass(toast.type)"
                @mouseenter="$store.toasts.pause(toast.id)"
                @mouseleave="$store.toasts.resume(toast.id)"
                @focusin="$store.toasts.pause(toast.id)"
                @focusout="$store.toasts.resume(toast.id)"
                role="status"
            >
                <div
                    class="flex gap-3 p-3.5 sm:p-4"
                    :class="toast.title ? 'items-start' : 'items-center'">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl shadow-theme-xs ring-1 sm:h-10 sm:w-10" :class="$store.toasts.iconClass(toast.type)">
                        <template x-if="toast.type === 'success'">
                            <x-menu.icon name="check" class="h-5 w-5" />
                        </template>
                        <template x-if="toast.type === 'warning'">
                            <x-menu.icon name="warning" class="h-5 w-5" />
                        </template>
                        <template x-if="toast.type === 'danger'">
                            <x-menu.icon name="x" class="h-5 w-5" />
                        </template>
                        <template x-if="toast.type === 'primary'">
                            <x-menu.icon name="notification" class="h-5 w-5" />
                        </template>
                    </span>

                    <div
                        class="min-w-0 flex-1"
                        :class="toast.title ? 'pt-0.5' : 'flex min-h-9 items-center sm:min-h-10'">
                        <p
                            x-show="toast.title"
                            style="display: none;"
                            class="max-w-full break-words text-sm font-semibold leading-5 [overflow-wrap:anywhere]"
                            :class="$store.toasts.titleClass(toast.type)"
                            x-text="toast.title"></p>
                        <p
                            x-show="!toast.action"
                            class="max-w-full whitespace-pre-line break-words text-[13px] leading-5 [overflow-wrap:anywhere] sm:text-sm"
                            :class="[toast.title ? 'mt-1' : '', $store.toasts.messageClass(toast.type)]"
                            x-text="toast.message"></p>
                        <p
                            x-show="toast.action"
                            style="display: none;"
                            class="max-w-full whitespace-pre-line break-words text-[13px] leading-5 [overflow-wrap:anywhere] sm:text-sm"
                            :class="[toast.title ? 'mt-1' : '', $store.toasts.messageClass(toast.type)]"><span x-text="toast.action ? toast.action.before : ''"></span><a
                                class="font-semibold underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-current focus-visible:ring-offset-1 rounded-sm"
                                :href="toast.action ? toast.action.url : '#'"
                                x-text="toast.action ? toast.action.label : ''"></a><span x-text="toast.action ? toast.action.after : ''"></span></p>
                    </div>

                    <button
                        type="button"
                        class="inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg transition focus:outline-none focus:ring-2"
                        :class="$store.toasts.closeClass(toast.type)"
                        @click="$store.toasts.remove(toast.id)"
                        aria-label="{{ __('navigation.close') }}"
                    >
                        <x-menu.icon name="x" class="h-4 w-4" />
                    </button>
                </div>
                <div x-show="toast.duration > 0" class="h-1 w-full bg-white/55 dark:bg-white/10" aria-hidden="true">
                    <div
                        class="edugames-toast-progress h-full rounded-r-full"
                        :class="$store.toasts.progressClass(toast.type)"
                        :style="`width: ${toast.progress}%; transition-duration: ${toast.paused ? 0 : 120}ms`"
                    ></div>
                </div>
            </div>
        </template>
    </div>
</div>
