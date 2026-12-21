@php
    $isOwn = auth()->check() && (int) $passage->user_id === (int) auth()->id();
    $playsCount = (int) ($playsCount ?? 0);
    $shareUrl = url(route('games.speed-reading.play', ['locale' => $locale, 'passage' => $passage->public_id], false));
    $deleteUrl = route('games.speed-reading.destroy', ['locale' => $locale, 'passage' => $passage->public_id]);
    $isPrivate = ! $passage->isPublic();
    $playUrl = route('games.speed-reading.play', ['locale' => $locale, 'passage' => $passage->public_id]);
    $chipClass = 'inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800';
    $excerpt = \Illuminate\Support\Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $passage->body)), 160);
@endphp

<article
    class="group relative flex h-full flex-col rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30"
    @if ($isOwn)
        x-data="speedReadingPassageCard({
            passageKey: @js($passage->public_id),
            deleteUrl: @js($deleteUrl),
            title: @js($passage->title),
            linkCopiedMessage: @js(__('games.link_copied')),
            copyFailedMessage: @js(__('games.copy_failed')),
        })"
        :class="menuOpen ? 'z-30' : 'z-0'"
        @keydown.escape.stop="closeMenu(true)"
    @endif
>
    <a href="{{ $playUrl }}" class="absolute inset-0 z-0 rounded-[10px]" aria-label="{{ $passage->title }}"></a>

    <div class="pointer-events-none relative z-10">
        <div class="aspect-[16/9] overflow-hidden rounded-t-[10px] border-b border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
            <img
                src="{{ $cardImage }}"
                alt="{{ $passage->title }}"
                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                loading="lazy"
            >
        </div>
    </div>

    @if ($isOwn)
        <div class="absolute right-4 top-4 z-40" x-on:click.outside="closeMenu()">
            <x-games.card-menu-button x-ref="menuTrigger" click="toggleMenu()" controls="menuId" />

            <div
                :id="menuId"
                x-show="menuOpen"
                x-cloak
                role="menu"
                class="absolute right-0 top-14 z-50 w-64 rounded-2xl border border-gray-200 bg-white p-2 shadow-2xl dark:border-gray-700 dark:bg-gray-900"
            >
                <button
                    x-ref="firstMenuItem"
                    type="button"
                    role="menuitem"
                    class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]"
                    @click.stop="copyLink(@js($shareUrl))"
                >
                    <x-menu.icon name="share" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                    {{ __('speed_reading.actions.share') }}
                </button>

                {{-- Visibility is a field of the edit page, which already carries it, so
                     the menu sends the teacher there instead of adding a second writer. --}}
                <a
                    href="{{ route('games.speed-reading.edit', ['locale' => $locale, 'passage' => $passage->public_id]) }}"
                    role="menuitem"
                    class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]"
                >
                    <x-menu.icon name="globe" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                    {{ __('speed_reading.actions.visibility') }}
                </a>

                <button
                    type="button"
                    role="menuitem"
                    class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-error-600 transition hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10"
                    @click.stop="requestDelete()"
                >
                    <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.actions.delete') }}
                </button>
            </div>
        </div>
    @endif

    <div class="pointer-events-none relative z-10 flex flex-1 flex-col p-4">
        <div class="flex items-start justify-between gap-3">
            <h2 lang="{{ $passage->language }}" class="line-clamp-2 min-w-0 break-words text-base font-semibold tracking-tight text-gray-900 dark:text-white/90 sm:text-lg">
                {{ $passage->title }}
            </h2>

            @if ($isPrivate)
                <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700">
                    <x-menu.icon name="lock" class="h-3.5 w-3.5" aria-hidden="true" />
                    {{ __('speed_reading.visibility.private') }}
                </span>
            @elseif ($isOwn)
                <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-[11px] font-semibold text-brand-600 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                    {{ __('speed_reading.list.own_badge') }}
                </span>
            @endif
        </div>

        @if ($excerpt !== '')
            <p lang="{{ $passage->language }}" class="mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $excerpt }}</p>
        @endif

        <div class="mt-3 flex flex-wrap gap-2 text-[11px] font-medium text-gray-500 dark:text-gray-400">
            <span class="{{ $chipClass }}">
                <x-menu.icon name="globe" class="h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                <span class="min-w-0 truncate">{{ $languageNames[$passage->language] ?? strtoupper((string) $passage->language) }}</span>
            </span>

            @php($gradeBadge = $passage->gradeBadge() ?? $passage->grade_label)

            @if ($gradeBadge)
                <span class="{{ $chipClass }}">
                    <x-menu.icon name="layer-group" class="h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                    <span class="min-w-0 truncate">{{ $gradeBadge }}</span>
                </span>
            @endif

            <span class="{{ $chipClass }}">
                <x-menu.icon name="article" class="h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                <span class="min-w-0 truncate">{{ __('speed_reading.list.word_count', ['count' => $passage->word_count]) }}</span>
            </span>

            <span class="{{ $chipClass }}">
                <x-menu.icon name="play-circle" class="h-3.5 w-3.5 shrink-0 text-brand-500" aria-hidden="true" />
                <span class="min-w-0 truncate">{{ \App\Support\PlayCount::label($playsCount) }}</span>
            </span>
        </div>

        <div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
            <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" aria-hidden="true" />
            <span class="min-w-0 truncate">{{ __('games.by_author', ['name' => $passage->authorLabel()]) }}</span>
            <x-verified-badge :user="$passage->owner" />
        </div>

        <div class="pointer-events-auto mt-auto flex flex-col gap-2 pt-4">
            <a
                href="{{ $playUrl }}"
                class="relative z-20 inline-flex h-11 w-full items-center justify-center gap-2 whitespace-nowrap rounded-2xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:-translate-y-0.5 hover:bg-brand-600 hover:shadow-theme-md"
            >
                <x-menu.icon name="play-circle" class="h-4 w-4" aria-hidden="true" />
                {{ __('speed_reading.actions.open') }}
            </a>

            @if ($isOwn)
                <a
                    href="{{ route('games.speed-reading.edit', ['locale' => $locale, 'passage' => $passage->public_id]) }}"
                    class="relative z-20 inline-flex h-11 w-full items-center justify-center gap-2 whitespace-nowrap rounded-2xl border border-gray-200 bg-white/90 px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:-translate-y-0.5 hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30"
                >
                    <x-menu.icon name="edit" class="h-4 w-4" aria-hidden="true" />
                    {{ __('speed_reading.actions.edit') }}
                </a>
            @endif
        </div>
    </div>
</article>
