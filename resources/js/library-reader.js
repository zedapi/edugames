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
    const annotationsUrl = el.dataset.annotationsUrl || '';
    const inkPrefix = `library.ink.${el.dataset.readerUser || ''}.${el.dataset.bookId || ''}.`;
    const newInkId = () => globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`;
    let inkTab = '';
    try {
        inkTab = window.sessionStorage.getItem(inkPrefix + 'tab') || newInkId();
        window.sessionStorage.setItem(inkPrefix + 'tab', inkTab);
    } catch { inkTab = `${Date.now()}-${Math.random()}`; }
    const inkKey = `${inkPrefix}${inkTab}.`;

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
    const inkStatus = el.querySelector('[data-reader-ink-status]');
    const drawings = new Map();
    const inkPages = new Map();
    const strokeHistory = [];
    let drawingTool = null;
    let activeStroke = null;
    let activeErase = false;
    let erased = false;
    let touchTool = null;
    let turnSequence = 0;
    let cancelTurn = null;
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
        const spread = state.spread && state.page < pagesCount && target < pagesCount;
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
                filmstripTrack.scrollLeft = thumb.offsetLeft - filmstripTrack.offsetLeft
                    - (filmstripTrack.clientWidth - thumb.offsetWidth) / 2;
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

    function inkMessage(message) {
        if (inkStatus) inkStatus.textContent = message || '';
    }

    function inkUrl(page) {
        return annotationsUrl.replace('{page}', String(page));
    }

    function backupInk(page, strokes) {
        try {
            window.localStorage.setItem(inkKey + page, JSON.stringify({ strokes, base: inkPages.get(page)?.base || [] }));
        } catch {
            // The server remains the primary store if local storage is unavailable.
        }
    }

    // A backup is written under this tab's own id, so a tab that is closed before its
    // retry succeeds would leave work no later tab ever reads and a key nothing ever
    // removes. Every tab's backup for the page is collected instead, merged into what
    // the server holds, and dropped once the merge is saved.
    function pendingInkKeys(page) {
        const keys = [];
        try {
            for (let index = 0; index < window.localStorage.length; index += 1) {
                const key = window.localStorage.key(index);
                if (key && key.startsWith(inkPrefix) && key.endsWith(`.${page}`)) keys.push(key);
            }
        } catch {
            // The server remains the primary store if local storage is unavailable.
        }
        return keys;
    }

    function dropPendingInk(entry, page) {
        try {
            window.localStorage.removeItem(inkKey + page);
            for (const key of entry.pendingKeys || []) window.localStorage.removeItem(key);
        } catch {
            // The server remains the primary store if local storage is unavailable.
        }
        entry.pendingKeys = [];
    }

    function mergeInk(base, local, remote) {
        const baseIds = new Set(base.map((stroke) => stroke.id));
        const localIds = new Set(local.map((stroke) => stroke.id));
        const remoteIds = new Set(remote.map((stroke) => stroke.id));
        return [
            ...remote.filter((stroke) => !baseIds.has(stroke.id) || localIds.has(stroke.id)),
            ...local.filter((stroke) => !baseIds.has(stroke.id) && !remoteIds.has(stroke.id)),
        ];
    }

    async function fetchInk(page) {
        const response = await fetch(inkUrl(page), { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!response.ok) throw new Error(String(response.status));
        return response.json();
    }

    function redrawInkPage(page) {
        for (let i = strokeHistory.length - 1; i >= 0; i -= 1) {
            if (strokeHistory[i].page === page) strokeHistory.splice(i, 1);
        }
        (drawings.get(page) || []).forEach((stroke) => strokeHistory.push({ page, stroke }));
        slots.filter((slot) => slot.dataset.pageNumber === page && !slot.hidden).forEach(paintInk);
    }

    function loadInk(page) {
        const key = String(page);
        if (inkPages.has(key)) return;
        const entry = { loaded: !annotationsUrl, saving: false, revision: 0, serverRevision: 0, base: [], timer: null, pendingKeys: [] };
        inkPages.set(key, entry);
        if (!annotationsUrl) return;
        inkMessage(labels.inkLoading);
        fetchInk(key)
            .then((data) => {
                const remote = Array.isArray(data.strokes) ? data.strokes : [];
                entry.base = remote.slice();
                entry.serverRevision = Number(data.revision) || 0;
                entry.pendingKeys = pendingInkKeys(key);
                let merged = remote;
                let hasPending = false;
                for (const storageKey of entry.pendingKeys) {
                    let pending = null;
                    try { pending = JSON.parse(window.localStorage.getItem(storageKey)); } catch { /* unavailable */ }
                    if (!Array.isArray(pending?.strokes) || !Array.isArray(pending?.base)) continue;
                    merged = mergeInk(pending.base, pending.strokes, merged);
                    hasPending = true;
                }
                drawings.set(key, merged);
                entry.loaded = true;
                redrawInkPage(key);
                if (hasPending) scheduleInkSave(key);
                else inkMessage('');
            })
            .catch(() => {
                inkPages.delete(key);
                inkMessage(labels.inkFailed);
                window.setTimeout(() => {
                    if (slots.some((slot) => !slot.hidden && slot.dataset.pageNumber === key)) loadInk(key);
                }, 5000);
            });
    }

    function scheduleInkSave(page) {
        if (!annotationsUrl) return;
        const key = String(page);
        const entry = inkPages.get(key);
        if (!entry?.loaded) return;
        entry.revision += 1;
        backupInk(key, drawings.get(key) || []);
        inkMessage(labels.inkSaving);
        window.clearTimeout(entry.timer);
        entry.timer = window.setTimeout(() => saveInk(key), 600);
    }

    async function saveInk(page) {
        const entry = inkPages.get(page);
        if (!entry || entry.saving) return;
        entry.saving = true;
        const revision = entry.revision;
        const strokes = JSON.parse(JSON.stringify(drawings.get(page) || []));
        try {
            const response = await fetch(inkUrl(page), {
                method: 'PUT', credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json', Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({ strokes, revision: entry.serverRevision }),
            });
            if (response.status === 409) {
                const latest = await fetchInk(page);
                const remote = Array.isArray(latest.strokes) ? latest.strokes : [];
                drawings.set(page, mergeInk(entry.base, drawings.get(page) || [], remote));
                entry.base = remote.slice();
                entry.serverRevision = Number(latest.revision) || 0;
                backupInk(page, drawings.get(page));
                redrawInkPage(page);
                entry.saving = false;
                entry.timer = window.setTimeout(() => saveInk(page), 300);
                return;
            }
            if (!response.ok) throw new Error(String(response.status));
            const result = await response.json();
            entry.serverRevision = Number(result.revision);
            entry.base = strokes;
            if (entry.revision === revision) {
                dropPendingInk(entry, page);
                inkMessage(labels.inkSaved);
            }
        } catch {
            inkMessage(labels.inkFailed);
            window.clearTimeout(entry.timer);
            entry.timer = window.setTimeout(() => saveInk(page), 5000);
            entry.saving = false;
            return;
        }
        entry.saving = false;
        if (entry.revision !== revision) saveInk(page);
    }

    function paintInk(slot) {
        const svg = slot.querySelector('[data-reader-ink]');
        if (!svg) return;
        svg.replaceChildren();
        for (const stroke of drawings.get(slot.dataset.pageNumber) || []) {
            const line = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
            line.setAttribute('points', stroke.points.map((point) => point.join(',')).join(' '));
            line.setAttribute('fill', 'none');
            line.setAttribute('stroke', stroke.tool === 'marker' ? '#facc15' : '#2563eb');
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
                inkMessage(labels.inkLimit);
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
            if (annotationsUrl && !inkPages.get(slot.dataset.pageNumber)?.loaded) {
                inkMessage(labels.inkLoading);
                loadInk(slot.dataset.pageNumber);
                return;
            }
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
                inkMessage(labels.inkLimit);
                return;
            }
            activeStroke = { id: newInkId(), tool: drawingTool, points: [] };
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
                if (shouldSave) scheduleInkSave(slot.dataset.pageNumber);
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

        if (target.closest('[data-reader-draw]')) {
            const button = target.closest('[data-reader-draw]');
            if (button === touchTool) {
                touchTool = null;
                return;
            }
            setDrawingTool(button.dataset.readerDraw);
        } else if (target.closest('[data-reader-undo]') || target.closest('[data-reader-clear]')) {
            const visible = slots.filter((item) => !item.hidden);
            if (annotationsUrl && visible.some((slot) => !inkPages.get(slot.dataset.pageNumber)?.loaded)) {
                inkMessage(labels.inkLoading);
                return;
            }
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
            visible.forEach((slot) => scheduleInkSave(slot.dataset.pageNumber));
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
        } else if (target.closest('[data-reader-fit]')) {
            setZoom((stage.clientWidth - 80) / spreadEl.offsetWidth);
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
