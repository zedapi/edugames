@php
    $join = static fn (string $key): string => __('online-game.screens.join.'.$key);
@endphp

<section data-view="join" class="og-join" data-part="private" hidden>
    <x-games.play-topbar>
        <x-slot:start>
            <a href="{{ route('games.online', ['locale' => app()->getLocale()]) }}" class="game-play-topbar__action" data-join-back data-t-label="screens.join.back" aria-label="{{ $join('back') }}">
                <x-menu.icon name="chevron-left" aria-hidden="true" />
            </a>
        </x-slot:start>
    </x-games.play-topbar>

    <div class="og-join__stage">
        <div class="og-join__card" data-join-card>
            <div class="og-join__art">
                <x-online-game.arena :live="false" :text="__('online-game.screens.entry.art')" />
            </div>

            <div class="og-join__body">
                <div class="og-join__wait" data-join-wait>
                    <p class="sr-only" role="status" data-t="screens.join.checking">{{ $join('checking') }}</p>
                    <span class="og-join__bone" aria-hidden="true"></span>
                    <span class="og-join__bone" aria-hidden="true"></span>
                    <span class="og-join__bone og-join__bone--button" aria-hidden="true"></span>
                </div>

                <h2 class="og-join__title" tabindex="-1" data-join-title hidden></h2>
                <p class="og-join__text" data-join-match hidden></p>
                <p class="og-join__text" data-join-note hidden></p>

                <form class="og-join__form" data-join-form novalidate hidden>
                    <label class="og-join__label" for="onlineJoinName" data-t="screens.join.name">{{ $join('name') }}</label>
                    <input id="onlineJoinName" type="text" class="og-join__field ym-disable-keys" maxlength="32" autocomplete="off">
                    <p class="og-join__error" role="alert" data-join-error hidden></p>
                    <button type="submit" class="og-button og-button--solid">
                        <x-menu.icon name="login" class="h-5 w-5" aria-hidden="true" />
                        <span data-t="screens.join.join">{{ $join('join') }}</span>
                    </button>
                </form>

                <form class="og-join__form" data-join-code novalidate hidden>
                    <label class="og-join__label" for="onlineJoinCode" data-t="screens.join.other_code">{{ $join('other_code') }}</label>
                    <input id="onlineJoinCode" type="text" inputmode="numeric" class="og-join__field ym-disable-keys" autocomplete="off" placeholder="000000">
                    <p class="og-join__error" role="alert" data-join-code-error hidden></p>
                    <button type="submit" class="og-button og-button--outline">
                        <x-menu.icon name="login" class="h-5 w-5" aria-hidden="true" />
                        <span data-t="screens.entry.join">{{ __('online-game.screens.entry.join') }}</span>
                    </button>
                </form>

                <button type="button" class="og-button og-button--solid" data-join-primary data-press hidden></button>
                <button type="button" class="og-button og-button--quiet" data-join-secondary data-press hidden></button>
                <p class="og-join__text" data-join-visitor hidden></p>
            </div>
        </div>
    </div>
</section>
