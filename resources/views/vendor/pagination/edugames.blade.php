@php
    $pageControl = 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-sm font-semibold transition focus:outline-none focus:ring-4 focus:ring-brand-500/15';
    $arrowControl = 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border text-sm font-semibold transition focus:outline-none focus:ring-4 focus:ring-brand-500/15';
    $idle = 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]';
    $arrowIdle = 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]';
    $muted = 'border-gray-200 bg-white text-gray-300 dark:border-gray-800 dark:bg-white/[0.02] dark:text-gray-600';
    $active = 'bg-brand-500 text-white shadow-theme-xs';
@endphp

@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('pagination.label') }}"
        class="flex justify-center">
        <ul class="flex flex-wrap items-center justify-center gap-2">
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

            @foreach ($elements as $element)
                @if (is_string($element))
                    <li>
                        <span class="{{ $pageControl }} text-gray-700 dark:text-gray-200" aria-hidden="true">...</span>
                    </li>
                @endif

                @if (is_array($element))
                    @foreach ($element as $page => $url)
                        <li>
                            @if ($page == $paginator->currentPage())
                                <span class="{{ $pageControl }} {{ $active }}" aria-current="page">
                                    <span class="sr-only">{{ __('pagination.page', ['page' => $page]) }}</span>
                                    <span aria-hidden="true">{{ $page }}</span>
                                </span>
                            @else
                                <a href="{{ $url }}" class="{{ $pageControl }} {{ $idle }}"
                                    aria-label="{{ __('pagination.page', ['page' => $page]) }}">{{ $page }}</a>
                            @endif
                        </li>
                    @endforeach
                @endif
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
        </ul>
    </nav>
@endif
