@props(['locale' => null, 'code' => null])

@php
    $flagUrl = \App\Support\FlagIcon::url(locale: $locale, code: $code);
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex h-5 w-5 overflow-hidden rounded-full ring-1 ring-gray-200 dark:ring-gray-700']) }} aria-hidden="true">
    <img
        src="{{ $flagUrl }}"
        alt=""
        width="20"
        height="20"
        loading="lazy"
        decoding="async"
        class="h-full w-full object-cover"
    >
</span>
