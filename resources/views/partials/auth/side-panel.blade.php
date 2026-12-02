<aside class="relative hidden select-none overflow-hidden bg-brand-950 lg:flex lg:h-dvh lg:min-h-0 lg:items-center">
    <div class="absolute inset-0 bg-[radial-gradient(circle_at_top,rgba(70,95,255,0.24),transparent_48%)]"></div>
    <div class="relative z-1 mx-auto flex w-full max-w-2xl flex-col items-center px-8 py-8 text-center lg:-translate-y-8 xl:px-10">
        <div class="w-full overflow-hidden rounded-[10px] border border-white/10 bg-white/[0.06] p-2 shadow-theme-lg">
            <img
                src="{{ asset('images/auth/6376109c-8c3f-5777-9cdf-4bae1906dbca.webp') }}"
                alt="{{ __('auth.aside_image_alt') }}"
                class="aspect-[16/9] max-h-[360px] w-full rounded-lg object-cover"
                loading="lazy"
                decoding="async"
                width="1672"
                height="941"
            >
        </div>

        <a href="{{ \App\Support\Localization::path('/') }}" class="mt-8 inline-flex">
            <img src="{{ asset('images/logo/logo-w.svg') }}" alt="EduGames.uz" class="h-11 w-auto" draggable="false" />
        </a>

        <p class="mt-4 max-w-md text-base leading-7 text-white/75">
            {{ __('home.footer.mission') }}
        </p>
    </div>
</aside>
