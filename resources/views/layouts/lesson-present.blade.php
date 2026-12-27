<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="lesson-page">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('partials.seo')
    @vite(['resources/css/lessons.css', 'resources/js/lessons/present.js'])
    @include('partials.analytics-head')
</head>

<body>
    @include('partials.analytics-noscript')
    @yield('content')
    @include('partials.cookie-consent')
</body>

</html>
