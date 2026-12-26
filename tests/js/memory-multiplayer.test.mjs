import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it } from 'node:test';

import { GAME_TIME_SECONDS, MP_MAX_LEVEL, PREP_TIME_SECONDS, nextPanelLevel } from '../../resources/free-games/memory/core.js';
import { startMultiplayerSession } from '../../resources/free-games/memory/multiplayer.js';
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
});

class FakeElement {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.parent = null;
        this.listeners = {};
        this.dataset = {};
        this.attributes = new Set();
        this.style = { values: {}, setProperty: (name, value) => { this.style.values[name] = value; } };
        this.clientWidth = 0;
        this.clientHeight = 0;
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

    focus() {
        globalThis.document.activeElement = this;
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
let resized;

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
    ['document', 'window', 'ResizeObserver', 'requestAnimationFrame', 'cancelAnimationFrame', 'Element', 'performance', 'setInterval', 'setTimeout', 'clearInterval', 'clearTimeout', 'fetch'].forEach((key) => {
        realGlobals[key] = Object.getOwnPropertyDescriptor(globalThis, key);
    });
    const define = (key, value) => Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
    define('document', { createElement: (tag) => new FakeElement(tag), activeElement: null });
    define('window', {
        innerWidth: 1366,
        innerHeight: 641,
        matchMedia: () => ({ matches: window.innerHeight <= 480 && window.innerWidth >= window.innerHeight * 1.5 }),
        getComputedStyle: () => ({ getPropertyValue: () => '0px' }),
    });
    define('ResizeObserver', class {
        constructor(handler) { resized = handler; }
        observe() {}
        disconnect() {}
    });
    define('requestAnimationFrame', (handler) => { handler(); return 0; });
    define('cancelAnimationFrame', () => {});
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

function resizeTo(stage, [width, height]) {
    Object.assign(window, { innerWidth: width, innerHeight: height });
    Object.assign(stage, { clientWidth: width, clientHeight: height - 56 });
}

function boot(count = 2, { respond = () => ({ ok: true }), refresh = async () => false, size = null } = {}) {
    const stage = new FakeElement('div');
    if (size) resizeTo(stage, size);
    const clockPill = new FakeElement('span');
    clockPill.append(new FakeElement('strong'));
    const topScores = new FakeElement('ul');
    const opened = [];
    const posts = [];
    globalThis.fetch = async (url) => {
        posts.push(url);
        return respond(url);
    };
    const session = startMultiplayerSession({
        stage,
        clockPill,
        topScores,
        resultUi: { open: ({ tone, title }) => opened.push([tone, title]) },
        stopUi: { closeModal: () => {} },
        resultList: new FakeElement('ol'),
        selection: { count, minutes: 1, names: ['', '', '', ''] },
        i18n: { mpLevel: 'Level', mpScore: 'Score', mpWinner: ':name wins', mpDraw: 'Draw', mpWrong: 'Wrong', mpTimeUp: 'Time up', mpWaitTitle: 'Small', mpWaitText: 'Turn it back', readyLabel: 'Ready' },
        defaultNames: ['P1', 'P2', 'P3', 'P4'],
        isNameBlocked: () => false,
        analytics: { endpoint: '/analytics', playTokens: { csrf: 'c', value: 'v', refresh } },
    });

    return { stage, clockPill, topScores, session, opened, posts, panels: session.getPanels() };
}

const boardOf = (stage, item) => stage.querySelectorAll('.match-board')[item.id];
const cardsOf = (stage, item) => boardOf(stage, item).querySelectorAll('.match-card');
const tap = (stage, item, card) => boardOf(stage, item).fire('pointerdown', { target: card, pointerId: 1, pointerType: 'touch' });
const release = (stage) => stage.fire('pointerup', { pointerId: 1 });

function tapSequence(item, stage) {
    for (let position = 1; position <= item.sequence.length; position += 1) {
        const card = cardsOf(stage, item).find((node) => Number(node.dataset.val) === position);
        tap(stage, item, card);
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
        const { panels, stage } = boot(2);
        tickTo(PREP_TIME_SECONDS * 1000);
        const wrongCard = cardsOf(stage, panels[0]).find((node) => Number(node.dataset.val) === 0);
        const before = panels[0].sequence.slice();

        tap(stage, panels[0], wrongCard);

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
        tap(stage, panels[0], cardsOf(stage, panels[0]).find((node) => Number(node.dataset.val) === 0));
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

        assert.deepEqual(opened, [['finished', 'Draw']]);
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
        const { panels, stage } = boot(1);
        tickTo(PREP_TIME_SECONDS * 1000);
        const first = cardsOf(stage, panels[0]).find((node) => Number(node.dataset.val) === 1);

        tap(stage, panels[0], first);
        tap(stage, panels[0], first);

        assert.equal(panels[0].score, 5);
    });

    it('keeps every score and the clock in the strip and in the top bar', () => {
        const { panels, stage, clockPill, topScores } = boot(2);
        const valuesOf = (root) => root.querySelectorAll('.match-score__value').map((node) => node.textContent);
        tickTo(PREP_TIME_SECONDS * 1000);
        tapSequence(panels[1], stage);

        assert.deepEqual(valuesOf(stage), ['0', '20']);
        assert.deepEqual(valuesOf(topScores), ['0', '20']);
        assert.equal(clockPill.querySelector('strong').textContent, '0:50');
    });

    it('stands still while the stage is too small and goes on from the same second', () => {
        const { panels, stage, opened } = boot(2, { size: [740, 360] });
        const numbersShown = () => stage.querySelectorAll('.match-grid')[0].inert !== true;
        tickTo(4000);
        resizeTo(stage, [480, 260]);
        resized();
        assert.equal(numbersShown(), false);
        assert.ok(stage.attributes.has('data-waiting'));
        assert.deepEqual(stage.querySelectorAll('.match-wait')[0].children.map((node) => node.textContent), ['Small', 'Turn it back']);

        tickTo(300_000);
        assert.equal(opened.length, 0);
        assert.deepEqual(panels.map((item) => item.phase), ['preview', 'preview']);

        resizeTo(stage, [360, 640]);
        resized();
        assert.equal(numbersShown(), true);
        tickTo(300_000 + 5000);
        assert.deepEqual(panels.map((item) => item.phase), ['preview', 'preview']);
        tickTo(300_000 + 6000);
        assert.deepEqual(panels.map((item) => item.phase), ['play', 'play']);
        tickTo(300_000 + 56_000);
        assert.equal(opened.length, 1);
    });

    it('keeps the two reasons to wait apart', () => {
        const { panels, stage, session } = boot(2, { size: [740, 360] });
        resizeTo(stage, [480, 260]);
        resized();
        session.pause('stop');
        session.resume('stop');
        tickTo(PREP_TIME_SECONDS * 2000);
        assert.equal(panels[0].phase, 'preview');

        session.pause('stop');
        resizeTo(stage, [740, 360]);
        resized();
        tickTo(PREP_TIME_SECONDS * 3000);
        assert.equal(panels[0].phase, 'preview');

        session.resume('stop');
        tickTo(PREP_TIME_SECONDS * 4000);
        assert.equal(panels[0].phase, 'play');
    });

    it('waits from the start on a stage that is already too small', () => {
        const { panels, stage } = boot(2, { size: [480, 260] });

        tickTo(PREP_TIME_SECONDS * 2000);
        assert.ok(stage.attributes.has('data-waiting'));
        assert.equal(panels[0].phase, 'preview');
    });
});
