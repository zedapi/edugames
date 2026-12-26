import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { loadFreeGame } from './support/free-game-harness.mjs';
import { CONTEXT, EVENTS_URL, ID, VISIT, accepted, arrival, openBrowser, reply, settle } from './support/home-cards-page.mjs';

const originalFetch = globalThis.fetch;

afterEach(() => {
    globalThis.fetch = originalFetch;
});

const REFUSAL = { code: 'guest_round_quota', data: { guest_gate: { variant: 'hard', blocked: true } } };
const RECORD = { url: '/api/v1/games/set/plays', game: 'set', token: 'page-token', csrf: 'csrf' };

async function openGamePage(game, { serve = () => reply(200, {}), browser = openBrowser(), tab = browser.openTab(), ...options } = {}) {
    const path = `/uz/games/${game}`;

    browser.serve = serve;
    if (options.navigation !== 'reload') tab.sessionStorage.setItem('home-card-visit', arrival(browser.clock, path));

    const page = tab.open({ path, boot: { url: EVENTS_URL, game, counted: true }, gate: true, ...options });
    const cards = await page.bootCards();

    return { browser, tab, page, cards, clock: browser.clock, reopen: (next) => openGamePage(game, { serve, browser, tab, ...options, ...next }) };
}

const story = (browser) => browser.events.map(({ event }) => event).filter((name) => name !== 'arrived');
const rounds = (browser, name) => browser.sent(name).map(({ round }) => round);

function assertTwoWholeRounds(browser, game) {
    const [first, second] = rounds(browser, 'round_started');

    assert.deepEqual(story(browser).filter((name) => !name.endsWith('played_60s')), ['round_started', 'finished', 'round_started', 'finished']);
    assert.match(first, ID);
    assert.match(second, ID);
    assert.notEqual(second, first);
    assert.deepEqual(rounds(browser, 'finished'), [first, second]);
    assert.deepEqual(browser.sent('finished')[1], { event: 'finished', game, round: second, slot: 3, visit: VISIT });
    assert.equal(browser.requests.at(-1).body.context, CONTEXT);
}

describe('home cards in tug of war', () => {
    const RIGHT = '3t3a';
    const QUESTIONS = Array.from({ length: 12 }, (_, index) => ({ question: `Savol ${index}`, h: RIGHT, options: ['a', 'b', 'c', 'd'] }));

    async function openTug({ rounds: startRound = () => reply(200, { round_token: 'round-token' }), limit = 60 } = {}) {
        const opened = await openGamePage('tug_of_war', {
            view: 'resources/views/pages/games/tug-of-war.blade.php',
            serve: (path) => (path === '/questions' ? reply(200, QUESTIONS) : path === '/rounds' ? startRound() : reply(200, { ok: true })),
            globals: {
                i18n: { currentLang: 'uz', questionLang: () => '', t: (key) => key, getCountdown: String },
                __GAME_CONFIG__: { mode: 'quiz', questionsUrl: '/questions', startRoundUrl: '/rounds', securityEnabled: false },
            },
        });
        const { page, clock } = opened;
        const { TugOfWarGame } = page.load('resources/tug-of-war/script.js', ['TugOfWarGame']);
        let game;

        for (const method of ['fitBoardToViewport', 'autoFitAllProblemTexts', 'autoFitProblemText', 'autoFitOptionTexts', 'refreshZoomFloor', 'triggerConfetti']) {
            TugOfWarGame.prototype[method] = () => {};
        }

        const { setupEventListeners } = TugOfWarGame.prototype;

        TugOfWarGame.prototype.setupEventListeners = function listen() {
            game = this;
            setupEventListeners.call(this);
        };

        Object.assign(page.document.getElementById('backgroundMusic'), { play: async () => {}, pause() {}, load() {} });
        await page.dispatch('DOMContentLoaded');

        const click = async (id) => {
            page.document.getElementById(id).listeners.click.forEach((listener) => listener({}));
            await settle();
        };

        return {
            ...opened,
            game,
            click,
            async start(id = 'startGameBtn') {
                await click(id);
                game.state.timeLimitMs = limit * 1000;
                await clock.advance(3_799);
                assert.equal(game.state.isActive, false);
                await clock.advance(1);
            },
        };
    }

    it('tells a round from the end of the countdown to its time limit, and a replay as another', async () => {
        const { browser, game, start, clock } = await openTug();

        await start();
        assert.deepEqual(story(browser), ['round_started']);
        game.state.scores.left = 1;
        await clock.advance(60_000);
        assert.equal(game.state.gameEnded, true);
        assert.deepEqual(story(browser), ['round_started', 'played_60s', 'card_played_60s', 'finished']);

        await start('playAgainBtn');
        game.endGame('rope');
        game.endGame('rope');
        await settle();
        assertTwoWholeRounds(browser, 'tug_of_war');
    });

    it('takes the whole minute of a round whose last tick came early', async () => {
        const { browser, game, start, clock } = await openTug();

        await start();
        await clock.advance(59_000);
        game.state.scores.left = 1;
        game.endGame('time');
        await settle();
        assert.deepEqual(story(browser), ['round_started', 'played_60s', 'card_played_60s', 'finished']);
    });

    for (const [label, whole] of [['during it', false], ['after its end', true]]) {
        it(`counts the round of 60 seconds that brings the cohort ${label} as a whole minute`, async () => {
            const { browser, game, start, clock } = await openTug();
            let release;
            const held = new Promise((resolve) => { release = resolve; });

            browser.answer = async (count, { names }) => {
                if (names[0] === 'round_started') await held;

                return accepted(count);
            };

            await start();
            await clock.advance(33_000);
            if (!whole) release();
            await clock.advance(26_000);
            game.state.scores.left = 1;
            game.endGame('time');
            await settle();
            release();
            await clock.advance(1_000);

            assert.deepEqual(story(browser), ['round_started', 'played_60s', 'card_played_60s', 'finished']);
            assert.equal(browser.localStorage.json('home-cards-active').ms.tug_of_war, 60_000);
        });
    }

    it('does not take a minute from a round won before its limit', async () => {
        const { browser, game, start, clock } = await openTug();

        await start();
        await clock.advance(20_000);
        game.endGame('rope');
        await settle();
        assert.deepEqual(story(browser), ['round_started', 'finished']);
    });

    it('gives an idle round no end', async () => {
        const { browser, game, start, clock } = await openTug();

        await start();
        await clock.advance(60_000);
        assert.equal(game.state.lastResult.isNoAction, true);
        assert.deepEqual(browser.sent('finished'), []);
    });

    it('gives a round left for the settings no end', async () => {
        const { browser, start, click, clock } = await openTug();

        await start();
        await clock.advance(5_000);
        await click('openSettingsBtn');
        await clock.advance(100_000);
        assert.deepEqual(story(browser), ['round_started']);
    });

    it('says nothing of a round the guest limit refused, whenever the answer comes', async () => {
        const early = await openTug({ rounds: () => reply(403, REFUSAL) });

        await early.click('startGameBtn');
        await early.clock.advance(100_000);
        assert.deepEqual(story(early.browser), []);

        let refuse;
        const late = await openTug({ rounds: () => new Promise((resolve) => { refuse = () => resolve(reply(403, REFUSAL)); }) });

        await late.start();
        await late.clock.advance(30_000);
        assert.deepEqual(story(late.browser), []);
        refuse();
        await late.clock.advance(100_000);
        assert.equal(late.game.state.isActive, false);
        assert.deepEqual(story(late.browser), []);
    });

    for (const [label, answer, told] of [
        ['refused', () => reply(403, REFUSAL), []],
        ['allowed', () => reply(200, { round_token: 'round-token' }), ['round_started']],
    ]) {
        it(`waits for a round that is asked for after the countdown and then ${label}`, async () => {
            const { browser, game, start, clock } = await openTug({ rounds: answer });
            let enter;

            game.enterFullscreenIfAvailable = () => new Promise((resolve) => { enter = resolve; });
            await start();
            await clock.advance(5_000);
            assert.equal(game.state.isActive, true);
            assert.deepEqual(browser.others.filter(({ path }) => path === '/rounds'), []);
            assert.deepEqual(story(browser), []);

            enter();
            await clock.advance(5_000);
            assert.equal(browser.others.filter(({ path }) => path === '/rounds').length, 1);
            assert.deepEqual(story(browser), told);

            await clock.advance(100_000);
            assert.equal(browser.sent('round_started').length, told.length);
            if (told.length === 0) assert.deepEqual(story(browser), []);
        });
    }

    it('sends its start with the end when the server never answered the round', async () => {
        const { browser, game, start } = await openTug({ rounds: () => new Promise(() => {}) });

        await start();
        assert.deepEqual(story(browser), []);
        game.endGame('rope');
        await settle();
        assert.deepEqual(story(browser), ['round_started', 'finished']);
    });

    it('stands still in the security pause and goes on after it', async () => {
        const { browser, game, start, clock } = await openTug({ limit: 300 });

        await clock.advance(100_000);
        await start();
        await clock.advance(58_000);
        game.onDevToolsDetected('shortcut');
        await clock.advance(1_500);
        assert.equal(game.state.isActive, true);
        await clock.advance(1_999);
        assert.deepEqual(browser.sent('played_60s'), []);
        await clock.advance(1);
        assert.equal(browser.sent('played_60s').length, 1);
    });
});

describe('home cards in colors, one player', () => {
    const roundReply = () => reply(200, { ok: true, round_token: 'round-token' });

    async function openColors({ round = roundReply } = {}) {
        const opened = await openGamePage('colors');
        const { page, clock, cards } = opened;
        const game = loadFreeGame('colors', {
            fetch: async (path) => (String(path).startsWith('/round') ? round() : reply(200, { ok: true, words: [], rankings: [] })),
        });

        for (const name of ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval']) {
            game.context[name] = page.context[name];
            game.context.window[name] = page.context[name];
        }

        game.context.performance = page.context.performance;
        game.context.homeCardRound = cards;
        game.context.alert = () => {};
        game.context.playClip = () => {};
        game.context.__guestGate = page.context.__guestGate;
        game.context.getComputedStyle = () => ({});

        const tiles = [];
        const board = game.document.getElementById('color-board');
        const { createElement } = game.document;

        game.document.createElement = (name) => {
            const element = createElement(name);
            const styles = new Map();

            element.style = {
                setProperty: (property, value) => styles.set(property, value),
                getPropertyValue: (property) => styles.get(property) ?? '',
                removeProperty: (property) => styles.delete(property),
            };
            element.classList.forEach = () => {};
            element.closest = () => element;

            return element;
        };
        board.appendChild = (tile) => tiles.push(tile);
        board.querySelectorAll = () => tiles;
        Object.defineProperty(board, 'innerHTML', { set: () => tiles.splice(0) });
        await settle();

        return {
            ...opened,
            game,
            async press(id) {
                game.click(id);
                await settle();
            },
            tiles,
            async tap(right) {
                const odd = game.realm('oddTile');

                await clock.advance(1_000);
                board.listeners.click.forEach((listener) => listener({ target: right ? odd : tiles.find((tile) => tile !== odd) }));
                await settle();
            },
        };
    }

    it('tells a round once, for a wrong colour and for the end of the time, and a restart as another', async () => {
        const { browser, press, tap, clock } = await openColors();

        await press('ready-btn');
        assert.deepEqual(story(browser), ['round_started']);
        await tap(true);
        await tap(false);
        await tap(false);
        assert.deepEqual(story(browser), ['round_started', 'finished']);

        await press('restart-inline-btn');
        await clock.advance(20_000);
        assertTwoWholeRounds(browser, 'colors');
        assert.deepEqual(browser.sent('played_60s'), []);
    });

    it('starts no round before the server has allowed it', async () => {
        let allow;
        const { browser, press } = await openColors({ round: () => new Promise((resolve) => { allow = () => resolve(roundReply()); }) });

        await press('ready-btn');
        assert.deepEqual(story(browser), []);
        allow();
        await settle();
        assert.deepEqual(story(browser), ['round_started']);
    });

    it('says nothing of a round the guest limit refused or that failed to start', async () => {
        for (const answer of [reply(403, REFUSAL), reply(422, { ok: false })]) {
            const { browser, press, clock } = await openColors({ round: () => answer });

            await press('ready-btn');
            await clock.advance(100_000);
            assert.deepEqual(story(browser), []);
        }
    });

    it('gives a tampered round no end', async () => {
        const { browser, game, press, tiles, clock } = await openColors();

        await press('ready-btn');
        await clock.advance(5_000);
        tiles.pop();
        await clock.advance(100_000);
        assert.equal(game.realm('gameOver'), true);
        assert.deepEqual(story(browser), ['round_started']);
    });

    it('stands still after the security pause', async () => {
        const { browser, game, press, clock } = await openColors();

        await press('ready-btn');
        await clock.advance(5_000);
        game.realm("onDevToolsDetected('shortcut')");
        await clock.advance(300_000);
        assert.deepEqual(browser.sent('played_60s'), []);
    });

    it('leaves the clock of a match of several players running at a security event', async () => {
        const { browser, game, clock } = await openColors();
        const keydown = [];

        game.document.addEventListener = (type, listener) => type === 'keydown' && keydown.push(listener);
        game.realm('setupSecurityMeasures()');
        game.realm("launchMultiplayer({ count: 2, minutes: 2, names: ['A', 'B'] })");
        await clock.advance(5_000);
        assert.deepEqual(story(browser), ['round_started']);
        keydown.forEach((listener) => listener({ key: 's', ctrlKey: true, preventDefault() {}, stopPropagation() {} }));
        assert.equal(game.realm('devtoolsDetected'), true);
        await clock.advance(5_000);
        assert.equal(browser.localStorage.json('home-cards-active').ms.colors, 10_000);
    });
});

describe('home cards in colors, several players', () => {
    async function openMatch({ minutes = 2 } = {}) {
        const opened = await openGamePage('colors');
        const { page } = opened;
        const node = (name) => {
            const element = page.document.createElement(name);
            const children = [];

            element.append = (...items) => children.push(...items);
            element.replaceChildren = (...items) => children.splice(0, children.length, ...items);
            element.toggleAttribute = () => {};
            element.querySelector = () => node('strong');
            element.clientWidth = 400;

            return element;
        };
        const { createElement } = page.document;

        page.document.createElement = (name) => {
            const element = createElement(name);

            element.toggleAttribute = () => {};

            return element;
        };

        const { startMultiplayerSession } = page.load('resources/free-games/colors/multiplayer.js');
        const modal = { openModal() {}, closeModal() {}, open() {} };

        return {
            ...opened,
            launch: () => startMultiplayerSession({
                stage: node('div'),
                countdownPill: node('div'),
                resultUi: modal,
                stopUi: modal,
                resultList: node('ol'),
                selection: { count: 2, minutes, names: ['A', 'B'] },
                i18n: {},
                title: '',
                defaultNames: ['1', '2'],
                isNameBlocked: () => false,
                analytics: null,
                lockIcon: null,
                checkIcon: null,
                timeIcon: null,
            }),
        };
    }

    it('tells a round once and the next one as another', async () => {
        const { browser, launch, clock } = await openMatch();

        const first = launch();
        await clock.advance(121_000);
        first.destroy();
        launch();
        await clock.advance(121_000);
        assertTwoWholeRounds(browser, 'colors');
    });

    it('gives a match left before its end no end', async () => {
        const { browser, launch, clock } = await openMatch();
        const match = launch();

        await clock.advance(1_000);
        match.destroy();
        await clock.advance(300_000);
        assert.deepEqual(story(browser), ['round_started']);
    });

    it('stands still while the stop window is open and goes on after it', async () => {
        const { browser, clock, launch } = await openMatch();
        const match = launch();

        await clock.advance(5_000);
        match.pause();
        await clock.advance(300_000);
        assert.equal(browser.localStorage.json('home-cards-active').ms.colors, 5_000);
        match.resume();
        await clock.advance(5_000);
        assert.equal(browser.localStorage.json('home-cards-active').ms.colors, 10_000);
    });
});

describe('home cards in true/false', () => {
    const statements = [{ id: 1, type: 'text', content: 'A' }, { id: 2, type: 'text', content: 'B' }];

    async function openTrueFalse({ questions = statements, correct = true, record = () => reply(200, { data: { counted: true } }), restart = () => reply(200, {}) } = {}) {
        const opened = await openGamePage('true_false', {
            view: 'resources/views/pages/games/true-false.blade.php',
            playRecord: RECORD,
            serve: (path) => (path === RECORD.url ? record() : path === '/restart' ? restart() : reply(200, { data: { correct } })),
            globals: { __TRUE_FALSE__: { questions, checkUrl: '/check', restartUrl: '/restart' } },
        });
        const { page, clock } = opened;

        page.load('resources/true-false/script.js');
        await page.dispatch('DOMContentLoaded');

        return {
            ...opened,
            async answer() {
                page.document.getElementById('yesBtn').onclick();
                await settle();
                await clock.advance(1_200);
            },
            async replay(id) {
                page.document.getElementById(id).listeners.click.forEach((listener) => listener({}));
                await settle();
            },
        };
    }

    for (const [label, correct, button] of [['with points', true, 'replayBtn'], ['without one right answer', false, 'replayBtn']]) {
        it(`tells a round once ${label}, and a replay as another`, async () => {
            const { browser, clock, answer, replay } = await openTrueFalse({ correct });

            assert.deepEqual(story(browser), ['round_started']);
            await answer();
            assert.deepEqual(story(browser), ['round_started']);
            await answer();
            await clock.advance(500);
            assert.deepEqual(story(browser), ['round_started', 'finished']);

            await replay(button);
            await answer();
            await answer();
            assertTwoWholeRounds(browser, 'true_false');
        });
    }

    it('gives a round broken off by a restart no end', async () => {
        let restarted;
        const { browser, clock, answer, replay } = await openTrueFalse({ restart: () => new Promise((resolve) => { restarted = () => resolve(reply(200, {})); }) });

        await answer();
        await replay('replayBtn');
        await clock.advance(100_000);
        assert.deepEqual(story(browser), ['round_started']);
        restarted();
        await settle();
        assert.deepEqual(story(browser), ['round_started', 'round_started']);
        assert.deepEqual(browser.sent('finished'), []);
    });

    it('says nothing of a refused round and of an empty set', async () => {
        const refused = await openTrueFalse({ record: () => reply(403, REFUSAL) });

        await refused.answer();
        await refused.answer();
        await refused.clock.advance(100_000);
        assert.deepEqual(story(refused.browser), []);

        const empty = await openTrueFalse({ questions: [] });

        await empty.clock.advance(100_000);
        assert.deepEqual(story(empty.browser), []);
    });
});

describe('home cards in odd one out', () => {
    const question = (id) => ({ id, prompt: `Q${id}`, options: [{ id: 1, text: 'a' }, { id: 2, text: 'b' }] });

    async function openOdd({ questions = [question(1), question(2)], record = () => reply(200, { data: { counted: true } }), ...options } = {}) {
        const opened = await openGamePage('odd_one_out', {
            view: 'resources/views/pages/games/odd-one-out.blade.php',
            playRecord: RECORD,
            serve: (path) => (path === RECORD.url ? record() : reply(200, { data: { correct: false, correct_option_id: 2 } })),
            globals: { __ODD_ONE_OUT__: { questions, checkUrl: '/check' } },
            ...options,
        });
        const { page, clock } = opened;

        page.load('resources/odd-one-out/script.js');
        await page.dispatch('DOMContentLoaded');

        return {
            ...opened,
            async pick() {
                page.made('oo-item').listeners.click[0]();
                await clock.advance(1_300);
            },
        };
    }

    it('tells a round once without one right answer, and the replay after a reload as another', async () => {
        const first = await openOdd();

        assert.deepEqual(story(first.browser), ['round_started']);
        await first.pick();
        assert.deepEqual(story(first.browser), ['round_started']);
        await first.pick();
        assert.deepEqual(story(first.browser), ['round_started', 'finished']);

        first.page.document.getElementById('replayBtn').listeners.click[0]();
        assert.equal(first.page.location.reloads, 1);

        const state = await first.page.leave();
        const second = await openOdd({ browser: first.browser, tab: first.tab, navigation: 'reload', state });

        await second.pick();
        await second.pick();
        assertTwoWholeRounds(first.browser, 'odd_one_out');
        assert.equal(first.browser.sent('arrived').length, 1);
    });

    it('gives a round left in the middle no end, and says nothing of a refused one and of an empty set', async () => {
        const left = await openOdd();

        await left.pick();
        await left.page.leave();
        assert.deepEqual(story(left.browser), ['round_started']);

        const refused = await openOdd({ record: () => reply(403, REFUSAL) });

        await refused.pick();
        await refused.pick();
        assert.deepEqual(story(refused.browser), []);

        const empty = await openOdd({ questions: [] });

        await empty.clock.advance(100_000);
        assert.deepEqual(story(empty.browser), []);
    });
});

describe('home cards in jeopardy', () => {
    const tiles = [{ id: 1, category: 'A', points: 100, content: 'q1', answer: 'a1' }, { id: 2, category: 'A', points: 200, content: 'q2', answer: 'a2' }];

    async function openJeopardy({ record = () => reply(200, { data: { counted: true } }), stored = null } = {}) {
        const browser = openBrowser();

        if (stored) browser.localStorage.setItem('edugames:jeopardy:state:set', JSON.stringify(stored));

        const opened = await openGamePage('jeopardy', {
            browser,
            view: 'resources/views/pages/games/jeopardy-play.blade.php',
            playRecord: RECORD,
            serve: () => record(),
            globals: { ZAKOVAT_GAME: { questions: tiles, subjectSlug: 'set' }, confirm: () => true },
        });
        const { page } = opened;
        const click = async (id) => {
            page.document.getElementById(id).listeners.click.forEach((listener) => listener({ target: null }));
            await settle();
        };

        page.load('resources/jeopardy/script.js');
        await settle();

        return {
            ...opened,
            click,
            async open(points) {
                page.made('zk-value-cell', (cell) => cell.textContent === String(points)).listeners.click[0]();
                await settle();
            },
            async judge(right = true) {
                await click('revealAnswerBtn');
                await click(right ? 'markCorrectBtn' : 'markWrongBtn');
            },
        };
    }

    it('tells a round from the first tile to the last once, and the next game as another', async () => {
        const { browser, clock, open, judge, click } = await openJeopardy();

        await clock.advance(100_000);
        assert.deepEqual(story(browser), []);

        for (let game = 0; game < 2; game += 1) {
            await open(100);
            await judge(false);
            await open(200);
            assert.equal(browser.sent('round_started').length, game + 1);
            await judge(false);
            await click('playAgainBtn');
        }

        assertTwoWholeRounds(browser, 'jeopardy');
    });

    it('gives a game started again in the middle no end', async () => {
        const { browser, open, judge, click } = await openJeopardy();

        await open(100);
        await judge();
        await click('resetBtn');
        await click('confirmOkBtn');
        await open(100);
        assert.deepEqual(story(browser), ['round_started', 'round_started']);
    });

    it('stands still after a restart until a tile is opened again', async () => {
        const { browser, clock, open, click } = await openJeopardy();

        await open(100);
        await clock.advance(5_000);
        await click('resetBtn');
        await click('confirmOkBtn');
        await clock.advance(100_000);
        assert.deepEqual(story(browser), ['round_started']);
        assert.equal(browser.localStorage.json('home-cards-active').ms.jeopardy, 5_000);
    });

    it('says nothing of a refused game', async () => {
        const { browser, clock, open, judge } = await openJeopardy({ record: () => reply(403, REFUSAL) });

        await open(100);
        await judge();
        await open(200);
        await judge();
        await clock.advance(100_000);
        assert.deepEqual(story(browser), []);
    });
});

describe('home cards in baraban', () => {
    const questions = [1, 2, 3].map((id) => ({ id, type: 'multiple_choice', prompt: `Q${id}`, grade_token: `token-${id}`, options: [{ id: 'a', text: 'a' }, { id: 'b', text: 'b' }] }));

    async function openBaraban() {
        const opened = await openGamePage('baraban', {
            view: 'resources/views/pages/games/baraban.blade.php',
            playRecord: RECORD,
            serve: (path) => (path === '/questions' ? reply(200, { questions, answer_salt: 'salt' }) : reply(200, { data: { counted: true } })),
            globals: {
                __BARABAN__: { questionsUrl: '/questions', i18n: {} },
                NodeFilter: { SHOW_TEXT: 4 },
                HTMLAudioElement: class {},
                HTMLCanvasElement: class {
                    static [Symbol.hasInstance](value) {
                        return typeof value?.classList === 'object';
                    }
                },
            },
        });
        const { page, clock } = opened;

        page.document.createTreeWalker = () => ({ nextNode: () => false });
        const byId = page.document.getElementById;

        page.document.getElementById = (id) => {
            const element = byId(id);

            if (element) element.toggleAttribute ??= () => {};

            return element;
        };

        const { BarabanApp } = page.load('resources/js/baraban.js', ['BarabanApp']);
        const context2d = new Proxy({}, { get: (target, key) => target[key] ?? (() => ({ addColorStop() {}, width: 0 })) });
        let app;

        page.document.getElementById('wheelCanvas').getContext = () => context2d;

        const { init } = BarabanApp.prototype;

        BarabanApp.prototype.init = function start() {
            app = this;

            return init.call(this);
        };

        await page.dispatch('DOMContentLoaded');
        await clock.advance(1);

        return {
            ...opened,
            app,
            async spin() {
                page.document.getElementById('spinButton').listeners.click.forEach((listener) => listener({}));
                await settle();
                await clock.advance(5_000);
            },
        };
    }

    for (const mode of ['questions', 'students']) {
        it(`tells one round from the first spin that starts, with ${mode} on the wheel, and no end`, async () => {
            const { browser, app, spin, clock } = await openBaraban();

            if (mode === 'students') {
                app.state.wheelSource = 'students';
                app.state.activeStudents = ['A', 'B'];
                app.wheel.setNames(['A', 'B']);
            }

            await clock.advance(100_000);
            assert.deepEqual(story(browser), []);

            const { spin: turn } = app.wheel;
            let refused = 0;

            app.wheel.spin = () => {
                refused += 1;

                return false;
            };
            await spin();
            assert.equal(refused, 1);
            assert.deepEqual(story(browser), []);

            let turned = 0;

            app.wheel.spin = (onComplete) => {
                turned += 1;

                return turn.call(app.wheel, onComplete);
            };
            await spin();
            await spin();
            assert.equal(turned, 2);
            assert.deepEqual(story(browser), ['round_started']);

            await clock.advance(100_000);
            assert.deepEqual(story(browser), ['round_started', 'played_60s', 'card_played_60s']);
            assert.equal(browser.sent('round_started')[0].game, 'baraban');
            assert.deepEqual(browser.sent('finished'), []);
        });
    }
});
