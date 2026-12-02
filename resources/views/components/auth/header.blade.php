<div {{ $attributes->merge(['class' => 'mx-auto flex w-full items-center justify-between gap-3 py-3 sm:py-4']) }}>
    <a href="{{ \App\Support\Localization::path('/') }}"
        class="inline-flex shrink-0 items-center rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
        <img width="3840" height="769" src="{{ asset('images/logo/logo-b.svg') }}" alt="EduGames.uz"
            class="h-auto w-[clamp(176px,52vw,232px)] dark:hidden" draggable="false" />
        <img width="3840" height="769" src="{{ asset('images/logo/logo-w.svg') }}" alt="EduGames.uz"
            class="hidden h-auto w-[clamp(176px,52vw,232px)] dark:block" draggable="false" />
    </a>

    <x-header.language-dropdown align="right" />
</div>
