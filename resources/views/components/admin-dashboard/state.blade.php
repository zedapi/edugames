{{--
    A failed aggregate and a genuinely empty dataset are different facts and
    must never render the same way. The error state carries no SQL, table name,
    identifier or payload; the detail stays in the application log.
--}}
@props([
    'variant' => 'empty',
    'message',
    'height' => null,
])

<div
    {{ $attributes->class(['admin-dash-state', 'admin-dash-state--'.$variant]) }}
    @if (filled($height)) style="min-height: {{ $height }}" @endif
    @if ($variant === 'error') role="alert" @endif
>
    <x-filament::icon
        :icon="$variant === 'error' ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-inbox'"
        class="admin-dash-state__icon"
        aria-hidden="true"
    />

    <p class="admin-dash-state__message">{{ $message }}</p>

    @if ($variant === 'error')
        <button
            type="button"
            class="admin-dash-btn admin-dash-btn--retry"
            wire:click="retryAnalytics"
            wire:loading.attr="disabled"
            wire:target="retryAnalytics"
        >
            <span wire:loading.remove wire:target="retryAnalytics">{{ __('admin.dashboard.states.retry') }}</span>
            <span wire:loading wire:target="retryAnalytics">{{ __('admin.dashboard.states.retrying') }}</span>
        </button>
    @endif
</div>
