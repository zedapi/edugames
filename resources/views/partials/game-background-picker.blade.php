@php
    use App\Support\GameBackground;

    $bgOptions = GameBackground::options();
@endphp
<div class="game-bg-picker game-bg-picker--inline" data-game-bg-picker>
    <div data-game-bg-panel>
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
                        <svg viewBox="0 0 24 24" width="12" height="12" fill="none" aria-hidden="true">
                            <path d="M5.75 12.35L10.1 16.75L18.25 7.75" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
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
            } catch (error) {}

            mark(id);
        }

        swatches.forEach(function (swatch) {
            swatch.addEventListener('click', function () {
                apply(swatch.getAttribute('data-game-bg-value'));
            });
        });

        mark(currentId());
    })();
</script>
