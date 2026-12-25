import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { loadFreeGame, settle } from './support/free-game-harness.mjs';

const originalFetch = globalThis.fetch;

afterEach(() => {
    globalThis.fetch = originalFetch;
});

const ROUND_BLOCKED = 'Localized start failure';
const NAME_FORBIDDEN = 'Localized forbidden name';
const NAME_INVALID = 'Localized invalid name';

function json(status, body) {
    return { ok: status >= 200 && status < 300, status, text: async () => JSON.stringify(body), json: async () => body };
}

function recordingFetch(roundReply) {
    const calls = [];
    const fetch = async (url, options = {}) => {
        const path = String(url);
        calls.push({ path, method: options.method || 'GET', body: options.body });

        if (path.startsWith('/round')) {
            return roundReply();
        }

        if (path.startsWith('/leaderboard') && options.method === 'POST') {
            return json(200, { ok: true, updated: true, rankings: [], personal_best: null, play_token: 'page-token' });
        }

        return json(200, { ok: true, words: [], rankings: [] });
    };

    return { calls, fetch };
}

async function settleAll(passes = 10) {
    for (let pass = 0; pass < passes; pass += 1) await settle();
}

function showsRecord(harness, text) {
    const line = harness.document.getElementById('new-record-text');

    return harness.results.resultWindow?.data.badge === text
        || (line?.textContent === text && line.style.display !== 'none');
}

function formField(body, key) {
    return body instanceof FormData ? body.get(key) : JSON.parse(body)[key];
}

describe('free game round starts', () => {
    for (const game of ['colors', 'memory']) {
        it(`starts one round for a burst of ${game} restart taps`, async () => {
            const { calls, fetch } = recordingFetch(() => new Promise(() => {}));
            const harness = loadFreeGame(game, { fetch });

            await settleAll(5);

            harness.click('result-restart-btn');
            harness.click('result-restart-btn');
            harness.click('restart-inline-btn');
            await settleAll();

            assert.equal(calls.filter((call) => call.path.startsWith('/round')).length, 1);
        });
    }

    for (const game of ['colors', 'memory']) {
        it(`shows a busy ${game} start button while a restart waits for its round`, async () => {
            let release = null;
            const { fetch } = recordingFetch(() => new Promise((resolve) => {
                release = () => resolve(json(200, { ok: true, round_token: 'round-2', play_token: 'page-token' }));
            }));
            const harness = loadFreeGame(game, { fetch });
            const ready = harness.document.getElementById('ready-btn');

            await settleAll(5);
            ready.style.display = 'none';
            harness.click('result-restart-btn');
            await settleAll();

            assert.equal(ready.style.display, 'flex');
            assert.equal(ready.disabled, true);
            assert.equal(ready.getAttribute('aria-busy'), 'true');

            release();
            await settleAll();

            assert.equal(ready.getAttribute('aria-busy'), null);
        });
    }

    for (const [game, startButton] of [['colors', 'ready-btn'], ['memory', 'ready-btn'], ['mental-arithmetic', 'ma-start-btn']]) {
        it(`asks the ${game} player for another name when the server refuses the name`, async () => {
            const { fetch } = recordingFetch(() => json(422, { ok: false, error: 'Username contains forbidden words' }));
            const harness = loadFreeGame(game, { fetch, i18n: { roundBlocked: ROUND_BLOCKED, nameForbidden: NAME_FORBIDDEN } });

            await settleAll(5);
            harness.click(startButton);
            await settleAll();

            const texts = [...harness.elements.values()].map((element) => element.textContent);

            assert.ok(!texts.includes(ROUND_BLOCKED), 'the reload advice is not shown for a refused name');
            assert.equal(harness.document.getElementById('player-name-hint').textContent, NAME_FORBIDDEN);
        });
    }
});

it('asks the flags player for another name when the server refuses the name', async () => {
    const { fetch } = recordingFetch(() => json(422, { ok: false, error: 'Username contains forbidden words' }));
    const dataset = Array.from({ length: 50 }, (_, index) => ({ code: `c${index}`, name: `Country ${index}` }));
    const harness = loadFreeGame('flags', { fetch, i18n: { startFailed: ROUND_BLOCKED, nameForbidden: NAME_FORBIDDEN }, config: { dataset } });

    await settleAll(5);
    harness.realm('startGame()');
    await settleAll();

    const texts = [...harness.elements.values()].map((element) => element.textContent);

    assert.ok(!texts.includes(ROUND_BLOCKED), 'the reload advice is not shown for a refused name');
    assert.equal(harness.document.getElementById('player-name-hint').textContent, NAME_FORBIDDEN);
});

describe('free game name rule', () => {
    for (const [game, startButton] of [['colors', 'ready-btn'], ['memory', 'ready-btn'], ['flags', null], ['mental-arithmetic', 'ma-start-btn']]) {
        it(`refuses the ${game} name "<3 Ali" in the name dialog as the server would`, async () => {
            const { calls, fetch } = recordingFetch(() => json(200, { ok: true, round_token: 'round', play_token: 'page-token' }));
            const harness = loadFreeGame(game, { fetch, i18n: { nameInvalid: NAME_INVALID, nameForbidden: NAME_FORBIDDEN } });

            await settleAll(5);
            harness.document.getElementById('player-name').value = '<3 Ali';
            harness.click('name-modal-save-btn');
            await settleAll();

            assert.equal(calls.filter((call) => call.path.startsWith('/round')).length, 0);
            assert.equal(harness.document.getElementById('player-name-hint').textContent, NAME_INVALID);
        });

        it(`takes the ${game} refusal copy from the server error`, async () => {
            const { fetch } = recordingFetch(() => json(422, { ok: false, error: 'Username is required' }));
            const dataset = Array.from({ length: 50 }, (_, index) => ({ code: `c${index}`, name: `Country ${index}` }));
            const harness = loadFreeGame(game, { fetch, config: { dataset }, i18n: { roundBlocked: ROUND_BLOCKED, startFailed: ROUND_BLOCKED, nameInvalid: NAME_INVALID, nameForbidden: NAME_FORBIDDEN } });

            await settleAll(5);
            if (startButton) harness.click(startButton);
            else harness.realm('startGame()');
            await settleAll();

            assert.equal(harness.document.getElementById('player-name-hint').textContent, NAME_INVALID);
        });
    }
});

describe('free game result submission', () => {
    it('sends the memory result at game over, before a restart can cancel it', async () => {
        const { calls, fetch } = recordingFetch(() => new Promise(() => {}));
        const harness = loadFreeGame('memory', { fetch });

        await settleAll(5);
        harness.realm("memoryRoundToken = 'finished-round'; score = 25; level = 2; gameStartAt = -20000; gameOver = false;");
        harness.realm("showResult('wrong')");
        harness.click('result-restart-btn');
        await settleAll();

        const submitted = calls.find((call) => call.path.startsWith('/leaderboard') && call.method === 'POST');

        assert.ok(submitted, 'the finished round was submitted');
        assert.equal(formField(submitted.body, 'round_token'), 'finished-round');
        assert.equal(Number(formField(submitted.body, 'score')), 25);
        assert.deepEqual(harness.progress.flushed, ['finished-round']);
    });

    it('sends a pending colors result when the player restarts inside the result delay', async () => {
        const { calls, fetch } = recordingFetch(() => new Promise(() => {}));
        const harness = loadFreeGame('colors', { fetch });

        await settleAll(5);
        harness.realm("colorsRoundToken = 'finished-round'; score = 40; level = 5; gameStartAt = -20000; gameOver = false;");
        harness.realm("showResult('wrong')");

        assert.equal(calls.filter((call) => call.path.startsWith('/leaderboard') && call.method === 'POST').length, 0);

        harness.click('result-restart-btn');
        await settleAll();

        const submitted = calls.filter((call) => call.path.startsWith('/leaderboard') && call.method === 'POST');

        assert.equal(submitted.length, 1);
        assert.equal(formField(submitted[0].body, 'round_token'), 'finished-round');
        assert.equal(Number(formField(submitted[0].body, 'score')), 40);
        assert.deepEqual(harness.progress.flushed, ['finished-round']);
    });

    it('flushes flags progress before the result and sends it with its round token', async () => {
        const { calls, fetch } = recordingFetch(() => new Promise(() => {}));
        const harness = loadFreeGame('flags', { fetch });

        await settleAll(5);
        harness.realm("flagsRoundToken = 'finished-round'; submitScore({ level: 20, score: 8, time: 12 })");
        await settleAll();

        const submitted = calls.find((call) => call.path.startsWith('/leaderboard') && call.method === 'POST');

        assert.ok(submitted, 'the finished round was submitted');
        assert.equal(formField(submitted.body, 'round_token'), 'finished-round');
        assert.deepEqual(harness.progress.flushed, ['finished-round']);
    });

    it('tells the player when a result is still not saved after the retry', async () => {
        const failing = async (url, options = {}) => {
            if (String(url).startsWith('/leaderboard') && options.method === 'POST') {
                return json(503, {});
            }

            return json(200, { ok: true, words: [], rankings: [] });
        };
        const harness = loadFreeGame('memory', { fetch: failing, i18n: { scoreNotSaved: 'Localized not saved' } });

        await settleAll(5);
        harness.realm("memoryRoundToken = 'finished-round'; score = 25; level = 2; gameStartAt = -20000; gameOver = false;");
        harness.realm("showResult('wrong')");
        await settleAll();

        const notice = harness.document.getElementById('score-save-notice');

        assert.equal(notice.hidden, false);
        assert.equal(notice.textContent, 'Localized not saved');
    });
});

describe('free game save notice', () => {
    function lateFailureFetch() {
        const pending = [];
        const fetch = async (url, options = {}) => {
            const path = String(url);

            if (path.startsWith('/leaderboard') && options.method === 'POST') {
                return new Promise((resolve) => pending.push(() => resolve(json(503, {}))));
            }

            if (path.startsWith('/round')) {
                return json(200, { ok: true, round_token: 'round-2', play_token: 'page-token', level: 20 });
            }

            return json(200, { ok: true, words: [], rankings: [] });
        };

        return {
            fetch,
            async failAll() {
                while (pending.length > 0) {
                    pending.shift()();
                    await settleAll();
                }
            },
        };
    }

    const scenarios = {
        memory: {
            finishFirst: "memoryRoundToken = 'round-1'; score = 25; level = 2; gameStartAt = -20000; gameOver = false; showResult('wrong')",
            startSecond: (harness) => harness.click('result-restart-btn'),
            finishSecond: "score = 0; gameOver = false; showResult('wrong')",
            openOther: "memoryRoundToken = 'round-3'; score = 0; gameOver = false; showResult('wrong')",
        },
        colors: {
            finishFirst: "colorsRoundToken = 'round-1'; score = 40; level = 5; gameStartAt = -20000; gameOver = false; showResult('wrong'); clearPendingFlow()",
            startSecond: (harness) => harness.click('result-restart-btn'),
            finishSecond: "score = 0; gameOver = false; showResult('wrong')",
            openOther: "colorsRoundToken = 'round-3'; score = 0; gameOver = false; showResult('wrong')",
        },
        flags: {
            finishFirst: "flagsRoundToken = 'round-1'; correctCount = 8; bestStreak = 3; startedAt = Date.now() - 12000; gameActive = true; finishGame()",
            startSecond: (harness) => harness.realm('startGame()'),
            finishSecond: "correctCount = 0; gameActive = true; finishGame()",
            openOther: "flagsRoundToken = 'round-3'; correctCount = 0; gameActive = true; finishGame()",
        },
    };

    for (const [game, scenario] of Object.entries(scenarios)) {
        it(`never shows a ${game} round-1 save failure that lands during round 2`, async () => {
            const network = lateFailureFetch();
            const dataset = Array.from({ length: 50 }, (_, index) => ({ code: `c${index}`, name: `Country ${index}` }));
            const harness = loadFreeGame(game, { fetch: network.fetch, config: { dataset }, i18n: { scoreNotSaved: 'Localized not saved' } });
            const notice = harness.document.getElementById('score-save-notice');

            await settleAll(5);
            harness.realm(scenario.finishFirst);
            await settleAll();
            scenario.startSecond(harness);
            await settleAll();
            await network.failAll();

            assert.equal(notice.hidden, true, 'round 1 failure is not shown while round 2 is played');

            harness.realm(scenario.finishSecond);
            await settleAll();

            assert.equal(notice.hidden, true, 'round 2 result screen opens without round 1 failure');
            assert.equal(notice.textContent, '');
        });

        it(`clears the ${game} save failure when the next result screen opens`, async () => {
            const network = lateFailureFetch();
            const dataset = Array.from({ length: 50 }, (_, index) => ({ code: `c${index}`, name: `Country ${index}` }));
            const harness = loadFreeGame(game, { fetch: network.fetch, config: { dataset }, i18n: { scoreNotSaved: 'Localized not saved' } });
            const notice = harness.document.getElementById('score-save-notice');

            await settleAll(5);
            harness.realm(scenario.finishFirst);
            await settleAll();
            await network.failAll();

            assert.equal(notice.hidden, false, 'the failure of the round on screen is shown');
            assert.equal(notice.textContent, 'Localized not saved');

            harness.realm(scenario.openOther);

            assert.equal(notice.hidden, true);
        });
    }
});

describe('free game result screen', () => {
    const DATASET = Array.from({ length: 50 }, (_, index) => ({ code: `c${index}`, name: `Country ${index}` }));
    const finish = {
        memory: "memoryRoundToken = 'round-1'; score = 25; level = 2; gameStartAt = -20000; gameOver = false; showResult('wrong')",
        colors: "colorsRoundToken = 'round-1'; score = 40; level = 5; gameStartAt = -20000; gameOver = false; showResult('wrong'); clearPendingFlow()",
        flags: "flagsRoundToken = 'round-1'; correctCount = 8; bestStreak = 3; startedAt = Date.now() - 12000; gameActive = true; finishGame()",
    };

    function submitAnswer(reply) {
        return async (url, options = {}) => {
            const path = String(url);

            if (path.startsWith('/leaderboard') && options.method === 'POST') {
                return reply();
            }

            return json(200, { ok: true, words: [], rankings: [] });
        };
    }

    for (const game of Object.keys(finish)) {
        it(`never shows ${game} "new record" beside a save that failed`, async () => {
            const harness = loadFreeGame(game, {
                fetch: submitAnswer(() => json(503, {})),
                config: { dataset: DATASET },
                i18n: { newRecord: 'Localized record', scoreNotSaved: 'Localized not saved' },
            });

            await settleAll(5);
            harness.realm(finish[game]);
            await settleAll();

            assert.equal(harness.document.getElementById('score-save-notice').hidden, false);
            assert.equal(showsRecord(harness, 'Localized record'), false);
        });

        it(`names a ${game} name refusal at submit in the result notice`, async () => {
            const harness = loadFreeGame(game, {
                fetch: submitAnswer(() => json(422, { ok: false, error: 'Username contains forbidden words' })),
                config: { dataset: DATASET },
                i18n: { nameForbidden: NAME_FORBIDDEN, scoreNotSaved: 'Localized not saved' },
            });

            await settleAll(5);
            harness.realm(finish[game]);
            await settleAll();

            assert.equal(harness.document.getElementById('score-save-notice').textContent, NAME_FORBIDDEN);
        });
    }

    it('shows flags "new record" only once the server kept the result', async () => {
        const harness = loadFreeGame('flags', {
            fetch: submitAnswer(() => json(200, { ok: true, updated: true, rankings: [], personal_best: null, play_token: 'page-token' })),
            config: { dataset: DATASET },
            i18n: { newRecord: 'Localized record' },
        });
        const { data } = harness.results.resultWindow;

        await settleAll(5);
        harness.realm('submitScore = ((original) => (...args) => { window.__badgeBeforeSave = resultUi.data.badge; return original(...args); })(submitScore)');
        harness.realm(finish.flags);
        await settleAll();

        assert.equal(harness.context.window.__badgeBeforeSave, null);
        assert.equal(data.badge, 'Localized record');
    });

    it('names a mental-arithmetic name refusal at submit in the result alert', async () => {
        const harness = loadFreeGame('mental-arithmetic', {
            fetch: submitAnswer(() => json(422, { ok: false, error: 'Username contains forbidden words' })),
            i18n: { nameForbidden: NAME_FORBIDDEN, scoreNotSaved: 'Localized not saved' },
        });

        await settleAll(5);
        harness.realm("mentalRoundToken = 'round-1'; session = { correctCount: 1, results: [] }; submitScore(10, 0)");
        await settleAll();

        assert.equal(harness.document.getElementById('ma-submit-error').textContent, NAME_FORBIDDEN);
    });

    for (const game of ['colors', 'memory']) {
        it(`keeps the ${game} result screen with a busy, visible restart button until the round starts`, async () => {
            let release = null;
            const { calls, fetch } = recordingFetch(() => new Promise((resolve) => {
                release = () => resolve(json(200, { ok: true, round_token: 'round-2', play_token: 'page-token' }));
            }));
            const harness = loadFreeGame(game, { fetch });
            const result = harness.results.resultWindow;
            const restart = harness.document.getElementById('result-restart-btn');

            await settleAll(5);
            harness.realm('resultUi.open({})');
            harness.click('result-restart-btn');
            harness.click('result-restart-btn');
            await settleAll();

            assert.equal(calls.filter((call) => call.path.startsWith('/round')).length, 1);
            assert.equal(result.isOpen, true, 'the result screen stays while the round starts');
            assert.equal(harness.isVisible(restart), true, 'no hidden ancestor hides the busy button');
            assert.equal(restart.getAttribute('aria-busy'), 'true');
            assert.equal(restart.disabled, true);

            release();
            await settleAll();

            assert.equal(result.isOpen, false);
            assert.equal(restart.getAttribute('aria-busy'), null);
            assert.equal(restart.disabled, false);
        });

        it(`marks the visible ${game} inline restart button busy while the round starts`, async () => {
            const { fetch } = recordingFetch(() => new Promise(() => {}));
            const harness = loadFreeGame(game, { fetch });
            const inline = harness.document.getElementById('restart-inline-btn');

            await settleAll(5);
            harness.realm("timerSection.classList.remove('hidden'); setRestartButtonVisible(true)");
            harness.click('restart-inline-btn');
            await settleAll();

            assert.equal(harness.isVisible(inline), true);
            assert.equal(inline.getAttribute('aria-busy'), 'true');
            assert.equal(inline.disabled, true);
        });
    }
});

describe('free game overlapping saves', () => {
    const DATASET = Array.from({ length: 50 }, (_, index) => ({ code: `c${index}`, name: `Country ${index}` }));
    const games = {
        memory: {
            first: "memoryRoundToken = 'round-1'; score = 25; level = 2; gameStartAt = -20000; gameOver = false; showResult('wrong')",
            start: (harness) => harness.click('result-restart-btn'),
            second: "score = 25; level = 2; gameStartAt = -20000; gameOver = false; showResult('wrong')",
        },
        colors: {
            first: "colorsRoundToken = 'round-1'; score = 40; level = 5; gameStartAt = -20000; gameOver = false; showResult('wrong'); clearPendingFlow()",
            start: (harness) => harness.click('result-restart-btn'),
            second: "score = 40; level = 5; gameStartAt = -20000; gameOver = false; showResult('wrong'); clearPendingFlow()",
        },
        flags: {
            first: "flagsRoundToken = 'round-1'; correctCount = 8; bestStreak = 3; startedAt = Date.now() - 12000; gameActive = true; finishGame()",
            start: (harness) => harness.realm('startGame()'),
            second: "correctCount = 9; bestStreak = 3; startedAt = Date.now() - 12000; gameActive = true; finishGame()",
        },
    };

    function heldFirstRound(secondReply) {
        const posts = [];
        let releaseFirst = null;
        const fetch = async (url, options = {}) => {
            const path = String(url);

            if (path.startsWith('/round')) {
                return json(200, { ok: true, round_token: 'round-2', play_token: 'page-token', level: 20 });
            }

            if (path.startsWith('/leaderboard') && options.method === 'POST') {
                const token = formField(options.body, 'round_token');
                posts.push(token);

                if (token === 'round-1') {
                    return new Promise((resolve) => {
                        releaseFirst = () => resolve(json(200, { ok: true, updated: true, rankings: [], personal_best: null, play_token: 'page-token' }));
                    });
                }

                return secondReply();
            }

            return json(200, { ok: true, words: [], rankings: [] });
        };

        return { posts, fetch, release: () => releaseFirst?.() };
    }

    for (const [game, steps] of Object.entries(games)) {
        it(`sends the ${game} result of a round finished while the previous save is still in flight`, async () => {
            const network = heldFirstRound(() => json(200, { ok: true, updated: true, rankings: [], personal_best: null, play_token: 'page-token' }));
            const harness = loadFreeGame(game, { fetch: network.fetch, config: { dataset: DATASET } });

            await settleAll(5);
            harness.realm(steps.first);
            await settleAll();
            steps.start(harness);
            await settleAll();
            harness.realm(steps.second);
            await settleAll();

            assert.deepEqual(network.posts, ['round-1', 'round-2']);
        });

        it(`sends the ${game} result of a round that began before the previous save was answered`, async () => {
            const network = heldFirstRound(() => json(200, { ok: true, updated: true, rankings: [], personal_best: null, play_token: 'page-token' }));
            const harness = loadFreeGame(game, { fetch: network.fetch, config: { dataset: DATASET } });

            await settleAll(5);
            harness.realm(steps.first);
            await settleAll();
            steps.start(harness);
            await settleAll();
            network.release();
            await settleAll();
            harness.realm(steps.second);
            await settleAll();

            assert.deepEqual(network.posts, ['round-1', 'round-2']);
        });

        it(`never writes ${game} "new record" for an earlier round that saves after a later one`, async () => {
            const network = heldFirstRound(() => json(503, {}));
            const harness = loadFreeGame(game, {
                fetch: network.fetch,
                config: { dataset: DATASET },
                i18n: { newRecord: 'Localized record', scoreNotSaved: 'Localized not saved' },
            });
            await settleAll(5);
            harness.realm(steps.first);
            await settleAll();
            steps.start(harness);
            await settleAll();
            harness.realm(steps.second);
            await settleAll();

            assert.equal(harness.document.getElementById('score-save-notice').hidden, false);

            network.release();
            await settleAll();

            assert.equal(showsRecord(harness, 'Localized record'), false);
        });
    }

    for (const game of ['colors', 'memory']) {
        it(`shows ${game} "new record" once the server kept the result`, async () => {
            const fetch = async (url, options = {}) => (String(url).startsWith('/leaderboard') && options.method === 'POST'
                ? json(200, { ok: true, updated: true, rankings: [], personal_best: null, play_token: 'page-token' })
                : json(200, { ok: true, words: [], rankings: [] }));
            const harness = loadFreeGame(game, { fetch, i18n: { newRecord: 'Localized record' } });

            await settleAll(5);
            harness.realm(games[game].first);
            await settleAll();

            assert.equal(showsRecord(harness, 'Localized record'), true);
        });
    }

    it('keeps flags "new record" hidden when the server answers that it kept an older best', async () => {
        const fetch = async (url, options = {}) => (String(url).startsWith('/leaderboard') && options.method === 'POST'
            ? json(200, { ok: true, updated: false, skipped: true, rankings: [], personal_best: null, play_token: 'page-token' })
            : json(200, { ok: true, words: [], rankings: [] }));
        const harness = loadFreeGame('flags', { fetch, config: { dataset: DATASET }, i18n: { newRecord: 'Localized record' } });

        await settleAll(5);
        harness.realm(games.flags.first);
        await settleAll();

        assert.equal(harness.results.resultWindow.isOpen, true);
        assert.equal(harness.results.resultWindow.data.badge, null);
    });
});
