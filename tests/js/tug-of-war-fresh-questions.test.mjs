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
