import '../css/guest-gate.css';
import { guestGate } from './lib/guest-gate.js';

const SWIPE_MAX_MS = 400;
const SWIPE_MIN_DX = 50;
const SWIPE_DY_RATIO = 0.7;
const PROGRESS_DEBOUNCE_MS = 600;
const ZOOM_STEPS = [0.5, 0.75, 1, 1.25, 1.5, 2, 3];
const HIGH_TIER_FROM = 1.5;
const SPREAD_QUERY = '(min-width: 1024px) and (min-aspect-ratio: 7/5)';
const SOUND_KEY = 'library.reader.sound';
const SOUND_VOLUME = 0.45;
const CHROME_IDLE_MS = 2500;
const COMPACT_QUERY = '(max-width: 640px)';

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
    // The preview bound, when this viewer is a guest reading a bounded preview. Every
    // page number that becomes a URL or a control goes through `effectiveMax`, never
    // through `pagesCount`: the credential is signed `pages:N`, so a request above the
    // bound is a 403 the reader should never make. `pagesCount` stays the book's real
    // length, because the counter says "page 5 of 212" on purpose.
    const previewPages = Number.parseInt(el.dataset.previewPages || '', 10);
    const previewing = Number.isInteger(previewPages) && previewPages > 0;
    const effectiveMax = previewing ? Math.min(previewPages, pagesCount) : pagesCount;
    // `previewing` is the viewer's state; `bounded` is only whether there are pages left
    // past the bound to blur. A book no longer than the bound is previewing and not
    // bounded: nothing is withheld, so nothing is blurred, but the invitation is still
    // owed — on the last page, once.
    const bounded = previewing && effectiveMax < pagesCount;
    const progressKey = `library.reader.${el.dataset.bookId || ''}`;
    // Drawing is a reading aid, not stored content: it lives in this tab and dies with
    // it. Session storage keeps a page's ink across a reload and across page turns
    // without a request per page.
    const inkKey = `library.ink.${el.dataset.bookId || ''}.`;
    const newInkId = () => globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`;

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
    const flipSoundUrl = el.dataset.flipSound || '';
    const soundToggle = el.querySelector('[data-reader-sound-toggle]');
    const soundIcons = {
        on: soundToggle?.querySelector('[data-reader-sound-icon="on"]') || null,
        off: soundToggle?.querySelector('[data-reader-sound-icon="off"]') || null,
    };
    const goto = el.querySelector('[data-reader-goto]');
    const gotoForm = el.querySelector('[data-reader-goto-form]');
    const gotoInput = el.querySelector('[data-reader-goto-input]');
    const closeLink = el.querySelector('[data-reader-close]');
    const range = el.querySelector('[data-reader-range]');
    const moreToggle = el.querySelector('[data-reader-more-toggle]');
    const morePanel = el.querySelector('[data-reader-more]');
    const toolbar = el.querySelector('.lr-toolbar');
    const bars = [el.querySelector('.lr-topbar'), toolbar].filter(Boolean);
    const finePointer = window.matchMedia('(pointer: fine)');
    const compactMedia = window.matchMedia(COMPACT_QUERY);
    let dragging = false;
    let slideCommit = null;
    let idleTimer = null;
    let tabbing = false;
    const drawings = new Map();
    const strokeHistory = [];
    let drawingTool = null;
    let inkColour = el.querySelector('[data-reader-colour]')?.dataset.readerColour || '#2563eb';
    let activeStroke = null;
    let activeErase = false;
    let erased = false;
    let touchTool = null;
    let turnSequence = 0;
    let cancelTurn = null;
    let soundOn = readSoundPreference();
    let flipSound = null;
    const turnModule = import('./library-page-turn.js').catch(() => null);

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

    // The registration gate the games already use: `role="dialog"`, `aria-modal`, an
    // `inert` seal over the content behind it, a capture-phase Escape, focus return and
    // the reshow cadence all come from there rather than from a second implementation.
    // The module builds the instance itself on import and publishes it; constructing a
    // second one over the same node gives two gates with independent state, each with its
    // own listeners, and a page that opens one through the other's event would leave this
    // reader believing no dialog is up.
    const gate = guestGate();
    const gateRoot = document.querySelector('[data-guest-gate]');
    const gateBody = gateRoot?.querySelector('[data-guest-gate-body]') || null;
    let endOfPreviewShown = false;
    let refusalAnnounced = false;

    // The gate offers no close callback, so the dialog's own `hidden` attribute is the
    // signal. A blur left over a page the guest is entitled to read — the page they were
    // on when they asked for a locked one — has to go when the dialog does; a blur at the
    // bound itself stays, because that is the boundary frame they came back to.
    if (gateRoot) {
        new MutationObserver(() => {
            if (gateRoot.hidden && state.page < effectiveMax) {
                clearBoundary();
            }
        }).observe(gateRoot, { attributes: true, attributeFilter: ['hidden'] });
    }

    // Registered here, before the gate adds its own capture listener on open, so this one
    // sees the gate still open for the very event that closes it.
    let gateHeldKey = false;

    document.addEventListener('keydown', (event) => {
        gateHeldKey = Boolean(gate) && gate.mode !== null && event.key === 'Escape';
    }, true);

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

        const payload = await response.json().catch(() => null);

        if (!response.ok) {
            // The cap answers 429 with its own code. Without this the reader would report
            // the refusal as a failed session: an empty frame and "could not load", with
            // no modal and no way to register — which is the one thing the cap exists to
            // offer.
            if (response.status === 429) {
                if (payload?.code === 'library_preview_exhausted') {
                    showRefusal(labels.previewExhausted);
                } else if (payload?.code === 'library_preview_unbound') {
                    showRefusal(labels.previewUnbound);
                }
            }

            throw new Error(String(response.status));
        }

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
        if (!state.spread || state.page >= effectiveMax) {
            return [state.page];
        }

        return [state.page, state.page + 1];
    }

    function renderSlot(slot, page, data, requestId) {
        const image = slot.querySelector('[data-reader-image]');
        const stateEl = slot.querySelector('[data-reader-state]');
        const retry = slot.querySelector('[data-reader-retry]');

        slot.hidden = false;
        slot.dataset.pageNumber = String(page);
        paintInk(slot);
        loadInk(page);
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
            if (loader.naturalWidth && loader.naturalHeight) {
                slot.style.setProperty('--lr-page-ratio', String(loader.naturalWidth / loader.naturalHeight));
            }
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
                if (page >= 1 && page <= effectiveMax) {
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
            // A refusal is not a fault. The cap and the unbound arm have already said
            // what happened, in the modal and in the live region; overwriting that with
            // "could not load" would be the second message a screen reader hears and the
            // only one it is left with.
            if (!refusalAnnounced) {
                announce(labels.sessionFailed || '');
            }

            refusalAnnounced = false;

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
        announceSlowLoad(requestId);
        maybeInviteAtEnd();
        prefetch(data);
    }

    function announceSlowLoad(requestId) {
        const said = live?.textContent;

        setTimeout(() => {
            if (requestId === state.request && live?.textContent === said && slots.some((slot) => !slot.hidden && slot.classList.contains('is-loading'))) {
                announce(labels.loading);
            }
        }, 500);
    }

    function updateChrome() {
        const pages = visiblePages();
        const label = pages.length > 1 ? `${pages[0]}–${pages[1]}` : String(state.page);

        if (!dragging) {
            showPosition(label);

            if (range) {
                range.value = String(state.page);
            }
        }

        announce(fill(labels.pageOf, { page: label, total: pagesCount }));
        markFilmstrip();
    }

    function showPosition(label) {
        if (counter) {
            counter.textContent = `${label} / ${pagesCount}`;
        }

        range?.setAttribute('aria-valuetext', fill(labels.pageOf, { page: label, total: pagesCount }));
    }

    function endDrag() {
        if (!dragging) {
            return;
        }

        dragging = false;
        range.value = String(state.page);

        const pages = visiblePages();
        showPosition(pages.length > 1 ? `${pages[0]}–${pages[1]}` : String(state.page));
    }

    function cancelDrag() {
        window.clearTimeout(slideCommit);
        slideCommit = null;
        endDrag();
    }

    function moreOpen() {
        return Boolean(morePanel?.classList.contains('is-open'));
    }

    function toggleMore(open) {
        if (open && filmstrip && !filmstrip.hidden) {
            toggleFilmstrip(false);
        }

        morePanel?.classList.toggle('is-open', open);
        moreToggle?.setAttribute('aria-expanded', String(open));
    }

    function closeOpenPanel() {
        if (moreOpen()) {
            toggleMore(false);
            moreToggle.focus();
        } else if (goto && !goto.hidden) {
            toggleGoto(false);
            el.querySelector('[data-reader-goto-open]')?.focus();
        } else if (filmstrip && !filmstrip.hidden) {
            toggleFilmstrip(false);
            filmstripToggle?.focus();
        } else {
            return false;
        }

        return true;
    }

    function immersive() {
        return document.fullscreenElement === el && finePointer.matches;
    }

    function chromeHeld() {
        return (goto && !goto.hidden)
            || (filmstrip && !filmstrip.hidden)
            || (gate && gate.mode !== null)
            || Boolean(drawingTool)
            || dragging
            || moreOpen()
            || bars.some((bar) => bar.matches(':hover') || (tabbing && bar.contains(document.activeElement)));
    }

    function wakeChrome() {
        window.clearTimeout(idleTimer);
        el.classList.remove('is-chrome-hidden');

        if (immersive()) {
            idleTimer = window.setTimeout(hideChrome, CHROME_IDLE_MS);
        }
    }

    function hideChrome() {
        if (!immersive()) {
            return;
        }

        if (chromeHeld()) {
            wakeChrome();

            return;
        }

        el.classList.add('is-chrome-hidden');
    }

    function syncImmersive() {
        el.classList.toggle('is-immersive', immersive());
        wakeChrome();
    }

    function announce(text) {
        if (live && text) {
            live.textContent = text;
        }
    }

    // The boundary is a presentation of a limit that already exists at the edge: the
    // credential is signed `pages:N`, so page N+1 is refused there whatever this code
    // does. Blurring the last allowed page is how the reader says so without holding
    // bytes it is pretending not to show.
    /**
     * Raises the gate's dismissible arm, optionally with a one-off message of its own.
     *
     * `apply(state)` is the gate's public API and the arm is chosen by the state:
     * `show_modal` raises the dismissible arm, `blocked` the one that cannot be left. The
     * boundary is dismissible on purpose — closing it leaves the guest on the last allowed
     * page rather than in a dead end. The copy the gate paints comes from the attribute it
     * read on construction, so a message for one occasion is written over it afterwards.
     */
    function raiseGate(message) {
        if (!gate) {
            return;
        }

        gate.apply({ ...(gate.state || {}), blocked: false, show_modal: true });
        wakeChrome();

        if (message && gateBody) {
            gateBody.textContent = message;
        }
    }

    function showBoundary() {
        el.classList.add('is-preview-boundary');
        announce(labels.lockedPage || '');
        raiseGate(null);

        // The dismissible arm traps Tab but does not seal, because a game behind it is
        // still playable. The blurred page behind this one is not: a keyboard must not
        // reach it. The gate's own `unseal()` clears this on close, because it looks for
        // exactly this attribute on `[data-guest-gate-seal]`.
        stage?.setAttribute('inert', '');
    }

    function clearBoundary() {
        el.classList.remove('is-preview-boundary');
        stage?.removeAttribute('inert');
    }

    /**
     * A refusal from the open endpoint. There is nothing to show behind it — the session
     * was never minted — so it carries its own sentence and no blur. The two refusals say
     * different things: a day already spent, or a browser that keeps no cookie, which has
     * no day to come back after.
     */
    function showRefusal(message) {
        refusalAnnounced = true;
        announce(message || '');
        raiseGate(message || null);
    }

    /**
     * A book no longer than the bound withholds nothing, so it gets no blurred frame and
     * no locked controls — but the invitation is still owed, once, on the last page.
     */
    function maybeInviteAtEnd() {
        if (!previewing || bounded || endOfPreviewShown || state.page < pagesCount) {
            return;
        }

        endOfPreviewShown = true;
        raiseGate(null);
    }

    function goTo(page, { save = true } = {}) {
        const wanted = Math.max(1, Math.round(page));

        // A page above the bound is never fetched. The boundary frame is the last allowed
        // page, blurred, with the modal over it — so no request is made that is expected
        // to fail, and a real 403 stays what it is: a fault, not a gate.
        if (bounded && wanted > effectiveMax) {
            showBoundary();

            if (state.page === effectiveMax) {
                return;
            }

            page = effectiveMax;
        }

        const target = Math.min(Math.max(1, Math.round(page)), effectiveMax);

        if (target === state.page) {
            return;
        }

        clearBoundary();

        playFlip();
        animateTurn(Math.sign(target - state.page), target);
        state.page = target;
        render();

        if (save) {
            rememberPage();
        }
    }

    function animateTurn(direction, target) {
        const sequence = ++turnSequence;
        cancelTurn?.();
        cancelTurn = null;
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || !state.session) return;
        const spread = state.spread && state.page < effectiveMax && target < effectiveMax;
        const count = spread ? 2 : 1;
        const current = slots.slice(0, count);
        if (current.some((slot) => slot.hidden || slot.classList.contains('is-loading') || !slot.querySelector('[data-reader-image]')?.getAttribute('src'))) return;
        const before = current.map((slot) => {
            const face = document.createElement('div');
            face.className = 'lr-turn-content';
            face.appendChild(slot.querySelector('[data-reader-image]').cloneNode());
            const ink = slot.querySelector('[data-reader-ink]');
            if (ink) face.appendChild(ink.cloneNode(true));
            return face;
        });
        const after = Array.from({ length: count }, (_, index) => {
            const face = document.createElement('div');
            face.className = 'lr-turn-content';
            const img = document.createElement('img');
            img.src = pageUrl(state.session, target + index, tierFor(state.zoom));
            img.alt = '';
            face.appendChild(img);
            const existingInk = current[0].querySelector('[data-reader-ink]');
            if (existingInk && drawings.has(String(target + index))) {
                face.dataset.pageNumber = String(target + index);
                face.appendChild(existingInk.cloneNode(false));
                paintInk(face);
            }
            return face;
        });
        turnModule.then((module) => {
            if (!module || sequence !== turnSequence) return;
            try {
                const turn = module.turnPages(spreadEl, before, after, direction, spread);
                cancelTurn = turn.cancel;
                turn.done.catch(() => {}).finally(() => {
                    if (sequence === turnSequence) cancelTurn = null;
                });
            } catch {
                // Navigation remains usable if an animation cannot be created.
            }
        });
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
        spreadEl.style.zoom = String(state.zoom);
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
            const locked = bounded && page > effectiveMax;

            button.type = 'button';
            button.className = locked ? 'lr-thumb lr-thumb--locked' : 'lr-thumb';
            button.dataset.readerThumb = String(page);
            button.textContent = String(page);
            button.setAttribute('aria-label', locked
                ? `${fill(labels.pageLabel, { page })} — ${labels.lockedPage || ''}`.trim()
                : fill(labels.pageLabel, { page }));

            if (locked) {
                // A locked thumb opens the modal instead of navigating; it is not
                // disabled, because a control a keyboard cannot reach cannot explain
                // itself.
                button.dataset.readerThumbLocked = '1';
            }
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
                filmstripTrack.scrollLeft = thumb.offsetLeft - filmstripTrack.offsetLeft
                    - (filmstripTrack.clientWidth - thumb.offsetWidth) / 2;
            }
        });
    }

    function toggleFilmstrip(force) {
        const open = force ?? filmstrip.hidden;

        if (open) {
            toggleMore(false);
            buildFilmstrip();
        }

        filmstrip.hidden = !open;
        filmstripToggle?.setAttribute('aria-pressed', open ? 'true' : 'false');
        markFilmstrip();
    }

    function toggleGoto(open) {
        goto.hidden = !open;

        if (open) {
            toggleMore(false);
            gotoInput.max = String(effectiveMax);
            gotoInput.value = String(state.page);
            gotoInput.focus();
            gotoInput.select();
        }
    }

    function readSoundPreference() {
        try {
            return window.localStorage.getItem(SOUND_KEY) !== '0';
        } catch {
            return true;
        }
    }

    function setSound(next) {
        soundOn = next;
        soundToggle?.setAttribute('aria-pressed', next ? 'true' : 'false');

        if (soundIcons.on && soundIcons.off) {
            soundIcons.on.hidden = !next;
            soundIcons.off.hidden = next;
        }

        if (soundToggle && labels.soundOn && labels.soundOff) {
            const label = next ? labels.soundOn : labels.soundOff;
            soundToggle.setAttribute('aria-label', label);
            soundToggle.setAttribute('title', label);
        }

        try {
            window.localStorage.setItem(SOUND_KEY, next ? '1' : '0');
        } catch {
            // A blocked storage costs the preference, not the reader.
        }
    }

    function playFlip() {
        if (!soundOn || !flipSoundUrl) {
            return;
        }

        try {
            if (!flipSound) {
                flipSound = new Audio(flipSoundUrl);
                flipSound.preload = 'auto';
                flipSound.volume = SOUND_VOLUME;
            }

            flipSound.currentTime = 0;
            flipSound.play()?.catch(() => {});
        } catch {
            // Playback the browser refuses is not a reason to stop reading.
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

    function storeInk(page) {
        try {
            const strokes = drawings.get(String(page)) || [];

            if (strokes.length === 0) {
                window.sessionStorage.removeItem(inkKey + page);

                return;
            }

            window.sessionStorage.setItem(inkKey + page, JSON.stringify(strokes));
        } catch {
            // The drawing still lives in memory for as long as the reader is open.
        }
    }

    function loadInk(page) {
        const key = String(page);

        if (drawings.has(key)) {
            return;
        }

        let stored = null;

        try {
            stored = JSON.parse(window.sessionStorage.getItem(inkKey + key));
        } catch {
            stored = null;
        }

        drawings.set(key, Array.isArray(stored) ? stored.filter((stroke) => Array.isArray(stroke?.points)) : []);
        redrawInkPage(key);
    }

    function redrawInkPage(page) {
        for (let i = strokeHistory.length - 1; i >= 0; i -= 1) {
            if (strokeHistory[i].page === page) strokeHistory.splice(i, 1);
        }
        (drawings.get(page) || []).forEach((stroke) => strokeHistory.push({ page, stroke }));
        slots.filter((slot) => slot.dataset.pageNumber === page && !slot.hidden).forEach(paintInk);
    }

    function paintInk(slot) {
        const svg = slot.querySelector('[data-reader-ink]');
        if (!svg) return;
        svg.replaceChildren();
        for (const stroke of drawings.get(slot.dataset.pageNumber) || []) {
            const line = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
            line.setAttribute('points', stroke.points.map((point) => point.join(',')).join(' '));
            line.setAttribute('fill', 'none');
            line.setAttribute('stroke', stroke.colour || (stroke.tool === 'marker' ? '#facc15' : '#2563eb'));
            line.setAttribute('stroke-width', stroke.tool === 'marker' ? '22' : '5');
            line.setAttribute('stroke-opacity', stroke.tool === 'marker' ? '0.4' : '1');
            line.setAttribute('stroke-linecap', 'round');
            line.setAttribute('stroke-linejoin', 'round');
            svg.appendChild(line);
        }
    }

    function setDrawingTool(tool) {
        drawingTool = drawingTool === tool ? null : tool;
        el.classList.toggle('is-drawing', !!drawingTool);
        el.querySelectorAll('[data-reader-draw]').forEach((button) => {
            button.setAttribute('aria-pressed', String(button.dataset.readerDraw === drawingTool));
        });
    }

    slots.forEach((slot) => {
        const svg = slot.querySelector('[data-reader-ink]');
        if (!svg) return;
        const eraseAt = (event) => {
            const rect = svg.getBoundingClientRect();
            const strokes = drawings.get(slot.dataset.pageNumber) || [];
            const x = event.clientX - rect.left;
            const y = event.clientY - rect.top;
            const radius = event.pointerType === 'touch' ? 22 : 12;
            const near = (a, b) => {
                const ax = a[0] * rect.width / 1000;
                const ay = a[1] * rect.height / 1000;
                const bx = b[0] * rect.width / 1000;
                const by = b[1] * rect.height / 1000;
                const dx = bx - ax;
                const dy = by - ay;
                const length = dx * dx + dy * dy;
                const t = length ? Math.max(0, Math.min(1, ((x - ax) * dx + (y - ay) * dy) / length)) : 0;
                return Math.hypot(x - ax - t * dx, y - ay - t * dy) <= radius;
            };
            const index = strokes.findLastIndex((stroke) => stroke.points.some((point, i) => near(point, stroke.points[i + 1] || point)));
            if (index < 0) return;
            const removed = strokes.splice(index, 1)[0];
            const historyIndex = strokeHistory.findLastIndex((entry) => entry.stroke === removed);
            if (historyIndex >= 0) strokeHistory.splice(historyIndex, 1);
            erased = true;
            paintInk(slot);
        };
        const addPoint = (event) => {
            const rect = svg.getBoundingClientRect();
            const strokes = drawings.get(slot.dataset.pageNumber) || [];
            const totalPoints = strokes.reduce((total, stroke) => total + stroke.points.length, 0);
            if (!rect.width || !rect.height || activeStroke.points.length >= 500) return;
            if (totalPoints >= 19999) {
                return;
            }
            const point = [
                Math.round(Math.max(0, Math.min(1000, (event.clientX - rect.left) / rect.width * 1000)) * 10) / 10,
                Math.round(Math.max(0, Math.min(1000, (event.clientY - rect.top) / rect.height * 1000)) * 10) / 10,
            ];
            const previous = activeStroke.points.at(-1);
            if (previous && Math.hypot(point[0] - previous[0], point[1] - previous[1]) < 1) return;
            activeStroke.points.push(point);
            let line = svg.lastElementChild;
            if (activeStroke.points.length === 1) {
                paintInk(slot);
                line = svg.lastElementChild;
            }
            line?.setAttribute('points', activeStroke.points.map((item) => item.join(',')).join(' '));
        };
        svg.addEventListener('pointerdown', (event) => {
            if (!drawingTool || event.button !== 0 || slot.classList.contains('is-loading')) return;
            loadInk(slot.dataset.pageNumber);
            event.preventDefault();
            event.stopPropagation();
            const strokes = drawings.get(slot.dataset.pageNumber) || [];
            if (drawingTool === 'eraser') {
                activeErase = true;
                erased = false;
                svg.setPointerCapture(event.pointerId);
                eraseAt(event);
                return;
            }
            if (strokes.length >= 200 || strokes.reduce((total, stroke) => total + stroke.points.length, 0) >= 19999) {
                return;
            }
            activeStroke = { id: newInkId(), tool: drawingTool, colour: inkColour, points: [] };
            strokes.push(activeStroke);
            drawings.set(slot.dataset.pageNumber, strokes);
            strokeHistory.push({ page: slot.dataset.pageNumber, stroke: activeStroke });
            svg.setPointerCapture(event.pointerId);
            addPoint(event);
        });
        svg.addEventListener('pointermove', (event) => {
            if (!svg.hasPointerCapture(event.pointerId)) return;
            if (activeStroke) addPoint(event);
            else if (activeErase) eraseAt(event);
        });
        const finish = (event) => {
            if (svg.hasPointerCapture(event.pointerId)) {
                if (activeStroke?.points.length === 1) activeStroke.points.push([...activeStroke.points[0]]);
                activeStroke = null;
                const shouldSave = !activeErase || erased;
                activeErase = false;
                svg.releasePointerCapture(event.pointerId);
                paintInk(slot);
                if (shouldSave) storeInk(slot.dataset.pageNumber);
            }
        };
        svg.addEventListener('pointerup', finish);
        svg.addEventListener('pointercancel', finish);
    });

    // A touch drawing gesture can suppress the following compatibility click in
    // mobile browsers. Select a drawing tool on touch release and consume its click.
    el.addEventListener('pointerup', (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-reader-draw]') : null;
        if (event.pointerType !== 'touch' || !button) return;
        setDrawingTool(button.dataset.readerDraw);
        touchTool = button;
        window.setTimeout(() => { if (touchTool === button) touchTool = null; }, 800);
    });

    el.addEventListener('click', (event) => {
        // Every control carries its icon as an inline <svg>, and that icon is what the
        // pointer lands on. An SVGElement is not an HTMLElement, so narrowing to
        // HTMLElement here dropped every click that hit an icon: the page did not turn
        // and nothing was reported. Element is the type `closest()` is defined on.
        const target = event.target instanceof Element ? event.target : null;

        if (!target) {
            return;
        }

        tabbing ||= event.detail === 0;

        if (target.closest('[data-reader-colour]')) {
            const swatch = target.closest('[data-reader-colour]');
            inkColour = swatch.dataset.readerColour;
            el.querySelectorAll('[data-reader-colour]').forEach((item) => {
                item.setAttribute('aria-pressed', String(item === swatch));
            });

            if (!drawingTool || drawingTool === 'eraser') {
                setDrawingTool('pen');
            }
        } else if (target.closest('[data-reader-draw]')) {
            const button = target.closest('[data-reader-draw]');
            if (button === touchTool) {
                touchTool = null;
                return;
            }
            setDrawingTool(button.dataset.readerDraw);
        } else if (target.closest('[data-reader-undo]') || target.closest('[data-reader-clear]')) {
            const visible = slots.filter((item) => !item.hidden);
            const pageNumbers = visible.map((slot) => slot.dataset.pageNumber);
            if (target.closest('[data-reader-clear]')) {
                pageNumbers.forEach((page) => drawings.delete(page));
                for (let i = strokeHistory.length - 1; i >= 0; i -= 1) {
                    if (pageNumbers.includes(strokeHistory[i].page)) strokeHistory.splice(i, 1);
                }
            } else {
                const index = strokeHistory.findLastIndex((entry) => pageNumbers.includes(entry.page));
                if (index >= 0) {
                    const entry = strokeHistory.splice(index, 1)[0];
                    const strokes = drawings.get(entry.page);
                    const strokeIndex = strokes?.indexOf(entry.stroke) ?? -1;
                    if (strokeIndex >= 0) strokes.splice(strokeIndex, 1);
                }
            }
            visible.forEach(paintInk);
            visible.forEach((slot) => storeInk(slot.dataset.pageNumber));
        } else if (target.closest('[data-reader-prev]')) {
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
        } else if (target.closest('[data-reader-sound-toggle]')) {
            setSound(!soundOn);
        } else if (target.closest('[data-reader-more-toggle]')) {
            toggleMore(!moreOpen());
        } else if (target.closest('[data-reader-goto-open]')) {
            toggleGoto(true);
        } else if (target.closest('[data-reader-goto-cancel]')) {
            toggleGoto(false);
        } else if (target.closest('[data-reader-retry]')) {
            render();
        } else if (target.closest('[data-reader-thumb]')) {
            const thumb = target.closest('[data-reader-thumb]');

            if (thumb.dataset.readerThumbLocked === '1') {
                // Land on the last allowed page first: the boundary frame is that page
                // blurred, never whichever page the guest happened to be reading.
                goTo(effectiveMax);
                showBoundary();
            } else {
                goTo(Number.parseInt(thumb.dataset.readerThumb, 10));
            }
        }
    });

    gotoForm?.addEventListener('submit', (event) => {
        event.preventDefault();
        goTo(Number.parseInt(gotoInput.value, 10) || state.page);
        toggleGoto(false);
    });

    if (range) {
        range.max = String(effectiveMax);

        range.addEventListener('pointerdown', (event) => {
            if (event.button !== 0) {
                return;
            }

            dragging = true;
        });
        range.addEventListener('input', () => {
            dragging = true;
            showPosition(range.value);
        });
        range.addEventListener('change', () => {
            const page = Number.parseInt(range.value, 10);

            window.clearTimeout(slideCommit);
            slideCommit = window.setTimeout(() => {
                slideCommit = null;
                dragging = false;
                goTo(page);
            }, 0);
        });
        range.addEventListener('pointerup', () => window.setTimeout(() => {
            if (slideCommit === null) {
                endDrag();
            }
        }, 0));
        range.addEventListener('pointercancel', cancelDrag);
        range.addEventListener('blur', cancelDrag);
    }

    document.addEventListener('pointerdown', (event) => {
        tabbing = false;
        wakeChrome();

        if (moreOpen() && !morePanel.contains(event.target) && !moreToggle.contains(event.target)) {
            toggleMore(false);
        }
    }, true);
    document.addEventListener('pointermove', wakeChrome, { capture: true, passive: true });
    document.addEventListener('keydown', (event) => {
        tabbing ||= event.key === 'Tab';
        wakeChrome();
    }, true);
    document.addEventListener('fullscreenchange', syncImmersive);
    finePointer.addEventListener('change', syncImmersive);
    compactMedia.addEventListener('change', () => {
        if (!compactMedia.matches) {
            toggleMore(false);
        }
    });

    const barSizes = new ResizeObserver((entries) => entries.forEach(({ target }) => {
        el.style.setProperty(target === toolbar ? '--lr-toolbar-size' : '--lr-topbar-size', `${target.offsetHeight}px`);
    }));
    bars.forEach((bar) => barSizes.observe(bar, { box: 'border-box' }));

    document.addEventListener('keydown', (event) => {
        const escapesControl = event.key === 'Escape' && (moreOpen() || !goto.hidden);

        if (event.target === range && (event.ctrlKey || event.metaKey) && event.key.startsWith('Arrow')) {
            event.preventDefault();

            return;
        }

        if ((typingInInput(event.target) && event.target !== range && !escapesControl) || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        // The Escape that dismissed the gate is not an Escape for the book. The gate's own
        // handler runs in the capture phase and closes itself there, so by the time this
        // one runs its mode is already null — hence the flag, set by a capture listener
        // registered before the gate's. Swallowing the key globally inside the shared gate
        // module would have been the shorter fix and the wrong one: an overlay seals the
        // keyboard for itself, it does not take the key away from the whole page.
        if (gateHeldKey) {
            gateHeldKey = false;

            return;
        }

        if (gate && gate.mode !== null) {
            return;
        }

        if (event.key === 'Escape' && closeOpenPanel()) {
            event.preventDefault();

            return;
        }

        const step = state.spread ? 2 : 1;

        const sliderKeys = { ArrowUp: 'ArrowRight', ArrowDown: 'ArrowLeft' };
        const key = event.target === range ? sliderKeys[event.key] || event.key : event.key;

        switch (key) {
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
                goTo(effectiveMax);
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
                if (!document.fullscreenElement) {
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
            if (drawingTool) return;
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

        if (drawingTool || state.zoom > 1 || elapsed > SWIPE_MAX_MS || Math.abs(dx) < SWIPE_MIN_DX || Math.abs(dy) > SWIPE_DY_RATIO * Math.abs(dx)) {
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
    setSound(soundOn);

    session()
        .then((data) => {
            state.page = Math.min(Math.max(1, restorePage(data)), effectiveMax);
            state.lastSaved = state.page;
            render();
        })
        .catch(() => {
            // Same rule as in `render()`: a refusal has already spoken for itself.
            if (!refusalAnnounced) {
                announce(labels.sessionFailed || '');
            }

            refusalAnnounced = false;
        });
}
