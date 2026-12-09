@props([
    'user' => null,
    'verified' => null,
    'size' => 'sm',
])

@if ((bool) ($verified ?? $user?->is_verified))
    @php
        $sizeClass = $size === 'xs' ? 'h-3.5 w-3.5' : ($size === 'lg' ? 'h-5 w-5' : 'h-4 w-4');
    @endphp
    <span
        {{ $attributes->merge(['class' => 'inline-flex shrink-0 items-center justify-center']) }}
        role="img"
        aria-label="{{ __('profile.verified_user') }}"
        title="{{ __('profile.verified_user') }}"
    >
        <img src="{{ asset('images/icons/verified.svg') }}" alt="" class="{{ $sizeClass }}" draggable="false" />
        <span class="sr-only">{{ __('profile.verified_user') }}</span>
    </span>
@endif
