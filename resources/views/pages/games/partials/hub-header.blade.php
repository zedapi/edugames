@php
    use App\Support\Localization;

    $secondaryActions = $secondaryActions ?? [];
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

    @auth
        @if ($secondaryActions !== [])
            <div class="mt-3 grid w-full grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:justify-center">
                @foreach ($secondaryActions as $action)
                    <a
                        href="{{ $action['url'] }}"
                        class="inline-flex min-h-10 min-w-0 items-center justify-center gap-2 rounded-xl border border-transparent px-3 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 active:bg-gray-200 dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10 sm:px-4"
                    >
                        <x-menu.icon :name="$action['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span class="text-center leading-tight">{{ $action['label'] }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    @endauth
</div>
