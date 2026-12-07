const SWIPE_MAX_MS = 400;
const SWIPE_MIN_DX = 50;
const SWIPE_DY_RATIO = 0.7;
const PROGRESS_DEBOUNCE_MS = 600;
const ZOOM_STEPS = [0.5, 0.75, 1, 1.25, 1.5, 2, 3];
const HIGH_TIER_FROM = 1.5;
const SPREAD_QUERY = '(min-width: 1024px) and (min-aspect-ratio: 7/5)';

const root = document.querySelector('[data-library-reader]');

if (root) {
    start(root);
}

function start(el) {
    const labels = readLabels(el);
    const pagesCount = Math.max(1, Number.parseInt(el.dataset.pages || '1', 10) || 1);
    const openUrl = el.dataset.openUrl || '';
    const progressUrl = el.dataset.progressUrl || '';
    const storeProgress = el.dataset.storeProgress === '1';
    const progressKey = `library.reader.${el.dataset.bookId || ''}`;

    const stage = el.querySelector('[data-reader-stage]');
    const spreadEl = el.querySelector('[data-reader-spread]');
    const slots = Array.from(el.querySelectorAll('[data-reader-page]'));
    const counter = el.querySelector('[data-reader-counter]');
    const zoomReadout = el.querySelector('[data-reader-zoom-readout]');
    const live = el.querySelector('[data-reader-live]');
    const filmstrip = el.querySelector('[data-reader-filmstrip]');
    const filmstripTrack = el.querySelector('[data-reader-filmstrip-track]');
    const filmstripToggle = el.querySelector('[data-reader-filmstrip-toggle]');
    const spreadToggle = el.querySelector('[data-reader-spread-toggle]');
    const goto = el.querySelector('[data-reader-goto]');
    const gotoForm = el.querySelector('[data-reader-goto-form]');
    const gotoInput = el.querySelector('[data-reader-goto-input]');
    const closeLink = el.querySelector('[data-reader-close]');

    const state = {
        page: 1,
        zoom: 1,
        spread: false,
        spreadPinned: false,
        session: null,
        renewing: null,
        request: 0,
        progressTimer: null,
        lastSaved: null,
    };

    const spreadMedia = window.matchMedia(SPREAD_QUERY);
    state.spread = spreadMedia.matches;

    // A monotonic id per render: a slow page must never paint over a newer one.
    const nextRequest = () => (state.request += 1);

    function readLabels(node) {
        const holder = node.querySelector('[data-reader-labels]');

        try {
            return JSON.parse(holder?.textContent || '{}');
        } catch {
            return {};
        }
    }

    function fill(template, values) {
        return Object.entries(values).reduce(
            (text, [key, value]) => text.replaceAll(`{${key}}`, String(value)),
            String(template || ''),
        );
    }

    async function openSession() {
        const response = await fetch(openUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Locale': document.documentElement.lang || '',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: '{}',
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const payload = await response.json();

        return payload?.data || null;
    }

    // The page credential expires. Renewing is a fresh mint, never a refresh of the old
    // one, and a single in-flight renewal is shared so a spread does not mint twice.
    // `renewAfter` comes from the server: the moment it stops handing this URL out.
    function session() {
        const current = state.session;
        // A missing `renewAfter` is an expiry the server could not read, not one that never
        // comes: it withholds the value for exactly the URL it also refuses to cache. Reading
        // it as "fresh forever" holds a dead credential and every page silently 403s.
        const stillFresh = current
            && typeof current.renewAfter === 'number'
            && current.renewAfter > Math.floor(Date.now() / 1000);

        if (stillFresh) {
            return Promise.resolve(current);
        }

        if (!state.renewing) {
            state.renewing = openSession()
                .then((data) => {
                    state.session = data;

                    return data;
                })
                .finally(() => {
                    state.renewing = null;
                });
        }

        return state.renewing;
    }

    function tierFor(zoom) {
        const scales = state.session?.scales || [1];
        const wanted = zoom > HIGH_TIER_FROM ? 2 : 1;

        return scales.includes(wanted) ? wanted : scales[0] || 1;
    }

    function pageUrl(data, page, scale) {
        return String(data.pageUrlTemplate || '')
            .replaceAll('{n}', String(page))
            .replaceAll('{s}', String(scale));
    }

    function visiblePages() {
        if (!state.spread || state.page >= pagesCount) {
            return [state.page];
        }

        return [state.page, state.page + 1];
    }

    function renderSlot(slot, page, data, requestId) {
        const image = slot.querySelector('[data-reader-image]');
        const stateEl = slot.querySelector('[data-reader-state]');
        const retry = slot.querySelector('[data-reader-retry]');

        slot.hidden = false;
        retry.hidden = true;
        stateEl.textContent = labels.loading || '';
        slot.classList.add('is-loading');
        slot.classList.remove('is-failed');
        image.setAttribute('aria-label', fill(labels.pageLabel, { page }));

        const url = pageUrl(data, page, tierFor(state.zoom));
        const loader = new Image();

        loader.onload = () => {
            if (requestId !== state.request) {
                return;
            }

            image.src = url;
            slot.classList.remove('is-loading');
            stateEl.textContent = '';
        };

        loader.onerror = () => {
            if (requestId !== state.request) {
                return;
            }

            slot.classList.remove('is-loading');
            slot.classList.add('is-failed');
            stateEl.textContent = labels.pageFailed || '';
            retry.hidden = false;
        };

        loader.src = url;
    }

    function prefetch(data) {
        const depth = state.spread ? 2 : 1;
        const scale = tierFor(state.zoom);

        for (let offset = 1; offset <= depth; offset += 1) {
            [state.page - offset, state.page + (state.spread ? 1 : 0) + offset].forEach((page) => {
                if (page >= 1 && page <= pagesCount) {
                    const warm = new Image();
                    warm.src = pageUrl(data, page, scale);
                }
            });
        }
    }

    async function render() {
        const requestId = nextRequest();
        let data;

        try {
            data = await session();
        } catch {
            announce(labels.sessionFailed || '');

            return;
        }

        if (!data || requestId !== state.request) {
            return;
        }

        const pages = visiblePages();

        slots.forEach((slot, index) => {
            if (index < pages.length) {
                renderSlot(slot, pages[index], data, requestId);
            } else {
                slot.hidden = true;
                slot.querySelector('[data-reader-image]').removeAttribute('src');
            }
        });

        updateChrome();
        prefetch(data);
    }

    function updateChrome() {
        const pages = visiblePages();
        const label = pages.length > 1 ? `${pages[0]}–${pages[1]}` : String(state.page);

        if (counter) {
            counter.textContent = `${label} / ${pagesCount}`;
        }

        announce(fill(labels.pageOf, { page: label, total: pagesCount }));
        markFilmstrip();
    }

    function announce(text) {
        if (live && text) {
            live.textContent = text;
        }
    }

    function goTo(page, { save = true } = {}) {
        const target = Math.min(Math.max(1, Math.round(page)), pagesCount);

        if (target === state.page) {
            return;
        }

        state.page = target;
        render();

        if (save) {
            rememberPage();
        }
    }

    function rememberPage() {
        if (!storeProgress) {
            try {
                window.sessionStorage.setItem(progressKey, String(state.page));
            } catch {
                // A blocked storage is not a reason to stop reading.
            }

            return;
        }

        window.clearTimeout(state.progressTimer);
        state.progressTimer = window.setTimeout(() => {
            if (state.lastSaved === state.page) {
                return;
            }

            const page = state.page;

            fetch(progressUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({ page }),
            })
                .then((response) => {
                    if (response.ok) {
                        state.lastSaved = page;
                    }
                })
                .catch(() => {
                    // Losing one position ping is not worth interrupting the reader.
                });
        }, PROGRESS_DEBOUNCE_MS);
    }

    function applyZoom() {
        spreadEl.style.transform = state.zoom === 1 ? '' : `scale(${state.zoom})`;
        stage.classList.toggle('is-zoomed', state.zoom > 1);

        if (zoomReadout) {
            zoomReadout.textContent = `${Math.round(state.zoom * 100)}%`;
        }
    }

    function setZoom(zoom) {
        const next = Math.min(Math.max(zoom, ZOOM_STEPS[0]), ZOOM_STEPS[ZOOM_STEPS.length - 1]);
        const tierChanged = tierFor(next) !== tierFor(state.zoom);

        state.zoom = next;
        applyZoom();

        // Only fetch the larger tier when the user actually crosses into it: never two
        // tiers for one view.
        if (tierChanged) {
            render();
        }
    }

    function stepZoom(direction) {
        const index = ZOOM_STEPS.findIndex((step) => step >= state.zoom - 0.001);
        const next = ZOOM_STEPS[Math.min(Math.max(index + direction, 0), ZOOM_STEPS.length - 1)];

        setZoom(next);
    }

    function buildFilmstrip() {
        if (!filmstripTrack || filmstripTrack.childElementCount > 0) {
            return;
        }

        const fragment = document.createDocumentFragment();

        for (let page = 1; page <= pagesCount; page += 1) {
            const item = document.createElement('li');
            const button = document.createElement('button');

            button.type = 'button';
            button.className = 'lr-thumb';
            button.dataset.readerThumb = String(page);
            button.textContent = String(page);
            button.setAttribute('aria-label', fill(labels.pageLabel, { page }));
            item.appendChild(button);
            fragment.appendChild(item);
        }

        filmstripTrack.appendChild(fragment);
    }

    function markFilmstrip() {
        if (!filmstripTrack || filmstripTrack.childElementCount === 0) {
            return;
        }

        const pages = visiblePages();

        filmstripTrack.querySelectorAll('[data-reader-thumb]').forEach((thumb) => {
            const page = Number.parseInt(thumb.dataset.readerThumb, 10);
            const current = pages.includes(page);

            thumb.classList.toggle('is-current', current);
            thumb.setAttribute('aria-current', current ? 'true' : 'false');

            if (current && page === pages[0] && !filmstrip.hidden) {
                thumb.scrollIntoView({ block: 'nearest', inline: 'center' });
            }
        });
    }

    function toggleFilmstrip(force) {
        const open = force ?? filmstrip.hidden;

        if (open) {
            buildFilmstrip();
        }

        filmstrip.hidden = !open;
        filmstripToggle?.setAttribute('aria-pressed', open ? 'true' : 'false');
        markFilmstrip();
    }

    function toggleGoto(open) {
        goto.hidden = !open;

        if (open) {
            gotoInput.value = String(state.page);
            gotoInput.focus();
            gotoInput.select();
        }
    }

    function setSpread(next, { pin = true } = {}) {
        state.spread = next;

        if (pin) {
            state.spreadPinned = true;
        }

        spreadToggle?.setAttribute('aria-pressed', next ? 'true' : 'false');
        el.classList.toggle('is-spread', next);
        render();
    }

    function toggleFullscreen() {
        if (document.fullscreenElement) {
            document.exitFullscreen?.();

            return;
        }

        el.requestFullscreen?.().catch(() => {
            // A refused fullscreen request is the browser's decision, not an error state.
        });
    }

    function typingInInput(target) {
        const node = target instanceof HTMLElement ? target : null;

        return !!node && (node.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(node.tagName));
    }

    el.addEventListener('click', (event) => {
        // Every control carries its icon as an inline <svg>, and that icon is what the
        // pointer lands on. An SVGElement is not an HTMLElement, so narrowing to
        // HTMLElement here dropped every click that hit an icon: the page did not turn
        // and nothing was reported. Element is the type `closest()` is defined on.
        const target = event.target instanceof Element ? event.target : null;

        if (!target) {
            return;
        }

        if (target.closest('[data-reader-prev]')) {
            goTo(state.page - (state.spread ? 2 : 1));
        } else if (target.closest('[data-reader-next]')) {
            goTo(state.page + (state.spread ? 2 : 1));
        } else if (target.closest('[data-reader-zoom-in]')) {
            stepZoom(1);
        } else if (target.closest('[data-reader-zoom-out]')) {
            stepZoom(-1);
        } else if (target.closest('[data-reader-zoom-reset]')) {
            setZoom(1);
        } else if (target.closest('[data-reader-fullscreen]')) {
            toggleFullscreen();
        } else if (target.closest('[data-reader-filmstrip-toggle]')) {
            toggleFilmstrip();
        } else if (target.closest('[data-reader-spread-toggle]')) {
            setSpread(!state.spread);
        } else if (target.closest('[data-reader-goto-open]')) {
            toggleGoto(true);
        } else if (target.closest('[data-reader-goto-cancel]')) {
            toggleGoto(false);
        } else if (target.closest('[data-reader-retry]')) {
            render();
        } else if (target.closest('[data-reader-thumb]')) {
            goTo(Number.parseInt(target.closest('[data-reader-thumb]').dataset.readerThumb, 10));
        }
    });

    gotoForm?.addEventListener('submit', (event) => {
        event.preventDefault();
        goTo(Number.parseInt(gotoInput.value, 10) || state.page);
        toggleGoto(false);
    });

    document.addEventListener('keydown', (event) => {
        if (typingInInput(event.target) || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        const step = state.spread ? 2 : 1;

        switch (event.key) {
            case 'ArrowLeft':
            case 'PageUp':
                goTo(state.page - step);
                break;
            case 'ArrowRight':
            case 'PageDown':
                goTo(state.page + step);
                break;
            case 'Home':
                goTo(1);
                break;
            case 'End':
                goTo(pagesCount);
                break;
            case '+':
            case '=':
                stepZoom(1);
                break;
            case '-':
                stepZoom(-1);
                break;
            case '0':
                setZoom(1);
                break;
            case 'f':
            case 'F':
                toggleFullscreen();
                break;
            case 't':
            case 'T':
                toggleFilmstrip();
                break;
            case 'Escape':
                if (!goto.hidden) {
                    toggleGoto(false);
                } else if (!document.fullscreenElement) {
                    closeLink?.click();
                }

                return;
            default:
                return;
        }

        event.preventDefault();
    });

    stage.addEventListener(
        'wheel',
        (event) => {
            if (!event.ctrlKey) {
                return;
            }

            event.preventDefault();
            stepZoom(event.deltaY < 0 ? 1 : -1);
        },
        { passive: false },
    );

    let touchStart = null;
    let pinchStart = null;

    stage.addEventListener(
        'touchstart',
        (event) => {
            if (event.touches.length === 2) {
                pinchStart = { distance: touchDistance(event.touches), zoom: state.zoom };
                touchStart = null;

                return;
            }

            const touch = event.touches[0];
            touchStart = { x: touch.clientX, y: touch.clientY, at: Date.now() };
        },
        { passive: true },
    );

    stage.addEventListener(
        'touchmove',
        (event) => {
            if (event.touches.length !== 2 || !pinchStart) {
                return;
            }

            event.preventDefault();
            setZoom(pinchStart.zoom * (touchDistance(event.touches) / pinchStart.distance));
        },
        { passive: false },
    );

    stage.addEventListener('touchend', (event) => {
        pinchStart = null;

        if (!touchStart || event.changedTouches.length !== 1) {
            return;
        }

        const touch = event.changedTouches[0];
        const dx = touch.clientX - touchStart.x;
        const dy = touch.clientY - touchStart.y;
        const elapsed = Date.now() - touchStart.at;

        touchStart = null;

        if (elapsed > SWIPE_MAX_MS || Math.abs(dx) < SWIPE_MIN_DX || Math.abs(dy) > SWIPE_DY_RATIO * Math.abs(dx)) {
            return;
        }

        goTo(state.page + (dx < 0 ? 1 : -1) * (state.spread ? 2 : 1));
    });

    function touchDistance(touches) {
        const dx = touches[0].clientX - touches[1].clientX;
        const dy = touches[0].clientY - touches[1].clientY;

        return Math.hypot(dx, dy) || 1;
    }

    // A resize listener alone misses rotation, the consent banner and collapsing browser
    // chrome; the observer and the fullscreen event are what actually fire on those.
    const resizeObserver = new ResizeObserver(() => syncViewport());
    resizeObserver.observe(stage);
    document.addEventListener('fullscreenchange', () => syncViewport());
    window.visualViewport?.addEventListener('resize', syncViewport);
    window.visualViewport?.addEventListener('scroll', syncViewport);

    function syncViewport() {
        const height = window.visualViewport?.height || window.innerHeight;
        el.style.setProperty('--reader-vh', `${height}px`);

        // The pinned choice survives a resize: undoing a reader's explicit spread toggle
        // on rotation is the same class of defect as resetting their zoom.
        if (!state.spreadPinned && spreadMedia.matches !== state.spread) {
            setSpread(spreadMedia.matches, { pin: false });
        }
    }

    function restorePage(data) {
        if (storeProgress) {
            return data?.lastPage || 1;
        }

        try {
            return Number.parseInt(window.sessionStorage.getItem(progressKey) || '1', 10) || 1;
        } catch {
            return 1;
        }
    }

    syncViewport();
    applyZoom();
    el.classList.toggle('is-spread', state.spread);
    spreadToggle?.setAttribute('aria-pressed', state.spread ? 'true' : 'false');

    session()
        .then((data) => {
            state.page = Math.min(Math.max(1, restorePage(data)), pagesCount);
            state.lastSaved = state.page;
            render();
        })
        .catch(() => {
            announce(labels.sessionFailed || '');
        });
}
