<div
    data-builder-summary
    role="alert"
    tabindex="-1"
    class="builder-anchor flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 px-4 py-3 text-sm text-warning-700 outline-hidden focus-visible:ring-2 focus-visible:ring-warning-600 dark:focus-visible:ring-warning-500 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200"
>
    <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
    <div class="min-w-0">
        <p class="font-semibold">{{ __('online-quiz.manage.changed_title') }}</p>
        <p class="mt-1">{{ __('online-quiz.manage.changed_kept') }}</p>
        <p class="mt-1">{{ __('online-quiz.manage.changed_replace', ['button' => __('games.update_set')]) }}</p>
        <a href="{{ route('games.online-quiz.subjects.edit', ['locale' => app()->getLocale(), 'subject' => $subject]) }}" target="_blank" rel="noopener" class="mt-1 inline-flex min-h-11 items-center gap-2 font-semibold underline underline-offset-4">
            <x-menu.icon name="external-link" class="h-4 w-4 shrink-0" aria-hidden="true" />
            {{ __('online-quiz.manage.changed_open') }}
        </a>
    </div>
</div>
