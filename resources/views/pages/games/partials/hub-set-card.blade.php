@php
    use App\Support\Localization;

    $countTransKey = $countTransKey ?? 'games.questions_count';
    $requiresAuthToPlay = $requiresAuthToPlay ?? true;
    $launchAttribute = $launchAttribute ?? null;

    $playsCount = (int) ($set->display_plays_count ?? $set->plays_count ?? 0);
    $playsLabel = \App\Support\PlayCount::label($playsCount);
    $countLabel = trans_choice($countTransKey, (int) $set->items_count, ['count' => (int) $set->items_count]);
    $subjectLabel = $set->subject?->localizedName() ?: (data_get($set->config, 'subject_fallback') === 'other' ? __('games.other_subject') : null);
    $canManage = auth()->check() && (int) $set->owner_id === (int) auth()->id();
    $frozen = $canManage && app(\App\Services\Games\ContentFreeze::class)->frozen(auth()->user(), $set);
    $canPlayDirectly = ! $requiresAuthToPlay || auth()->check();
    $playHref = $canPlayDirectly
        ? route($playRouteName, ['locale' => Localization::contentSetLocale($set), 'contentSet' => $set])
        : Localization::path('/login');
    $playLabel = $canPlayDirectly ? $playText : __('auth.sign_in');
    $shareUrl = url(Localization::path('/games/'.$set->uuid, Localization::contentSetLocale($set)));
    $visibilityUrl = route('games.visibility.update', ['locale' => app()->getLocale(), 'contentSet' => $set]);
    $cardPublicMin = app(\App\Services\Games\GameContentService::class)->publicMinItems((string) $gameKey);
    $createdLabel = optional($set->created_at)->format('d.m.Y');
@endphp

<article
    class="group relative flex h-full cursor-pointer flex-col overflow-visible rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30"
    x-data="{
        ...gameHubSetCard({
            visibility: @js($set->visibility),
            setKey: @js($set->uuid),
            activeTab: @js($panelScope),
            itemsCount: {{ (int) $set->items_count }},
            publicMinItems: {{ $cardPublicMin }},
            linkCopiedMessage: @js(__('games.link_copied')),
            copyFailedMessage: @js(__('games.copy_failed')),
            visibilityUpdatedMessage: @js(__('games.messages.visibility_updated')),
            publicRequiresMinMessage: @js(__('games.public_requires_min', ['min' => $cardPublicMin])),
        }),
        menuId: '{{ $gameKey }}-{{ $panelScope }}-card-menu-{{ $set->uuid }}',
        openMenu() {
            this.menuOpen = true;
            this.$nextTick(() => this.$refs.firstMenuItem?.focus());
        },
        closeMenu(restoreFocus = false) {
            this.menuOpen = false;

            if (restoreFocus) {
                this.$nextTick(() => this.$refs.menuTrigger?.focus());
            }
        },
        toggleMenu() {
            if (this.menuOpen) {
                this.closeMenu(true);
                return;
            }

            this.openMenu();
        },
    }"
    :class="menuOpen ? 'z-30' : 'z-0'"
    @hub-set-visibility.window="syncVisibility($event.detail)"
    @keydown.escape.stop="closeMenu(true)"
>
    <a
        href="{{ Localization::path('/games/'.$set->uuid, Localization::contentSetLocale($set)) }}"
        class="absolute inset-0 z-0 rounded-[10px]"
        aria-label="{{ $set->title }}"
    ></a>

    <div class="relative z-10 pointer-events-none">
        <div class="aspect-[16/9] overflow-hidden rounded-t-[10px] border-b border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
            <img
                src="{{ $set->game_card_image_url }}"
                alt="{{ $set->title }}"
                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                loading="lazy"
            >
        </div>
    </div>

    @if ($canManage)
        <div class="absolute right-4 top-4 z-40" x-on:click.outside="closeMenu()">
            <x-games.card-menu-button x-ref="menuTrigger" click="toggleMenu()" controls="menuId" />

            <div
                :id="menuId"
                x-show="menuOpen"
                x-cloak
                role="menu"
                class="absolute right-0 top-14 z-50 w-72 rounded-2xl border border-gray-200 bg-white p-2 shadow-2xl dark:border-gray-700 dark:bg-gray-900"
            >
                <button x-ref="firstMenuItem" type="button" role="menuitem" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]" @click.stop="if (visibility === 'private') { $dispatch('open-private-share', { key: @js($set->uuid), url: @js($shareUrl), action: @js($visibilityUrl), belowMinimum: isBelowPublicMinimum(), minMessage: @js(__('games.public_requires_min', ['min' => $cardPublicMin])) }); closeMenu(); } else { copyLink(@js($shareUrl)); }">
                    <x-menu.icon name="share" class="h-4 w-4 text-brand-500" />
                    {{ __('games.share_set') }}
                </button>
                <button
                    type="button"
                    role="menuitem"
                    class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:opacity-60 dark:text-gray-200 dark:hover:bg-white/[0.04]"
                    @click.stop="changeVisibility(visibility === 'public' ? 'private' : 'public', @js($visibilityUrl))"
                    :disabled="toggling"
                >
                    <x-menu.icon name="globe" class="h-4 w-4 text-brand-500" />
                    <span x-text="visibility === 'public' ? @js(__('games.make_private')) : @js(__('games.make_public'))"></span>
                </button>
                @if ($frozen)
                    @include('pages.games.partials.frozen-set-actions')
                @else
                <a href="{{ Localization::path('/games/'.$set->uuid.'/edit') }}" role="menuitem" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]">
                    <x-menu.icon name="edit" class="h-4 w-4 text-brand-500" />
                    {{ __('games.edit_set') }}
                </a>
                <button
                    type="button"
                    role="menuitem"
                    class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]"
                    @click.stop="$dispatch('open-edit-meta', { action: @js(route('games.meta.update', ['locale' => app()->getLocale(), 'contentSet' => $set])), title: @js($set->title), description: @js((string) $set->description) }); closeMenu();"
                >
                    <x-menu.icon name="info" class="h-4 w-4 text-brand-500" />
                    {{ __('games.card_edit.action') }}
                </button>
                @endif
                <button
                    type="button"
                    role="menuitem"
                    class="mt-1 flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-error-600 transition hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10"
                    @click.stop="$dispatch('open-delete', { action: @js(route('games.destroy', ['locale' => app()->getLocale(), 'contentSet' => $set])), title: @js($set->title) }); closeMenu();"
                >
                    <x-menu.icon name="trash-can" class="h-4 w-4" />
                    {{ __('games.delete_set') }}
                </button>
                <div class="mt-1 rounded-xl bg-gray-50 px-3 py-3 text-xs text-gray-500 dark:bg-white/[0.04] dark:text-gray-400">
                    <div class="flex items-center gap-2">
                        <x-menu.icon name="calendar" class="h-3.5 w-3.5 text-brand-500" />
                        {{ __('games.created_at_label', ['date' => $createdLabel]) }}
                    </div>
                    <div class="mt-1 flex items-center gap-2">
                        <x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />
                        {{ $countLabel }}
                    </div>
                    <div class="mt-1 flex items-center gap-2">
                        <x-menu.icon name="play-circle" class="h-3.5 w-3.5 text-brand-500" />
                        {{ $playsLabel }}
                    </div>
                </div>
            </div>
        </div>
    @endif

    <div class="relative z-10 flex flex-1 flex-col p-4 pointer-events-none">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h2 class="line-clamp-2 text-base font-semibold tracking-tight text-gray-900 dark:text-white/90 sm:text-lg">{{ $set->title }}</h2>
                @if (filled($set->description))
                    <p class="mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $set->description }}</p>
                @endif
            </div>
            {{-- `display:none` inline, not a `hidden` class: Tailwind emits `.inline-flex`
                 after `.hidden`, so the class would lose and the badge would show. --}}
            <span
                x-show="visibility !== 'public'"
                @if ($set->visibility === \App\Services\Games\GameContentService::VISIBILITY_PUBLIC) style="display: none;" @endif
                class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700"
            >
                <x-menu.icon name="lock" class="h-3.5 w-3.5" aria-hidden="true" />
                {{-- Seeded only where it is true: a public card's HTML must not say
                     "private" to a reader that never runs the script. --}}
                <span x-text="@js(__('games.private_label'))">@if ($set->visibility !== \App\Services\Games\GameContentService::VISIBILITY_PUBLIC){{ __('games.private_label') }}@endif</span>
            </span>
        </div>

        <div class="mt-3 flex flex-wrap gap-2 text-[11px] font-medium text-gray-500 dark:text-gray-400">
            @if ($frozen)
                @include('pages.games.partials.frozen-set-badge')
            @endif
            @if (! empty($gameTypeLabel))
                <span data-chip class="inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                    <x-menu.icon name="game" class="h-3.5 w-3.5 shrink-0" />
                    <span class="min-w-0 truncate">{{ $gameTypeLabel }}</span>
                </span>
            @endif
            <span data-chip class="inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                <x-menu.icon name="article" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                <span class="min-w-0 truncate">{{ $countLabel }}</span>
            </span>
            <span data-chip class="inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                <x-menu.icon name="play-circle" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                <span class="min-w-0 truncate">{{ $playsLabel }}</span>
            </span>
            @if ($gradeBadge = $set->gradeBadge())
                <span data-chip class="inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                    <x-menu.icon name="layer-group" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                    <span class="min-w-0 truncate"><x-games.grade-badge-text :set="$set" /></span>
                </span>
            @endif
            @if ($subjectLabel)
                <span data-chip class="inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                    <x-menu.icon name="book-open" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                    <span class="min-w-0 truncate">{{ $subjectLabel }}</span>
                </span>
            @endif
            <span data-chip class="inline-flex max-w-full shrink-0 items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                <x-menu.icon name="sparkles" class="h-3.5 w-3.5 shrink-0 text-brand-500" />
                <span class="min-w-0 truncate">{{ strtoupper((string) $set->language) }}</span>
            </span>
        </div>

        <div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
            <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" />
            <span class="min-w-0 truncate">{{ __('games.by_author', ['name' => $set->authorLabel()]) }}</span>
            <x-verified-badge :user="$set->owner" />
        </div>

        <div class="mt-auto flex flex-col gap-2 pt-4 pointer-events-auto">
            <a
                href="{{ $playHref }}"
                @if ($launchAttribute && auth()->check()) data-{{ $launchAttribute }} @endif
                class="relative z-20 inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:-translate-y-0.5 hover:bg-brand-600 hover:shadow-theme-md"
            >
                <x-menu.icon name="play-circle" class="h-4 w-4" />
                {{ $playLabel }}
            </a>
            <a
                href="{{ Localization::path('/games/'.$set->uuid, Localization::contentSetLocale($set)) }}"
                class="inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl border border-gray-200 bg-white/90 px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:-translate-y-0.5 hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30"
            >
                <x-menu.icon name="question-circle" class="h-4 w-4" />
                {{ __('games.view_questions') }}
            </a>
        </div>
    </div>
</article>
