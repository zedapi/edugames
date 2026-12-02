@php
    use App\Support\Localization;

    $locale = app()->getLocale();

    $offerings = [
        ['icon' => 'game', 'key' => 'games'],
        ['icon' => 'sparkles', 'key' => 'materials'],
        ['icon' => 'play-circle', 'key' => 'online'],
        ['icon' => 'book-open', 'key' => 'subjects'],
    ];
    $values = [
        ['icon' => 'shield-check', 'key' => 'trust'],
        ['icon' => 'bolt', 'key' => 'simple'],
        ['icon' => 'users', 'key' => 'access'],
    ];
@endphp

@extends('layouts.app')

@section('content')
    <main class="mx-auto max-w-5xl space-y-6">
        <a href="{{ Localization::path('/', $locale) }}" class="inline-flex min-h-10 items-center gap-2 text-sm font-medium text-brand-600 transition hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300">
            <x-menu.icon name="chevron-left" class="h-4 w-4" />
            {{ __('legal.back_home') }}
        </a>

        {{-- Intro --}}
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-10 dark:border-gray-800 dark:bg-white/[0.03] sm:px-10 sm:py-12">
            <p class="inline-flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.04em] text-brand-600 dark:text-brand-300">
                <x-menu.icon name="info" class="h-4 w-4" />
                {{ __('about.eyebrow') }}
            </p>
            <h1 class="mt-3 max-w-3xl text-2xl font-bold tracking-tight text-gray-950 dark:text-white sm:text-4xl">{{ __('about.title') }}</h1>
            <p class="mt-4 max-w-3xl text-sm leading-7 text-gray-600 dark:text-gray-300 sm:text-base">{{ __('about.intro') }}</p>
        </section>

        {{-- Mission --}}
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">{{ __('about.mission_title') }}</h2>
            <p class="mt-3 max-w-3xl text-sm leading-7 text-gray-600 dark:text-gray-300">{{ __('about.mission_text') }}</p>
        </section>

        {{-- Offerings --}}
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">{{ __('about.offer_title') }}</h2>
            <div class="mt-6 grid gap-4 sm:grid-cols-2">
                @foreach ($offerings as $item)
                    <article class="flex items-start gap-4 rounded-2xl border border-gray-200 bg-gray-50/60 p-5 dark:border-gray-800 dark:bg-white/[0.03]">
                        <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                            <x-menu.icon :name="$item['icon']" class="h-5 w-5" />
                        </span>
                        <div class="min-w-0">
                            <h3 class="text-base font-semibold text-gray-900 dark:text-white">{{ __('about.offerings.'.$item['key'].'.title') }}</h3>
                            <p class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('about.offerings.'.$item['key'].'.text') }}</p>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        {{-- Values --}}
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">{{ __('about.values_title') }}</h2>
            <div class="mt-6 grid gap-4 md:grid-cols-3">
                @foreach ($values as $item)
                    <article class="rounded-2xl border border-gray-200 bg-gray-50/60 p-5 dark:border-gray-800 dark:bg-white/[0.03]">
                        <span class="inline-flex h-11 w-11 items-center justify-center rounded-2xl bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                            <x-menu.icon :name="$item['icon']" class="h-5 w-5" />
                        </span>
                        <h3 class="mt-4 text-base font-semibold text-gray-900 dark:text-white">{{ __('about.values.'.$item['key'].'.title') }}</h3>
                        <p class="mt-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('about.values.'.$item['key'].'.text') }}</p>
                    </article>
                @endforeach
            </div>
        </section>

        {{-- Contact CTA --}}
        <section class="overflow-hidden rounded-[10px] border border-gray-200 bg-white px-6 py-8 dark:border-gray-800 dark:bg-white/[0.03] sm:px-8">
            <div class="flex flex-col items-start justify-between gap-5 sm:flex-row sm:items-center">
                <div class="min-w-0">
                    <h2 class="text-xl font-semibold text-gray-900 dark:text-white">{{ __('about.contact_title') }}</h2>
                    <p class="mt-1.5 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('about.contact_text') }}</p>
                </div>
                <a href="{{ route('contact.show', ['locale' => $locale]) }}" class="inline-flex shrink-0 items-center gap-2 rounded-xl bg-brand-500 px-5 py-2.5 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600">
                    {{ __('about.contact_cta') }}
                    <x-menu.icon name="arrow-right" class="h-4 w-4" />
                </a>
            </div>
        </section>
    </main>
@endsection
