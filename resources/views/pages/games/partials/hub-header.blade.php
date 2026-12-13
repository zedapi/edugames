@php
    use App\Support\Localization;
@endphp

<x-page-header
    :title="$title"
    :description="$description"
    :back-url="Localization::path('/games')"
    :back-label="__('games.back_to_games')"
/>
