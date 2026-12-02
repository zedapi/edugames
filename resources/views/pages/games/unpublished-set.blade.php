@extends('layouts.fullscreen-layout')

@section('content')
@php
    $currentYear = date('Y');
@endphp
  <div class="relative flex flex-col items-center justify-center min-h-dvh p-6 overflow-hidden z-1">
      <x-common.common-grid-shape />

      <div class="mx-auto w-full max-w-[242px] text-center sm:max-w-[472px]">
          <span class="mx-auto mb-6 flex h-14 w-14 items-center justify-center rounded-2xl bg-warning-50 text-warning-600 ring-4 ring-warning-100/70 dark:bg-warning-500/10 dark:text-warning-200 dark:ring-warning-500/20">
              <x-menu.icon name="lock" class="h-7 w-7" aria-hidden="true" />
          </span>

          <h1 class="mb-4 font-bold text-gray-800 text-title-sm dark:text-white/90 xl:text-title-md">
              {{ __('games.unpublished.title') }}
          </h1>

          <p class="mb-3 text-base text-gray-700 dark:text-gray-400 sm:text-lg">
              {{ __('games.unpublished.text') }}
          </p>

          <p class="mb-8 text-sm text-gray-500 dark:text-gray-400">
              {{ auth()->check() ? __('games.unpublished.ask_author') : __('games.unpublished.author_hint') }}
          </p>

          <div class="flex flex-col items-center justify-center gap-3 sm:flex-row">
              @if (! auth()->check())
                  <a href="{{ \App\Support\Localization::path('/login') }}"
                      class="inline-flex items-center justify-center gap-2 rounded-lg bg-brand-500 px-5 py-3.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600">
                      <x-menu.icon name="login" class="h-4 w-4" aria-hidden="true" />
                      {{ __('auth.sign_in') }}
                  </a>
              @endif

              <a href="{{ \App\Support\Localization::path('/games') }}"
                  class="inline-flex items-center justify-center gap-2 rounded-lg border border-gray-300 bg-white px-5 py-3.5 text-sm font-medium text-gray-700 shadow-theme-xs hover:bg-gray-50 hover:text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 dark:hover:bg-white/[0.03] dark:hover:text-gray-200">
                  <x-menu.icon name="game" class="h-4 w-4" aria-hidden="true" />
                  {{ __('games.unpublished.browse') }}
              </a>
          </div>
      </div>

      <p class="absolute text-sm text-center text-gray-500 -translate-x-1/2 bottom-6 left-1/2 dark:text-gray-400">
          &copy; {{ $currentYear }} - Edugames.uz
      </p>
  </div>
@endsection
