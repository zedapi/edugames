<x-ui.confirm-modal
    open="deleteModalOpen"
    cancel="closeDeleteModal()"
    :title="$modalTitle ?? __('games.delete_confirm_title')"
    :description="$modalDescription ?? __('games.delete_confirm_text')"
    icon="trash-can"
    tone="danger"
    :title-id="$titleId"
>
    <p class="text-sm font-medium text-gray-700 dark:text-gray-200" x-show="deleteTitle" x-text="deleteTitle"></p>

    <x-slot:actions>
        <button
            type="button"
            data-modal-cancel
            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 active:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-white/[0.03] dark:active:bg-white/10"
            x-on:click="closeDeleteModal()"
        >
            <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
            {{ __('games.delete_cancel_btn') }}
        </button>
        <form method="POST" x-bind:action="deleteAction" class="w-full">
            @csrf
            @method('DELETE')
            <button
                type="submit"
                class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-error-600 active:bg-error-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error-500/40 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900"
            >
                <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                {{ $confirmLabel ?? __('games.delete_confirm_btn') }}
            </button>
        </form>
    </x-slot:actions>
</x-ui.confirm-modal>
