{{--
    Share warning shared by every surface that offers a set link.
    Driven by the page-level gameHubPage() state and opened through the
    `open-private-share` event a set card dispatches instead of copying.
--}}
<x-ui.confirm-modal
    open="privateShareOpen"
    cancel="closePrivateShare()"
    :title="__('games.private_share.title')"
    :description="__('games.private_share.modal_text')"
    icon="warning"
    tone="warning"
    :title-id="$titleId ?? 'hub-private-share-title'"
>
    <p
        x-show="privateShareBelowMinimum"
        x-cloak
        class="text-sm font-medium text-warning-700 dark:text-warning-300"
    >{{ __('games.public_requires_min', ['min' => \App\Services\Games\GameContentService::PUBLIC_MIN_ITEMS]) }}</p>

    <x-slot:actions>
        <button
            type="button"
            data-modal-cancel
            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 disabled:opacity-60 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/[0.03] dark:active:bg-white/10"
            :disabled="privateSharePublishing"
            x-on:click="copyPrivateShare()"
        >
            <x-menu.icon name="copy" class="h-4 w-4" aria-hidden="true" />
            {{ __('games.private_share.copy_anyway') }}
        </button>
        <button
            type="button"
            x-show="! privateShareBelowMinimum"
            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 active:bg-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-70 dark:focus-visible:ring-offset-gray-900"
            :disabled="privateSharePublishing"
            x-on:click="publishPrivateShare()"
        >
            <x-menu.icon name="globe" class="h-4 w-4" aria-hidden="true" />
            {{ __('games.private_share.publish_and_copy') }}
        </button>
    </x-slot:actions>
</x-ui.confirm-modal>
