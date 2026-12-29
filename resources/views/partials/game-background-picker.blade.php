@php
    use App\Support\GameBackground;

    $bgOptions = GameBackground::options();
    $bgGroups = GameBackground::groups();
@endphp
<div class="game-bg-picker game-bg-picker--inline" data-game-bg-picker>
    <div data-game-bg-panel>
        @foreach ($bgGroups as $bgGroup => $bgGroupIds)
            <span class="game-bg-group" id="gameBgGroup-{{ $bgGroup }}" data-game-bg-group="{{ $bgGroup }}">{{ __('game_background.groups.'.$bgGroup) }}</span>
            <div class="game-bg-swatches" role="group" aria-labelledby="gameBgGroup-{{ $bgGroup }}">
                @foreach ($bgGroupIds as $bgId)
                    @php
                        $bgOption = $bgOptions[$bgId];
                        $swatchStyle = isset($bgOption['thumb'])
                            ? "--swatch: url('".addcslashes(\App\Support\MediaAsset::url($bgOption['thumb']), "'\\")."')"
                            : '';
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
                        <svg viewBox="0 0 24 24" width="12" height="12" fill="none" aria-hidden="true">
                            <path d="M5.75 12.35L10.1 16.75L18.25 7.75" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                    </span>
                </button>
                @endforeach
            </div>
        @endforeach
        <x-game.settings-switch :label="__('game_background.motion')" tone="screen" icon="play" data-game-bg-motion-switch :checked="true" />
        <span class="game-bg-motion-note" id="gameBgMotionNote" data-game-bg-motion-note hidden>{{ __('game_background.motion_system') }}</span>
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
        var swatches = Array.prototype.slice.call(root.querySelectorAll('[data-game-bg-value]'));
        var storageKey = 'edugames:game:background';
        var motionKey = 'edugames:game:background-motion';
        var motionSwitch = root.querySelector('[data-game-bg-motion-switch]');
        var motionNote = root.querySelector('[data-game-bg-motion-note]');
        var reduced = null;
        var contrast = null;

        try {
            reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
            contrast = window.matchMedia('(prefers-contrast: more)');
        } catch (error) {}

        function changed() {
            window.dispatchEvent(new Event('game-bg:change'));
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

        function syncMotion() {
            var scene = Object.prototype.hasOwnProperty.call(config.scenes || {}, currentId());
            var still = !!(reduced && reduced.matches);

            motionSwitch.hidden = !scene;
            motionSwitch.setAttribute('aria-checked', !still && doc.getAttribute('data-game-bg-motion') !== 'off' ? 'true' : 'false');

            if (still) {
                motionSwitch.setAttribute('aria-disabled', 'true');
                motionSwitch.setAttribute('aria-describedby', motionNote.id);
            } else {
                motionSwitch.removeAttribute('aria-disabled');
                motionSwitch.removeAttribute('aria-describedby');
            }

            motionNote.hidden = !(scene && still);
        }

        function apply(id) {
            if (config.ids.indexOf(id) === -1) {
                id = config.def;
            }

            doc.setAttribute('data-game-bg', id);

            if (id === 'plain' || (contrast && contrast.matches)) {
                doc.removeAttribute('data-game-bg-active');
            } else {
                doc.setAttribute('data-game-bg-active', '');
            }

            try {
                localStorage.setItem(storageKey, id);
            } catch (error) {}

            mark(id);
            syncMotion();
            changed();
        }

        swatches.forEach(function (swatch) {
            swatch.addEventListener('click', function () {
                apply(swatch.getAttribute('data-game-bg-value'));
            });
        });

        motionSwitch.addEventListener('click', function () {
            if (reduced && reduced.matches) {
                return;
            }

            var off = motionSwitch.getAttribute('aria-checked') === 'true';

            if (off) {
                doc.setAttribute('data-game-bg-motion', 'off');
            } else {
                doc.removeAttribute('data-game-bg-motion');
            }

            try {
                if (off) {
                    localStorage.setItem(motionKey, 'off');
                } else {
                    localStorage.removeItem(motionKey);
                }
            } catch (error) {}

            syncMotion();
            changed();
        });

        if (reduced && reduced.addEventListener) {
            reduced.addEventListener('change', syncMotion);
        }

        root.addEventListener('keydown', function (event) {
            if (/^(Arrow(Up|Down|Left|Right)|[adAD0-9]| |Enter)$/.test(event.key) || /^(Key[AD]|Digit\d|Numpad\d)$/.test(event.code)) {
                event.stopPropagation();
            }
        });

        mark(currentId());
        syncMotion();
    })();
</script>
