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
    game.questionsSeq = 0;
    game.questionsLoad = null;
    game.questionsRefresh = null;
    game.questionsLang = '';
    game.questionsRequestedLang = '';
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
const RIGHT_ANSWERS = { english: '3t3a', russian: '3t3b', german: '3t3c' };
const rightAnswer = (name) => RIGHT_ANSWERS[name.split(' ').at(-1)];
const SUBJECT_DEMO = {
    mode: 'quiz',
    demoSlug: 'chemistry',
    questionsUrl: '/en/games/tug-of-war/chemistry/questions',
    homeUrl: '/en',
    startRoundUrl: '/en/games/tug-of-war/chemistry/rounds',
    freshQuestionsEachRound: true,
    securityEnabled: false,
    localeUrls: Object.fromEntries(['en', 'ru', 'de'].map((lang) => [lang, {
        questions: `/${lang}/games/tug-of-war/chemistry/questions`,
        page: `/${lang}/games/tug-of-war/chemistry`,
        home: `/${lang}`,
    }])),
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
        removeAttribute() {},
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
        'leftTeamHeader', 'rightTeamHeader', 'teamLeftName', 'teamRightName', 'winnerDisplay',
    ].map((id) => [id, fakeNode()]));
    const i18n = {
        currentLang: 'en',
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
        async pause() {
            game.onDevToolsDetected('shortcut');
            await settle();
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

const ORDERS = [[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]];

describe('tug-of-war language press: order of the requests', () => {
    it('ends on the list of the last press whatever arrives first and whatever fails', async () => {
        for (const order of ORDERS) {
            for (let failures = 0; failures < 8; failures += 1) {
                const board = openBoard({ abortable: false });
                await board.press('ru');
                await board.press('en');

                assert.deepEqual(board.urls(), [
                    '/en/games/tug-of-war/chemistry/questions',
                    '/ru/games/tug-of-war/chemistry/questions',
                    '/en/games/tug-of-war/chemistry/questions',
                ]);

                for (const index of order) {
                    if (failures & (1 << index)) await board.fail(index);
                    else await board.respond(index, ['first english', 'russian', 'last english'][index]);
                }

                const failed = [0, 1, 2].filter((index) => failures & (1 << index));
                assert.equal(board.list(), failures & 4 ? '' : 'last english', `order ${order}, failed ${failed}`);
            }
        }
    });

    it('aborts the load it replaces, so the start button is free at once', async () => {
        const board = openBoard();
        assert.equal(board.nodes.startGameBtn.disabled, true);

        await board.press('ru');

        assert.equal(board.calls[0].aborted, true);
        assert.equal(board.nodes.startGameBtn.disabled, false);
        assert.equal(board.calls[1].aborted, false);
    });

    it('sends one request for one press', async () => {
        const board = await openReadyBoard();
        await board.press('ru');
        await board.press('ru');

        assert.equal(board.calls.length, 2);
    });

    it('drops the silent refresh of the old language', async () => {
        const board = await openFinishedBoard();
        await board.replay();
        assert.deepEqual(board.urls().slice(1), ['/en/games/tug-of-war/chemistry/questions']);

        await board.press('ru');
        assert.equal(board.calls[1].aborted, true);
        assert.equal(board.calls[2].url, '/ru/games/tug-of-war/chemistry/questions');

        await board.respond(2, 'russian');
        await board.clock.advance(COUNTDOWN_MS);
        assert.equal(board.shown(), 'russian');
        assert.equal(board.calls.length, 3);
    });

    it('takes back the message of a failed start', async () => {
        const board = openBoard();
        await board.fail(0);
        await board.start();
        await board.fail(1);
        assert.equal(board.message(), LOAD_ERROR);

        await board.press('ru');
        assert.equal(board.message(), '');
    });
});

describe('tug-of-war language press: a start that waits', () => {
    it('waits for the new list when the press replaced the first load', async () => {
        const board = openBoard();
        await board.press('ru');
        await board.start();
        await board.clock.advance(6000);

        assert.equal(board.running(), false);
        assert.equal(board.countdownShown(), true);

        await board.respond(1, 'russian');
        await board.clock.advance(100);

        assert.equal(board.running(), true);
        assert.equal(board.shown(), 'russian');
        assert.equal(board.shown('right'), 'russian');
        assert.equal(board.calls.length, 2);
    });

    it('keeps waiting for the newest load after an older one has settled', async () => {
        const board = openBoard({ abortable: false });
        await board.press('ru');
        await board.press('de');
        await board.fail(0);
        await board.start();
        await board.fail(1);
        await board.clock.advance(6000);

        assert.equal(board.running(), false);
        assert.equal(board.calls.length, 3);

        await board.respond(2, 'german');
        await board.clock.advance(100);
        assert.equal(board.shown(), 'german');
        assert.equal(board.calls.length, 3);
    });

    it('follows every press made while it waits, with one request each', async () => {
        const board = openBoard();
        await board.fail(0);
        await board.start();
        await board.press('ru');
        await board.press('de');

        assert.deepEqual(board.urls().slice(1), [
            '/en/games/tug-of-war/chemistry/questions',
            '/ru/games/tug-of-war/chemistry/questions',
            '/de/games/tug-of-war/chemistry/questions',
        ]);

        await board.respond(3, 'german');
        await board.clock.advance(COUNTDOWN_MS);

        assert.equal(board.shown(), 'german');
        assert.equal(board.calls.length, 4);
    });

    for (const [name, open, begin] of [
        ['the setup dialog', openReadyBoard, 'start'],
        ['the end of a round', openFinishedBoard, 'replay'],
    ]) {
        it(`does not let the countdown begin on the old list from ${name}`, async () => {
            const board = await open();
            await board.press('ru');
            await board[begin]();
            await board.clock.advance(10_000);

            assert.equal(board.running(), false);
            assert.equal(board.countdownShown(), true);

            await board.respond(1, 'russian');
            await board.clock.advance(100);

            assert.equal(board.running(), true);
            assert.equal(board.shown(), 'russian');
            assert.equal(board.calls.length, 2);
        });
    }
});

describe('tug-of-war language press: a countdown and a running round', () => {
    it('starts on the old list and turns to the new one at the next question', async () => {
        const board = await openReadyBoard();
        await board.start();
        await board.press('ru');
        await board.clock.advance(COUNTDOWN_MS);

        assert.equal(board.running(), true);
        assert.equal(board.calls[1].aborted, false);
        assert.equal(board.shown(), 'english');

        await board.respond(1, 'russian');
        assert.equal(board.shown(), 'english');

        await board.answerRight('left');
        await board.answerRight('right');
        assert.equal(board.shown(), 'russian');
        assert.equal(board.shown('right'), 'russian');
    });

    it('starts and goes on when the request of the countdown fails', async () => {
        const board = await openReadyBoard();
        await board.start();
        await board.press('ru');
        await board.fail(1);
        await board.clock.advance(COUNTDOWN_MS);

        assert.equal(board.running(), true);
        await board.answerRight('left');
        assert.equal(board.shown(), 'english');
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
        await board.respond(1, 'russian');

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
});

describe('tug-of-war language press: a failed request', () => {
    async function failInRound() {
        const board = await openRunningBoard();
        await board.press('ru');
        await board.fail(1);
        await board.answerRight('left');
        assert.equal(board.shown(), 'english');
        await board.clock.advance(60_000);
        assert.equal(board.game.state.gameEnded, true);

        return board;
    }

    it('loads the current language before the next round', async () => {
        const board = await failInRound();
        await board.replay();
        await board.clock.advance(6000);

        assert.equal(board.calls[2].url, '/ru/games/tug-of-war/chemistry/questions');
        assert.equal(board.running(), false);

        await board.respond(2, 'russian');
        await board.clock.advance(100);
        assert.equal(board.shown(), 'russian');
        assert.equal(board.calls.length, 3);
    });

    it('shows the message and spends no round when that fails too', async () => {
        const board = await failInRound();
        const spent = board.starts.length;

        await board.replay();
        await board.fail(2);
        await board.clock.advance(10_000);

        assert.equal(board.message(), LOAD_ERROR);
        assert.equal(board.running(), false);
        assert.equal(board.countdownShown(), false);
        assert.equal(board.starts.length, spent);

        await board.start();
        await board.fail(3);
        await board.clock.advance(10_000);
        assert.equal(board.message(), LOAD_ERROR);
        assert.equal(board.running(), false);
        assert.equal(board.starts.length, spent);
    });

    it('stops waiting for a server that never answers', async () => {
        const board = await openReadyBoard();
        await board.press('ru');
        await board.start();
        await board.clock.advance(12_000);
        assert.equal(board.calls.length, 3);
        assert.equal(board.countdownShown(), true);

        await board.clock.advance(12_000);
        assert.equal(board.message(), LOAD_ERROR);
        assert.equal(board.countdownShown(), false);
        assert.equal(board.running(), false);
        assert.deepEqual(board.starts, []);
    });

    it('keeps the old list for a return to its language', async () => {
        const board = await openReadyBoard();
        await board.press('ru');
        await board.fail(1);
        await board.press('en');
        await board.fail(2);
        await board.start();
        await board.clock.advance(COUNTDOWN_MS);

        assert.equal(board.shown(), 'english');
        assert.equal(board.calls.length, 3);
    });
});

describe('tug-of-war language press: the refresh of the next round', () => {
    it('asks for new questions after a list that arrived in a round', async () => {
        const board = await openRunningBoard();
        await board.press('ru');
        await board.respond(1, 'russian');
        await board.clock.advance(60_000);
        await board.replay();

        assert.deepEqual(board.urls().slice(2), ['/ru/games/tug-of-war/chemistry/questions']);
    });

    it('counts a security pause as part of the round', async () => {
        const board = await openRunningBoard();
        await board.press('ru');
        await board.pause();
        assert.equal(board.running(), false);
        await board.respond(1, 'russian');
        await board.clock.advance(60_000);
        await board.clock.advance(2000);
        await board.replay();

        assert.equal(board.calls.length, 3);
    });

    for (const [name, open, begin] of [
        ['before a round', openReadyBoard, 'start'],
        ['after the end', openFinishedBoard, 'replay'],
    ]) {
        for (const paused of [false, true]) {
            it(`asks for nothing more after a list that arrived ${name}${paused ? ' in a security pause' : ''}`, async () => {
                const board = await open();
                await board.press('ru');
                if (paused) await board.pause();
                await board.respond(1, 'russian');
                await board[begin]();
                await board.clock.advance(COUNTDOWN_MS);

                assert.equal(board.shown(), 'russian');
                assert.equal(board.calls.length, 2);
            });
        }
    }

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

    it('replays in the language of a press after the end', async () => {
        let screens = 0;
        const board = await openFinishedBoard({
            fullscreen: () => (screens++ === 0 ? Promise.resolve() : new Promise(() => {})),
        });
        await board.press('ru');
        await board.fail(1);
        await board.replay();
        assert.equal(board.calls.length, 3);

        await board.respond(2, 'russian');
        await board.clock.advance(COUNTDOWN_MS);
        assert.equal(board.running(), true);
        assert.equal(board.shown(), 'russian');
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

    for (const [name, config, home] of [['a subject demo', SUBJECT_DEMO, '/ru'], ['a user set', USER_SET, '/en']]) {
        it(`leads the home button of ${name} to ${home}`, async () => {
            const board = await openReadyBoard({ config });
            await board.press('ru');
            board.nodes.homeBtn.click();

            assert.deepEqual(board.homes, [home]);
        });
    }
});
