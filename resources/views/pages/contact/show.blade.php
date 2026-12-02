@php
    $locale = app()->getLocale();
    $contactEmail = trim((string) config('edugames.contact.public_email', 'support@edugames.uz'));
    $telegramHandle = trim((string) config('edugames.contact.telegram_handle', '@edugamesuz'));
    $telegramUrl = trim((string) config('edugames.contact.telegram_url', 'https://t.me/edugamesuz'));

    $infoCards = [
        [
            'icon' => 'telegram',
            'title' => __('contact.channels.telegram'),
            'text' => __('contact.channels.telegram_note'),
            'value' => $telegramHandle,
            'href' => $telegramUrl,
            'action' => __('contact.channels.telegram_action'),
        ],
        [
            'icon' => 'mail',
            'title' => __('contact.channels.email'),
            'text' => __('contact.channels.email_note'),
            'value' => $contactEmail,
            'href' => 'mailto:'.$contactEmail,
            'action' => __('contact.channels.email_action'),
        ],
        [
            'icon' => 'clock',
            'title' => __('contact.channels.hours'),
            'text' => __('contact.channels.hours_note'),
            'value' => __('contact.channels.hours_value'),
            'href' => null,
            'action' => null,
        ],
    ];

    $fieldClass = 'w-full rounded-[10px] border border-gray-300 bg-white px-4 text-sm text-gray-900 shadow-theme-xs outline-none transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30 dark:focus:border-brand-800';
@endphp

@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="support" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('contact.title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('contact.subtitle') }}</p>
                </div>
            </div>

            <div class="dashboard-surface-body">
                <div class="grid gap-6 lg:grid-cols-[minmax(0,0.85fr)_minmax(0,1.4fr)]">
                    <div class="grid gap-4 sm:grid-cols-3 lg:grid-cols-1">
                        @foreach ($infoCards as $card)
                            <article class="dashboard-subcard flex min-w-0 items-start gap-3.5 p-4">
                                <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                                    <x-menu.icon :name="$card['icon']" class="h-5 w-5" aria-hidden="true" />
                                </span>
                                <div class="min-w-0">
                                    <h2 class="text-base font-semibold text-gray-900 dark:text-white">{{ $card['title'] }}</h2>
                                    <p class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $card['text'] }}</p>

                                    @if ($card['href'])
                                        <a href="{{ $card['href'] }}" aria-label="{{ $card['action'] }}" @if (str_starts_with($card['href'], 'http')) target="_blank" rel="noopener noreferrer" @endif class="mt-3 inline-flex min-h-10 max-w-full items-center justify-center gap-2 rounded-[10px] border border-gray-200 bg-white px-3 text-sm font-semibold text-brand-600 transition hover:border-brand-200 hover:text-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:border-gray-700 dark:bg-gray-900/70 dark:text-brand-300 dark:hover:border-brand-500/30">
                                            <span class="truncate">{{ $card['value'] }}</span>
                                            <x-menu.icon name="arrow-right" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                        </a>
                                    @else
                                        <p class="mt-3 text-sm font-semibold text-gray-900 dark:text-white">{{ $card['value'] }}</p>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>

                    <div class="dashboard-subcard p-5 sm:p-6">
                        <div class="flex items-start gap-3.5">
                            <span class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-brand-50 text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                                <x-menu.icon name="mail" class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <div class="min-w-0">
                                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('contact.form.title') }}</h2>
                                <p class="mt-1 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ __('contact.form.subtitle') }}</p>
                            </div>
                        </div>

                        @if (session('status'))
                            <div class="mt-4 flex items-start gap-2 rounded-[10px] border border-success-200 bg-success-50 px-4 py-3 text-sm font-medium text-success-700 dark:border-success-500/30 dark:bg-success-500/10 dark:text-success-300">
                                <x-menu.icon name="check" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                                <span>{{ session('status') }}</span>
                            </div>
                        @endif
                        @if (session('error'))
                            <div class="mt-4 flex items-start gap-2 rounded-[10px] border border-error-200 bg-error-50 px-4 py-3 text-sm font-medium text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-300">
                                <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                                <span>{{ session('error') }}</span>
                            </div>
                        @endif

                        <form method="POST" action="{{ route('contact.submit', ['locale' => $locale]) }}" class="mt-5 space-y-5">
                            @csrf
                            <div class="hidden" aria-hidden="true">
                                <label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
                            </div>

                            <div class="grid gap-5 sm:grid-cols-2">
                                <div>
                                    <label for="contact-name" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('contact.form.name') }}<span class="text-error-500">*</span></label>
                                    <input
                                        id="contact-name"
                                        type="text"
                                        name="name"
                                        value="{{ old('name') }}"
                                        required
                                        maxlength="120"
                                        placeholder="{{ __('contact.form.name_placeholder') }}"
                                        class="h-12 {{ $fieldClass }}"
                                    >
                                    @error('name')<p class="mt-1.5 text-xs text-error-600 dark:text-error-400">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label for="contact-email" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('contact.form.email') }}<span class="text-error-500">*</span></label>
                                    <input
                                        id="contact-email"
                                        type="email"
                                        name="email"
                                        value="{{ old('email') }}"
                                        required
                                        maxlength="150"
                                        placeholder="{{ __('contact.form.email_placeholder') }}"
                                        class="h-12 {{ $fieldClass }}"
                                    >
                                    @error('email')<p class="mt-1.5 text-xs text-error-600 dark:text-error-400">{{ $message }}</p>@enderror
                                </div>
                            </div>

                            <div>
                                <label for="contact-message" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('contact.form.message') }}<span class="text-error-500">*</span></label>
                                <textarea
                                    id="contact-message"
                                    name="message"
                                    rows="6"
                                    required
                                    minlength="5"
                                    maxlength="2000"
                                    placeholder="{{ __('contact.form.message_placeholder') }}"
                                    class="py-3 {{ $fieldClass }}"
                                >{{ old('message') }}</textarea>
                                @error('message')<p class="mt-1.5 text-xs text-error-600 dark:text-error-400">{{ $message }}</p>@enderror
                            </div>

                            <div class="flex flex-col-reverse items-start justify-between gap-3 sm:flex-row sm:items-center">
                                <p class="text-xs leading-5 text-gray-500 dark:text-gray-400">{{ __('contact.form.required_hint') }}</p>
                                <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-[10px] bg-brand-500 px-6 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-900 sm:w-auto">
                                    <x-menu.icon name="paper-airplane" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('contact.form.submit') }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
