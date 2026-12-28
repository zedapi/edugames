import { existsSync, readFileSync } from 'node:fs';
import vm from 'node:vm';

import { generateSession, LIMITS } from '../../../resources/free-games/mental-arithmetic/generator.js';
import { rankPanels } from '../../../resources/free-games/shared/game-core.js';
import { normalizePlayerName } from '../../../resources/free-games/shared/player-name.js';
import { createPlayTokenStore, isRefusedPlayToken, isRefusedUsername, usernameRefusal } from '../../../resources/free-games/shared/play-token.js';
import { sendFreeGameRequest, withTimeout } from '../../../resources/free-games/shared/round-request.js';
import { createStageLine } from '../../../resources/free-games/shared/stage.js';
import { setSwitch } from '../../../resources/js/lib/settings-card.js';
import { createSetupSteps } from '../../../resources/js/lib/setup-steps.js';

const VOID_TAGS = new Set(['input', 'img', 'br', 'hr', 'meta', 'link', 'source', 'path', 'circle', 'rect']);

export function parseView(markup) {
    const nodes = [];
    const stack = [];
    const tagPattern = /<(\/?)([a-zA-Z][\w.-]*)((?:[^>"']|"[^"]*"|'[^']*')*?)(\/?)>/g;
    let match;

    while ((match = tagPattern.exec(markup)) !== null) {
        const [, closing, rawTag, attrs, selfClosing] = match;
        const tag = rawTag.toLowerCase();

        if (closing) {
            const at = stack.map((index) => nodes[index].tag).lastIndexOf(tag);

            if (at !== -1) stack.length = at;

            continue;
        }

        const id = /\sid="([^"]+)"/.exec(attrs)?.[1] ?? null;
        const classes = (/\sclass="([^"]*)"/.exec(attrs)?.[1] ?? '').split(/\s+/).filter(Boolean);

        const role = /\srole="([^"]+)"/.exec(attrs)?.[1] ?? null;
        const name = /\sname="([^"]+)"/.exec(attrs)?.[1] ?? null;

        nodes.push({ tag, id, classes, role, name, hidden: /\shidden(?=[\s>=]|$)/.test(attrs), parent: stack.at(-1) ?? null });

        if (!selfClosing && !VOID_TAGS.has(tag) && !tag.startsWith('x-')) {
            stack.push(nodes.length - 1);
        }
    }

    return nodes;
}

export function createDom(nodes) {
    const elements = new Map();
    const methods = {
        querySelector: () => null,
        querySelectorAll: () => [],
        closest: () => null,
        getBoundingClientRect: () => ({ top: 0, left: 0, width: 0, height: 0, right: 0, bottom: 0 }),
        getAttribute: () => null,
        setAttribute: () => {},
        removeAttribute: () => {},
        hasAttribute: () => false,
        appendChild: (child) => child,
        append: () => {},
        prepend: () => {},
        replaceChildren: () => {},
        removeChild: () => {},
        remove: () => {},
        insertBefore: () => {},
        cloneNode: () => makeElement(null),
        focus: () => {},
        blur: () => {},
        click: () => {},
        removeEventListener: () => {},
        animate: () => ({ finished: Promise.resolve(), cancel: () => {} }),
        contains: () => false,
        decode: () => new Promise(() => {}),
        showModal: () => {},
        close: () => {},
        scrollIntoView: () => {},
    };

    function makeElement(index) {
        const classes = new Set(index === null ? [] : nodes[index].classes);
        const element = {
            node: index,
            hidden: index === null ? false : nodes[index].hidden,
            textContent: '',
            innerHTML: '',
            value: '',
            disabled: false,
            style: { setProperty: () => {}, removeProperty: () => {} },
            dataset: {},
            children: [],
            listeners: {},
            classList: {
                add: (...names) => names.forEach((name) => classes.add(name)),
                remove: (...names) => names.forEach((name) => classes.delete(name)),
                toggle: (name, force) => {
                    const on = force === undefined ? !classes.has(name) : Boolean(force);

                    if (on) classes.add(name);
                    else classes.delete(name);

                    return on;
                },
                contains: (name) => classes.has(name),
            },
            addEventListener(type, handler) {
                (this.listeners[type] ||= []).push(handler);
            },
            ...methods,
            attributes: {},
            setAttribute(name, value) {
                this.attributes[name] = String(value);
            },
            getAttribute(name) {
                return this.attributes[name] ?? null;
            },
            removeAttribute(name) {
                delete this.attributes[name];
            },
            toggleAttribute(name, on) {
                if (on) this.attributes[name] = '';
                else delete this.attributes[name];
            },
            hasAttribute(name) {
                return name in this.attributes;
            },
        };

        Object.defineProperty(element, 'innerText', {
            get: () => element.textContent,
            set: (value) => {
                element.textContent = String(value);
            },
        });

        return element;
    }

    function elementFor(index) {
        if (index === -1 || index === undefined) return makeElement(null);

        if (!elements.has(index)) elements.set(index, makeElement(index));

        return elements.get(index);
    }

    function select(selector) {
        const simple = /^([#.])([\w-]+)$/.exec(selector.trim());

        if (!simple) return null;

        const index = nodes.findIndex((node) => (simple[1] === '#' ? node.id === simple[2] : node.classes.includes(simple[2])));

        return index === -1 ? null : elementFor(index);
    }

    const document = {
        body: makeElement(null),
        documentElement: makeElement(null),
        fullscreenElement: null,
        getElementById: (id) => {
            const index = nodes.findIndex((node) => node.id === id);

            return index === -1 ? null : elementFor(index);
        },
        querySelector: select,
        querySelectorAll: () => [],
        createElement: () => makeElement(null),
        createElementNS: () => makeElement(null),
        createDocumentFragment: () => makeElement(null),
        addEventListener: () => {},
        removeEventListener: () => {},
        visibilityState: 'visible',
    };

    function isVisible(element) {
        for (let index = element.node; index !== null; index = nodes[index].parent) {
            const live = elements.get(index);
            const hidden = live ? live.hidden || live.classList.contains('hidden') : nodes[index].hidden || nodes[index].classes.includes('hidden');

            if (hidden) return false;
        }

        return true;
    }

    return { document, elements, isVisible, nodes };
}

export const settle = () => new Promise((resolve) => setImmediate(resolve));

export function loadFreeGame(game, { fetch, i18n = {}, config = {}, playerName = 'Player', storage = {} }) {
    const audio = [];
    const view = readFileSync(new URL(`../../../resources/views/pages/games/free/${game}.blade.php`, import.meta.url), 'utf8');
    const strip = (relative) => readFileSync(new URL(`../../../${relative}`, import.meta.url), 'utf8')
        .replace(/^import .*?;$/gm, '')
        .replace(/^import \{[\s\S]*?\} from .*?;$/gm, '')
        .replace(/^export /gm, '');

    // This harness strips the game's imports, so the gate module, its rail helper and the stage are
    // concatenated into the same realm instead.
    const gate = `${strip('resources/js/lib/guest-gate.js')}\n${strip('resources/free-games/shared/guest-gate-rail.js')}\n${strip('resources/free-games/shared/stage.js')}\n${strip('resources/js/lib/bad-words.js')}`;

    const core = [
        ...['panels', 'match-stage', 'match-session', 'boards-setup'].map((name) => `resources/free-games/shared/${name}.js`),
        ...['lookalikes', 'core', 'multiplayer', 'stages', 'abacus', 'abacus-screen'].map((name) => `resources/free-games/${game}/${name}.js`),
    ]
        .filter((path) => existsSync(new URL(`../../../${path}`, import.meta.url)))
        .map(strip)
        .join('\n');

    const script = readFileSync(new URL(`../../../resources/free-games/${game}/script.js`, import.meta.url), 'utf8')
        .replace(/^import[\s\S]*?;\s*$/gm, '')
        .replace(/^\(\(\) => \{\n\s*'use strict';\n/m, '')
        .replace(/\n\}\)\(\);\s*$/, '\n');
    const { document, elements, isVisible, nodes } = createDom(parseView(view));
    const stub = () => new Proxy(() => {}, { get: (target, key) => (key === 'then' ? undefined : stub()), apply: () => stub() });
    const window = {
        __FREE_GAME_CONFIG__: {
            roundUrl: '/round',
            progressUrl: '/progress',
            playTokenUrl: '/play-token',
            leaderboardUrl: '/leaderboard',
            badWordsUrl: '/bad-words',
            securityEnabled: false,
            initialLeaderboard: { ok: true, entries: [] },
            i18n,
            ...config,
        },
        addEventListener: () => {},
        removeEventListener: () => {},
        matchMedia: () => ({ matches: false, addEventListener: () => {}, removeEventListener: () => {} }),
        getComputedStyle: () => ({ getPropertyValue: () => '1' }),
        requestAnimationFrame: () => 0,
        cancelAnimationFrame: () => {},
        setTimeout: () => 0,
        clearTimeout: () => {},
        setInterval: () => 0,
        clearInterval: () => {},
        innerWidth: 390,
        innerHeight: 740,
        devicePixelRatio: 1,
        location: { href: 'https://edugames.uz/uz/games/' + game, pathname: '/uz/games/' + game, origin: 'https://edugames.uz' },
        localStorage: {
            getItem: (key) => (key in storage ? storage[key] : null),
            setItem: (key, value) => { storage[key] = String(value); },
            removeItem: (key) => { delete storage[key]; },
        },
        sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    };
    const progress = { flushed: [] };
    const results = {};
    const context = {
        window,
        document,
        fetch,
        console,
        URL,
        navigator: { userAgent: 'node', vibrate: () => false },
        localStorage: window.localStorage,
        sessionStorage: window.sessionStorage,
        location: window.location,
        performance: { now: () => 0 },
        setTimeout: window.setTimeout,
        clearTimeout: window.clearTimeout,
        setInterval: window.setInterval,
        clearInterval: window.clearInterval,
        requestAnimationFrame: window.requestAnimationFrame,
        cancelAnimationFrame: window.cancelAnimationFrame,
        Audio: function Audio(source) {
            const track = {
                src: source ?? '',
                paused: true,
                plays: 0,
                currentTime: 0,
                play() { track.paused = false; track.plays += 1; return Promise.resolve(); },
                pause() { track.paused = true; },
                load: () => {},
                addEventListener: () => {},
                cloneNode() { return this; },
            };

            audio.push(track);

            return track;
        },
        MutationObserver: function MutationObserver() {
            return { observe: () => {}, disconnect: () => {}, takeRecords: () => [] };
        },
        ResizeObserver: function ResizeObserver() {
            return { observe: () => {}, disconnect: () => {} };
        },
        CustomEvent: function CustomEvent() {},
        Event: function Event() {},
        CURRENT_USER: playerName,
        CSRF_TOKEN: 'csrf',
        initFreeGamePage: ({ modalSelector } = {}) => {
            const modal = modalSelector ? document.querySelector(modalSelector) : null;
            const ui = {
                openModal: () => modal?.classList.add('is-open'),
                closeModal: () => modal?.classList.remove('is-open'),
                isModalOpen: () => Boolean(modal?.classList.contains('is-open')),
            };

            return new Proxy(ui, { get: (target, key) => (key in target ? target[key] : stub()) });
        },
        initFreeGameResult: (root) => {
            if (!root) return null;

            const result = {
                isOpen: false,
                data: {},
                update: (data) => Object.assign(result.data, data),
                open(data = {}) {
                    result.isOpen = true;
                    result.update(data);
                },
                close: () => { result.isOpen = false; },
            };

            results[nodes[root.node].id] = result;

            return result;
        },
        modalLayerIsOpen: () => false,
        bindPressFeedback: () => {},
        setSwitch,
        createSetupSteps,
        createStageLine,
        noticeAside: () => {},
        ignoreEarlyPresses: () => {},
        initViewControls: () => {
            const controls = { setOpen: () => {}, isOpen: () => false, updateFullscreenIcon: () => {} };

            return new Proxy(controls, { get: (target, key) => (key in target ? target[key] : stub()) });
        },
        readStoredPlayerName: () => playerName,
        persistPlayerName: () => {},
        createRoundProgressReporter: () => ({
            reset: () => {},
            report: () => {},
            flush: async (token) => {
                progress.flushed.push(token);
            },
            stop: () => {},
        }),
        createPlayTokenStore,
        isRefusedPlayToken,
        isRefusedUsername,
        usernameRefusal,
        normalizePlayerName,
        rankPanels,
        homeCardRound: { start: () => {}, pause: () => {}, stop: () => {}, finish: () => {} },
        sendFreeGameRequest: (options) => sendFreeGameRequest({ ...options, delay: async () => {} }),
        withTimeout,
        generateSession,
        LIMITS,
    };

    context.createResultWindow = context.initFreeGameResult;
    context.globalThis = context;
    window.document = document;
    vm.createContext(context);
    globalThis.fetch = fetch;
    vm.runInContext(`${gate}\n${core}\n${script}`, context);

    return {
        audio,
        context,
        document,
        elements,
        isVisible,
        nodes,
        progress,
        results,
        realm: (source) => vm.runInContext(source, context),
        click(id) {
            const element = document.getElementById(id);

            if (typeof element.onclick === 'function') element.onclick();
            else element.listeners.click?.forEach((handler) => handler({ preventDefault: () => {} }));
        },
    };
}
