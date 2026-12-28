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
    $bgScenes = GameBackground::scenes();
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
        background-color: var(--game-bg-ground, transparent);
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
        background-color: var(--game-bg-ground, transparent);
        background-image:
            linear-gradient(var(--game-bg-wash, transparent), var(--game-bg-wash, transparent)),
            var(--game-bg-image, none);
        background-size: cover, cover;
        background-position: var(--game-bg-position, center), var(--game-bg-position, center);
        background-repeat: no-repeat, no-repeat;
    }

    html[data-game-bg-active] :-webkit-full-screen {
        background-color: var(--game-bg-ground, transparent);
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
            $wide = $bgType === 'scene' ? $bgScenes[$bgId]['wide'] : asset($bgOption['image']);
            $washLight = (float) ($bgOption['wash_light'] ?? 0.3);
            $washDark = (float) ($bgOption['wash_dark'] ?? 0.45);
            $position = $bgOption['position'] ?? 'center';
        @endphp
    html[data-game-bg="{{ $bgId }}"] {
        --game-bg-image: url('{!! addcslashes($wide, "'\\") !!}');
        --game-bg-wash: {{ $washLight > 0 ? "rgba(255, 255, 255, {$washLight})" : 'transparent' }};
        --game-bg-position: {{ $position }};
        @if (isset($bgOption['ground']))
        --game-bg-ground: {{ $bgOption['ground'] }};
        @endif
    }

    html.dark[data-game-bg="{{ $bgId }}"] {
        --game-bg-wash: rgba(15, 23, 42, {{ $washDark }});
    }

    @if ($bgType === 'scene')
    @@media (max-aspect-ratio: 20/21), (max-width: 479.98px) {
        html[data-game-bg="{{ $bgId }}"] {
            --game-bg-image: url('{!! addcslashes($bgScenes[$bgId]['tall'], "'\\") !!}');
        }
    }

    @endif
    @endforeach

    /* Accessibility fallback: a high-contrast request drops every curated
       backdrop to plain. */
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

    .game-bg-picker svg {
        width: 20px;
        height: 20px;
    }

    .game-bg-group {
        display: block;
        margin: 10px 0 6px;
        color: var(--settings-second, #475467);
        font-size: 14px;
        font-weight: 600;
        line-height: 1.3;
        text-align: start;
    }

    .game-bg-group:first-child {
        margin-top: 2px;
    }

    .game-bg-motion-note {
        display: block;
        padding-inline-start: 56px;
        color: var(--settings-second, #475467);
        font-size: 14px;
        line-height: 1.4;
        text-align: start;
    }

    .game-bg-motion-note[hidden] {
        display: none;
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
            scenes: @json($bgScenes, \App\Support\Json::SCRIPT),
        };
        window.__GAME_BG__ = config;
        doc.setAttribute('data-game-bg-scope', config.scope);

        var query = null;
        var stored = null;
        var contrast = null;

        try {
            query = new URLSearchParams(window.location.search).get('bg');
        } catch (error) {
            query = null;
        }

        try {
            stored = localStorage.getItem('edugames:game:background');

            if (localStorage.getItem('edugames:game:background-motion') === 'off') {
                doc.setAttribute('data-game-bg-motion', 'off');
            }
        } catch (error) {
            stored = null;
        }

        try {
            contrast = window.matchMedia('(prefers-contrast: more)');
        } catch (error) {
            contrast = null;
        }

        function known(id) {
            return config.ids.indexOf(id) !== -1;
        }

        function ground() {
            if (doc.getAttribute('data-game-bg') !== 'plain' && !(contrast && contrast.matches)) {
                doc.setAttribute('data-game-bg-active', '');
            } else {
                doc.removeAttribute('data-game-bg-active');
            }
        }

        doc.setAttribute('data-game-bg', known(query) ? query : (known(stored) ? stored : config.def));
        ground();

        if (contrast && contrast.addEventListener) {
            contrast.addEventListener('change', function () {
                ground();
                window.dispatchEvent(new Event('game-bg:change'));
            });
        }
    })();
</script>
