@php
    use App\Support\Localization;

    $locale = app()->getLocale();

    $normalize = static function (mixed $items): array {
        if (! is_array($items)) {
            return [];
        }

        $rows = [];

        foreach ($items as $item) {
            if (is_array($item) && isset($item['question'], $item['answer'])) {
                $rows[] = [
                    'question' => (string) $item['question'],
                    'answer' => (string) $item['answer'],
                ];
            }
        }

        return $rows;
    };

    $hasVideos = \App\Support\VideoLessonSupport::hasPublished();

    $groups = [
        ['key' => 'platform', 'icon' => 'info', 'items' => $normalize(trans('home.faq.items'))],
        ['key' => 'games', 'icon' => 'game', 'items' => $normalize(trans('games.hub_faq.items'))],
        ['key' => 'account', 'icon' => 'lock', 'items' => $normalize(trans('faq.sections.account.items'))],
        ['key' => 'content', 'icon' => 'sparkles', 'items' => $normalize(\Illuminate\Support\Arr::except((array) trans('faq.sections.content.items'), $hasVideos ? [] : ['videos']))],
        ['key' => 'billing', 'icon' => 'credit-card', 'items' => $normalize(trans('faq.sections.billing.items'))],
        ['key' => 'support', 'icon' => 'support', 'items' => $normalize(trans('faq.sections.support.items'))],
    ];

    $groups = array_values(array_filter($groups, static fn (array $group): bool => $group['items'] !== []));

    $groupTitle = static fn (string $key): string => (string) __('faq.sections.'.$key.($key === 'content' && ! $hasVideos ? '.title_without_videos' : '.title'));

    $allItems = [];

    foreach ($groups as $group) {
        $allItems = [...$allItems, ...$group['items']];
    }

    $supportUrl = auth()->check()
        ? Localization::path('/support/new', $locale)
        : route('contact.show', ['locale' => $locale]);
@endphp

@extends('layouts.app')

@push('head')
@if (! empty($allItems))
<script type="application/ld+json">
{!! json_encode([
    '@'.'context' => 'https://schema.org',
    '@type' => 'FAQPage',
    'mainEntity' => array_map(static fn (array $faq): array => [
        '@type' => 'Question',
        'name' => $faq['question'],
        'acceptedAnswer' => [
            '@type' => 'Answer',
            'text' => $faq['answer'],
        ],
    ], $allItems),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) !!}
</script>
@endif
@endpush

@section('content')
    <main id="main" class="mx-auto max-w-4xl space-y-6">
        <a href="{{ Localization::path('/', $locale) }}" class="inline-flex min-h-10 items-center gap-2 text-sm font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300">
            <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
            {{ __('legal.back_home') }}
        </a>

        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-9 dark:border-gray-800 dark:bg-white/[0.03] sm:px-10 sm:py-11">
            <p class="inline-flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.04em] text-brand-600 dark:text-brand-300">
                <x-menu.icon name="support" class="h-4 w-4" aria-hidden="true" />
                {{ __('faq.eyebrow') }}
            </p>
            <h1 class="mt-3 max-w-3xl text-2xl font-bold tracking-tight text-gray-950 dark:text-white sm:text-4xl">{{ __('faq.title') }}</h1>
            <p class="mt-4 max-w-3xl text-sm leading-7 text-gray-600 dark:text-gray-300 sm:text-base">{{ __('faq.subtitle') }}</p>

            <nav aria-label="{{ __('faq.title') }}" class="mt-6 flex flex-wrap gap-2">
                @foreach ($groups as $group)
                    <a href="#faq-{{ $group['key'] }}" class="inline-flex min-h-9 items-center rounded-full border border-gray-200 bg-gray-50 px-3.5 text-xs font-medium text-gray-700 transition hover:border-brand-200 hover:text-brand-700 dark:border-gray-800 dark:bg-white/[0.04] dark:text-gray-300 dark:hover:text-brand-200 sm:text-sm">
                        {{ $groupTitle($group['key']) }}
                    </a>
                @endforeach
            </nav>
        </section>

        @foreach ($groups as $group)
            <section id="faq-{{ $group['key'] }}" aria-labelledby="faq-{{ $group['key'] }}-title" class="scroll-mt-24 rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
                <div class="border-b border-gray-100 pb-5 dark:border-gray-800">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="dashboard-page-icon">
                                <x-menu.icon name="{{ $group['icon'] }}" class="h-6 w-6" aria-hidden="true" />
                            </span>
                            <h2 id="faq-{{ $group['key'] }}-title" class="min-w-0 dashboard-page-title">{{ $groupTitle($group['key']) }}</h2>
                        </div>
                    </div>
                </div>

                <div class="space-y-3 pt-6">
                    @foreach ($group['items'] as $faq)
                        <details class="group rounded-[10px] border border-gray-200 bg-gray-50/70 px-5 py-4 dark:border-gray-800 dark:bg-white/[0.03]">
                            <summary class="grid cursor-pointer list-none grid-cols-[minmax(0,1fr)_auto] items-center gap-3 text-left text-sm font-semibold text-gray-900 outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:text-white sm:text-base">
                                <span class="min-w-0 hyphens-auto break-words leading-6 sm:leading-7">{{ $faq['question'] }}</span>
                                <span class="flex h-10 w-10 items-center justify-center">
                                    <x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0 transition group-open:rotate-180" aria-hidden="true" />
                                </span>
                            </summary>
                            <p class="mt-4 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $faq['answer'] }}</p>
                        </details>
                    @endforeach
                </div>
            </section>
        @endforeach

        <section aria-labelledby="faq-contact-title" class="rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <h2 id="faq-contact-title" class="text-xl font-semibold text-gray-900 dark:text-white">{{ __('faq.contact_title') }}</h2>
            <p class="mt-3 max-w-2xl text-sm leading-7 text-gray-600 dark:text-gray-300">{{ __('faq.contact_text') }}</p>
            <a href="{{ $supportUrl }}" class="mt-6 inline-flex min-h-11 items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-5 text-sm font-semibold text-white transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900">
                <x-menu.icon name="support" class="h-4 w-4" aria-hidden="true" />
                {{ __('faq.contact_action') }}
            </a>
        </section>
    </main>
@endsection
