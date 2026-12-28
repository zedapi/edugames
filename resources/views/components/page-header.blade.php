@props([
    'title',
    'description' => null,
    'backUrl' => null,
    'backLabel' => null,
    'icon' => null,
    'headingLevel' => 'h1',
    'wholeDescription' => false,
])

@php
    $heading = in_array($headingLevel, ['h1', 'h2', 'h3'], true) ? $headingLevel : 'h1';
@endphp

<div {{ $attributes->merge(['class' => 'dashboard-page-header']) }}>
    <div class="dashboard-page-heading">
        @if (filled($backUrl))
            <a
                href="{{ $backUrl }}"
                class="dashboard-page-tile dashboard-page-tile--back"
                aria-label="{{ $backLabel }}"
                title="{{ $backLabel }}"
            >
                <x-menu.icon name="arrow-left" class="h-5 w-5" aria-hidden="true" />
            </a>
        @elseif (filled($icon))
            <span class="dashboard-page-tile" aria-hidden="true">
                <x-menu.icon :name="$icon" class="h-6 w-6" />
            </span>
        @endif

        <div class="dashboard-page-copy">
            <{{ $heading }} class="dashboard-page-title">{{ $title }}</{{ $heading }}>
            @if (filled($description))
                <p class="dashboard-page-subtitle{{ $wholeDescription ? '' : ' line-clamp-2' }}">{{ $description }}</p>
            @endif
        </div>
    </div>

    {{ $slot }}
</div>
