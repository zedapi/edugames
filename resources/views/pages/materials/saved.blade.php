@extends('layouts.app')

@php
    use App\Support\Localization;
@endphp

@section('content')
    <div class="dashboard-page">
        <section
            x-data="materialsTabbedPage({
                initialTab: 'mine',
                routes: {
                    public: @js(Localization::path('/materials/public')),
                    mine: @js(Localization::path('/materials/saved')),
                },
                labels: {
                    public: {
                        title: @js(__('materials.public.title')),
                        subtitle: @js(__('materials.public.subtitle')),
                    },
                    mine: {
                        title: @js(__('materials.saved_title')),
                        subtitle: @js(__('materials.saved_subtitle')),
                    },
                },
            })"
            class="dashboard-surface dashboard-surface--viewport materials-saved-shell"
        >
            <div class="dashboard-surface-header block">
                <div class="dashboard-header-bar">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <a x-show="activeTab === 'mine'" href="{{ Localization::path('/materials') }}" class="materials-saved-back inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-4 focus:ring-brand-500/15 dark:border-gray-700 dark:text-gray-200" aria-label="{{ __('materials.back') }}">
                                <x-menu.icon name="chevron-left" class="h-5 w-5" aria-hidden="true" />
                            </a>
                            <span class="dashboard-page-icon" x-show="activeTab === 'public'" x-cloak>
                                <x-menu.icon name="globe" class="h-6 w-6" aria-hidden="true" />
                            </span>
                            <span class="dashboard-page-icon" x-show="activeTab === 'mine'">
                                <x-menu.icon name="copy" class="h-6 w-6" aria-hidden="true" />
                            </span>
                            <div class="dashboard-page-copy materials-saved-copy">
                                <h1 class="dashboard-page-title" x-text="activeLabel('title')">{{ __('materials.saved_title') }}</h1>
                            </div>
                        </div>
                        <p class="dashboard-page-subtitle" x-text="activeLabel('subtitle')">{{ __('materials.saved_subtitle') }}</p>
                    </div>
                    @include('partials.materials-tabs', ['active' => 'mine'])
                </div>
            </div>

            <div x-ref="panel" data-materials-panel-host @click="handlePanelClick($event)">
                @include('pages.materials.partials.saved-panel')
            </div>
        </section>
    </div>
@endsection
