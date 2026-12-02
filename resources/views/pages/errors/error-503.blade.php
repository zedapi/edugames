@extends('layouts.fullscreen-layout')

@section('content')
@php
    $currentYear = date('Y');
    // Maintenance mode aborts in the global stack before SetLocale, so the
    // request locale has to be resolved here or every visitor gets APP_LOCALE.
    $errorLocale = \App\Support\Localization::normalize(request()->segment(1));
    $errorLocale = \App\Support\Localization::isEnabled($errorLocale)
        ? $errorLocale
        : \App\Support\Localization::detect(request());
@endphp
  <div class="relative flex flex-col items-center justify-center min-h-dvh p-6 overflow-hidden z-1">
      <x-common.common-grid-shape />

      <div class="mx-auto w-full max-w-[242px] text-center sm:max-w-[472px]">
          <h1 class="mb-8 font-bold text-gray-800 text-title-md dark:text-white/90 xl:text-title-2xl">
              {{ __('errors.error', [], $errorLocale) }}
          </h1>

          <img src="/images/error/503.svg" alt="503" class="dark:hidden" />
          <img src="/images/error/503-dark.svg" alt="503" class="hidden dark:block" />

          <p class="mt-10 mb-6 text-base text-gray-700 dark:text-gray-400 sm:text-lg">
              {{ __('errors.maintenance', [], $errorLocale) }}
          </p>

          <a href="{{ \App\Support\Localization::path('/', $errorLocale) }}"
              class="inline-flex items-center justify-center rounded-lg border border-gray-300 bg-white px-5 py-3.5 text-sm font-medium text-gray-700 shadow-theme-xs hover:bg-gray-50 hover:text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-white/[0.03] dark:hover:text-gray-200">
              {{ __('errors.back_home', [], $errorLocale) }}
          </a>
      </div>

      <p class="absolute text-sm text-center text-gray-500 -translate-x-1/2 bottom-6 left-1/2 dark:text-gray-400">
          &copy; {{ $currentYear }} - Edugames.uz
      </p>
  </div>
@endsection
