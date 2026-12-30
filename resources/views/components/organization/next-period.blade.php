@props(['term'])

@if ($term !== null)
    <p {{ $attributes->class('flex items-start gap-2 text-sm text-gray-600 dark:text-gray-300') }} data-next-period-settled>
        <x-menu.icon name="calendar" class="mt-0.5 h-4 w-4 shrink-0 text-brand-600 dark:text-brand-300" aria-hidden="true" />
        <span class="min-w-0">{{ $term->announcement() }}</span>
    </p>
@endif
