import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/tug-of-war/script.js', import.meta.url), 'utf8')
    .replace(/^import[\s\S]*?;\s*$/gm, '');

const list = (name) => [{ question: name, h: 'x', options: ['a', 'b', 'c', 'd'] }];
const ok = (body) => ({ ok: true, status: 200, json: async () => body });

async function settle() {
    for (let i = 0; i < 10; i += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

function loadGame({ fresh = true } = {}) {
    const calls = [];
    const window = {
        __GAME_CONFIG__: { mode: 'quiz', questionsUrl: '/questions', freshQuestionsEachRound: fresh },
        setTimeout: () => 0,
        clearTimeout: () => {},
    };
    const context = {
        window,
        document: { addEventListener: () => {} },
        homeCardRound: { start: () => {}, stop: () => {} },
        createResultWindow: () => null,
        createSettingsCard: () => ({ isOpen: false, setOpen() {}, toggle() {} }),
        bindFullscreenSwitch: () => {},
        bindPressFeedback: () => {},
        AbortController,
        fetch: (url, options) => new Promise((resolve, reject) => {
            calls.push({ url, signal: options.signal, resolve, reject });
        }),
    };

    vm.runInNewContext(`${source}\nglobalThis.TugOfWarGame = TugOfWarGame;`, context);

    const game = Object.create(context.TugOfWarGame.prototype);

    game.config = { questionsTimeoutMs: 1000 };
    game.elements = {};
    game.state = { questionsLoaded: false, isActive: false };
    game.quizDatabase = [];
    game.questionsLoad = null;
    game.questionsRefresh = null;
    game.questionsAwaited = false;
    game.questionsPlayed = false;
    game.questionOrder = { left: [], right: [], leftIndex: 0, rightIndex: 0 };

    for (const method of ['setSetupStatusMessage', 'updateSideEnabledStates', 'startTimer', 'generateRoundPrompt']) {
        game[method] = () => {};
    }

    const shown = () => Array.from(game.quizDatabase, (entry) => entry.question);
    const finishRound = () => {
        game.state.isActive = false;
    };

    return { game, calls, shown, finishRound };
}

async function playFirstRound(harness) {
    const loading = harness.game.loadQuestions();
    harness.calls[0].resolve(ok(list('first')));
    await loading;
    assert.equal(await harness.game.ensureQuestionsReady(), true);
    harness.game.activateRoundWhenReady();
    harness.finishRound();
}

describe('tug-of-war fresh questions', () => {
    it('loads the first round once', async () => {
        const harness = loadGame();
        await playFirstRound(harness);

        assert.equal(harness.calls.length, 1);
        assert.deepEqual(harness.shown(), ['first']);
    });

    it('draws a new list for a replay without waiting for it', async () => {
        const harness = loadGame();
        await playFirstRound(harness);

        assert.equal(await harness.game.ensureQuestionsReady(), true);
        assert.equal(harness.calls.length, 2);
        assert.deepEqual(harness.shown(), ['first']);
        assert.equal(harness.game.state.questionsLoaded, true);

        harness.calls[1].resolve(ok(list('second')));
        await settle();
        harness.game.activateRoundWhenReady();

        assert.deepEqual(harness.shown(), ['second']);
    });

    it('keeps the old list after a failed refresh and tries again next round', async () => {
        const harness = loadGame();
        await playFirstRound(harness);

        await harness.game.ensureQuestionsReady();
        harness.calls[1].reject(new TypeError('Failed to fetch'));
        await settle();

        assert.deepEqual(harness.shown(), ['first']);
        assert.equal(harness.game.state.questionsLoaded, true);

        await harness.game.ensureQuestionsReady();
        assert.equal(harness.calls.length, 3);
    });

    it('ignores an answer that arrives after the round is active', async () => {
        const harness = loadGame();
        await playFirstRound(harness);

        await harness.game.ensureQuestionsReady();
        harness.game.activateRoundWhenReady();
        assert.equal(harness.calls[1].signal.aborted, true);

        harness.calls[1].resolve(ok(list('late')));
        await settle();

        assert.deepEqual(harness.shown(), ['first']);
    });

    it('does not start a refresh while a round is active', async () => {
        const harness = loadGame();
        await playFirstRound(harness);
        harness.game.state.isActive = true;

        assert.equal(await harness.game.ensureQuestionsReady(), true);
        assert.equal(harness.calls.length, 1);
        assert.deepEqual(harness.shown(), ['first']);
    });

    it('does not fetch again where the page does not ask for it', async () => {
        const harness = loadGame({ fresh: false });
        await playFirstRound(harness);

        assert.equal(await harness.game.ensureQuestionsReady(), true);
        assert.equal(harness.calls.length, 1);
    });
});

const LOAD_ERROR = 'Savollar yuklanmadi';
const RIGHT_ANSWERS = { english: '3t3a' };
const rightAnswer = (name) => RIGHT_ANSWERS[name.split(' ').at(-1)];
const SUBJECT_DEMO = {
    mode: 'quiz',
    demoSlug: 'chemistry',
    questionsUrl: '/en/games/tug-of-war/chemistry/questions',
    homeUrl: '/en',
    startRoundUrl: '/en/games/tug-of-war/chemistry/rounds',
    freshQuestionsEachRound: true,
    securityEnabled: false,
};
const USER_SET = {
    mode: 'quiz',
    demoSlug: null,
    questionsUrl: '/en/games/tug-of-war/0199/questions',
    homeUrl: '/en',
    startRoundUrl: '/en/games/tug-of-war/0199/rounds',
    securityEnabled: false,
};
const MATHS_DEMO = {
    mode: 'math',
    demoSlug: 'math',
    questionsUrl: null,
    homeUrl: '/en',
    startRoundUrl: '/en/games/tug-of-war/math/rounds',
    freshQuestionsEachRound: false,
    securityEnabled: false,
};

function manualClock() {
    const timers = new Map();
    let now = 1_000_000;
    let lastId = 0;

    const add = (handler, delay, every) => {
        lastId += 1;
        timers.set(lastId, { handler, at: now + (Number(delay) || 0), every });

        return lastId;
    };

    return {
        now: () => now,
        setTimeout: (handler, delay) => add(handler, delay, 0),
        setInterval: (handler, delay) => add(handler, delay, delay),
        clear: (id) => timers.delete(id),
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = [...timers].filter(([, timer]) => timer.at <= until).sort((a, b) => a[1].at - b[1].at)[0];
                if (!due) break;

                const [id, timer] = due;
                now = Math.max(now, timer.at);
                if (timer.every) timer.at += timer.every;
                else timers.delete(id);

                timer.handler();
                await settle();
            }

            now = until;
            await settle();
        },
    };
}

function fakeNode() {
    const listeners = {};

    return {
        children: [],
        dataset: {},
        style: {},
        attributes: {},
        hidden: false,
        disabled: false,
        textContent: '',
        classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
        set innerHTML(_) {
            this.children = [];
        },
        appendChild(child) {
            this.children.push(child);
        },
        setAttribute(name, value) {
            this.attributes[name] = value;
        },
        getAttribute(name) {
            return this.attributes[name] ?? null;
        },
        removeAttribute(name) {
            delete this.attributes[name];
        },
        addEventListener(type, listener) {
            (listeners[type] ??= []).push(listener);
        },
        click() {
            if (this.disabled) return;

            (listeners.click ?? []).forEach((listener) => listener({}));
        },
        querySelectorAll() {
            return this.children;
        },
        querySelector: () => null,
        contains: () => false,
        closest: () => null,
        focus() {},
        blur() {},
        play: async () => {},
        pause() {},
        load() {},
    };
}

function openBoard({ config = SUBJECT_DEMO, abortable = true, fullscreen = async () => {} } = {}) {
    const clock = manualClock();
    const calls = [];
    const starts = [];
    const homes = [];
    const documentListeners = {};
    const nodes = Object.fromEntries([
        'startGameBtn', 'playAgainBtn', 'homeBtn', 'countdown', 'setupStatusHint', 'startScreen',
        'leftProblemText', 'rightProblemText', 'leftQuizKeypad', 'rightQuizKeypad', 'leftScore', 'rightScore',
        'leftTeamHeader', 'rightTeamHeader', 'teamLeftName', 'teamRightName',
    ].map((id) => [id, fakeNode()]));
    const i18n = {
        currentLang: 'en',
        questionLang: () => (config.demoSlug && config.mode !== 'math' ? 'en' : ''),
        t: (key) => (key === 'questionsLoadError' ? LOAD_ERROR : key),
        getCountdown: (value) => String(value),
    };

    const questionRequest = (url, signal) => new Promise((resolve, reject) => {
        const call = {
            url,
            aborted: false,
            answer: (name) => call.headers().body(name),
            headers() {
                let body;
                const arrived = new Promise((done) => {
                    body = done;
                });
                resolve({ ok: true, status: 200, json: () => arrived });

                return {
                    body: (name) => body(Array.from({ length: 4 }, (_, index) => ({
                        question: `${name} ${index + 1}`,
                        h: rightAnswer(name),
                        options: ['a', 'b', 'c', 'd'],
                    }))),
                };
            },
            fail: () => reject(new TypeError('Failed to fetch')),
        };
        signal?.addEventListener('abort', () => {
            call.aborted = true;
            reject(new DOMException('Aborted', 'AbortError'));
        });
        calls.push(call);
    });

    const window = {
        i18n,
        __GAME_CONFIG__: config,
        QuizMathJax: {
            renderRichText: (container, text) => {
                container.textContent = text;
            },
        },
        localStorage: { length: 0, key: () => null, getItem: () => null, setItem() {}, removeItem() {} },
        location: { origin: 'https://edugames.uz', href: 'https://edugames.uz/en' },
        innerWidth: 1440,
        innerHeight: 900,
        setTimeout: clock.setTimeout,
        clearTimeout: clock.clear,
        requestAnimationFrame() {},
        addEventListener() {},
        getComputedStyle: () => ({ display: 'none' }),
    };
    const context = {
        window,
        homeCardRound: { start: () => {}, pause: () => {}, resume: () => {}, stop: () => {}, finish: () => {} },
        createResultWindow: () => null,
        createSettingsCard: () => ({ isOpen: false, setOpen() {}, toggle() {} }),
        bindFullscreenSwitch: () => {},
        bindPressFeedback: () => {},
        document: {
            body: fakeNode(),
            documentElement: { requestFullscreen: fullscreen },
            getElementById: (id) => nodes[id] ?? null,
            querySelector: () => null,
            querySelectorAll: () => [],
            createElement: fakeNode,
            addEventListener(type, listener) {
                (documentListeners[type] ??= []).push(listener);
            },
        },
        navigator: { sendBeacon: () => false },
        localStorage: window.localStorage,
        HTMLElement: class {},
        Audio: fakeNode,
        AbortController: abortable ? AbortController : undefined,
        Date: class extends Date {
            static now() {
                return clock.now();
            }
        },
        setTimeout: clock.setTimeout,
        clearTimeout: clock.clear,
        setInterval: clock.setInterval,
        clearInterval: clock.clear,
        performance: { now: () => clock.now() },
        SETTINGS_STORAGE_KEY: 'tug',
        RESULT_OUTBOX_STORAGE_KEY: 'outbox',
        createPromptHistory: () => ({ reset() {}, pick: (build) => build() }),
        digitRange: () => ({ min: 1, max: 9 }),
        buildArithmeticPrompt: () => ({ kind: 'math', text: '1 + 1', answer: '2' }),
        guestGate: () => null,
        applyGateResponse: () => null,
        isQuotaRefusal: () => false,
        readGateState: () => null,
        goHomeOrBack: (url) => homes.push(url),
        fetch: (url, options = {}) => {
            if (options.method !== 'POST') return questionRequest(url, options.signal);

            starts.push(url);
            const response = { ok: true, status: 200, json: async () => ({ round_token: 't' }), clone: () => response };

            return Promise.resolve(response);
        },
    };

    vm.runInNewContext(`${source}\nglobalThis.TugOfWarGame = TugOfWarGame;`, context);

    for (const method of ['fitBoardToViewport', 'autoFitAllProblemTexts', 'autoFitProblemText', 'autoFitOptionTexts', 'refreshZoomFloor', 'triggerConfetti']) {
        context.TugOfWarGame.prototype[method] = () => {};
    }

    const game = new context.TugOfWarGame();
    const shown = (side = 'left') => nodes[`${side}ProblemText`].textContent.replace(/ \d+$/, '');

    return {
        game,
        calls,
        starts,
        homes,
        nodes,
        clock,
        shown,
        list: () => Array.from(game.quizDatabase, (entry) => entry.question.replace(/ \d+$/, ''))[0] ?? '',
        urls: () => calls.map((call) => call.url),
        running: () => game.state.isActive,
        countdownShown: () => nodes.countdown.style.display === 'flex',
        message: () => (nodes.setupStatusHint.hidden ? '' : nodes.setupStatusHint.textContent),
        async press(lang) {
            i18n.currentLang = lang;
            documentListeners.languageChanged.forEach((listener) => listener());
            await settle();
        },
        async start() {
            nodes.startGameBtn.click();
            await settle();
        },
        async replay() {
            nodes.playAgainBtn.click();
            await settle();
        },
        async respond(index, name) {
            calls[index].answer(name);
            await settle();
        },
        async fail(index) {
            calls[index].fail();
            await settle();
        },
        async answerRight(side) {
            nodes[`${side}QuizKeypad`].children.find((button) => button.dataset.answerHash === rightAnswer(shown(side))).click();
            await clock.advance(800);
        },
    };
}

const COUNTDOWN_MS = 3800;

async function openReadyBoard(options) {
    const board = openBoard(options);
    await board.respond(0, 'english');

    return board;
}

async function openRunningBoard(options) {
    const board = await openReadyBoard(options);
    await board.start();
    await board.clock.advance(COUNTDOWN_MS);
    assert.equal(board.running(), true);

    return board;
}

async function openFinishedBoard(options) {
    const board = await openRunningBoard(options);
    await board.clock.advance(60_000);
    assert.equal(board.game.state.gameEnded, true);

    return board;
}

const DEMO_URL = '/en/games/tug-of-war/chemistry/questions';
const OFFERED_ADDRESSES = Object.fromEntries(['en', 'ru'].map((lang) => [lang, {
    questions: `/${lang}/games/tug-of-war/chemistry/questions`,
    page: `/${lang}/games/tug-of-war/chemistry`,
    home: `/${lang}`,
}]));

const marked = (board) => ['left', 'right'].flatMap((side) => [
    board.nodes[`${side}ProblemText`].attributes.lang,
    ...board.nodes[`${side}QuizKeypad`].children.map((button) => button.attributes.lang),
]);

describe('tug-of-war language press on a subject demo: the questions stay', () => {
    it('keeps the list, the addresses and the language of the questions before, in and after a round', async () => {
        const board = await openReadyBoard({ config: { ...SUBJECT_DEMO, localeUrls: OFFERED_ADDRESSES } });
        await board.press('ru');
        assert.deepEqual(board.urls(), [DEMO_URL]);
        await board.start();
        await board.press('de');
        await board.clock.advance(COUNTDOWN_MS);
        await board.press('ru');

        assert.equal(board.shown(), 'english');
        assert.equal(board.shown('right'), 'english');
        await board.answerRight('left');
        await board.answerRight('right');
        assert.equal(board.shown(), 'english');
        assert.equal(board.shown('right'), 'english');
        assert.deepEqual(board.urls(), [DEMO_URL]);

        await board.clock.advance(60_000);
        await board.press('de');
        assert.deepEqual(board.urls(), [DEMO_URL]);

        await board.replay();
        await board.respond(1, 'english');
        await board.clock.advance(COUNTDOWN_MS);
        assert.equal(board.shown(), 'english');
        assert.deepEqual(board.urls(), [DEMO_URL, DEMO_URL]);

        board.nodes.homeBtn.click();
        assert.deepEqual(board.homes, ['/en']);
    });

    it('leaves the score, the clock, the names and the question of a running round alone', async () => {
        const board = await openReadyBoard();
        board.nodes.teamLeftName.value = 'Burgutlar';
        board.nodes.teamRightName.value = 'Lochinlar';
        await board.start();
        await board.clock.advance(COUNTDOWN_MS);
        await board.answerRight('left');
        const question = board.nodes.leftProblemText.textContent;
        const { startTime, roundToken, position } = board.game.state;

        await board.press('ru');

        assert.equal(board.nodes.leftProblemText.textContent, question);
        assert.equal(board.nodes.leftScore.textContent, '1');
        assert.equal(board.nodes.leftTeamHeader.textContent, 'Burgutlar');
        assert.equal(board.nodes.rightTeamHeader.textContent, 'Lochinlar');
        assert.deepEqual(
            [board.game.state.startTime, board.game.state.roundToken, board.game.state.position],
            [startTime, 't', position],
        );
        assert.equal(roundToken, 't');

        await board.answerRight('left');
        assert.equal(board.nodes.leftScore.textContent, '2');
    });

    it('leaves the first load alone, and the start button waits for it', async () => {
        const board = openBoard();
        await board.press('ru');

        assert.equal(board.calls[0].aborted, false);
        assert.equal(board.nodes.startGameBtn.disabled, true);

        await board.respond(0, 'english');
        assert.equal(board.nodes.startGameBtn.disabled, false);
        assert.equal(board.list(), 'english');
        assert.equal(board.calls.length, 1);
    });

    it('keeps the silent refresh of the next round', async () => {
        const board = await openFinishedBoard();
        await board.replay();
        await board.press('ru');

        assert.equal(board.calls[1].aborted, false);

        await board.respond(1, 'english');
        await board.clock.advance(COUNTDOWN_MS);
        assert.equal(board.running(), true);
        assert.equal(board.calls.length, 2);
    });

    it('takes back the message of a failed start without asking again', async () => {
        const board = openBoard();
        await board.fail(0);
        await board.start();
        await board.fail(1);
        assert.equal(board.message(), LOAD_ERROR);

        await board.press('ru');
        assert.equal(board.message(), '');
        assert.equal(board.calls.length, 2);
    });

    it('keeps a start that waits for its load through any number of presses', async () => {
        const board = openBoard();
        await board.fail(0);
        await board.start();
        await board.press('ru');
        await board.press('de');
        await board.clock.advance(6000);

        assert.equal(board.running(), false);
        assert.equal(board.countdownShown(), true);

        await board.respond(1, 'english');
        await board.clock.advance(100);

        assert.equal(board.running(), true);
        assert.equal(board.shown(), 'english');
        assert.equal(board.calls.length, 2);
    });
});

describe('tug-of-war language press on a subject demo: the marked language', () => {
    it('marks the question and the answers with the page language while they are shown', async () => {
        const board = await openRunningBoard();
        await board.press('ru');

        assert.deepEqual(marked(board), Array(10).fill('en'));
        await board.answerRight('left');
        assert.deepEqual(marked(board), Array(10).fill('en'));
    });

    it('marks neither the result nor the placeholder', async () => {
        const board = await openFinishedBoard();
        assert.deepEqual(marked(board), [undefined, undefined]);

        board.game.resetGame();
        assert.equal(board.shown(), 'questionPlaceholder');
        assert.deepEqual(marked(board), [undefined, undefined]);
    });

    it('takes the mark off the question a reset replaces with the placeholder', async () => {
        const board = await openRunningBoard();
        board.game.resetGame();

        assert.deepEqual(marked(board), [undefined, undefined]);
    });

    it('marks nothing on a user set', async () => {
        const board = await openRunningBoard({ config: USER_SET });

        assert.deepEqual(marked(board), Array(10).fill(undefined));
    });
});

describe('tug-of-war language press on a subject demo: a failed request', () => {
    it('starts and goes on when the refresh of the countdown fails', async () => {
        const board = await openFinishedBoard();
        await board.replay();
        await board.press('ru');
        await board.fail(1);
        await board.clock.advance(COUNTDOWN_MS);

        assert.equal(board.running(), true);
        await board.answerRight('left');
        assert.equal(board.shown(), 'english');
    });

    it('shows the message and spends no round when there is no list to start on', async () => {
        const board = openBoard();
        await board.fail(0);
        await board.press('ru');
        await board.start();
        await board.fail(1);
        await board.clock.advance(10_000);

        assert.equal(board.message(), LOAD_ERROR);
        assert.equal(board.running(), false);
        assert.equal(board.countdownShown(), false);
        assert.deepEqual(board.starts, []);

        await board.start();
        await board.fail(2);
        await board.clock.advance(10_000);
        assert.equal(board.message(), LOAD_ERROR);
        assert.equal(board.running(), false);
        assert.deepEqual(board.starts, []);
        assert.deepEqual(board.urls(), [DEMO_URL, DEMO_URL, DEMO_URL]);
    });

    it('stops waiting for a server that never answers', async () => {
        const board = openBoard();
        await board.fail(0);
        await board.start();
        await board.press('ru');
        await board.clock.advance(11_000);
        assert.equal(board.countdownShown(), true);

        await board.clock.advance(2000);
        assert.equal(board.message(), LOAD_ERROR);
        assert.equal(board.countdownShown(), false);
        assert.equal(board.running(), false);
        assert.deepEqual(board.starts, []);
    });

    it('ignores a refresh whose body arrives just after the round began', async () => {
        const board = await openFinishedBoard({ abortable: false });
        await board.replay();
        const response = board.calls[1].headers();
        await board.clock.advance(COUNTDOWN_MS);
        assert.equal(board.running(), true);

        response.body('late english');
        await settle();
        assert.equal(board.list(), 'english');
        await board.answerRight('left');
        assert.equal(board.shown(), 'english');
    });
});

describe('tug-of-war start with a full screen that never answers', () => {
    const fullscreen = () => new Promise(() => {});

    for (const [name, config] of [['a subject demo', SUBJECT_DEMO], ['a user set', USER_SET]]) {
        it(`loads the missing list and starts on ${name}`, async () => {
            const board = openBoard({ config, fullscreen });
            await board.fail(0);
            await board.start();
            assert.equal(board.calls.length, 2);

            await board.respond(1, 'english');
            await board.clock.advance(COUNTDOWN_MS);
            assert.equal(board.running(), true);
            assert.equal(board.shown(), 'english');
        });
    }

    it('starts on the maths demo', async () => {
        const board = openBoard({ config: MATHS_DEMO, fullscreen });
        await settle();
        await board.start();
        await board.clock.advance(COUNTDOWN_MS);

        assert.equal(board.running(), true);
    });

    it('replays in the page language after a press at the end', async () => {
        let screens = 0;
        const board = await openFinishedBoard({
            fullscreen: () => (screens++ === 0 ? Promise.resolve() : new Promise(() => {})),
        });
        await board.press('ru');
        await board.replay();
        assert.deepEqual(board.urls(), [DEMO_URL, DEMO_URL]);

        await board.clock.advance(COUNTDOWN_MS);
        assert.equal(board.running(), true);
        assert.equal(board.shown(), 'english');
    });
});

describe('tug-of-war language press: pages with one list', () => {
    it('neither reloads the list of a user set nor refuses its start', async () => {
        const board = await openReadyBoard({ config: USER_SET });
        await board.press('ru');
        assert.deepEqual(board.urls(), ['/en/games/tug-of-war/0199/questions']);

        await board.start();
        await board.clock.advance(COUNTDOWN_MS);
        assert.equal(board.running(), true);
        assert.equal(board.shown(), 'english');
        assert.equal(board.calls.length, 1);
        assert.deepEqual(board.starts, ['/en/games/tug-of-war/0199/rounds']);
    });

    it('shows the message of a user set without a list and loads again at the next start', async () => {
        const board = openBoard({ config: USER_SET });
        await board.fail(0);
        await board.start();
        await board.fail(1);
        assert.equal(board.message(), LOAD_ERROR);
        assert.deepEqual(board.starts, []);

        await board.start();
        await board.respond(2, 'english');
        await board.clock.advance(COUNTDOWN_MS);
        assert.equal(board.running(), true);
    });

    it('requests nothing on the maths demo', async () => {
        const board = openBoard({ config: MATHS_DEMO });
        await settle();
        await board.press('ru');

        assert.deepEqual(board.calls, []);
    });

    for (const [name, config, home] of [['a subject demo', SUBJECT_DEMO, '/en'], ['a user set', USER_SET, '/en']]) {
        it(`leads the home button of ${name} to ${home}`, async () => {
            const board = await openReadyBoard({ config });
            await board.press('ru');
            board.nodes.homeBtn.click();

            assert.deepEqual(board.homes, [home]);
        });
    }
});
