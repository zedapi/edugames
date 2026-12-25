{{--
    Applies the teacher's chosen game background before first paint, exactly like
    `partials.theme-boot` applies the theme, so there is no flash of the default
    background on navigation. Kept inline (no bundle import) because it must run
    ahead of the game's stylesheet.

    The choice is global to the user (one key, every game) and lives in
    `edugames:game:background`. The identifier is validated against the config
    allowlist here and only ever set as a `data-game-bg` attribute value — it is
    never interpolated into CSS, so an unknown value simply matches no rule and
    falls back to plain. The curated CSS below is compiled from trusted config.

    Params:
      $scope  'page'    - standalone full-bleed game pages (own <html>); the
                          backdrop fills the viewport and <body> goes transparent.
              'surface' - dashboard-shell pages (layouts.app); the backdrop is
                          scoped to a `.game-bg-surface` container so it never
                          bleeds behind the sidebar, header or bottom nav.
--}}
@php
    use App\Support\GameBackground;

    $bgScope = ($scope ?? 'page') === 'surface' ? 'surface' : 'page';
    $bgOptions = GameBackground::options();
    $bgIds = GameBackground::ids();
    $bgDefault = GameBackground::default();
@endphp
<style nonce="{{ $cspNonce }}">
    /* Full-bleed backdrop for standalone game pages. Both layers sit behind the
       page content (negative z-index) with the wash painted over the image. */
    html[data-game-bg-scope="page"][data-game-bg-active],
    html[data-game-bg-scope="page"][data-game-bg-active] body {
        background: transparent;
    }

    html[data-game-bg-scope="page"][data-game-bg-active]::before {
        content: "";
        position: fixed;
        inset: 0;
        z-index: -2;
        background-image: var(--game-bg-image, none);
        background-size: cover;
        background-position: var(--game-bg-position, center);
        background-repeat: no-repeat;
    }

    html[data-game-bg-scope="page"][data-game-bg-active]::after {
        content: "";
        position: fixed;
        inset: 0;
        z-index: -1;
        background: var(--game-bg-wash, transparent);
    }

    /* Scoped backdrop for dashboard-shell pages: painted as the game container's
       own layered background so it stays inside the game (never behind the
       sidebar, header or bottom nav) without creating a stacking context — a
       `::before` + `isolation` layer would trap the game's own fixed bars (e.g.
       grouping's submit bar) below the mobile bottom nav. The wash is expressed
       as a one-colour gradient so it can sit as a layer over the image. */
    html[data-game-bg-scope="surface"][data-game-bg-active] .game-bg-surface {
        background-image:
            linear-gradient(var(--game-bg-wash, transparent), var(--game-bg-wash, transparent)),
            var(--game-bg-image, none);
        background-size: cover, cover;
        background-position: var(--game-bg-position, center), var(--game-bg-position, center);
        background-repeat: no-repeat, no-repeat;
    }

    /* A game that fullscreens its own element moves it into the browser's top layer,
       where neither the page-level `html::before` backdrop nor the scoped surface can
       reach it, and the game's own opaque `:fullscreen` fill then covers the choice.
       The backdrop is repainted on whatever element went fullscreen, as the same two
       layers. Games that fullscreen `<html>` itself keep the rules above: `:fullscreen`
       needs a descendant, so those are not matched here. The `-webkit-` form is a
       separate rule because one unknown selector would void the whole list. */
    html[data-game-bg-active] :fullscreen {
        background-image:
            linear-gradient(var(--game-bg-wash, transparent), var(--game-bg-wash, transparent)),
            var(--game-bg-image, none);
        background-size: cover, cover;
        background-position: var(--game-bg-position, center), var(--game-bg-position, center);
        background-repeat: no-repeat, no-repeat;
    }

    html[data-game-bg-active] :-webkit-full-screen {
        background-image:
            linear-gradient(var(--game-bg-wash, transparent), var(--game-bg-wash, transparent)),
            var(--game-bg-image, none);
        background-size: cover, cover;
        background-position: var(--game-bg-position, center), var(--game-bg-position, center);
        background-repeat: no-repeat, no-repeat;
    }

    html[data-game-bg-active] :fullscreen::backdrop {
        background: transparent;
    }

    @foreach ($bgOptions as $bgId => $bgOption)
        @php
            $bgType = $bgOption['type'] ?? 'plain';
        @endphp
        @continue($bgType === 'plain')
        @php
            $imgUrl = null;
            if ($bgType === 'image') {
                $imgUrl = "url('".addcslashes(asset($bgOption['image']), "'\\")."')";
                $light = $imgUrl;
                $dark = $imgUrl;
            } else {
                $light = $bgOption['light'] ?? 'none';
                $dark = $bgOption['dark'] ?? ($bgOption['light'] ?? 'none');
            }
            $washLight = (float) ($bgOption['wash_light'] ?? 0.3);
            $washDark = (float) ($bgOption['wash_dark'] ?? 0.45);
            $position = $bgOption['position'] ?? 'center';
        @endphp
    html[data-game-bg="{{ $bgId }}"] {
        --game-bg-image: {!! $light !!};
        --game-bg-wash: rgba(255, 255, 255, {{ $washLight }});
        --game-bg-position: {{ $position }};
    }

    html.dark[data-game-bg="{{ $bgId }}"] {
        --game-bg-image: {!! $dark !!};
        --game-bg-wash: rgba(15, 23, 42, {{ $washDark }});
    }

    @endforeach

    /* Accessibility fallback: a high-contrast request drops every curated
       backdrop to plain. Reduced-motion is handled the same way in the boot
       script (our backgrounds are static, but the preference still wins). */
    @media (prefers-contrast: more) {
        html::before,
        html::after,
        .game-bg-surface::before,
        .game-bg-surface::after {
            display: none !important;
        }
    }

    /* Self-contained picker, so it looks and reads the same on every game
       regardless of that game's own CSS framework. Selectors are scoped under
       `.game-bg-picker` so host rules like `.gg-actions button` (element +
       class) cannot override the controls. Dark theme keys on the `.dark`
       class the games set before first paint; the light default is always
       legible where a game carries no theme class. */
    .game-bg-picker {
        position: relative;
        display: inline-flex;
    }

    .game-bg-picker .game-bg-trigger {
        /* Size and radius default to a neutral square but each game sets these
           (via the picker's size/radius params, or --game-bg-trigger-* in its
           own CSS where the control size is responsive) so the trigger matches
           that game's other control buttons. */
        width: var(--game-bg-trigger-size, 38px);
        height: var(--game-bg-trigger-size, 38px);
        flex: none;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 0;
        border-radius: var(--game-bg-trigger-radius, 12px);
        border: 1px solid rgba(15, 23, 42, 0.12);
        background: rgba(255, 255, 255, 0.9);
        color: #334155;
        box-shadow: 0 1px 2px rgba(16, 24, 40, 0.06);
        -webkit-backdrop-filter: blur(10px);
        backdrop-filter: blur(10px);
        cursor: pointer;
        transition: background-color 0.18s ease, color 0.18s ease, border-color 0.18s ease;
    }

    .game-bg-picker .game-bg-trigger:hover {
        color: #465fff;
        border-color: rgba(70, 95, 255, 0.3);
    }

    .game-bg-picker .game-bg-trigger[aria-expanded="true"] {
        color: #465fff;
        border-color: rgba(70, 95, 255, 0.3);
        background: rgba(70, 95, 255, 0.1);
    }

    .game-bg-picker svg {
        width: 20px;
        height: 20px;
    }

    .game-bg-picker .game-bg-panel {
        position: absolute;
        z-index: 200;
        width: min(232px, calc(100vw - 24px));
        max-height: min(70dvh, 460px);
        overflow-y: auto;
        overscroll-behavior: contain;
        padding: 12px;
        border-radius: 16px;
        border: 1px solid rgba(15, 23, 42, 0.1);
        background: #ffffff;
        color: #101828;
        box-shadow: 0 18px 40px rgba(15, 23, 42, 0.18);
    }

    /* Anchor away from the nearest screen edge: down-pickers live in the games'
       top-right control clusters (open below, aligned right); up-pickers live in
       the bottom-left clusters (open above, aligned left). */
    .game-bg-picker--down .game-bg-panel {
        top: calc(100% + 8px);
        right: 0;
        left: auto;
    }

    .game-bg-picker--up .game-bg-panel {
        bottom: calc(100% + 8px);
        inset-inline-start: 0;
        inset-inline-end: auto;
    }

    .game-bg-picker .game-bg-panel[hidden] {
        display: none;
    }

    /* Phones: the panel is anchored to a trigger that sits in a corner cluster, so
       an absolutely positioned 232px box runs off the opposite screen edge. Below
       this width it becomes a viewport-wide sheet pinned inside the safe area
       instead, on the same side the picker already opens toward. */
    @media (max-width: 640px) {
        .game-bg-picker .game-bg-panel {
            position: fixed;
            left: max(10px, env(safe-area-inset-left));
            right: max(10px, env(safe-area-inset-right));
            width: auto;
            max-height: min(58dvh, 420px);
            overflow-y: auto;
            overscroll-behavior: contain;
        }

        .game-bg-picker--up .game-bg-panel {
            top: auto;
            bottom: calc(var(--game-bg-sheet-offset, 76px) + env(safe-area-inset-bottom));
        }

        .game-bg-picker--down .game-bg-panel {
            bottom: auto;
            top: calc(var(--game-bg-sheet-offset, 76px) + env(safe-area-inset-top));
        }

        /* Scoped so the later unscoped two-column base rule cannot win on equal specificity. */
        .game-bg-picker .game-bg-swatches {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
    }

    .game-bg-panel__title {
        margin: 0 0 10px;
        font-size: 0.8rem;
        font-weight: 700;
        color: #475467;
    }

    .game-bg-swatches {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }

    .game-bg-picker .game-bg-swatch {
        position: relative;
        width: auto;
        height: auto;
        min-height: 0;
        display: grid;
        gap: 6px;
        padding: 6px;
        border-radius: 12px;
        border: 1px solid rgba(15, 23, 42, 0.1);
        background: rgba(255, 255, 255, 0.6);
        cursor: pointer;
        text-align: left;
        font: inherit;
        color: inherit;
        box-shadow: none;
        transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }

    .game-bg-picker .game-bg-swatch:hover {
        border-color: rgba(70, 95, 255, 0.4);
    }

    .game-bg-picker .game-bg-swatch.is-selected {
        border-color: #465fff;
        box-shadow: 0 0 0 2px rgba(70, 95, 255, 0.25);
    }

    .game-bg-swatch__preview {
        display: block;
        height: 40px;
        border-radius: 8px;
        border: 1px solid rgba(15, 23, 42, 0.08);
        background: var(--swatch, #f2f4f7);
        background-size: cover;
        background-position: center;
    }

    .game-bg-swatch[data-game-bg-value="plain"] .game-bg-swatch__preview {
        background:
            linear-gradient(135deg, transparent 46%, rgba(240, 68, 56, 0.5) 46%, rgba(240, 68, 56, 0.5) 54%, transparent 54%),
            #ffffff;
    }

    .game-bg-swatch__label {
        font-size: 0.74rem;
        font-weight: 600;
        color: #344054;
    }

    .game-bg-swatch__check {
        position: absolute;
        top: 10px;
        right: 10px;
        width: 18px;
        height: 18px;
        border-radius: 999px;
        align-items: center;
        justify-content: center;
        background: #465fff;
        color: #ffffff;
        display: none;
    }

    .game-bg-picker .game-bg-swatch__check svg {
        width: 12px;
        height: 12px;
    }

    .game-bg-picker .game-bg-swatch.is-selected .game-bg-swatch__check {
        display: inline-flex;
    }

    html.dark .game-bg-picker .game-bg-trigger {
        background: rgba(15, 27, 48, 0.92);
        border-color: rgba(148, 163, 184, 0.2);
        color: #cbd5e1;
    }

    html.dark .game-bg-picker .game-bg-trigger:hover,
    html.dark .game-bg-picker .game-bg-trigger[aria-expanded="true"] {
        color: #93b4ff;
        border-color: rgba(117, 146, 255, 0.4);
        background: rgba(117, 146, 255, 0.14);
    }

    html.dark .game-bg-picker .game-bg-panel {
        background: #0f1b30;
        color: #eef5ff;
        border-color: rgba(148, 163, 184, 0.18);
        box-shadow: 0 18px 40px rgba(0, 0, 0, 0.5);
    }

    html.dark .game-bg-panel__title {
        color: #9eb4d6;
    }

    html.dark .game-bg-picker .game-bg-swatch {
        background: rgba(15, 27, 48, 0.6);
        border-color: rgba(148, 163, 184, 0.18);
    }

    html.dark .game-bg-swatch__label {
        color: #cbd5e1;
    }

    html.dark .game-bg-swatch[data-game-bg-value="plain"] .game-bg-swatch__preview,
    .view-controls--card[data-card-theme="dark"] .game-bg-swatch[data-game-bg-value="plain"] .game-bg-swatch__preview {
        background:
            linear-gradient(135deg, transparent 46%, rgba(248, 113, 113, 0.6) 46%, rgba(248, 113, 113, 0.6) 54%, transparent 54%),
            #0b1220;
    }
</style>
<script nonce="{{ $cspNonce }}">
    (function () {
        var doc = document.documentElement;
        var config = {
            ids: @json($bgIds, \App\Support\Json::SCRIPT),
            def: @json($bgDefault),
            scope: @json($bgScope),
        };
        window.__GAME_BG__ = config;
        doc.setAttribute('data-game-bg-scope', config.scope);

        var prefersPlain = false;

        try {
            prefersPlain = window.matchMedia('(prefers-reduced-motion: reduce)').matches
                || window.matchMedia('(prefers-contrast: more)').matches;
        } catch (error) {
            prefersPlain = false;
        }

        var id = null;

        try {
            var query = new URLSearchParams(window.location.search).get('bg');
            id = query !== null ? query : localStorage.getItem('edugames:game:background');
        } catch (error) {
            id = null;
        }

        if (config.ids.indexOf(id) === -1) {
            id = config.def;
        }

        doc.setAttribute('data-game-bg', id);

        if (id !== 'plain' && !prefersPlain) {
            doc.setAttribute('data-game-bg-active', '');
        }
    })();
</script>
