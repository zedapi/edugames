@props([
    'bodyClass' => 'p-4 md:p-5',
])

<section {{ $attributes->class(['rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]']) }}>
    <div class="{{ $bodyClass }}">
        {{ $slot }}
    </div>
</section>
