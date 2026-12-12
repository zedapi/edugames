@php
    use App\Support\Localization;
@endphp

<div class="dashboard-page-header dashboard-page-header--centered">
    <div class="dashboard-page-heading dashboard-page-heading--centered">
        <a
            href="{{ Localization::path('/games') }}"
            class="dashboard-page-back"
            aria-label="{{ __('games.page_title') }}"
            title="{{ __('games.page_title') }}"
        >
            <x-menu.icon name="chevron-left" class="h-5 w-5" aria-hidden="true" />
        </a>
        <div class="dashboard-page-copy">
            <h1 class="dashboard-page-title">{{ $title }}</h1>
            @if ($description)
                <p class="dashboard-page-subtitle line-clamp-1">{{ $description }}</p>
            @endif
        </div>
    </div>
</div>
