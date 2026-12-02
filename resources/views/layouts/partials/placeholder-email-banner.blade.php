@php
    $placeholderEmailUser = auth()->user();
@endphp

@if ($placeholderEmailUser instanceof \App\Models\User && $placeholderEmailUser->hasPlaceholderEmail() && ! request()->routeIs('profile'))
    <div class="border-b border-amber-200 bg-amber-50/95 px-4 py-3 text-amber-950 shadow-sm dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-100">
        <div class="mx-auto flex max-w-7xl flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                <div class="min-w-0">
                    <p class="text-sm font-semibold">{{ __('common.placeholder_email.title') }}</p>
                    <p class="text-xs text-amber-800/90 dark:text-amber-100/80">{{ __('common.placeholder_email.description') }}</p>
                </div>
            </div>

            <a
                href="{{ url(\App\Support\Localization::path('/profile')) }}#email-change"
                class="inline-flex min-h-10 shrink-0 items-center justify-center rounded-xl border border-amber-300 bg-white px-4 py-2 text-sm font-medium text-amber-900 transition hover:border-amber-400 hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-amber-500/40 dark:border-amber-400/30 dark:bg-amber-500/10 dark:text-amber-50 dark:hover:bg-amber-500/20"
            >
                {{ __('common.placeholder_email.action') }}
            </a>
        </div>
    </div>
@endif
