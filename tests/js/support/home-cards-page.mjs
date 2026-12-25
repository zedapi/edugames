import { readFileSync } from 'node:fs';
import vm from 'node:vm';

import { createDom, parseView } from './free-game-harness.mjs';

const ROOT = new URL('../../../', import.meta.url);

export const EVENTS_URL = '/api/v1/home-cards/events';
export const CONTEXT = 'eyJzaWduZWQiOiJjb250ZXh0In0.5f0c';
export const COHORT = 'home-cards-2026-12|20261224';
export const NOON = Date.UTC(2026, 11, 24, 7);
export const VISIT = '0123456789abcdef0123456789abcdef';
export const ID = /^[0-9a-f]{32}$/;

export const settle = async () => {
    for (let pass = 0; pass < 3; pass += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
};

export function manualClock(at = NOON) {
    const timers = new Map();
    let passed = 0;
    let suspended = 0;
    let lastId = 0;

    const add = (owner, handler, delay, every) => {
        lastId += 1;
        timers.set(lastId, { owner, handler, at: passed + (Number(delay) || 0), every: every && Math.max(1, Number(delay) || 0) });

        return lastId;
    };

    return {
        now: () => at + passed + suspended,
        monotonic: () => passed,
        timers: (owner) => ({
            setTimeout: (handler, delay) => add(owner, handler, delay, false),
            setInterval: (handler, delay) => add(owner, handler, delay, true),
            clear: (id) => timers.delete(id),
        }),
        forget(owner) {
            [...timers].filter(([, timer]) => timer.owner === owner).forEach(([id]) => timers.delete(id));
        },
        sleep(ms) {
            passed += ms;
        },
        suspend(ms) {
            suspended += ms;
        },
        async advance(ms) {
            const until = passed + ms;

            await settle();

            for (;;) {
                const due = [...timers].filter(([, timer]) => timer.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (!due) break;

                const [id, timer] = due;

                passed = Math.max(passed, timer.at);

                if (timer.every) timer.at = passed + timer.every;
                else timers.delete(id);

                timer.handler();
                await settle();
            }

            passed = until;
            await settle();
        },
    };
}

export function memoryStorage() {
    const items = new Map();
    const refuse = () => {
        throw new DOMException('The operation is insecure.', 'SecurityError');
    };

    return {
        blocked: false,
        items,
        getItem(key) {
            return this.blocked ? refuse() : items.get(key) ?? null;
        },
        setItem(key, value) {
            if (this.blocked) refuse();
            items.set(key, String(value));
        },
        removeItem(key) {
            if (this.blocked) refuse();
            items.delete(key);
        },
        get length() {
            return items.size;
        },
        key: (index) => [...items.keys()][index] ?? null,
        json(key) {
            return JSON.parse(items.get(key) ?? 'null');
        },
    };
}

export function reply(status, body) {
    const response = {
        ok: status >= 200 && status < 300,
        status,
        json: async () => {
            if (body === undefined) throw new SyntaxError('Unexpected token < in JSON');

            return JSON.parse(JSON.stringify(body));
        },
        text: async () => JSON.stringify(body),
        clone: () => response,
    };

    return response;
}

export const accepted = (count, cohort = COHORT) => reply(200, { accepted: count, ignored: 0, refused: 0, cohort });
export const ignored = (count, cohort = null) => reply(200, { accepted: 0, ignored: count, refused: 0, cohort });
export const offline = () => {
    throw new TypeError('Failed to fetch');
};

function eventTarget() {
    const listeners = {};

    return {
        listeners,
        addEventListener(type, listener, options) {
            const capture = options === true || options?.capture === true;

            listeners[type] = capture ? [listener, ...(listeners[type] ?? [])] : [...(listeners[type] ?? []), listener];
        },
        removeEventListener(type, listener) {
            listeners[type] = (listeners[type] ?? []).filter((candidate) => candidate !== listener);
        },
        dispatch(type, detail = {}) {
            let stopped = false;
            const event = {
                type,
                defaultPrevented: false,
                preventDefault() {
                    event.defaultPrevented = true;
                },
                stopPropagation() {},
                stopImmediatePropagation() {
                    stopped = true;
                },
                ...detail,
            };

            (listeners[type] ?? []).slice().forEach((listener) => stopped || listener(event));

            return event;
        },
    };
}

function transform(source) {
    const names = [];
    const collect = (_, kind, name) => {
        names.push(name);

        return `${kind} ${name}`;
    };
    const body = source
        .replace(/^\s*import\s+['"][^'"]+['"];?\s*$/gm, '')
        .replace(/^\s*import\s+\*\s+as\s+(\w+)\s+from\s+['"]([^'"]+)['"];?/gm, 'const $1 = __import("$2");')
        .replace(/^\s*import\s+\{([^}]*)\}\s+from\s+['"]([^'"]+)['"];?/gm, (_, list, from) => `const {${list.replace(/\s+as\s+/g, ': ')}} = __import("${from}");`)
        .replace(/^export\s+(const|let|class|function|async function)\s+(\w+)/gm, collect)
        .replace(/^export\s+\{([^}]*)\};?/gm, (_, list) => {
            names.push(...list.split(',').map((name) => name.trim()).filter(Boolean));

            return '';
        });

    return { body, names };
}

function moduleLoader(context) {
    const loaded = new Map();

    return function load(path, exposed = []) {
        const url = new URL(/\.\w+$/.test(path) ? path : `${path}.js`, ROOT);

        if (!loaded.has(url.href)) {
            const { body, names } = transform(readFileSync(url, 'utf8'));
            const found = [...names, ...exposed];
            const run = vm.runInContext(
                `(function (__import) {${body}\nreturn {${found.join(', ')}};\n})`,
                context,
                { filename: url.pathname },
            );
            const exports = run((from) => load(new URL(from, url).href.slice(ROOT.href.length)));

            loaded.set(url.href, new Proxy(exports, {
                get(target, name) {
                    if (typeof name === 'string' && name !== 'then' && !(name in target)) {
                        throw new SyntaxError(`${url.pathname} does not export ${name}`);
                    }

                    return target[name];
                },
            }));
        }

        return loaded.get(url.href);
    };
}

export function openBrowser({ at = NOON, answer = null } = {}) {
    const clock = manualClock(at);
    const localStorage = memoryStorage();
    const requests = [];
    const events = [];
    const beacons = [];
    const others = [];
    const browser = { clock, localStorage, requests, events, beacons, others, answer, serve: () => reply(200, {}) };

    async function fetch(url, options = {}) {
        const path = String(url);

        if (path !== EVENTS_URL) {
            others.push({ path, options });

            return browser.serve(path, options);
        }

        const body = JSON.parse(options.body);
        const request = { options, body, at: clock.monotonic(), names: body.events.map(({ event }) => event) };

        requests.push(request);

        const count = body.events.length;
        const response = await (browser.answer ? browser.answer(count, request) : accepted(count));

        events.push(...body.events);

        return response;
    }

    browser.sent = (name) => requests.flatMap(({ body }) => body.events).filter(({ event }) => event === name);
    browser.names = () => requests.map(({ names }) => names.join('+'));

    browser.openTab = () => {
        const sessionStorage = memoryStorage();

        return { sessionStorage, open: (options) => openPage(browser, fetch, sessionStorage, options) };
    };

    return browser;
}

export function arrival(clock, path, overrides = {}) {
    return JSON.stringify({ context: CONTEXT, path, at: clock.now(), visit: VISIT, slot: 3, ...overrides });
}

function openPage(browser, fetch, sessionStorage, {
    path = '/uz/games/colors',
    boot = null,
    view = null,
    playRecord = null,
    gate = false,
    navigation = 'navigate',
    state = null,
    visible = true,
    section = null,
    globals = {},
} = {}) {
    const { clock, localStorage, beacons } = browser;
    const owner = {};
    const timers = clock.timers(owner);
    const source = view ? readFileSync(new URL(view, ROOT), 'utf8') : '';
    const { document } = createDom(parseView(source));
    const made = [];
    const watched = [];
    const observers = [];
    const target = eventTarget();
    const windowTarget = eventTarget();
    const tag = (value) => (value === null ? null : { textContent: typeof value === 'string' ? value : JSON.stringify(value) });
    const scripts = {
        'script[data-home-cards-play]': tag(boot),
        'script[data-game-play-record]': tag(playRecord),
        '[data-home-cards]': section,
    };
    const byId = document.getElementById;
    const makeElement = document.createElement;
    let gateRoot = null;

    if (gate) {
        let hidden = true;

        gateRoot = makeElement('div');
        Object.defineProperty(gateRoot, 'hidden', {
            get: () => hidden,
            set(value) {
                hidden = Boolean(value);
                watched.filter((entry) => entry.target === gateRoot).forEach(({ callback }) => queueMicrotask(callback));
            },
        });
        scripts['[data-guest-gate]'] = gateRoot;
    }

    Object.assign(document, target, {
        referrer: '',
        activeElement: null,
        contains: () => true,
        hidden: !visible,
        visibilityState: visible ? 'visible' : 'hidden',
        querySelector: (selector) => scripts[selector] ?? null,
        getElementById: (id) => made.findLast((element) => element.id === id) ?? byId(id),
        createElement(name) {
            const element = makeElement(name);

            element.tagName = String(name).toUpperCase();
            made.push(element);

            return element;
        },
    });

    const history = {
        state,
        length: 1,
        addresses: [],
        replaceState(next, title, address) {
            history.state = JSON.parse(JSON.stringify(next));
            history.addresses.push(address);
        },
    };
    const location = { pathname: path, search: '', origin: 'https://edugames.uz', href: `https://edugames.uz${path}`, reloads: 0, reload: () => { location.reloads += 1; } };
    const audio = function Audio() {
        return {
            paused: true,
            play: async () => {},
            pause() {},
            load() {},
            setAttribute(name, value) {
                this[name] = value;
            },
            getAttribute(name) {
                return this[name] ?? null;
            },
            addEventListener() {},
            cloneNode() {
                return this;
            },
        };
    };
    const shared = {
        document,
        history,
        location,
        localStorage,
        sessionStorage,
        fetch,
        console,
        URL,
        AbortController,
        FormData,
        DOMException,
        Uint8Array,
        crypto: globalThis.crypto,
        navigator: { userAgent: 'node', sendBeacon: (...args) => beacons.push(args) },
        performance: { now: clock.monotonic, getEntriesByType: (type) => (type === 'navigation' ? [{ type: navigation }] : []) },
        Date: class extends Date {
            constructor(...args) {
                super(...(args.length === 0 ? [clock.now()] : args));
            }

            static now() {
                return clock.now();
            }
        },
        setTimeout: timers.setTimeout,
        clearTimeout: timers.clear,
        setInterval: timers.setInterval,
        clearInterval: timers.clear,
        requestAnimationFrame: () => 0,
        cancelAnimationFrame: () => {},
        getComputedStyle: () => ({ display: 'none', fontSize: '16px', getPropertyValue: () => '1' }),
        matchMedia: () => ({ matches: false, addEventListener() {}, removeEventListener() {} }),
        innerWidth: 1280,
        innerHeight: 800,
        Audio: audio,
        HTMLMediaElement: class {},
        HTMLElement: class {
            static [Symbol.hasInstance](value) {
                return typeof value?.classList === 'object';
            }
        },
        MutationObserver: class {
            constructor(callback) {
                this.callback = callback;
            }

            observe(element) {
                watched.push({ target: element, callback: this.callback });
            }

            disconnect() {}
        },
        IntersectionObserver: class {
            constructor(callback, options) {
                this.callback = callback;
                this.options = options;
                this.targets = new Set();
                observers.push(this);
            }

            observe(element) {
                this.targets.add(element);
            }

            unobserve(element) {
                this.targets.delete(element);
            }
        },
        ...globals,
    };
    const context = { ...shared, ...windowTarget };

    context.window = context;
    context.globalThis = context;
    vm.createContext(context);

    const load = moduleLoader(context);
    const hide = () => {
        document.visibilityState = 'hidden';
        document.hidden = true;
        document.dispatch('visibilitychange');
    };

    return {
        context,
        document,
        history,
        location,
        observers,
        load,
        made: (className, matches = () => true) => made.findLast((element) => element.className.split?.(' ')[0] === className && matches(element)),
        cards: () => load('resources/js/lib/home-cards-play.js'),
        async bootCards() {
            load('resources/js/home-cards-play.js');
            await settle();

            return this.cards();
        },
        async dispatch(type, detail) {
            document.dispatch(type, detail);
            await settle();
        },
        async dispatchWindow(type, detail) {
            context.dispatch(type, detail);
            await settle();
        },
        async hide() {
            hide();
            await settle();
        },
        async show() {
            document.visibilityState = 'visible';
            document.hidden = false;
            document.dispatch('visibilitychange');
            await settle();
        },
        async gate(status, guestGate) {
            context.__guestGate.applyResponse(status, { code: status === 403 ? 'guest_round_quota' : undefined, guest_gate: guestGate });
            await settle();
        },
        async leave() {
            context.dispatch('beforeunload');

            const kept = history.state;

            context.dispatch('pagehide', { persisted: false });
            hide();
            await settle();
            clock.forget(owner);

            return kept;
        },
    };
}
