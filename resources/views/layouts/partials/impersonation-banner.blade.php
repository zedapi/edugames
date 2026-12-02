@php
    /** @var \App\Services\Auth\AdminImpersonationService $impersonation */
    $impersonation = app(\App\Services\Auth\AdminImpersonationService::class);
    $isImpersonating = $impersonation->isActive(request());
    $impersonatorName = $impersonation->impersonatorName(request());
@endphp

@if ($isImpersonating)
    <div class="admin-impersonation-banner border-b border-amber-200 bg-amber-50/95 px-4 py-3 text-amber-950 shadow-sm dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-100">
        <div class="mx-auto flex max-w-7xl flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <p class="text-sm font-semibold">{{ __('common.impersonation.active_title') }}</p>
                <p class="text-xs text-amber-800/90 dark:text-amber-100/80">
                    {{ __('common.impersonation.active_description', ['name' => $impersonatorName ?: __('common.admin_panel')]) }}
                </p>
            </div>

            <form method="POST" action="{{ route('impersonation.leave', ['locale' => app()->getLocale()]) }}" class="shrink-0">
                @csrf

                <button
                    type="submit"
                    class="inline-flex min-h-10 items-center justify-center rounded-xl border border-amber-300 bg-white px-4 py-2 text-sm font-medium text-amber-900 transition hover:border-amber-400 hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-amber-500/40 dark:border-amber-400/30 dark:bg-amber-500/10 dark:text-amber-50 dark:hover:bg-amber-500/20"
                >
                    {{ __('common.impersonation.leave_action') }}
                </button>
            </form>
        </div>

        @if (session('impersonation_blocked'))
            <div class="mx-auto mt-3 flex max-w-7xl items-start gap-3 rounded-2xl border border-error-200 bg-error-50 p-4 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
                <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                <span class="min-w-0">{{ session('impersonation_blocked') }}</span>
            </div>
        @endif
    </div>
@endif
