@props([
    'title' => null,
    'description' => null,
    'bodyClass' => 'p-5',
    'headerClass' => 'border-b border-gray-100 px-5 py-4 dark:border-gray-800',
])

<section {{ $attributes->class(['rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]']) }}>
    @if (isset($header) || filled($title) || filled($description) || isset($actions))
        <div class="{{ $headerClass }}">
            @isset($header)
                {{ $header }}
            @else
                <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                    <div>
                        @if (filled($title))
                            <h2 class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ $title }}</h2>
                        @endif
                        @if (filled($description))
                            <p class="{{ filled($title) ? 'mt-1 ' : '' }}text-sm text-gray-500 dark:text-gray-400">{{ $description }}</p>
                        @endif
                    </div>

                    @isset($actions)
                        {{ $actions }}
                    @endisset
                </div>
            @endisset
        </div>
    @endif

    <div class="{{ $bodyClass }}">
        {{ $slot }}
    </div>
</section>
