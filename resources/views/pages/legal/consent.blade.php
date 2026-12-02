@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="shield-check" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('legal.consent.title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('legal.consent.description') }}</p>
                </div>
            </div>

            <div class="dashboard-surface-body">
                <div class="dashboard-subcard flex flex-col gap-5 p-5 sm:p-6">
                    @if ($documents !== [])
                        <div class="flex flex-col gap-2">
                            <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('legal.consent.changed_intro') }}</p>
                            <ul class="flex flex-col gap-1.5">
                                @foreach ($documents as $document => $updatedOn)
                                    <li class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-sm">
                                        <x-menu.icon name="article" class="h-4 w-4 shrink-0 text-brand-500 dark:text-brand-400" aria-hidden="true" />
                                        <a href="{{ route('legal.'.$document, ['locale' => app()->getLocale()]) }}"
                                            target="_blank" rel="noopener noreferrer"
                                            class="font-medium text-brand-500 underline decoration-brand-300 underline-offset-2 hover:text-brand-600 dark:text-brand-400">{{ __('auth.'.$document) }}</a>
                                        <span class="text-gray-500 dark:text-gray-400">{{ $updatedOn }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('legal.consent.store', ['locale' => app()->getLocale()]) }}" class="flex flex-col gap-4">
                        @csrf

                        <label for="legal-consent" class="flex cursor-pointer items-start gap-3 text-sm text-gray-600 dark:text-gray-300">
                            <input
                                id="legal-consent"
                                type="checkbox"
                                name="consent"
                                value="1"
                                required
                                @checked(old('consent'))
                                @error('consent') aria-invalid="true" @enderror
                                aria-describedby="legal-consent-error"
                                class="mt-0.5 h-5 w-5 shrink-0 rounded border-gray-300 text-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-900" />
                            <span class="min-w-0">
                                @include('partials.auth.legal-consent-text', ['textKey' => 'legal.consent.checkbox'])
                            </span>
                        </label>

                        <p id="legal-consent-error" aria-live="polite"
                            class="items-start gap-1.5 text-xs text-error-600 dark:text-error-400 @error('consent') flex @else hidden @enderror">
                            <x-menu.icon name="warning" class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span>{{ $errors->first('consent') }}</span>
                        </p>

                        <button
                            type="submit"
                            class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white transition hover:bg-brand-600 sm:w-auto sm:min-w-[170px]">
                            <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                            {{ __('legal.consent.submit') }}
                        </button>
                    </form>

                    <div class="flex flex-col gap-2 border-t border-gray-200 pt-4 dark:border-gray-800">
                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('legal.consent.exit_intro') }}</p>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="inline-flex items-center gap-1.5 font-medium text-gray-600 underline underline-offset-2 hover:text-gray-800 dark:text-gray-300 dark:hover:text-white">
                                    <x-menu.icon name="logout" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('legal.consent.exit_logout') }}
                                </button>
                            </form>

                            <a href="{{ \App\Support\Localization::path('/profile') }}"
                                class="inline-flex items-center gap-1.5 font-medium text-gray-600 underline underline-offset-2 hover:text-gray-800 dark:text-gray-300 dark:hover:text-white">
                                <x-menu.icon name="trash" class="h-4 w-4" aria-hidden="true" />
                                {{ __('legal.consent.exit_delete') }}
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
