const NON_TEXT_INPUT_TYPES = new Set(['button', 'submit', 'reset', 'image', 'file']);

export const compareBuilderErrorOrder = (left, right) => {
    const a = Array.isArray(left?.order) ? left.order : [];
    const b = Array.isArray(right?.order) ? right.order : [];
    const length = Math.max(a.length, b.length);

    for (let index = 0; index < length; index += 1) {
        const difference = (Number(a[index]) || 0) - (Number(b[index]) || 0);

        if (difference !== 0) {
            return difference;
        }
    }

    return 0;
};

export const sortBuilderErrors = (entries) => (Array.isArray(entries) ? entries : [])
    .filter((entry) => entry && typeof entry === 'object')
    .map((entry, position) => ({ entry, position }))
    .sort((left, right) => compareBuilderErrorOrder(left.entry, right.entry) || left.position - right.position)
    .map(({ entry }) => entry);

export const prefersReducedMotion = (win = globalThis.window) => {
    try {
        return Boolean(win?.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches);
    } catch (_) {
        return false;
    }
};

const isFocusable = (element) => Boolean(element)
    && typeof element.focus === 'function'
    && element.disabled !== true
    && element.getAttribute?.('aria-disabled') !== 'true';

export const revealBuilderError = async (entry, { notify = null, tick = null, win = globalThis.window } = {}) => {
    if (!entry) {
        return false;
    }

    if (typeof entry.message === 'string' && entry.message.trim() !== '') {
        notify?.(entry.message);
    }

    try {
        if (typeof entry.reveal === 'function') {
            await entry.reveal();
        }

        if (typeof tick === 'function') {
            await tick();
        }

        const anchor = typeof entry.resolveAnchor === 'function' ? entry.resolveAnchor() : null;

        if (!anchor) {
            return false;
        }

        const target = typeof entry.resolveFocus === 'function' ? entry.resolveFocus() : null;
        const focusTarget = isFocusable(target) ? target : anchor;
        const scrollTarget = (typeof entry.resolveScroll === 'function' ? entry.resolveScroll() : null)
            || (entry.scrollTo === 'anchor' ? anchor : focusTarget);
        const height = scrollTarget.getBoundingClientRect?.().height || 0;
        const viewport = Number(win?.innerHeight) || 0;

        scrollTarget.scrollIntoView?.({
            block: viewport > 0 && height > viewport / 2 ? 'start' : 'center',
            behavior: prefersReducedMotion(win) ? 'instant' : 'smooth',
        });

        focusTarget.focus?.({ preventScroll: true });

        return true;
    } catch (_) {
        return false;
    }
};

export const preventImplicitSubmit = (event) => {
    if (event?.key !== 'Enter' || event.isComposing) {
        return;
    }

    const target = event.target;

    if (!target || String(target.tagName || '').toUpperCase() !== 'INPUT') {
        return;
    }

    if (NON_TEXT_INPUT_TYPES.has(String(target.type || 'text').toLowerCase())) {
        return;
    }

    event.preventDefault();
};

export const waitForPendingWrites = async (writes, timeoutMs, win = globalThis.window) => {
    if (!writes || writes.size === 0) {
        return;
    }

    let timer = null;

    await Promise.race([
        Promise.allSettled([...writes]),
        new Promise((resolve) => {
            timer = win.setTimeout(resolve, timeoutMs);
        }),
    ]);

    win.clearTimeout(timer);
};

const snapshotOf = (target) => {
    try {
        return JSON.stringify(typeof target?.snapshot === 'function' ? target.snapshot() : null);
    } catch (_) {
        return '';
    }
};

export const serverErrorEntries = (messages, resolveTarget) => {
    const entries = [];
    let unmapped = 0;

    Object.entries(messages && typeof messages === 'object' ? messages : {}).forEach(([key, list]) => {
        const message = String((Array.isArray(list) ? list[0] : list) ?? '').trim();
        const target = typeof resolveTarget === 'function' ? resolveTarget(String(key)) : null;

        if (!target) {
            unmapped += 1;
            return;
        }

        const initial = snapshotOf(target);

        entries.push({
            ...target,
            message,
            server: true,
            isActive: () => snapshotOf(target) === initial,
        });
    });

    return { entries, unmapped };
};

export const mergeServerErrors = (clientEntries, serverEntries) => {
    const keys = new Set(clientEntries.map((entry) => entry.key));

    return sortBuilderErrors([
        ...clientEntries,
        ...(Array.isArray(serverEntries) ? serverEntries : []).filter((entry) => !keys.has(entry.key) && entry.isActive?.() !== false),
    ]);
};

const BUILDER_TOAST_TAG = 'builder-error';

export const notifyBuilderError = (message, win = globalThis.window) => {
    const text = String(message ?? '').trim();

    if (text === '') {
        return;
    }

    const store = win?.Alpine?.store?.('toasts');

    if (store && Array.isArray(store.items) && typeof store.push === 'function') {
        store.items
            .filter((toast) => toast.visible && toast.tag === BUILDER_TOAST_TAG)
            .forEach((toast) => store.remove?.(toast.id));

        const id = store.push({ type: 'warning', message: text });

        if (id !== null && id !== undefined) {
            store.mutate?.(id, (toast) => ({ ...toast, tag: BUILDER_TOAST_TAG }));
        }

        return;
    }

    win?.dispatchEvent?.(new CustomEvent('toast', { detail: { type: 'warning', message: text } }));
};
