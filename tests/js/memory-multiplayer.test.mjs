import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it } from 'node:test';

import {
    GAME_TIME_SECONDS,
    MIN_CARD_PX,
    MP_MAX_LEVEL,
    PREP_TIME_SECONDS,
    cardPx,
    clampPlayers,
    fitsPlayers,
    nextPanelLevel,
    panelBoardPx,
} from '../../resources/free-games/memory/core.js';
import { startMultiplayerSession } from '../../resources/free-games/memory/multiplayer.js';
import { initMultiplayerSettings, isSmallScreen, normalizeSelection } from '../../resources/free-games/memory/multiplayer-settings.js';
import { rankPanels } from '../../resources/free-games/shared/game-core.js';

const panel = (name, score, level, wrongTaps) => ({ name, score, level, wrongTaps });

describe('shared game core', () => {
    it('ranks by score, then level, then fewer wrong taps, then draws', () => {
        const result = rankPanels([panel('A', 50, 10, 3), panel('B', 50, 10, 1), panel('C', 50, 10, 1)]);

        assert.deepEqual(result.ranked.map((entry) => [entry.panel.name, entry.place]), [['B', 1], ['C', 1], ['A', 3]]);
        assert.equal(result.draw, true);
    });

    it('lets the saturated level fall through to wrong taps without a new tie-break', () => {
        const result = rankPanels([panel('A', 80, 10, 2), panel('B', 80, 10, 5)]);

        assert.equal(result.draw, false);
        assert.deepEqual(result.winners.map((item) => item.name), ['A']);
    });
});

describe('memory multiplayer rules', () => {
    it('stops the level counter at 10', () => {
        assert.equal(nextPanelLevel(1), 2);
        assert.equal(nextPanelLevel(9), 10);
        assert.equal(nextPanelLevel(MP_MAX_LEVEL), 10);
    });

    it('keeps a rendered card at 40px or more for every offered player count', () => {
        const viewports = [[360, 640], [390, 740], [412, 915], [640, 480], [768, 1024], [800, 600], [1024, 768], [1280, 720], [1366, 768], [1920, 1080]];

        for (const [width, height] of viewports) {
            const small = isSmallScreen(width, height);

            for (const count of [2, 3, 4]) {
                const offered = fitsPlayers(count, width, height) && !(small && count > 2);

                if (offered) assert.ok(cardPx(panelBoardPx(count, width, height)) >= MIN_CARD_PX, `${count} players at ${width}x${height}`);
            }
        }
    });

    it('caps the count where four panels cannot give a 40px card', () => {
        assert.equal(fitsPlayers(4, 800, 600), false);
        assert.equal(clampPlayers(4, 800, 600), 2);
        assert.equal(fitsPlayers(4, 1366, 768), true);
        assert.equal(clampPlayers(4, 320, 400), 1);
    });
});

describe('memory multiplayer settings', () => {
    it('stores under its own key shape and falls back for bad data', () => {
        assert.deepEqual(normalizeSelection({ count: 9, minutes: 4, names: [1, 'x'.repeat(30)] }), {
            count: 1,
            minutes: 2,
            names: ['', 'x'.repeat(20), '', ''],
        });
        assert.equal(isSmallScreen(639, 900), true);
        assert.equal(isSmallScreen(640, 480), false);
    });
});

describe('memory multiplayer settings notes', () => {
    const originalWindow = globalThis.window;

    afterEach(() => {
        globalThis.window = originalWindow;
    });

    function mountSettings(width, height) {
        globalThis.window = { innerWidth: width, innerHeight: height, addEventListener() {} };
        const inputs = [1, 2, 3, 4].map((value) => ({ name: 'mp-count', value: String(value), checked: value === 1, disabled: false, closest: () => null }));
        const small = { hidden: true };
        const tooSmall = { hidden: true };
        const nodes = { '[data-mp-small]': small, '[data-mp-too-small]': tooSmall };
        const root = {
            querySelectorAll: (selector) => (selector === 'input[name="mp-count"]' ? inputs : []),
            querySelector: (selector) => nodes[selector] ?? null,
            addEventListener() {},
        };
        const storage = { getItem: () => null, setItem() {} };
        initMultiplayerSettings({ root, storage });

        return { inputs, small, tooSmall };
    }

    it('explains a screen that offers no multi-player count', () => {
        const { inputs, small, tooSmall } = mountSettings(320, 568);

        assert.deepEqual(inputs.map((input) => input.disabled), [false, true, true, true]);
        assert.equal(tooSmall.hidden, false);
        assert.equal(small.hidden, true);
    });

    it('keeps the two-player note where exactly two players fit', () => {
        const { inputs, small, tooSmall } = mountSettings(390, 844);

        assert.deepEqual(inputs.map((input) => input.disabled), [false, false, true, true]);
        assert.equal(tooSmall.hidden, true);
        assert.equal(small.hidden, false);
    });

    it('shows no note when every count is offered', () => {
        const { small, tooSmall } = mountSettings(1366, 768);

        assert.equal(tooSmall.hidden, true);
        assert.equal(small.hidden, true);
    });
});

class FakeElement {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.parent = null;
        this.listeners = {};
        this.dataset = {};
        this.attributes = new Set();
        this.classes = new Set();
        this.textContent = '';
        this.hidden = false;
        this.className = '';
        this.classList = {
            add: (...names) => names.forEach((name) => this.classes.add(name)),
            remove: (...names) => names.forEach((name) => this.classes.delete(name)),
            contains: (name) => this.classes.has(name) || this.className.split(' ').includes(name),
        };
    }

    append(...nodes) {
        nodes.forEach((node) => {
            node.parent = this;
            this.children.push(node);
        });
    }

    replaceChildren(...nodes) {
        this.children = [];
        this.append(...nodes);
    }

    setAttribute(name) {
        this.attributes.add(name);
    }

    toggleAttribute(name, on) {
        if (on) this.attributes.add(name);
        else this.attributes.delete(name);
    }

    addEventListener(type, handler) {
        (this.listeners[type] ||= []).push(handler);
    }

    removeEventListener(type, handler) {
        this.listeners[type] = (this.listeners[type] || []).filter((item) => item !== handler);
    }

    all() {
        return this.children.flatMap((child) => [child, ...child.all()]);
    }

    querySelectorAll(selector) {
        const name = selector.replace('.', '');
        return this.all().filter((node) => node.classList.contains(name));
    }

    querySelector(selector) {
        return selector === 'strong' ? this.all().find((node) => node.tag === 'strong') ?? null : null;
    }

    contains(node) {
        return node === this || this.all().includes(node);
    }

    closest(selector) {
        const name = selector.replace('.', '');
        for (let node = this; node; node = node.parent) if (node.classList.contains(name)) return node;
        return null;
    }

    cloneNode() {
        return new FakeElement(this.tag);
    }

    fire(type, event) {
        (this.listeners[type] || []).forEach((handler) => handler({ currentTarget: this, target: event.target ?? this, ...event }));
    }
}

const realGlobals = {};
let clock;
let timers;

function tickTo(ms) {
    while (true) {
        const due = timers.filter((timer) => !timer.cleared && timer.at <= ms).sort((a, b) => a.at - b.at)[0];
        if (!due) break;
        clock = due.at;
        if (due.every) due.at += due.every;
        else due.cleared = true;
        due.fn();
    }
    clock = ms;
}

beforeEach(() => {
    clock = 0;
    timers = [];
    ['document', 'Element', 'performance', 'setInterval', 'setTimeout', 'clearInterval', 'clearTimeout', 'fetch'].forEach((key) => {
        realGlobals[key] = Object.getOwnPropertyDescriptor(globalThis, key);
    });
    const define = (key, value) => Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
    define('document', { createElement: (tag) => new FakeElement(tag) });
    define('Element', FakeElement);
    define('performance', { now: () => clock });
    define('setInterval', (fn, every) => {
        const timer = { fn, every, at: clock + every, cleared: false };
        timers.push(timer);
        return timer;
    });
    define('setTimeout', (fn, delay) => {
        const timer = { fn, at: clock + delay, cleared: false };
        timers.push(timer);
        return timer;
    });
    define('clearInterval', (timer) => { if (timer) timer.cleared = true; });
    define('clearTimeout', (timer) => { if (timer) timer.cleared = true; });
});

afterEach(() => {
    Object.entries(realGlobals).forEach(([key, descriptor]) => {
        if (descriptor) Object.defineProperty(globalThis, key, descriptor);
        else delete globalThis[key];
    });
});

function boot(count = 2, { respond = () => ({ ok: true }), refresh = async () => false } = {}) {
    const stage = new FakeElement('div');
    const countdownPill = new FakeElement('span');
    countdownPill.append(new FakeElement('strong'));
    const opened = [];
    const posts = [];
    globalThis.fetch = async (url) => {
        posts.push(url);
        return respond(url);
    };
    const session = startMultiplayerSession({
        stage,
        countdownPill,
        resultUi: { openModal: () => opened.push('result') },
        stopUi: { closeModal: () => {} },
        result: { title: new FakeElement('h2'), list: new FakeElement('ol') },
        selection: { count, minutes: 1, names: ['', '', '', ''] },
        i18n: { mpLevel: 'Level', mpScore: 'Score', mpWinner: ':name wins', mpDraw: 'Draw', readyLabel: 'Ready', statusMemorize: 'M', statusRepeat: 'R' },
        defaultNames: ['P1', 'P2', 'P3', 'P4'],
        isNameBlocked: () => false,
        analytics: { endpoint: '/analytics', playTokens: { csrf: 'c', value: 'v', refresh } },
        lockIcon: null,
        skipIcon: null,
    });

    return { stage, session, opened, posts, panels: session.getPanels() };
}

const cardsOf = (item) => item.boardEl.querySelectorAll('.card');
const tap = (item, card) => item.boardEl.fire('pointerdown', { target: card, pointerId: 1, pointerType: 'touch' });
const release = (stage) => stage.fire('pointerup', { pointerId: 1 });

function tapSequence(item, stage) {
    for (let position = 1; position <= item.sequence.length; position += 1) {
        const card = cardsOf(item).find((node) => Number(node.dataset.val) === position);
        tap(item, card);
        release(stage);
    }
}

describe('memory multiplayer session', () => {
    it('gives each panel its own preview, skip and state', () => {
        const { panels, stage } = boot(2);
        const skipOf = (item) => stage.all().find((node) => node.tag === 'button' && node.dataset.panel === String(item.id));

        assert.deepEqual(panels.map((item) => item.phase), ['preview', 'preview']);
        assert.equal(skipOf(panels[0]).hidden, false);

        skipOf(panels[0]).fire('click', {});

        assert.equal(panels[0].phase, 'play');
        assert.equal(panels[1].phase, 'preview');
        assert.equal(skipOf(panels[0]).hidden, true);
        assert.equal(skipOf(panels[1]).hidden, false);
    });

    it('scores +5 per correct tap, advances the level and starts the next preview', () => {
        const { panels, stage } = boot(2);
        tickTo(PREP_TIME_SECONDS * 1000);

        assert.equal(panels[0].phase, 'play');
        tapSequence(panels[0], stage);

        assert.equal(panels[0].score, 5 * 4);
        assert.equal(panels[0].level, 2);
        assert.equal(panels[1].score, 0);
        tickTo(clock + 700);
        assert.equal(panels[0].phase, 'preview');
        assert.equal(panels[0].sequence.length, 5);
    });

    it('restarts the same level with no further score after a wrong tap', () => {
        const { panels } = boot(2);
        tickTo(PREP_TIME_SECONDS * 1000);
        const wrongCard = cardsOf(panels[0]).find((node) => Number(node.dataset.val) === 0);
        const before = panels[0].sequence.slice();

        tap(panels[0], wrongCard);

        assert.equal(panels[0].wrongTaps, 1);
        assert.equal(panels[0].score, 0);
        assert.equal(panels[0].level, 1);
        assert.equal(panels[0].phase, 'beat');
        tickTo(clock + 1600);
        assert.equal(panels[0].phase, 'preview');
        assert.equal(panels[0].level, 1);
        assert.equal(panels[0].sequence.length, before.length);
        assert.equal(panels[1].wrongTaps, 0);
    });

    it('keeps a level-10 panel at level 10 and scoring on new level-10 sequences', () => {
        const { panels, stage } = boot(1);
        panels[0].level = MP_MAX_LEVEL;
        tickTo(PREP_TIME_SECONDS * 1000);
        tap(panels[0], cardsOf(panels[0]).find((node) => Number(node.dataset.val) === 0));
        release(stage);
        tickTo(clock + 1600);

        assert.equal(panels[0].sequence.length, 13);
        tickTo(clock + PREP_TIME_SECONDS * 1000);
        tapSequence(panels[0], stage);

        assert.equal(panels[0].score, 5 * 13);
        assert.equal(panels[0].level, MP_MAX_LEVEL);
        tickTo(clock + 700);
        assert.equal(panels[0].phase, 'preview');
        assert.equal(panels[0].sequence.length, 13);
    });

    it('ends only at the shared countdown, locks every panel and sends one analytics request', () => {
        const { panels, opened, posts } = boot(3);

        tickTo((GAME_TIME_SECONDS + PREP_TIME_SECONDS) * 1000);
        assert.equal(opened.length, 0);
        tickTo(60 * 1000);

        assert.deepEqual(opened, ['result']);
        assert.deepEqual(panels.map((item) => item.phase), ['over', 'over', 'over']);
        assert.deepEqual(posts, ['/analytics']);
        assert.ok(timers.every((timer) => timer.cleared));
    });

    it('never mints a new play token when the analytics ping is refused', async () => {
        let refreshed = 0;
        const refused = () => ({ ok: false, status: 403, json: async () => ({ error: 'Play token expired' }) });
        const { posts } = boot(2, { respond: refused, refresh: async () => { refreshed += 1; return true; } });

        await new Promise((resolve) => { setImmediate(resolve); });

        assert.deepEqual(posts, ['/analytics']);
        assert.equal(refreshed, 0);
    });

    it('ignores a second tap from a pointer that was not released', () => {
        const { panels } = boot(1);
        tickTo(PREP_TIME_SECONDS * 1000);
        const first = cardsOf(panels[0]).find((node) => Number(node.dataset.val) === 1);

        tap(panels[0], first);
        tap(panels[0], first);

        assert.equal(panels[0].score, 5);
    });
});
