@props(['summary', 'billingUrl' => null])

@if ($summary['used'] > $summary['paid'])
    <div role="status" class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200" data-seats-over-used>
        <x-menu.icon name="users" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
        <span class="min-w-0">
            {{ trans_choice('organization.console.billing.over_used', $summary['used'] - $summary['paid']) }}
            @if ($billingUrl !== null)
                <a href="{{ $billingUrl }}" class="font-semibold underline underline-offset-2 hover:no-underline">{{ __('organization.checkout.open_billing') }}</a>
            @endif
        </span>
    </div>
@endif
