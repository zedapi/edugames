@props(['href', 'label'])

<a href="{{ $href }}"
    {{ $attributes->merge(['class' => 'inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-gray-600 transition-colors hover:text-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-gray-400 dark:hover:text-brand-300']) }}>
    <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
    {{ $label }}
</a>
