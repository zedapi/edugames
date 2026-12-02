@props([
    'open' => 'deleteConfirmOpen',
    'submitting' => 'deleteConfirmSubmitting',
    'confirm' => 'confirmDeleteNotification()',
    'cancel' => 'cancelDeleteNotification()',
])

<x-ui.confirm-modal
    :open="$open"
    :cancel="$cancel"
    :title="__('notifications.delete_confirm_title')"
    :description="__('notifications.delete_confirm_text')"
    icon="trash-can"
    tone="danger"
>
    <x-slot:actions>
        <button
            type="button"
            data-modal-cancel
            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/[0.04]"
            x-bind:disabled="{{ $submitting }}"
            x-on:click="{{ $cancel }}"
        >
            <x-menu.icon name="chevron-left" class="h-4 w-4" />
            {{ __('notifications.delete_confirm_no') }}
        </button>

        <button
            type="button"
            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-error-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-error-600 disabled:cursor-not-allowed disabled:opacity-60"
            x-bind:disabled="{{ $submitting }}"
            x-on:click="{{ $confirm }}"
        >
            <x-menu.icon name="trash-can" class="h-4 w-4" />
            {{ __('notifications.delete_confirm_yes') }}
        </button>
    </x-slot:actions>
</x-ui.confirm-modal>
