import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/lib/guest-gate.js', import.meta.url), 'utf8')
    .replace(/^import .*?;$/gm, '')
    .replace(/^export /gm, '');

function element(attrs = {}, children = {}) {
    return {
        attrs: { ...attrs },
        hidden: attrs.hidden === true,
        textContent: '',
        focused: 0,
        listeners: {},
        children,
        classList: {
            added: [],
            removed: [],
            add(name) {
                this.added.push(name);
            },
            remove(name) {
                this.removed.push(name);
            },
        },
        getAttribute(name) {
            return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null;
        },
        setAttribute(name, value) {
            this.attrs[name] = value;
        },
        removeAttribute(name) {
            delete this.attrs[name];
        },
        addEventListener(type, handler) {
            (this.listeners[type] ||= []).push(handler);
        },
        dispatch(type, event) {
            (this.listeners[type] || []).forEach((handler) => handler(event));
        },
        focus() {
            this.focused += 1;
        },
        contains(node) {
            return node === this || Object.values(this.children).includes(node);
        },
        querySelector(selector) {
            return this.children[selector] || null;
        },
        querySelectorAll(selector) {
            const found = this.children[selector];

            return Array.isArray(found) ? found : (found ? [found] : []);
        },
    };
}

const STATE = {
    variant: 'hard',
    limit: 3,
    used: 3,
    remaining: 0,
    blocked: true,
    show_modal: true,
    resets_at: '2026-12-07T00:00:00+05:00',
    google_url: 'http://localhost/uz/games/continue/google',
    register_url: 'http://localhost/uz/games/continue/register',
    login_url: 'http://localhost/uz/games/continue/login',
};

const COPY = {
    soft: { title: 'Soft title', body: 'Soft body' },
    hard: { title: 'Hard title', body: 'Hard body' },
    unbound: { title: 'Unbound title', body: 'Unbound body' },
    resets: 'Free games renew at :time.',
};

function build(state = STATE) {
    const title = element();
    const body = element();
    const resets = element({ hidden: true });
    const dismiss = element({ hidden: true });
    const google = element();
    const register = element();
    const login = element();
    const labels = Object.fromEntries(['google', 'register', 'login', 'dismiss'].map((name) => [name, element()]));
    const first = element();
    const last = element();

    const dialog = element({ 'aria-describedby': 'gate-body' }, {
        '[data-guest-gate-title]': title,
        '[data-guest-gate-body]': body,
        '[data-guest-gate-initial-focus]': first,
        'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"]), input:not([disabled])': [first, last],
    });

    const root = element({
        'data-state': state === null ? '' : JSON.stringify(state),
        'data-copy': JSON.stringify(COPY),
        hidden: true,
    }, {
        '[data-guest-gate-dialog]': dialog,
        '[data-guest-gate-title]': title,
        '[data-guest-gate-body]': body,
        '[data-guest-gate-resets]': resets,
        '[data-guest-gate-dismiss]': dismiss,
        '[data-guest-gate-google]': google,
        '[data-guest-gate-register]': register,
        '[data-guest-gate-login]': login,
        ...Object.fromEntries(Object.entries(labels).map(([name, node]) => [`[data-guest-gate-${name}-label]`, node])),
    });

    const board = element();
    const play = element();
    const opener = element();

    const doc = {
        activeElement: opener,
        documentElement: { lang: 'en' },
        location: { pathname: '/uz/games/flags', search: '' },
        body: element(),
        keydownHandlers: [],
        listeners: {},
        addEventListener(type, handler, capture) {
            if (type === 'keydown' && capture === true) {
                this.keydownHandlers.push(handler);
            } else {
                (this.listeners[type] ||= []).push(handler);
            }
        },
        removeEventListener(type, handler) {
            this.listeners[type] = (this.listeners[type] || []).filter((entry) => entry !== handler);
            this.keydownHandlers = this.keydownHandlers.filter((entry) => entry !== handler);
        },
        querySelectorAll(selector) {
            if (selector === '[data-guest-gate-seal]') return [board];
            if (selector === '[data-guest-gate-play]') return [play];

            return [];
        },
        contains() {
            return true;
        },
    };

    const context = { console: undefined, globalThis: {} };

    vm.createContext(context);
    vm.runInContext(`${source}\nthis.createGuestGate = createGuestGate; this.readGateState = readGateState; this.isQuotaRefusal = isQuotaRefusal;`, context);

    const gate = context.createGuestGate({ root, doc, win: {} });

    return {
        gate, root, dialog, title, body, resets, dismiss,
        google, register, login, labels, board, play, opener, doc, first, last, context,
    };
}

function keydown(doc, key, target) {
    const event = {
        key,
        target,
        prevented: 0,
        stopped: 0,
        shiftKey: false,
        preventDefault() {
            this.prevented += 1;
        },
        stopImmediatePropagation() {
            this.stopped += 1;
        },
    };

    doc.keydownHandlers.forEach((handler) => handler(event));

    return event;
}

describe('guest gate payload reading', () => {
    it('reads the gate under either key name and inside a data envelope', () => {
        const { context } = build();

        assert.equal(context.readGateState({ guest_gate: { variant: 'soft' } }).variant, 'soft');
        assert.equal(context.readGateState({ guestGate: { variant: 'hard' } }).variant, 'hard');
        assert.equal(context.readGateState({ data: { guest_gate: { variant: 'soft' } } }).variant, 'soft');
        assert.equal(context.readGateState({ ok: true }), null);
        assert.equal(context.readGateState(null), null);
    });

    it('recognises the quota refusal and nothing else', () => {
        const { context } = build();

        assert.equal(context.isQuotaRefusal(403, { code: 'guest_round_quota' }), true);
        assert.equal(context.isQuotaRefusal(403, { code: 'invalid_play_token' }), false);
        assert.equal(context.isQuotaRefusal(429, { code: 'guest_round_quota' }), false);
    });
});

describe('the hard arm', () => {
    it('opens on a blocked pre-flight state, seals the board and marks the play control', () => {
        const { gate, root, board, play } = build();

        assert.equal(gate.mode, 'hard');
        assert.equal(root.hidden, false);
        assert.equal(board.getAttribute('inert'), '');
        assert.equal(play.getAttribute('aria-disabled'), 'true');
    });

    it('leaves a full-screen board that would hide the gate, and only that', () => {
        const refused = { guest_gate: STATE, code: 'guest_round_quota' };
        const run = (fullscreen) => {
            const { gate, doc } = build(null);
            let left = 0;

            doc.fullscreenElement = fullscreen;
            doc.exitFullscreen = () => {
                left += 1;

                return Promise.reject(new Error('already left'));
            };
            gate.applyResponse(403, refused);

            return left;
        };

        assert.equal(run({ contains: () => false }), 1);
        assert.equal(run({ contains: () => true }), 0);
        assert.equal(run(null), 0);
    });

    it('leaves a full screen that arrives while the gate stands, and lets one be after it closed', () => {
        for (const [type, name, exit] of [
            ['fullscreenchange', 'fullscreenElement', 'exitFullscreen'],
            ['webkitfullscreenchange', 'webkitFullscreenElement', 'webkitExitFullscreen'],
        ]) {
            const { gate, doc } = build(null);
            let left = 0;
            const arrive = () => {
                doc[name] = { contains: () => false };
                (doc.listeners[type] || []).forEach((handler) => handler({ type }));
            };

            doc[exit] = () => {
                left += 1;
                doc[name] = null;
            };
            arrive();
            assert.equal(left, 0, `${type} before the gate`);

            doc[name] = null;
            gate.apply({ ...STATE, blocked: false });
            gate.apply({ ...STATE, blocked: false });
            arrive();
            assert.equal(left, 1, `${type} under the gate`);

            gate.close();
            arrive();
            assert.equal(left, 1, `${type} after the gate`);
        }
    });

    it('swallows a game keystroke and never closes on Escape', () => {
        const { gate, doc, board } = build();

        const space = keydown(doc, ' ', board);

        assert.equal(space.prevented, 1);
        assert.equal(space.stopped, 1);

        const escape = keydown(doc, 'Escape', board);

        assert.equal(escape.prevented, 1);
        assert.equal(gate.mode, 'hard');

        gate.close();

        assert.equal(gate.mode, 'hard');
    });

    it('carries the page path into every continue link and the reset time into the copy', () => {
        const { google, register, login, resets, title, body } = build();

        assert.equal(
            google.getAttribute('href'),
            'http://localhost/uz/games/continue/google?path=%2Fuz%2Fgames%2Fflags'
        );
        assert.match(register.getAttribute('href'), /\?path=%2Fuz%2Fgames%2Fflags$/);
        assert.match(login.getAttribute('href'), /\?path=%2Fuz%2Fgames%2Fflags$/);
        assert.equal(title.textContent, 'Hard title');
        assert.equal(body.textContent, 'Hard body');
        assert.equal(resets.hidden, false);
        assert.match(resets.textContent, /^Free games renew at /);
    });
});

describe('the continue links', () => {
    it('join the page path with the separator the url calls for', () => {
        const plain = build();

        assert.equal(
            plain.register.getAttribute('href'),
            'http://localhost/uz/games/continue/register?path=%2Fuz%2Fgames%2Fflags'
        );

        const tagged = build({
            ...STATE,
            register_url: 'http://localhost/uz/games/continue/register?source=library',
        });

        assert.equal(
            tagged.register.getAttribute('href'),
            'http://localhost/uz/games/continue/register?source=library&path=%2Fuz%2Fgames%2Fflags'
        );
    });
});

describe('the soft arm', () => {
    it('opens dismissible, closes on Escape and restores focus to the opener', () => {
        const { gate, root, dismiss, doc, opener, title } = build({ ...STATE, variant: 'soft', blocked: false });

        assert.equal(gate.mode, null);
        assert.equal(root.hidden, true);

        gate.apply({ ...STATE, variant: 'soft', blocked: false, show_modal: true });

        assert.equal(gate.mode, 'soft');
        assert.equal(dismiss.hidden, false);
        assert.equal(title.textContent, 'Soft title');

        const escape = keydown(doc, 'Escape', doc.body);

        assert.equal(escape.prevented, 1);
        assert.equal(gate.mode, null);
        assert.equal(root.hidden, true);
        assert.equal(opener.focused, 1);
    });

    it('lets a game keystroke through while it is open', () => {
        const { gate, doc, board } = build({ ...STATE, variant: 'soft', blocked: false });

        gate.apply({ ...STATE, variant: 'soft', blocked: false, show_modal: true });

        const space = keydown(doc, ' ', board);

        assert.equal(space.prevented, 0);
        assert.equal(space.stopped, 0);
    });

    it('does not open when the response asks for no modal', () => {
        const { gate } = build({ ...STATE, variant: 'soft', blocked: false, show_modal: false });

        gate.apply({ variant: 'soft', blocked: false, show_modal: false, remaining: 2 });

        assert.equal(gate.mode, null);
    });
});

describe('a refusal answered mid-round', () => {
    it('seals on a 403 even when the body says the round was not blocked', () => {
        const { gate, board } = build({ ...STATE, variant: 'hard', blocked: false });

        assert.equal(gate.mode, null);

        gate.applyResponse(403, { code: 'guest_round_quota', guest_gate: { ...STATE, blocked: false } });

        assert.equal(gate.mode, 'hard');
        assert.equal(board.getAttribute('inert'), '');
    });

    it('ignores a body that carries no gate at all', () => {
        const { gate } = build({ ...STATE, blocked: false });

        assert.equal(gate.applyResponse(200, { ok: true }), null);
        assert.equal(gate.mode, null);
    });
});

describe('a blocked guest pressing play', () => {
    it('opens the gate instead of starting a round', () => {
        const { gate, play } = build({ ...STATE, blocked: false });

        gate.apply({ ...STATE, blocked: true, show_modal: false });
        gate.close();

        const event = {
            prevented: 0,
            stopped: 0,
            preventDefault() {
                this.prevented += 1;
            },
            stopImmediatePropagation() {
                this.stopped += 1;
            },
        };

        play.dispatch('click', event);

        assert.equal(event.prevented, 1);
        assert.equal(event.stopped, 1);
        assert.equal(gate.mode, 'hard');
    });
});

describe('the unbound refusal', () => {
    it('reads as itself and carries no reset line', () => {
        const { gate, title, body, resets } = build({ ...STATE, variant: 'unbound', blocked: true });

        assert.equal(gate.mode, 'hard');
        assert.equal(title.textContent, 'Unbound title');
        assert.equal(body.textContent, 'Unbound body');
        assert.equal(resets.hidden, true);
        assert.equal(resets.textContent, '');
    });
});

describe('releasing the board', () => {
    it('clears inert when a dismissible state follows a hard one', () => {
        const { gate, board } = build();

        assert.equal(board.getAttribute('inert'), '');

        gate.apply({ ...STATE, variant: 'soft', blocked: false, show_modal: true });

        assert.equal(board.getAttribute('inert'), null);

        gate.close();

        assert.equal(board.getAttribute('inert'), null);
    });
});

describe('the opening focus', () => {
    it('goes to the named hook rather than to whatever is first', () => {
        const { first, last } = build();

        assert.equal(first.focused, 1);
        assert.equal(last.focused, 0);
    });
});

const RUSSIAN = {
    copy: {
        soft: { title: 'Больше игр', body: 'С аккаунтом' },
        hard: { title: 'Игры закончились', body: 'Нужен аккаунт' },
        unbound: { title: 'Нужны cookie', body: 'Гость не виден' },
        resets: 'Новые игры в :time.',
        actions: { dismiss: 'Играть дальше' },
    },
    actions: { google: 'Через Google', register: 'Создать аккаунт', login: 'Войти' },
    urls: {
        google: 'http://localhost/ru/games/continue/google',
        register: 'http://localhost/ru/games/continue/register',
        login: 'http://localhost/ru/games/continue/login',
    },
};
const RUSSIAN_PAGE = '?path=%2Fru%2Fgames%2Fflags';

function texts({ title, body, resets, labels }) {
    return [
        title.textContent,
        body.textContent,
        resets.textContent.replace(/ в .*$/, ''),
        labels.google.textContent,
        labels.register.textContent,
        labels.login.textContent,
        labels.dismiss.textContent,
    ];
}

const links = ({ google, register, login }) => [google, register, login].map((node) => node.getAttribute('href'));

describe('a gate that changes its language', () => {
    const russianTexts = [
        'Игры закончились',
        'Нужен аккаунт',
        'Новые игры',
        'Через Google',
        'Создать аккаунт',
        'Войти',
        'Играть дальше',
    ];
    const russianLinks = [
        `http://localhost/ru/games/continue/google${RUSSIAN_PAGE}`,
        `http://localhost/ru/games/continue/register${RUSSIAN_PAGE}`,
        `http://localhost/ru/games/continue/login${RUSSIAN_PAGE}`,
    ];

    it('opens in the new language on a refusal written in the old one', () => {
        const harness = build({ ...STATE, blocked: false });

        harness.doc.location.pathname = '/ru/games/flags';
        harness.gate.localize(RUSSIAN);
        assert.equal(harness.gate.mode, null);
        assert.equal(harness.root.hidden, true);

        harness.gate.applyResponse(403, { code: 'guest_round_quota', guest_gate: STATE });

        assert.equal(harness.gate.mode, 'hard');
        assert.deepEqual(texts(harness), russianTexts);
        assert.deepEqual(links(harness), russianLinks);
    });

    it('rewrites an open window and leaves its mode, focus and seal alone', () => {
        const harness = build();
        assert.equal(harness.title.textContent, 'Hard title');

        harness.doc.location.pathname = '/ru/games/flags';
        harness.gate.localize(RUSSIAN);

        assert.deepEqual(texts(harness), russianTexts);
        assert.deepEqual(links(harness), russianLinks);
        assert.equal(harness.gate.mode, 'hard');
        assert.equal(harness.root.hidden, false);
        assert.equal(harness.first.focused, 1);
        assert.equal(harness.board.getAttribute('inert'), '');
        assert.equal(harness.doc.keydownHandlers.length, 1);
    });

    it('leaves alone every part that is not given', () => {
        const harness = build();

        harness.gate.localize(RUSSIAN);
        harness.gate.localize({ urls: { google: 'http://localhost/de/games/continue/google' } });
        assert.deepEqual(texts(harness), russianTexts);
        assert.deepEqual(links(harness), [
            'http://localhost/de/games/continue/google?path=%2Fuz%2Fgames%2Fflags',
            'http://localhost/ru/games/continue/register?path=%2Fuz%2Fgames%2Fflags',
            'http://localhost/ru/games/continue/login?path=%2Fuz%2Fgames%2Fflags',
        ]);

        harness.gate.localize({ actions: { login: 'Anmelden' } });
        harness.gate.localize({});
        assert.doesNotThrow(() => harness.gate.localize());
        assert.deepEqual(texts(harness), russianTexts.with(5, 'Anmelden'));
    });
});
