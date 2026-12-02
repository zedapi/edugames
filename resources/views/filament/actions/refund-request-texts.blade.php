<div class="fi-modal-content text-sm text-gray-950 dark:text-white">
    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('admin.refund_requests.reason') }}</p>
    <p class="mt-1 whitespace-pre-line break-words">{{ filled($record->reason) ? $record->reason : __('admin.refund_requests.view_reason_empty') }}</p>

    <p class="mt-5 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('admin.refund_requests.review_reason') }}</p>
    <p class="mt-1 whitespace-pre-line break-words">{{ filled($record->review_reason) ? $record->review_reason : __('admin.refund_requests.view_reason_empty') }}</p>
</div>
