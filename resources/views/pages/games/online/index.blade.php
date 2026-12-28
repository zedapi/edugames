@extends('layouts.app')

@php
    $noticeCode = session('online_game_notice');
    $notice = is_string($noticeCode) ? __('online-game.errors.'.$noticeCode) : '';
@endphp

@section('content')
    <div class="dashboard-page" data-online-entry>
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <x-page-header
                    :title="__('online-game.screens.entry.title')"
                    :description="__('online-game.screens.entry.subtitle')"
                    :back-url="\App\Support\Localization::path('/games')"
                    :back-label="__('games.back_to_games')"
                    whole-description
                />
            </div>

            <div class="dashboard-surface-body">
                <div class="grid gap-6 sm:grid-cols-2">
                    <div>
                        <a
                            href="{{ route('games.online.create', ['locale' => app()->getLocale()]) }}"
                            class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-base font-medium text-white transition hover:bg-brand-600"
                        >{{ __('online-game.screens.entry.create') }}</a>
                    </div>

                    <form method="get" action="{{ route('games.online', ['locale' => app()->getLocale()]) }}" class="space-y-3">
                        <label for="onlineTypedCode" class="block text-base font-medium text-gray-700 dark:text-gray-300">{{ __('online-game.screens.entry.code_label') }}</label>
                        <input
                            id="onlineTypedCode"
                            name="typed_code"
                            type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            required
                            class="ym-disable-keys h-11 w-full rounded-xl border border-gray-300 bg-transparent px-4 text-base text-gray-800 dark:border-gray-700 dark:text-white/90"
                            @if ($notice !== '') aria-invalid="true" aria-describedby="onlineCodeNotice" @endif
                        >
                        @if ($notice !== '')
                            <p id="onlineCodeNotice" role="alert" class="text-base text-error-600 dark:text-error-400">{{ $notice }}</p>
                        @endif
                        <button type="submit" class="inline-flex items-center justify-center gap-2 rounded-xl border border-brand-500 px-4 py-2.5 text-base font-medium text-brand-600 transition hover:bg-brand-50 dark:text-brand-300 dark:hover:bg-brand-500/10">{{ __('online-game.screens.entry.join') }}</button>
                    </form>
                </div>
            </div>
        </section>
    </div>
@endsection
