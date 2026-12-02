@php
    $codeHelpLink = fn (string $href, string $label, bool $external = false): string => '<a href="'.e($href).'"'
        .($external ? ' target="_blank" rel="noopener noreferrer"' : '')
        .' class="font-medium text-brand-600 underline decoration-brand-300 underline-offset-2 hover:text-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-brand-400 dark:hover:text-brand-300">'.e($label).'</a>';
@endphp

<section aria-labelledby="code-help-title" class="mt-6 rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm dark:border-gray-800 dark:bg-white/[0.03]">
    <h2 id="code-help-title" class="mb-2 flex items-center gap-2 font-semibold text-gray-800 dark:text-white/90">
        <x-menu.icon name="question-circle" class="h-4 w-4" aria-hidden="true" />
        {{ __('auth.code_help_title') }}
    </h2>
    <ul class="list-disc space-y-1.5 ps-5 text-gray-600 dark:text-gray-400">
        <li>{{ __('auth.code_help_spam') }}</li>
        <li>{!! __('auth.code_help_inbox_full', ['link' => $codeHelpLink('https://support.google.com/mail/?p=OverQuotaTemp&hl='.app()->getLocale(), __('auth.code_help_inbox_full_link'), true)]) !!}</li>
        <li>{{ __('auth.code_help_check_email') }}</li>
    </ul>
    <p class="mt-3 text-gray-600 dark:text-gray-400">
        {!! __('auth.code_help_google', ['link' => $codeHelpLink(\App\Support\Localization::path('/login'), __('auth.code_help_google_link'))]) !!}
    </p>
</section>
