@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="list" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ $title }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('legal.archive.changes.description') }}</p>
                </div>
            </div>

            @if ($versions->isEmpty())
                <div class="dashboard-empty-state">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                        <x-menu.icon name="list" class="h-8 w-8" aria-hidden="true" />
                    </div>
                    <h2 class="text-base font-semibold text-gray-800 dark:text-white/90">{{ __('legal.archive.changes.empty_title') }}</h2>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('legal.archive.changes.empty_text') }}</p>
                </div>
            @else
                <div class="dashboard-list">
                    @foreach ($versions as $version)
                        <x-legal.version-card :version="$version" show-document />
                    @endforeach
                </div>
            @endif
        </section>
    </div>
@endsection
