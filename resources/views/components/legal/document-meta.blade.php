<div class="dashboard-surface-footer">
    <div class="flex w-full max-w-3xl flex-wrap items-center gap-x-6 gap-y-1.5 text-xs leading-6 text-gray-500 dark:text-gray-400">
        {{ $slot }}

        <a href="mailto:{{ __('legal.contact_email') }}" class="font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300">{{ __('legal.contact_email') }}</a>
    </div>
</div>
