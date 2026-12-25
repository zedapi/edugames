{{--
    Background picker: one self-contained control shared by every game so the
    choice reads the same everywhere. Requires `partials.game-background` in the
    page <head> (it defines the styling and the `window.__GAME_BG__` allowlist).

    Params:
      $tailwind   true on dashboard-shell / Tailwind pages -> icons via
                  <x-menu.icon>; false on standalone game pages -> inline SVG
                  matching their local convention.
      $direction  'down' (default) opens below the trigger, 'up' opens above —
                  pick the one that keeps the panel on-screen next to the
                  game's existing controls.
      $size       optional trigger size (any CSS length) so the button matches
                  the game's own control buttons; omit for games whose control
                  size is responsive — those set --game-bg-trigger-size in CSS.
      $radius     optional trigger corner radius to match those controls.
      $inline     true lays the swatches out in place, with no trigger button
                  and no popup, for a panel that already is the dialog.
--}}
@php
    use App\Support\GameBackground;

    $bgTailwind = (bool) ($tailwind ?? false);
    $bgDirection = ($direction ?? 'down') === 'up' ? 'up' : 'down';
    $bgInline = (bool) ($inline ?? false);
    $bgOptions = GameBackground::options();

    $bgTriggerVars = collect([
        '--game-bg-trigger-size' => $size ?? null,
        '--game-bg-trigger-radius' => $radius ?? null,
    ])->filter()->map(fn ($value, $prop) => $prop.': '.$value)->implode('; ');
@endphp
<div class="game-bg-picker game-bg-picker--{{ $bgDirection }}{{ $bgInline ? ' game-bg-picker--inline' : '' }}" data-game-bg-picker @if ($bgTriggerVars !== '') style="{{ $bgTriggerVars }}" @endif>
@if (! $bgInline)
    <button
        type="button"
        class="game-bg-trigger"
        data-game-bg-toggle
        aria-haspopup="dialog"
        aria-expanded="false"
        aria-controls="gameBgPanel"
        aria-label="{{ __('game_background.title') }}"
        title="{{ __('game_background.title') }}"
    >
        @if ($bgTailwind)
            <x-menu.icon name="image" class="h-5 w-5" />
        @else
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" aria-hidden="true">
                <rect x="4.25" y="5.25" width="15.5" height="13.5" rx="2" stroke="currentColor" stroke-width="1.7" />
                <circle cx="9" cy="10" r="1.5" stroke="currentColor" stroke-width="1.7" />
                <path d="M5 16.5L9.5 12.5L13 15L16.25 12L19 15" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
        @endif
    </button>

@endif
@if ($bgInline)
    <div data-game-bg-panel>
@else
    <div class="game-bg-panel" id="gameBgPanel" data-game-bg-panel role="dialog" aria-label="{{ __('game_background.title') }}" hidden>
        <p class="game-bg-panel__title">{{ __('game_background.title') }}</p>
@endif
        <div class="game-bg-swatches" role="group" aria-label="{{ __('game_background.title') }}">
            @foreach ($bgOptions as $bgId => $bgOption)
                @php
                    $bgType = $bgOption['type'] ?? 'plain';
                    $swatchStyle = '';

                    if ($bgType === 'image') {
                        $swatchStyle = "--swatch: url('".addcslashes(asset($bgOption['image']), "'\\")."')";
                    } elseif ($bgType === 'gradient') {
                        $swatchStyle = '--swatch: '.($bgOption['light'] ?? 'none');
                    }
                @endphp
                <button
                    type="button"
                    class="game-bg-swatch"
                    data-game-bg-value="{{ $bgId }}"
                    @if ($swatchStyle !== '') style="{{ $swatchStyle }}" @endif
                    aria-pressed="false"
                    title="{{ __('game_background.options.'.$bgId) }}"
                >
                    <span class="game-bg-swatch__preview" aria-hidden="true"></span>
                    <span class="game-bg-swatch__label">{{ __('game_background.options.'.$bgId) }}</span>
                    <span class="game-bg-swatch__check" aria-hidden="true">
                        @if ($bgTailwind)
                            <x-menu.icon name="check" class="h-3 w-3" />
                        @else
                            <svg viewBox="0 0 24 24" width="12" height="12" fill="none" aria-hidden="true">
                                <path d="M5.75 12.35L10.1 16.75L18.25 7.75" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        @endif
                    </span>
                </button>
            @endforeach
        </div>
    </div>
</div>
<script nonce="{{ $cspNonce }}">
    (function () {
        var root = document.querySelector('[data-game-bg-picker]');

        if (!root) {
            return;
        }

        var doc = document.documentElement;
        var config = window.__GAME_BG__ || { ids: [], def: 'plain' };
        var toggle = root.querySelector('[data-game-bg-toggle]');
        var panel = root.querySelector('[data-game-bg-panel]');
        var swatches = Array.prototype.slice.call(root.querySelectorAll('[data-game-bg-value]'));
        var storageKey = 'edugames:game:background';

        function prefersPlain() {
            try {
                return window.matchMedia('(prefers-reduced-motion: reduce)').matches
                    || window.matchMedia('(prefers-contrast: more)').matches;
            } catch (error) {
                return false;
            }
        }

        function currentId() {
            var id = doc.getAttribute('data-game-bg');

            return config.ids.indexOf(id) !== -1 ? id : config.def;
        }

        function mark(id) {
            swatches.forEach(function (swatch) {
                var on = swatch.getAttribute('data-game-bg-value') === id;
                swatch.setAttribute('aria-pressed', on ? 'true' : 'false');
                swatch.classList.toggle('is-selected', on);
            });
        }

        function apply(id) {
            if (config.ids.indexOf(id) === -1) {
                id = config.def;
            }

            doc.setAttribute('data-game-bg', id);

            if (id === 'plain' || prefersPlain()) {
                doc.removeAttribute('data-game-bg-active');
            } else {
                doc.setAttribute('data-game-bg-active', '');
            }

            try {
                localStorage.setItem(storageKey, id);
            } catch (error) {
                // Storage can be unavailable (private mode); the choice still
                // applies for this page view.
            }

            mark(id);
        }

@if (! $bgInline)
        function open() {
            panel.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
        }

        function close() {
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
        }

        toggle.addEventListener('click', function (event) {
            event.stopPropagation();
            panel.hidden ? open() : close();
        });

@endif
        swatches.forEach(function (swatch) {
            swatch.addEventListener('click', function () {
                apply(swatch.getAttribute('data-game-bg-value'));
            });
        });

@if (! $bgInline)
        document.addEventListener('click', function (event) {
            if (!root.contains(event.target)) {
                close();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                close();
            }
        });

@endif
        mark(currentId());
    })();
</script>
