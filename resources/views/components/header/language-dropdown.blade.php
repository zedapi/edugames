@props(['align' => 'responsive', 'interfaceOnly' => false])

@php
    use App\Support\Localization;

    $locales = config('localization.enabled');
    $currentLocale = app()->getLocale();
    $currentMeta = $locales[$currentLocale] ?? null;
    $persistUrl = auth()->check()
        ? route('api.me.locale.update', [], false)
        : ($interfaceOnly ? route('api.locale.update', [], false) : null);
@endphp

<div
    class="relative shrink-0"
    x-data="languageDropdown({
        align: @js($align),
        currentLocale: @js($currentLocale),
        persistUrl: @js($persistUrl),
    })"
    @click.away="closeDropdown()"
    @resize.window="repositionIfOpen()"
    @scroll.window="repositionIfOpen()"
>
    <button
        x-ref="trigger"
        class="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-700 transition-colors hover:bg-gray-100 hover:text-gray-800 sm:h-11 sm:w-11 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-gray-800 dark:hover:text-white"
        @click="toggleDropdown()"
        type="button"
        aria-label="{{ __('navigation.change_language') }}"
    >
        <x-header.language-flag :locale="$currentLocale" />
        <span class="sr-only">{{ $currentMeta['native'] ?? strtoupper($currentLocale) }}</span>
    </button>

    <div
        x-ref="panel"
        x-show="dropdownOpen"
        x-transition:enter="transition ease-out duration-100"
        x-transition:enter-start="transform opacity-0 scale-95"
        x-transition:enter-end="transform opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-75"
        x-transition:leave-start="transform opacity-100 scale-100"
        x-transition:leave-end="transform opacity-0 scale-95"
        class="custom-scrollbar fixed z-[100000] w-[min(15rem,calc(100vw-1rem))] max-w-[calc(100vw-1rem)] overflow-y-auto rounded-[10px] border border-gray-200 bg-white p-2 shadow-theme-lg xsm:w-[min(16rem,calc(100vw-1.25rem))] sm:w-44 md:w-48 3xl:w-52 dark:border-gray-800 dark:bg-gray-dark"
        style="display: none;"
        x-bind:style="panelStyle"
    >
        @foreach ($locales as $locale => $meta)
            @php($href = Localization::currentUrlFor($locale))
            <a
                href="{{ $href }}"
                x-bind:href="localeHref(@js($href))"
                class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors hover:bg-gray-100 dark:hover:bg-white/5 {{ $currentLocale === $locale ? 'text-brand-500' : 'text-gray-700 dark:text-gray-400' }}"
                @click="changeLanguage($event, @js($locale), localeHref(@js($href)))"
            >
                <span class="flex min-w-0 items-center gap-3">
                    <x-header.language-flag :locale="$locale" />
                    <span class="truncate">{{ $meta['native'] }}</span>
                </span>
            </a>
        @endforeach
    </div>
</div>
