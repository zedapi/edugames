<article class="w-full max-w-3xl">
    @foreach ($sections as $section)
        <section @class(['mt-9' => ! $loop->first])>
            <h2 class="text-base font-semibold leading-7 text-gray-900 dark:text-white sm:text-lg">{{ $section['title'] ?? '' }}</h2>

            @if (! empty($section['body']))
                <p class="mt-2 text-sm leading-7 text-gray-600 dark:text-gray-300">{{ $section['body'] }}</p>
            @endif

            @if (! empty($section['items']))
                <ul class="mt-3 space-y-2">
                    @foreach ($section['items'] as $item)
                        <li class="flex items-start gap-3 text-sm leading-7 text-gray-600 dark:text-gray-300">
                            <span class="mt-3 inline-flex h-1.5 w-1.5 shrink-0 rounded-full bg-brand-500"></span>
                            <span>{{ $item }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endforeach
</article>
