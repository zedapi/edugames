@php
    $about = trans('games.hub_about.'.$aboutKey);
    $faqItems = array_values(array_map(
        fn (array $item): array => ['question' => $item['question'], 'answer' => $item['answer'], 'link' => null],
        (array) ($about['faq'] ?? []),
    ));
@endphp

<div class="dashboard-surface-body pt-0">
    <section class="games-hub-about rounded-2xl border border-gray-100 bg-gray-50/70 p-4 dark:border-gray-800 dark:bg-white/[0.02]" aria-labelledby="games-hub-about-title">
        <div class="flex items-start gap-2">
            <x-menu.icon name="info" class="mt-0.5 h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" aria-hidden="true" />
            <h2 id="games-hub-about-title" class="min-w-0 text-base font-semibold text-gray-900 dark:text-white/90">{{ $about['title'] }}</h2>
        </div>

        <div class="mt-3 w-full min-w-0 max-w-3xl space-y-3 break-words text-sm leading-7 text-gray-500 dark:text-gray-400">
            <p>{{ $about['what'] }}</p>
            <ol class="list-decimal space-y-1 ps-5 marker:font-semibold marker:text-gray-700 dark:marker:text-gray-300">
                @foreach ((array) $about['steps'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
            <p>{{ $about['fit'] }}</p>
        </div>

        <div class="mt-4">
            @include('pages.games.partials.faq-list', ['items' => $faqItems])
        </div>
    </section>
</div>
