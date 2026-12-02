@php
    use App\Support\Localization;

    $active = $active ?? 'public';
    $tabBase = 'inline-flex items-center gap-2 rounded-xl border px-4 py-2.5 text-sm font-semibold transition';
    $tabActive = 'border-brand-200 bg-brand-50 text-brand-700 dark:border-brand-500/30 dark:bg-brand-500/10 dark:text-brand-200';
    $tabIdle = 'border-gray-200 bg-white text-gray-600 hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-brand-500/30 dark:hover:text-brand-300';
@endphp

<div class="flex flex-wrap gap-2">
    <button
        type="button"
        class="{{ $tabBase }}"
        @click.prevent="selectTab('public')"
        :class="activeTab === 'public' ? @js($tabActive) : @js($tabIdle)"
        :aria-current="activeTab === 'public' ? 'page' : null"
    >
        <x-menu.icon name="globe" class="h-4 w-4" />
        {{ __('materials.public.tab_public') }}
    </button>
    @auth
        <button
            type="button"
            class="{{ $tabBase }}"
            @click.prevent="selectTab('mine')"
            :class="activeTab === 'mine' ? @js($tabActive) : @js($tabIdle)"
            :aria-current="activeTab === 'mine' ? 'page' : null"
        >
            <x-menu.icon name="copy" class="h-4 w-4" />
            {{ __('materials.public.tab_mine') }}
        </button>
    @endauth
</div>
