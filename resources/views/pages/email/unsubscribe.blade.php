@extends('layouts.fullscreen-layout')

@section('content')
    <div class="relative z-1 flex min-h-dvh w-full items-center justify-center bg-white p-6 pb-[calc(1.5rem+var(--app-cookie-consent-reserve,0px)+env(safe-area-inset-bottom))] dark:bg-gray-900">
        <main class="w-full max-w-md">
            <div class="mb-5 inline-flex h-14 w-14 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                <x-menu.icon name="mail" class="h-7 w-7" aria-hidden="true" />
            </div>

            @if ($justChanged)
                <p role="status"
                    class="mb-4 inline-flex items-center gap-2 rounded-lg bg-success-50 px-3 py-2 text-sm font-medium text-success-700 dark:bg-success-500/10 dark:text-success-400">
                    <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                    {{ $subscribed
                        ? __('notifications.email.resubscribed_status', [], $locale)
                        : __('notifications.email.unsubscribed_status', [], $locale) }}
                </p>
            @endif

            <h1 class="text-title-sm sm:text-title-md mb-3 font-semibold text-gray-800 dark:text-white/90">
                {{ $subscribed
                    ? __('notifications.email.unsubscribe_confirm_title', ['category' => $category->label($locale)], $locale)
                    : __('notifications.email.unsubscribed_title', [], $locale) }}
            </h1>

            <p class="text-sm leading-6 text-gray-500 dark:text-gray-400">
                {{ $subscribed
                    ? __('notifications.email.unsubscribe_confirm_description', ['category' => $category->label($locale)], $locale)
                    : __('notifications.email.unsubscribed_description', ['category' => $category->label($locale)], $locale) }}
            </p>

            <p class="mt-2 text-sm leading-6 text-gray-500 dark:text-gray-400">
                {{ $category->description($locale) }}
            </p>

            @if ($maskedEmail !== '')
                <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('notifications.email.acting_on_address', ['email' => $maskedEmail], $locale) }}
                </p>
            @endif

            <div class="mt-7 grid gap-3 sm:grid-cols-2">
                @if ($subscribed)
                    <form method="POST" action="{{ $confirmUrl }}" x-data="{ busy: false }" @submit="busy = true">
                        @csrf
                        <button type="submit" x-bind:disabled="busy"
                            class="bg-brand-500 shadow-theme-xs hover:bg-brand-600 inline-flex w-full min-h-11 items-center justify-center gap-2 rounded-lg px-4 py-3 text-sm font-medium text-white transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 dark:focus-visible:ring-offset-gray-900">
                            <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                            {{ __('notifications.email.unsubscribe_action', [], $locale) }}
                        </button>
                    </form>
                @else
                    <form method="POST" action="{{ \Illuminate\Support\Facades\URL::signedRoute('email.resubscribe', ['user' => $user->getKey(), 'category' => $category->value]) }}" x-data="{ busy: false }" @submit="busy = true">
                        @csrf
                        <button type="submit" x-bind:disabled="busy"
                            class="bg-brand-500 shadow-theme-xs hover:bg-brand-600 inline-flex w-full min-h-11 items-center justify-center gap-2 rounded-lg px-4 py-3 text-sm font-medium text-white transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 dark:focus-visible:ring-offset-gray-900">
                            <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                            {{ __('notifications.email.resubscribe_action', [], $locale) }}
                        </button>
                    </form>
                @endif

                <a href="{{ $profileUrl }}"
                    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-3 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:border-gray-300 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:bg-white/[0.08] dark:focus-visible:ring-offset-gray-900">
                    <x-menu.icon name="settings" class="h-4 w-4" aria-hidden="true" />
                    {{ __('notifications.email.all_preferences', [], $locale) }}
                </a>
            </div>

            <p class="mt-6 text-xs leading-5 text-gray-400 dark:text-gray-500">
                {{ __('notifications.email.transactional_note', [], $locale) }}
            </p>
        </main>
    </div>

    @include('partials.auth.theme-toggle')
@endsection
