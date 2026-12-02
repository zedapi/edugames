@php
    $pageControl = 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-sm font-semibold transition focus:outline-none focus:ring-4 focus:ring-brand-500/15';
    $arrowControl = 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border text-sm font-semibold transition focus:outline-none focus:ring-4 focus:ring-brand-500/15';
    $idle = 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]';
    $arrowIdle = 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]';
    $muted = 'border-gray-200 bg-white text-gray-300 dark:border-gray-800 dark:bg-white/[0.02] dark:text-gray-600';
    $active = 'bg-brand-500 text-white shadow-theme-xs';

    $current = $paginator->currentPage();
    $last = $paginator->lastPage();

    // Laravel's own window is twelve numbers wide on a long set, which stands three rows
    // tall on a phone. The window here is the current page, one neighbour either side and
    // the two ends, so the control is one row from 480px up and the compact form below it.
    $window = collect([1, $current - 1, $current, $current + 1, $last])
        ->filter(fn (int $page): bool => $page >= 1 && $page <= $last)
        ->unique()
        ->sort()
        ->values();

    // A gap of one page is filled: an ellipsis standing for a single number costs the
    // same box as the number it hides.
    $window = $window
        ->flatMap(fn (int $page, int $index): array => $index > 0 && $page - $window[$index - 1] === 2
            ? [$page - 1, $page]
            : [$page])
        ->values();
@endphp

@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('pagination.label') }}" class="flex justify-center">
        <ul class="flex flex-nowrap items-center justify-center gap-2">
            {{-- First and last are the compact form's only jump: above `sm` both pages
                 are already numbers in the window. --}}
            <li class="sm:hidden">
                @if ($paginator->onFirstPage())
                    <span class="{{ $arrowControl }} {{ $muted }}" aria-hidden="true">
                        <x-menu.icon name="chevron-double-left" class="h-4 w-4" />
                    </span>
                @else
                    <a href="{{ $paginator->url(1) }}"
                        class="{{ $arrowControl }} {{ $arrowIdle }}" aria-label="{{ __('pagination.first') }}">
                        <x-menu.icon name="chevron-double-left" class="h-4 w-4" aria-hidden="true" />
                    </a>
                @endif
            </li>

            <li>
                @if ($paginator->onFirstPage())
                    <span class="{{ $arrowControl }} {{ $muted }}" aria-hidden="true">
                        <x-menu.icon name="arrow-left" class="h-4 w-4" />
                    </span>
                @else
                    <a href="{{ $paginator->previousPageUrl() }}" rel="prev"
                        class="{{ $arrowControl }} {{ $arrowIdle }}" aria-label="{{ __('pagination.previous') }}">
                        <x-menu.icon name="arrow-left" class="h-4 w-4" aria-hidden="true" />
                    </a>
                @endif
            </li>

            <li class="sm:hidden">
                <span class="inline-flex h-10 shrink-0 items-center justify-center whitespace-nowrap rounded-lg px-3 text-sm font-semibold text-gray-700 dark:text-gray-200"
                    aria-current="page">
                    <span class="sr-only">{{ __('pagination.position_label', ['current' => $current, 'last' => $last]) }}</span>
                    <span aria-hidden="true">{{ __('pagination.position', ['current' => $current, 'last' => $last]) }}</span>
                </span>
            </li>

            @foreach ($window as $index => $page)
                @if ($index > 0 && $page - $window[$index - 1] > 1)
                    <li class="hidden sm:block">
                        <span class="{{ $pageControl }} text-gray-700 dark:text-gray-200" aria-hidden="true">...</span>
                    </li>
                @endif

                <li class="hidden sm:block">
                    @if ($page === $current)
                        <span class="{{ $pageControl }} {{ $active }}" aria-current="page">
                            <span class="sr-only">{{ __('pagination.page', ['page' => $page]) }}</span>
                            <span aria-hidden="true">{{ $page }}</span>
                        </span>
                    @else
                        <a href="{{ $paginator->url($page) }}" class="{{ $pageControl }} {{ $idle }}"
                            aria-label="{{ __('pagination.page', ['page' => $page]) }}">{{ $page }}</a>
                    @endif
                </li>
            @endforeach

            <li>
                @if ($paginator->hasMorePages())
                    <a href="{{ $paginator->nextPageUrl() }}" rel="next"
                        class="{{ $arrowControl }} {{ $arrowIdle }}" aria-label="{{ __('pagination.next') }}">
                        <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                    </a>
                @else
                    <span class="{{ $arrowControl }} {{ $muted }}" aria-hidden="true">
                        <x-menu.icon name="arrow-right" class="h-4 w-4" />
                    </span>
                @endif
            </li>

            <li class="sm:hidden">
                @if ($current === $last)
                    <span class="{{ $arrowControl }} {{ $muted }}" aria-hidden="true">
                        <x-menu.icon name="chevron-double-right" class="h-4 w-4" />
                    </span>
                @else
                    <a href="{{ $paginator->url($last) }}"
                        class="{{ $arrowControl }} {{ $arrowIdle }}" aria-label="{{ __('pagination.last') }}">
                        <x-menu.icon name="chevron-double-right" class="h-4 w-4" aria-hidden="true" />
                    </a>
                @endif
            </li>
        </ul>
    </nav>
@endif
