@php
    use App\Support\GameBackground;
    use App\Support\MediaAsset;

    $bgOptions = GameBackground::options();
    $bgGroups = GameBackground::groups();
    $bgSwatch = static fn (string $source): string => "--swatch: url('".addcslashes(MediaAsset::url($source), "'\\")."')";
    $bgMixThumbs = array_filter(array_map(
        static fn (string $id): ?string => $bgOptions[$id]['thumb'] ?? null,
        ['ocean', 'khiva', 'tulips', 'space'],
    ));
@endphp
<div class="game-bg-picker game-bg-picker--inline" data-game-bg-picker>
    <div class="game-bg-page" id="gameBgPage" data-game-bg-panel role="group" aria-labelledby="gameBgPageTitle" hidden>
        <div class="game-bg-page__head">
            <button class="game-settings__close" type="button" data-settings-back aria-label="{{ __('game_background.back') }}" title="{{ __('game_background.back') }}">
                <x-menu.icon name="chevron-left" aria-hidden="true" />
            </button>
            <h3 class="game-settings__title" id="gameBgPageTitle">{{ __('game_background.title') }}</h3>
            <button class="game-settings__close" type="button" data-settings-close aria-label="{{ __('game_shell.settings_close') }}" title="{{ __('game_shell.settings_close') }}">
                <x-menu.icon name="x" aria-hidden="true" />
            </button>
        </div>
        <div class="game-bg-tabs" role="tablist" aria-label="{{ __('game_background.title') }}">
            @foreach (array_keys($bgGroups) as $bgGroup)
                <button
                    class="game-bg-tab"
                    type="button"
                    role="tab"
                    id="gameBgTab-{{ $bgGroup }}"
                    data-game-bg-group="{{ $bgGroup }}"
                    aria-controls="gameBgList-{{ $bgGroup }}"
                    aria-selected="{{ $loop->first ? 'true' : 'false' }}"
                    tabindex="{{ $loop->first ? '0' : '-1' }}"
                >{{ __('game_background.groups.'.$bgGroup) }}</button>
            @endforeach
        </div>
        <span class="sr-only" role="status" data-game-bg-status></span>
        <div class="game-bg-lists">
            @foreach ($bgGroups as $bgGroup => $bgGroupIds)
                <div class="game-bg-swatches" role="tabpanel" id="gameBgList-{{ $bgGroup }}" data-game-bg-list="{{ $bgGroup }}" aria-labelledby="gameBgTab-{{ $bgGroup }}" @unless ($loop->first) inert @endunless>
                    @foreach ($bgGroupIds as $bgId)
                        <button
                            type="button"
                            class="game-bg-swatch"
                            data-game-bg-value="{{ $bgId }}"
                            @isset($bgOptions[$bgId]['thumb']) style="{{ $bgSwatch($bgOptions[$bgId]['thumb']) }}" @endisset
                            aria-pressed="false"
                            title="{{ __('game_background.options.'.$bgId) }}"
                        >
                            <span class="game-bg-swatch__preview" aria-hidden="true"></span>
                            <span class="game-bg-swatch__label">{{ __('game_background.options.'.$bgId) }}</span>
                            <span class="game-bg-swatch__check" aria-hidden="true"><x-menu.icon name="check" /></span>
                        </button>
                    @endforeach
                    @if ($bgGroup === 'general')
                        <button type="button" class="game-bg-swatch" data-game-bg-value="mix" aria-pressed="false" title="{{ __('game_background.mix') }}">
                            <span class="game-bg-swatch__preview game-bg-swatch__preview--mix" aria-hidden="true">
                                @foreach ($bgMixThumbs as $bgMixThumb)
                                    <span class="game-bg-swatch__quarter" style="{{ $bgSwatch($bgMixThumb) }}"></span>
                                @endforeach
                                <span class="game-bg-swatch__shuffle"><x-menu.icon name="shuffle" /></span>
                            </span>
                            <span class="game-bg-swatch__label">{{ __('game_background.mix') }}</span>
                            <span class="game-bg-swatch__check" aria-hidden="true"><x-menu.icon name="check" /></span>
                        </button>
                    @endif
                </div>
            @endforeach
        </div>
        <div class="game-bg-page__foot">
            <template data-game-bg-teacher>
                <button class="game-settings__row" type="button" data-game-bg-teacher-row hidden>
                    <span class="game-settings__tile game-settings__tile--ground" aria-hidden="true"><x-menu.icon name="undo" /></span>
                    <span class="game-settings__label">{{ __('game_background.teacher_ground') }}</span>
                </button>
            </template>
            <button class="game-settings__row" type="button" role="switch" aria-checked="true" aria-labelledby="gameBgMotionLabel" data-game-bg-motion-switch>
                <span class="game-settings__tile game-settings__tile--screen" aria-hidden="true"><x-menu.icon name="play" /></span>
                <span class="game-bg-motion__text">
                    <span class="game-settings__label" id="gameBgMotionLabel">{{ __('game_background.motion') }}</span>
                    <span class="game-bg-motion-note" id="gameBgMotionNote" data-game-bg-motion-note hidden>{{ __('game_background.motion_system') }}</span>
                    <span class="game-bg-motion-note" id="gameBgStillNote" data-game-bg-still-note hidden>{{ __('game_background.motion_none') }}</span>
                </span>
                <span class="game-settings__switch" aria-hidden="true"></span>
            </button>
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
        var motionKey = 'edugames:game:background-motion';
        var motionSwitch = root.querySelector('[data-game-bg-motion-switch]');
        var motionNote = root.querySelector('[data-game-bg-motion-note]');
        var stillNote = root.querySelector('[data-game-bg-still-note]');
        var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-game-bg-group]'));
        var lists = Array.prototype.slice.call(root.querySelectorAll('[data-game-bg-list]'));
        var tablist = root.querySelector('[role="tablist"]');
        var row = document.querySelector('[data-settings-page][aria-controls="gameBgPage"]');
        var rowName = document.querySelector('[data-game-bg-name]');
        var rowMini = document.querySelector('[data-game-bg-mini]');
        var status = root.querySelector('[data-game-bg-status]');
        var teacherRow = null;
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

        function chosen() {
            return doc.hasAttribute('data-game-bg-mix') ? 'mix' : currentId();
        }

        function tileOf(value) {
            return swatches.filter(function (swatch) {
                return swatch.getAttribute('data-game-bg-value') === value;
            })[0];
        }

        function mark() {
            var value = chosen();

            swatches.forEach(function (swatch) {
                var on = swatch.getAttribute('data-game-bg-value') === value;
                swatch.setAttribute('aria-pressed', on ? 'true' : 'false');
                swatch.classList.toggle('is-selected', on);
            });

            if (teacherRow) {
                teacherRow.hidden = !config.set.choice || config.set.choice === config.set.ground;
            }

            var named = tileOf(value);
            var standing = tileOf(currentId());
            var picture = standing ? standing.style.getPropertyValue('--swatch') : '';

            if (rowName && named) {
                rowName.textContent = named.querySelector('.game-bg-swatch__label').textContent;
            }

            if (!rowMini) {
                return;
            }

            if (picture) {
                rowMini.style.setProperty('--swatch', picture);
            } else {
                rowMini.style.removeProperty('--swatch');
            }
        }

        function show(group) {
            tabs.forEach(function (tab) {
                var on = tab.getAttribute('data-game-bg-group') === group;
                tab.setAttribute('aria-selected', on ? 'true' : 'false');
                tab.setAttribute('tabindex', on ? '0' : '-1');
            });

            lists.forEach(function (list) {
                list.toggleAttribute('inert', list.getAttribute('data-game-bg-list') !== group);
            });
        }

        function showChosen() {
            var tile = tileOf(chosen());
            var list = tile ? tile.closest('[data-game-bg-list]') : null;

            if (list) {
                show(list.getAttribute('data-game-bg-list'));
            }
        }

        function revealChosen() {
            var scroller = root.querySelector('.game-bg-lists');
            var tile = tileOf(chosen());

            if (!scroller) {
                return;
            }

            if (!tile || tile.closest('[inert]')) {
                scroller.scrollTop = 0;

                return;
            }

            var from = scroller.getBoundingClientRect().top - scroller.scrollTop;
            var box = tile.getBoundingClientRect();

            scroller.scrollTop = Math.max(0, Math.min(box.top - from - 6, box.bottom - from + 6 - scroller.clientHeight));
        }

        function syncMotion() {
            var scene = Object.prototype.hasOwnProperty.call(config.scenes || {}, currentId());
            var still = !!(reduced && reduced.matches);
            var flat = !!(contrast && contrast.matches);
            var off = still || flat || !scene;
            var note = still ? motionNote : (flat || !scene ? stillNote : null);

            motionSwitch.setAttribute('aria-checked', !off && doc.getAttribute('data-game-bg-motion') !== 'off' ? 'true' : 'false');

            if (off) {
                motionSwitch.setAttribute('aria-disabled', 'true');
                motionSwitch.setAttribute('aria-describedby', note.id);
            } else {
                motionSwitch.removeAttribute('aria-disabled');
                motionSwitch.removeAttribute('aria-describedby');
            }

            motionNote.hidden = note !== motionNote;
            stillNote.hidden = note !== stillNote;
        }

        function apply(value) {
            var mixed = value === 'mix' && typeof config.pick === 'function';
            var id = mixed ? config.pick(currentId()) : value;

            if (config.ids.indexOf(id) === -1) {
                id = config.def;
            }

            doc.setAttribute('data-game-bg', id);

            if (mixed) {
                doc.setAttribute('data-game-bg-mix', '');
            } else {
                doc.removeAttribute('data-game-bg-mix');
            }

            if (id === 'plain' || (contrast && contrast.matches)) {
                doc.removeAttribute('data-game-bg-active');
            } else {
                doc.setAttribute('data-game-bg-active', '');
            }

            if (config.set) {
                config.set.keep(mixed ? 'mix' : (id === config.set.ground ? null : id));
            } else {
                try {
                    localStorage.setItem(storageKey, mixed ? 'mix' : id);
                } catch (error) {}
            }

            status.textContent = mixed ? tileOf(id).querySelector('.game-bg-swatch__label').textContent : '';
            mark();
            syncMotion();
            changed();
        }

        swatches.forEach(function (swatch) {
            swatch.addEventListener('click', function () {
                apply(swatch.getAttribute('data-game-bg-value'));
            });
        });

        if (config.set) {
            var teacherTemplate = root.querySelector('[data-game-bg-teacher]');

            teacherTemplate.after(teacherTemplate.content.cloneNode(true));
            teacherRow = root.querySelector('[data-game-bg-teacher-row]');
            teacherRow.addEventListener('click', function () {
                apply(config.set.ground);
                showChosen();
                revealChosen();
                tileOf(config.set.ground).focus({ preventScroll: true });
            });
        }

        motionSwitch.addEventListener('click', function () {
            if (motionSwitch.getAttribute('aria-disabled') === 'true') {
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

        if (contrast && contrast.addEventListener) {
            contrast.addEventListener('change', syncMotion);
        }

        if (row) {
            row.addEventListener('click', function () {
                status.textContent = '';
                showChosen();
                window.requestAnimationFrame(revealChosen);
            });
        }

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                show(tab.getAttribute('data-game-bg-group'));
                revealChosen();
            });
        });

        if (tablist) {
            tablist.addEventListener('keydown', function (event) {
                var at = tabs.indexOf(event.target);
                var last = tabs.length - 1;
                var next = {
                    ArrowLeft: at === 0 ? last : at - 1,
                    ArrowRight: at === last ? 0 : at + 1,
                    Home: 0,
                    End: last,
                }[event.key];

                if (at === -1 || next === undefined) {
                    return;
                }

                event.preventDefault();
                event.stopPropagation();
                show(tabs[next].getAttribute('data-game-bg-group'));
                revealChosen();
                tabs[next].focus();
            });
        }

        window.addEventListener('game-bg:words', function () {
            status.textContent = '';
            mark();
        });

        root.addEventListener('keydown', function (event) {
            if (event.repeat && event.key === 'Enter') {
                event.preventDefault();
            }

            if (/^(Arrow(Up|Down|Left|Right)|[adAD0-9]| |Enter)$/.test(event.key) || /^(Key[AD]|Digit\d|Numpad\d)$/.test(event.code)) {
                event.stopPropagation();
            }
        });

        showChosen();
        mark();
        syncMotion();
    })();
</script>
