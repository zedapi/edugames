const MOMENTS = ['scene', 'blue-pull', 'red-pull', 'blue-win', 'red-win'];
const FINALS = ['blue-win', 'red-win', 'scene'];
const SIDES = { blue: { pose: 'blue-pull', toward: 1 }, red: { pose: 'red-pull', toward: -1 } };
const ANTICIPATE_MS = 100;
const UPRIGHT_MS = 300;
const HOLD_MS = 1200;
const LEAN_DEG = 4;
const RECOIL_DEG = 3.5;
const WIN_LEAD = 6;
const STILL_QUERY = '(prefers-reduced-motion: reduce)';

export function createArena(root, { reducedMotion, onError = () => {} } = {}) {
    const doc = root.ownerDocument;
    const travel = root.querySelector('[data-arena-travel]');
    const lean = root.querySelector('[data-arena-lean]');
    const motion = reducedMotion ?? doc.defaultView?.matchMedia?.(STILL_QUERY);
    const frame = (name) => root.querySelector(`[data-frame="${name}"]`);
    const ready = new Set();
    const loading = new Map();
    let wanted = MOMENTS.includes(root.getAttribute('data-moment')) ? root.getAttribute('data-moment') : 'scene';
    let finished = false;
    let destroyed = false;
    let swapTimer = null;
    let returnTimer = null;
    let pendingSwap = null;
    let animation = null;

    const reduced = () => (typeof motion === 'boolean' ? motion : Boolean(motion?.matches));
    const still = () => reduced() || Boolean(doc.hidden);
    const paint = () => root.setAttribute('data-moment', ready.has(wanted) ? wanted : 'scene');
    const flush = () => void root.offsetWidth;
    const markStill = () => root.toggleAttribute('data-still', still());

    const load = (name) => {
        if (loading.has(name)) {
            return loading.get(name);
        }

        const image = frame(name);

        if (!image) {
            onError(new Error(`Unknown arena picture: ${name}`), name);

            return Promise.resolve();
        }

        if (!image.getAttribute('src')) {
            for (const attribute of ['sizes', 'srcset', 'src']) {
                const value = image.getAttribute(`data-${attribute}`);

                if (value) {
                    image.setAttribute(attribute, value);
                }
            }
        }

        const arrived = () => {
            ready.add(name);

            if (!destroyed) {
                paint();
            }
        };

        const promise = image.decode().then(arrived, (error) => {
            if (image.complete && image.naturalWidth > 0) {
                arrived();

                return;
            }

            loading.delete(name);

            if (image.getAttribute('data-src')) {
                image.removeAttribute('srcset');
                image.removeAttribute('src');
            }

            if (!destroyed) {
                paint();
                onError(error, name);

                if (name !== 'scene') {
                    load('scene');
                }
            }
        });

        loading.set(name, promise);

        return promise;
    };

    const show = (name) => {
        wanted = name;

        if (!ready.has(name)) {
            load(name);
        }

        paint();
    };

    const stopSwap = () => {
        clearTimeout(swapTimer);
        swapTimer = null;
        pendingSwap = null;
        animation?.cancel();
        animation = null;
    };

    const stop = () => {
        stopSwap();
        clearTimeout(returnTimer);
        returnTimer = null;
    };

    const skew = (from, to, duration) => {
        animation?.cancel();
        animation = lean?.animate?.(
            [{ transform: `skewX(${from}deg)` }, { transform: `skewX(${to}deg)` }],
            { duration, easing: 'cubic-bezier(0.33, 1, 0.68, 1)', fill: 'forwards' },
        ) ?? null;
    };

    const move = (pose, toward) => {
        stopSwap();

        if (!ready.has(pose)) {
            load(pose);
        }

        if (still()) {
            show(pose);

            return;
        }

        const kept = wanted === pose;

        pendingSwap = pose;
        skew(0, toward * LEAN_DEG, ANTICIPATE_MS);
        swapTimer = setTimeout(() => {
            swapTimer = null;
            pendingSwap = null;
            show(pose);
            skew(kept ? toward * LEAN_DEG : -toward * RECOIL_DEG, 0, UPRIGHT_MS);
        }, ANTICIPATE_MS);
    };

    const onMotionChange = () => {
        markStill();

        if (!still()) {
            return;
        }

        const pose = pendingSwap;

        stopSwap();

        if (pose) {
            show(pose);
        }
    };

    const onVisibilityChange = () => {
        if (doc.hidden) {
            markStill();
            stop();

            if (!finished) {
                show('scene');
            }

            return;
        }

        flush();
        markStill();
    };

    doc.addEventListener('visibilitychange', onVisibilityChange);
    motion?.addEventListener?.('change', onMotionChange);
    markStill();
    load(wanted);

    return {
        setLead(lead) {
            const value = Number(lead);

            if (destroyed || !Number.isFinite(value)) {
                return;
            }

            const clamped = Math.max(-WIN_LEAD, Math.min(WIN_LEAD, value));

            markStill();
            travel?.style.setProperty('--og-rope', String(clamped === 0 ? 0 : -clamped / WIN_LEAD));
        },

        answer(side) {
            const team = SIDES[side];

            if (destroyed || finished || !team) {
                return;
            }

            clearTimeout(returnTimer);
            markStill();
            move(team.pose, team.toward);
            returnTimer = setTimeout(() => {
                returnTimer = null;
                move('scene', -team.toward);
            }, HOLD_MS);
        },

        finish(winner) {
            if (destroyed || !FINALS.includes(winner)) {
                return;
            }

            stop();
            finished = true;
            show(winner);
        },

        reset() {
            if (destroyed) {
                return;
            }

            stop();
            finished = false;
            root.toggleAttribute('data-still', true);
            travel?.style.setProperty('--og-rope', '0');
            show('scene');
            flush();
            markStill();
        },

        setText(text) {
            if (!destroyed) {
                root.setAttribute('aria-label', String(text));
            }
        },

        preload(names) {
            if (destroyed) {
                return Promise.resolve();
            }

            return Promise.all([names].flat().map(load)).then(() => {});
        },

        destroy() {
            if (destroyed) {
                return;
            }

            stop();
            destroyed = true;
            doc.removeEventListener('visibilitychange', onVisibilityChange);
            motion?.removeEventListener?.('change', onMotionChange);
        },
    };
}
