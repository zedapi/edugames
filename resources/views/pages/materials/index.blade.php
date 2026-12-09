@extends('layouts.app')

@php
    use App\Support\Localization;
    $cards = [
        [
            'href' => Localization::path('/materials/crossword/create'),
            'title' => __('materials.crossword_card_title'),
            'text' => __('materials.crossword_card_text'),
            'cta' => __('materials.open_builder'),
            'icon' => 'edit',
            'image' => asset('images/materials/44a7fd34-6158-5c4d-b0c9-f973de214462.webp'),
            'variant' => 'default',
        ],
        [
            'href' => Localization::path('/materials/worksheet/create'),
            'title' => __('materials.worksheet_card_title'),
            'text' => __('materials.worksheet_card_text'),
            'cta' => __('materials.open_builder'),
            'icon' => 'edit',
            'image' => asset('images/materials/93f7ff3d-9d50-5707-b00c-06be1ac540f0.webp'),
            'variant' => 'default',
        ],
        [
            'href' => Localization::path('/materials/math-crossword/create'),
            'title' => __('materials.math_crossword_card_title'),
            'text' => __('materials.math_crossword_card_text'),
            'cta' => __('materials.open_builder'),
            'icon' => 'edit',
            'image' => asset('images/materials/ede216ee-29dd-5166-8e4a-19b178cca2c7.webp'),
            'variant' => 'default',
        ],
        [
            'href' => Localization::path('/materials/topic/create'),
            'title' => __('materials.topic_card_title'),
            'text' => __('materials.topic_card_text'),
            'cta' => __('materials.open_builder'),
            'icon' => 'edit',
            'image' => asset('images/materials/3acdbf63-7b09-5c5b-8560-ec66e399a760.webp'),
            'variant' => 'default',
        ],
        [
            'href' => Localization::path('/materials/presentation/create'),
            'title' => __('materials.presentation_card_title'),
            'text' => __('materials.presentation_card_text'),
            'cta' => __('materials.open_builder'),
            'icon' => 'edit',
            'image' => asset('images/materials/presentation-card.webp'),
            'variant' => 'default',
        ],
        [
            'href' => Localization::path('/materials/saved'),
            'title' => __('materials.saved_card_title'),
            'text' => __('materials.saved_card_text'),
            'cta' => __('materials.open_saved'),
            'icon' => 'eye',
            'image' => asset('images/materials/dc5949d8-17de-5b36-8e98-a686f2af9625.webp'),
            'variant' => 'saved',
        ],
    ];
@endphp

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon">
                            <x-menu.icon name="book-open" class="h-6 w-6" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('materials.title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ __('materials.subtitle') }}</p>
                </div>
            </div>

            <div class="dashboard-surface-body">
                <div class="material-hub-grid">
                    @foreach ($cards as $card)
                        <article class="material-hub-card {{ $card['variant'] === 'saved' ? 'material-hub-card--saved' : '' }}">
                            <a href="{{ $card['href'] }}" class="material-hub-card-link" aria-label="{{ $card['title'] }}"></a>
                            <div class="material-hub-card-media">
                                <img src="{{ $card['image'] }}" alt="{{ $card['title'] }}" loading="lazy">
                            </div>
                            <div class="material-hub-card-content">
                                <div class="material-hub-card-body">
                                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $card['title'] }}</h2>
                                    <p class="text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $card['text'] }}</p>
                                </div>
                                <span class="material-hub-card-cta">
                                    <x-menu.icon :name="$card['icon']" class="h-4 w-4" />
                                    {{ $card['cta'] }}
                                </span>
                            </div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>
    </div>
@endsection
