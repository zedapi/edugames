const GATE_CODE = 'guest_round_quota';
const STATE_EVENT = 'guest-gate:state';
const FULLSCREEN_EVENTS = ['fullscreenchange', 'webkitfullscreenchange'];

function parseJson(raw) {
    if (typeof raw !== 'string' || raw === '') {
        return null;
    }

    try {
        return JSON.parse(raw);
    } catch {
        return null;
    }
}

function asState(value) {
    return value && typeof value === 'object' && !Array.isArray(value) ? value : null;
}

export function isQuotaRefusal(status, data) {
    return Number(status) === 403 && asState(data)?.code === GATE_CODE;
}

export function readGateState(data) {
    const body = asState(data);

    if (!body) {
        return null;
    }

    return asState(body.guest_gate)
        || asState(body.guestGate)
        || asState(asState(body.data)?.guest_gate)
        || asState(asState(body.data)?.guestGate);
}

function focusable(dialog) {
    const nodes = dialog?.querySelectorAll?.(
        'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"]), input:not([disabled])'
    );

    return Array.from(nodes || []).filter((node) => node.hidden !== true);
}

function formatResetTime(value, locale) {
    if (typeof value !== 'string' || value === '') {
        return '';
    }

    const at = new Date(value);

    if (Number.isNaN(at.getTime())) {
        return '';
    }

    const sameDay = at.toDateString() === new Date().toDateString();

    try {
        return sameDay
            ? at.toLocaleTimeString(locale || undefined, { hour: '2-digit', minute: '2-digit' })
            : at.toLocaleString(locale || undefined, { dateStyle: 'short', timeStyle: 'short' });
    } catch {
        return at.toISOString().slice(0, 16).replace('T', ' ');
    }
}

export function createGuestGate({ root, doc = document, win = window } = {}) {
    if (!root) {
        return null;
    }

    const dialog = root.querySelector('[data-guest-gate-dialog]');
    const title = root.querySelector('[data-guest-gate-title]');
    const body = root.querySelector('[data-guest-gate-body]');
    const resets = root.querySelector('[data-guest-gate-resets]');
    const dismiss = root.querySelector('[data-guest-gate-dismiss]');
    let copy = parseJson(root.getAttribute('data-copy')) || {};
    let localUrls = {};

    let state = asState(parseJson(root.getAttribute('data-state')));
    let mode = null;
    let restoreTo = null;

    const sealed = () => Array.from(doc.querySelectorAll?.('[data-guest-gate-seal]') || []);
    const playButtons = () => Array.from(doc.querySelectorAll?.('[data-guest-gate-play]') || []);

    function setUrls() {
        const map = {
            '[data-guest-gate-google]': localUrls.google || state?.google_url,
            '[data-guest-gate-register]': localUrls.register || state?.register_url,
            '[data-guest-gate-login]': localUrls.login || state?.login_url,
        };

        Object.entries(map).forEach(([selector, url]) => {
            const node = root.querySelector(selector);

            if (!node || typeof url !== 'string' || url === '') {
                return;
            }

            const path = doc.location ? `${doc.location.pathname}${doc.location.search}` : '';

            node.setAttribute('href', path === '' ? url : `${url}${url.includes('?') ? '&' : '?'}path=${encodeURIComponent(path)}`);
        });
    }

    function arm(next) {
        return next === 'hard' && state?.variant === 'unbound' && copy.unbound ? 'unbound' : next;
    }

    function setCopy(next) {
        const texts = copy[arm(next)] || {};

        if (title && typeof texts.title === 'string') {
            title.textContent = texts.title;
        }

        if (body && typeof texts.body === 'string') {
            body.textContent = texts.body;
        }

        if (!resets) {
            return;
        }

        // A visitor with no durable identity has no day to wait for, so no reset line.
        const at = arm(next) === 'hard' ? formatResetTime(state?.resets_at, doc.documentElement?.lang) : '';
        const line = typeof copy.resets === 'string' && at !== '' ? copy.resets.replace(':time', at) : '';

        resets.textContent = line;
        resets.hidden = line === '';
    }

    function markPlayButtons() {
        const blocked = Boolean(state?.blocked);

        playButtons().forEach((node) => {
            if (blocked) {
                node.setAttribute('aria-disabled', 'true');
                node.setAttribute('aria-describedby', dialog?.getAttribute('aria-describedby') || '');

                return;
            }

            node.removeAttribute('aria-disabled');
            node.removeAttribute('aria-describedby');
        });
    }

    function trapFocus(event) {
        const nodes = focusable(dialog);

        if (nodes.length === 0) {
            return;
        }

        const first = nodes[0];
        const last = nodes[nodes.length - 1];
        const active = doc.activeElement;

        if (event.shiftKey && (active === first || active === dialog)) {
            event.preventDefault();
            last.focus?.();

            return;
        }

        if (!event.shiftKey && active === last) {
            event.preventDefault();
            first.focus?.();
        }
    }

    // The board keeps its own key handlers on `document`, so a hard refusal has to seal
    // the keyboard as well as the pointer: `inert` alone leaves the game playable.
    function onKeydown(event) {
        if (mode === null) {
            return;
        }

        if (mode === 'soft') {
            if (event.key === 'Escape') {
                event.preventDefault();
                close();
            } else if (event.key === 'Tab') {
                trapFocus(event);
            }

            return;
        }

        if (event.key === 'Tab') {
            trapFocus(event);

            return;
        }

        if (!dialog?.contains?.(event.target)) {
            event.preventDefault();
        }

        // Keep document-level game handlers asleep, while leaving the modal
        // controls' native default actions available.
        event.stopImmediatePropagation();
    }

    function unseal() {
        sealed().forEach((node) => node.removeAttribute('inert'));
    }

    function leaveFullscreen() {
        const shown = doc.fullscreenElement || doc.webkitFullscreenElement;

        if (!shown || shown.contains(root)) {
            return;
        }

        const leave = doc.exitFullscreen || doc.webkitExitFullscreen;

        leave?.call(doc)?.catch?.(() => {});
    }

    function open(next) {
        leaveFullscreen();
        setUrls();
        setCopy(next);

        if (dismiss) {
            dismiss.hidden = next !== 'soft';
        }

        if (mode === null) {
            restoreTo = doc.activeElement || null;
            doc.addEventListener('keydown', onKeydown, true);
            FULLSCREEN_EVENTS.forEach((type) => doc.addEventListener(type, leaveFullscreen));
        }

        mode = next;
        root.hidden = false;
        doc.body?.classList?.add('guest-gate-open');

        if (next === 'hard') {
            sealed().forEach((node) => node.setAttribute('inert', ''));
        } else {
            unseal();
        }

        const target = dialog?.querySelector?.('[data-guest-gate-initial-focus]') || focusable(dialog)[0] || dialog;

        if (typeof win.requestAnimationFrame === 'function') {
            win.requestAnimationFrame(() => target?.focus?.({ preventScroll: true }));
        } else {
            target?.focus?.({ preventScroll: true });
        }
    }

    function close(force = false) {
        if (mode === null) {
            return;
        }

        // A hard refusal is never dismissed: the day is spent until it resets.
        if (mode === 'hard' && !force) {
            return;
        }

        mode = null;
        root.hidden = true;
        unseal();
        doc.removeEventListener('keydown', onKeydown, true);
        FULLSCREEN_EVENTS.forEach((type) => doc.removeEventListener(type, leaveFullscreen));
        doc.body?.classList?.remove('guest-gate-open');

        const back = restoreTo;
        restoreTo = null;

        if (back && typeof back.focus === 'function' && (doc.contains?.(back) ?? true)) {
            back.focus({ preventScroll: true });
        }
    }

    function apply(next) {
        const incoming = asState(next);

        if (!incoming) {
            return mode;
        }

        state = incoming;
        markPlayButtons();

        if (incoming.blocked) {
            open('hard');
        } else if (incoming.show_modal) {
            if (mode === 'hard') {
                close(true);
            }

            open('soft');
        } else if (mode !== null) {
            // A fresh successful response can clear a previously shown gate. This
            // is an internal state transition, not a user dismissal of a hard arm.
            close(true);
        }

        return mode;
    }

    function applyResponse(status, data) {
        const incoming = readGateState(data);

        if (incoming === null) {
            return mode;
        }

        if (isQuotaRefusal(status, data)) {
            return apply({ ...incoming, blocked: true });
        }

        return apply(incoming);
    }

    function setLabel(name, text) {
        const node = root.querySelector(`[data-guest-gate-${name}-label]`);

        if (node && typeof text === 'string') {
            node.textContent = text;
        }
    }

    function localize({ copy: nextCopy, actions, urls } = {}) {
        copy = asState(nextCopy) || copy;
        localUrls = { ...localUrls, ...asState(urls) };

        setLabel('google', actions?.google);
        setLabel('register', actions?.register);
        setLabel('login', actions?.login);
        setLabel('dismiss', asState(nextCopy)?.actions?.dismiss);

        if (mode !== null) {
            setUrls();
            setCopy(mode);
        }
    }

    dismiss?.addEventListener?.('click', () => close());

    root.addEventListener?.('click', (event) => {
        if (event.target === root) {
            close();
        }
    });

    playButtons().forEach((node) => {
        node.addEventListener?.('click', (event) => {
            if (!state?.blocked) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            open('hard');
        }, true);
    });

    markPlayButtons();

    if (state?.blocked) {
        open('hard');
    }

    return {
        get mode() {
            return mode;
        },
        get state() {
            return state;
        },
        get blocked() {
            return Boolean(state?.blocked);
        },
        apply,
        applyResponse,
        close,
        localize,
    };
}

export function guestGate() {
    return globalThis.__guestGate || null;
}

/**
 * The one entry point a play rail needs: it hands the gate a response it has already
 * parsed, and buffers it when the gate has not initialised yet.
 */
export function applyGateResponse(status, data) {
    const gate = globalThis.__guestGate;

    if (gate) {
        return gate.applyResponse(status, data);
    }

    if (!Array.isArray(globalThis.__guestGateBuffer)) {
        globalThis.__guestGateBuffer = [];
    }

    globalThis.__guestGateBuffer.push({ status, data });

    return null;
}

if (typeof document !== 'undefined') {
    const root = document.querySelector('[data-guest-gate]');

    if (root) {
        const gate = createGuestGate({ root });

        globalThis.__guestGate = gate;

        // `play-record.js` self-executes on import and cannot be ordered against this
        // module, so the event it dispatches is replayed from the buffer it leaves.
        const buffered = Array.isArray(globalThis.__guestGateBuffer) ? globalThis.__guestGateBuffer : [];

        buffered.forEach((entry) => gate?.applyResponse(entry?.status, entry?.data));
        globalThis.__guestGateBuffer = [];

        window.addEventListener(STATE_EVENT, (event) => {
            gate?.applyResponse(event?.detail?.status, event?.detail?.data);
        });
    }
}

export { STATE_EVENT };
