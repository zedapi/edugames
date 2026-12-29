@php
    $lobby = static fn (string $key): string => __('online-game.screens.lobby.'.$key);
@endphp

<section data-view="lobby" class="og-lobby" hidden>
    <x-games.play-topbar>
        <x-slot:start>
            <button type="button" class="game-play-topbar__action" data-lobby-leave data-t-label="screens.lobby.leave" aria-label="{{ $lobby('leave') }}">
                <x-menu.icon name="chevron-left" aria-hidden="true" />
            </button>
        </x-slot:start>
    </x-games.play-topbar>

    <div class="og-lobby__stage">
        <div class="og-lobby__media">
            <div class="og-lobby__qr" data-qr-inline hidden>
                <canvas data-qr-canvas role="img" data-t-label="screens.lobby.qr_alt" aria-label="{{ $lobby('qr_alt') }}"></canvas>
                <p data-qr-line data-t="screens.lobby.qr_hint">{{ $lobby('qr_hint') }}</p>
            </div>
            <div class="og-lobby__art">
                <x-online-game.arena :live="false" :text="__('online-game.screens.entry.art')" />
            </div>
        </div>

        <div class="og-lobby__card">
            <div class="og-lobby__head" data-lobby-head>
                <h2 class="og-lobby__title" id="ogLobbyTitle" tabindex="-1" data-lobby-title></h2>
                <p class="og-lobby__match" data-lobby-match></p>

                <div class="og-lobby__codes" data-lobby-codes hidden>
                    <span class="og-lobby__label" data-t="screens.lobby.code">{{ $lobby('code') }}</span>
                    <strong class="og-lobby__code" data-lobby-code aria-hidden="true"></strong>
                    <span class="sr-only" data-lobby-code-spoken></span>
                </div>

                <p class="og-lobby__time" data-lobby-time hidden></p>
            </div>

            <p class="og-lobby__offline" id="ogLobbyOffline" data-lobby-offline hidden></p>
            <div class="og-lobby__main" data-lobby-main-box>
                <button type="button" class="og-button og-button--solid" data-lobby-main aria-describedby="ogLobbyTitle">
                    <x-menu.icon name="paper-airplane" class="h-5 w-5" aria-hidden="true" data-main-icon="send" />
                    <x-menu.icon name="play" class="h-5 w-5" aria-hidden="true" data-main-icon="start" />
                    <span data-lobby-main-label></span>
                </button>
            </div>

            <div class="og-share" data-lobby-share>
                <a class="og-button og-button--outline" data-share-telegram data-press target="_blank" rel="noopener" href="#">
                    <x-menu.icon name="telegram" class="h-5 w-5" aria-hidden="true" />
                    <span>Telegram</span>
                </a>
                <button type="button" class="og-button og-button--outline og-share__qr" data-share-qr>
                    <x-menu.icon name="qr-code" class="h-5 w-5" aria-hidden="true" />
                    <span data-t="screens.lobby.qr">{{ $lobby('qr') }}</span>
                </button>
                <button type="button" class="og-button og-button--outline og-share__copy" data-share-copy>
                    <x-menu.icon name="copy" class="h-5 w-5" aria-hidden="true" data-copy-icon="idle" />
                    <x-menu.icon name="check" class="h-5 w-5" aria-hidden="true" data-copy-icon="done" />
                    <span data-copy-label></span>
                </button>
            </div>

            <p class="og-lobby__hint" data-lobby-hint data-t="screens.lobby.leave_app">{{ $lobby('leave_app') }}</p>
            <p class="og-lobby__rule" data-lobby-rule data-t="screens.lobby.rule" hidden>{{ $lobby('rule') }}</p>
            <p class="og-lobby__rule" data-lobby-goal hidden></p>
            <p class="og-lobby__rule" data-lobby-unlisted data-t="screens.lobby.listed_full" hidden>{{ $lobby('listed_full') }}</p>
        </div>

        <ul class="og-seats">
            @foreach (['host', 'guest'] as $side)
                <li class="og-seat og-seat--{{ $side }}" data-seat="{{ $side }}">
                    <span class="og-seat__mark" aria-hidden="true"><x-menu.icon name="user" class="h-5 w-5" /></span>
                    <span class="og-seat__body">
                        <strong class="og-seat__name" data-seat-name></strong>
                        <span class="og-seat__role" data-seat-role></span>
                        <span class="og-seat__away" data-seat-away hidden></span>
                    </span>
                    @if ($side === 'guest')
                        <button type="button" class="og-button og-button--quiet og-seat__kick" data-lobby-kick hidden>
                            <x-menu.icon name="user-minus" class="h-5 w-5" aria-hidden="true" />
                            <span data-t="screens.lobby.kick">{{ $lobby('kick') }}</span>
                        </button>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    <div class="og-dialog" data-qr-dialog hidden>
        <div class="og-dialog__backdrop" data-qr-close aria-hidden="true"></div>
        <div class="og-dialog__panel og-qr" role="dialog" aria-modal="true" aria-labelledby="ogQrTitle" tabindex="-1" data-qr-panel>
            <h2 class="og-dialog__title" id="ogQrTitle" data-t="screens.lobby.qr">{{ $lobby('qr') }}</h2>
            <canvas data-qr-canvas role="img" data-t-label="screens.lobby.qr_alt" aria-label="{{ $lobby('qr_alt') }}"></canvas>
            <p class="og-dialog__text" data-qr-line data-t="screens.lobby.qr_hint">{{ $lobby('qr_hint') }}</p>
            <div class="og-dialog__actions">
                <button type="button" class="og-dialog__cancel" data-qr-close data-t="screens.lobby.close">{{ $lobby('close') }}</button>
            </div>
        </div>
    </div>
</section>
