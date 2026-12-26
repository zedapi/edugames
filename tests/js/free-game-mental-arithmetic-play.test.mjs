import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';

import { loadFreeGame, settle } from './support/free-game-harness.mjs';

const originalFetch = globalThis.fetch;

afterEach(() => {
    globalThis.fetch = originalFetch;
});

const ok = async () => ({ ok: true, status: 200, text: async () => '{"ok":true}', json: async () => ({ ok: true, rankings: [] }) });

async function boot(storage = {}) {
    const harness = loadFreeGame('mental-arithmetic', { fetch: ok, storage });

    for (let pass = 0; pass < 5; pass += 1) await settle();

    return harness;
}

function press(harness, id, { repeat = false } = {}) {
    const element = harness.document.getElementById(id);
    let prevented = false;

    element.listeners.keydown?.forEach((handler) => handler({ repeat, preventDefault: () => { prevented = true; } }));

    return prevented;
}

describe('mental arithmetic advance guard', () => {
    it('ignores a press inside the first 250 ms and accepts the next one', async () => {
        const harness = await boot();
        harness.context.performance.now = () => 1000;
        harness.realm("advanced = false; waitForAdvance(document.getElementById('ma-feedback-next')).then((value) => { advanced = value; })");

        harness.context.performance.now = () => 1249;
        harness.click('ma-feedback-next');
        await settle();
        assert.equal(harness.realm('advanced'), false, 'a press at 249 ms advanced');

        harness.context.performance.now = () => 1250;
        harness.click('ma-feedback-next');
        await settle();
        assert.equal(harness.realm('advanced'), true, 'a press at 250 ms did not advance');
    });

    it('ignores the click a held key repeats and accepts the next fresh press', async () => {
        const harness = await boot();
        harness.context.performance.now = () => 1000;
        harness.realm("advanced = false; waitForAdvance(document.getElementById('ma-reveal-next')).then((value) => { advanced = value; })");
        harness.context.performance.now = () => 2000;

        assert.equal(press(harness, 'ma-reveal-next', { repeat: true }), true, 'the repeated keydown kept its default action');
        harness.click('ma-reveal-next');
        await settle();
        assert.equal(harness.realm('advanced'), false, 'a held key advanced');

        harness.context.setTimeout = (callback) => {
            callback();

            return 0;
        };
        harness.document.getElementById('ma-reveal-next').listeners.keyup.forEach((handler) => handler({}));
        harness.click('ma-reveal-next');
        await settle();
        assert.equal(harness.realm('advanced'), true, 'a fresh press after the key was released did not advance');
    });

    it('does not carry a held key over an abort into the next screen', async () => {
        const harness = await boot();
        harness.context.performance.now = () => 1000;
        harness.realm("waitForAdvance(document.getElementById('ma-reveal-next'))");
        press(harness, 'ma-reveal-next', { repeat: true });
        harness.realm('abortRun()');
        await settle();

        harness.realm("advanced = false; waitForAdvance(document.getElementById('ma-feedback-next')).then((value) => { advanced = value; })");
        harness.context.performance.now = () => 2000;
        harness.click('ma-feedback-next');
        await settle();
        assert.equal(harness.realm('advanced'), true, 'a key held before the abort froze the next screen');
    });

    it('releases a pending screen when the run is aborted', async () => {
        const harness = await boot();
        harness.realm("settled = null; waitForAdvance(document.getElementById('ma-ask-btn')).then((value) => { settled = value; }); abortRun();");
        await settle();

        assert.equal(harness.realm('settled'), false, 'the pending promise survived the abort');
    });
});

describe('mental arithmetic class reveal', () => {
    it('blanks the previous answer before the next example asks', async () => {
        const harness = await boot();
        const reveal = harness.document.getElementById('ma-reveal-value');
        const chain = harness.document.getElementById('ma-reveal-chain');
        const example = (answer) => `{ op: 'addsub', terms: [${answer}], answer: ${answer} }`;
        harness.context.performance.now = () => 1000;

        harness.realm(`revealGroupAnswer(runId, ${example(41)}, false)`);
        harness.context.performance.now = () => 2000;
        harness.click('ma-ask-btn');
        await settle();
        assert.equal(reveal.textContent, '41');

        harness.click('ma-reveal-next');
        await settle();
        harness.realm(`revealGroupAnswer(runId, ${example(7)}, true)`);

        assert.equal(reveal.textContent, '', 'the previous answer is still in the hidden reveal value');
        assert.equal(chain.textContent, '', 'the previous chain is still in the hidden reveal chain');
    });
});

describe('mental arithmetic answer field', () => {
    it('takes five digits at most and turns the confirming key on with the first one', async () => {
        const harness = await boot();
        const field = harness.document.getElementById('ma-answer-input');
        const off = () => harness.document.getElementById('ma-answer-ok').getAttribute('aria-disabled');
        const press = (...keys) => keys.forEach((key) => harness.realm(`pressKey('${key}')`));
        harness.realm('answers = []; askAnswer(runId).then((value) => answers.push(value))');

        assert.equal(off(), 'true');
        press('ok');
        await settle();
        assert.equal(harness.realm('answers.length'), 0, 'an empty field was sent');
        press(1);
        assert.equal(off(), 'false');
        press(2, 3, 4, 5, 6);
        assert.equal(field.value, '12345');
        press('del', 'del', 'del', 'del', 'del');
        assert.equal(off(), 'true');

        field.value = ' 98 765 432';
        field.listeners.input.forEach((handler) => handler({}));
        assert.equal(field.value, '98765');
        press('ok');
        await settle();
        assert.equal(harness.realm('answers[0]'), '98765');
    });
});

describe('mental arithmetic cross', () => {
    it('names the stages in a ready-made stage only, and the setup everywhere else', async () => {
        const harness = await boot();
        const cross = harness.document.getElementById('ma-back-abort');
        const names = () => [cross.getAttribute('aria-label'), cross.getAttribute('title')];
        const play = (stage) => harness.realm(`session = { examples: [], method: 'individual', stage: ${stage} }; showStage()`);

        play(4);
        assert.deepEqual(names(), ['Stages', 'Stages']);
        play(null);
        assert.deepEqual(names(), ['Back to setup', 'Back to setup']);
        play(4);
        harness.realm('setAbacusMode(true)');
        assert.deepEqual(names(), ['Back to setup', 'Back to setup'], 'the abacus after a stage');
    });
});

const option = (value, checked = false) => ({
    value: String(value),
    checked,
    listeners: {},
    addEventListener(type, handler) { (this.listeners[type] ||= []).push(handler); },
    closest: () => null,
});

function giveInputs(harness, groups) {
    harness.context.inputGroups = groups;
    harness.realm(`document.querySelectorAll = (selector) => inputGroups[/^input\\[name="(.+)"\\]$/.exec(selector)?.[1]] ?? []; wireSettingsControls();`);

    return (name, value) => {
        const input = groups[name].find((node) => node.value === String(value));
        input.checked = input.type === 'radio' ? true : !input.checked;
        input.listeners.change.forEach((handler) => handler({}));
    };
}

const checked = (inputs) => inputs.filter((node) => node.checked).map((node) => node.value).join(' ');

describe('mental arithmetic own settings', () => {
    it('keeps the formulas and "any" apart, and never leaves a row without a choice', async () => {
        const harness = await boot({ 'edugames:free-games:mental-arithmetic:settings': JSON.stringify({ stage: null, law: 'five' }) });
        const inputs = ['any', 1, 2, 3, 4].map((value) => option(value, value === 'any'));
        const press = giveInputs(harness, { 'ma-five': inputs });

        press('ma-five', 2);
        assert.equal(checked(inputs), '2');
        press('ma-five', 3);
        assert.equal(checked(inputs), '2 3');
        assert.deepEqual([...harness.realm('settings.fiveFormulas')], [2, 3]);
        press('ma-five', 2);
        press('ma-five', 3);
        assert.equal(checked(inputs), 'any');
        assert.equal(harness.realm('settings.fiveFormulas'), 'any', 'an emptied row was stored as no formula');
        press('ma-five', 1);
        press('ma-five', 'any');
        assert.equal(checked(inputs), 'any');
        press('ma-five', 'any');
        assert.equal(checked(inputs), 'any', 'the last choice could be cleared');
        assert.equal(harness.realm('settings.fiveFormulas'), 'any');
    });

    it('joins addition and subtraction, keeps multiplication and division alone and never leaves none', async () => {
        const harness = await boot({ 'edugames:free-games:mental-arithmetic:settings': JSON.stringify({ stage: null, digits: 3 }) });
        const inputs = ['add', 'sub', 'multiply', 'divide'].map((value) => option(value, value === 'add' || value === 'sub'));
        const press = giveInputs(harness, { 'ma-op': inputs });

        press('ma-op', 'sub');
        assert.equal(checked(inputs), 'add');
        press('ma-op', 'add');
        assert.equal(checked(inputs), 'add', 'the last operation could be cleared');
        press('ma-op', 'divide');
        assert.equal(checked(inputs), 'divide');
        assert.equal(harness.realm('settings.digits'), 2, 'three digits survived a division');
        press('ma-op', 'sub');
        press('ma-op', 'add');
        assert.equal(checked(inputs), 'add sub');
        assert.equal(harness.realm('settings.operation'), 'addsub');
    });

    it('brings the own settings back after a look at a ready-made exercise', async () => {
        const own = { stage: null, operation: 'sub', law: 'ten', fiveFormulas: 'any', tenFormulas: [2, 5], numbers: 7, digits: 2, examples: 20, pause_ms: 4000 };
        const harness = await boot({ 'edugames:free-games:mental-arithmetic:settings': JSON.stringify(own) });

        harness.realm("selectExercise('mix')");
        assert.equal(harness.realm('settings.stage'), 10);
        assert.equal(harness.realm('settings.numbers'), 5);
        harness.realm("selectExercise('custom')");
        assert.deepEqual(JSON.parse(harness.realm('JSON.stringify({ ...ownDrillOf(settings), stage: settings.stage })')), own);
    });

    it('opens an exercise on its first stage that is not passed, and keeps a stage already chosen in it', async () => {
        const harness = await boot({ 'edugames:free-games:mental-arithmetic:stages': '[1,4,5,10,11,12]' });
        const pick = (law) => harness.realm(`selectExercise('${law}'); settings.stage`);

        assert.equal(pick('five'), 6);
        assert.equal(pick('ten'), 7);
        harness.realm('selectStage(9)');
        assert.equal(pick('ten'), 9);
        assert.equal(pick('mix'), 10, 'every stage is passed');
    });
});

describe('mental arithmetic path of the setup', () => {
    const SETTINGS = 'edugames:free-games:mental-arithmetic:settings';
    const path = async (stored) => (await boot(stored === undefined ? {} : { [SETTINGS]: JSON.stringify(stored) })).realm("setupPath().join(' ')");

    it('follows what is stored, the older shapes included', async () => {
        const ready = 'mode exercise stage';
        const own = 'mode exercise operations numbers pace';

        assert.equal(await path(), ready);
        assert.equal(await path({ stage: 7, method: 'group' }), ready);
        assert.equal(await path({ stage: null, operation: 'multiply' }), own);
        assert.equal(await path({ operation: 'addsub', law: 'simple', numbers: 5, digits: 1, examples: 10, pause_ms: 1000 }), ready);
        assert.equal(await path({ operation: 'addsub', law: 'mix', numbers: 13, digits: 2, examples: 12, pause_ms: 700 }), own);
        assert.equal(await path({ stage: 99 }), own);
    });

    it('writes nothing to the store only because the page was opened', async () => {
        const stored = JSON.stringify({ operation: 'addsub', law: 'mix', numbers: 13, digits: 2, examples: 12, pause_ms: 700 });
        const storage = { [SETTINGS]: stored };
        await boot(storage);

        assert.deepEqual(storage, { [SETTINGS]: stored });
    });
});

describe('mental arithmetic start that is overtaken', () => {
    const refusal = { ok: false, status: 503, text: async () => '{}', json: async () => ({}) };
    const round = (token) => ({ ok: true, status: 200, text: async () => JSON.stringify({ ok: true, round_token: token }) });

    async function pending() {
        const harness = await boot();
        const answers = [];
        const settleAll = async () => { for (let pass = 0; pass < 20; pass += 1) await settle(); };
        globalThis.fetch = (url) => (String(url).startsWith('/round') ? new Promise((resolve) => answers.push(resolve)) : ok());
        harness.click('ma-start-btn');
        await settleAll();
        assert.equal(answers.length, 1);

        return { harness, answers, settleAll, screen: () => harness.realm('appRoot.dataset.screen') };
    }

    it('stays on the abacus whatever the server answers to the start before it', async () => {
        for (const answer of [round('late'), refusal]) {
            const { harness, answers, settleAll, screen } = await pending();
            harness.realm('setAbacusMode(true)');
            answers[0](answer);
            await settleAll();
            assert.equal(screen(), 'abacus');
            assert.equal(harness.realm('Boolean(session)'), false, 'a drill began under the abacus');

            harness.click('ma-back-abort');
            assert.equal(screen(), 'settings');
        }
    });

    it('lets a second start play on when the first one fails or answers late', async () => {
        for (const answer of [round('first'), refusal]) {
            const { harness, answers, settleAll, screen } = await pending();
            harness.realm('setAbacusMode(true)');
            harness.click('ma-back-abort');
            harness.click('ma-start-btn');
            await settleAll();
            answers[1](round('second'));
            await settleAll();
            assert.equal(screen(), 'play');

            answers[0](answer);
            await settleAll();
            assert.equal(screen(), 'play', 'the late answer ended the drill');
            assert.equal(harness.realm('mentalRoundToken'), 'second');
        }
    });
});

describe('mental arithmetic abacus mode across a reload', () => {
    const SETTINGS = 'edugames:free-games:mental-arithmetic:settings';
    const ABACUS = 'edugames:free-games:mental-arithmetic:abacus';
    const shown = (harness) => !harness.document.getElementById('ma-abacus-panel').hidden;

    async function choose(storage, value) {
        const harness = await boot(storage);
        const inputs = ['individual', 'group', 'abacus'].map((name) => ({ ...option(name), type: 'radio' }));
        giveInputs(harness, { 'ma-method': inputs })('ma-method', value);

        return harness;
    }

    it('opens the abacus with its button only, and again after a reload', async () => {
        const storage = {};
        const first = await choose(storage, 'abacus');
        assert.ok(!shown(first), 'the choice alone opened the abacus');
        assert.equal(first.document.getElementById('ma-start-btn').hidden, true);

        first.click('ma-abacus-open');
        assert.ok(shown(first));

        const second = await boot(storage);
        assert.ok(shown(second), 'the reload opened the setup');
    });

    it('leaves the stored method and exercise untouched while entering and leaving the abacus', async () => {
        const storage = { [SETTINGS]: JSON.stringify({ method: 'group', stage: 8 }) };
        const harness = await choose(storage, 'abacus');
        harness.click('ma-abacus-open');
        assert.equal(harness.realm('settings.method'), 'group');
        assert.equal(JSON.parse(storage[SETTINGS]).method, 'group');

        harness.click('ma-back-abort');
        assert.ok(!shown(harness));
        assert.equal(storage[ABACUS], undefined);
        assert.deepEqual([JSON.parse(storage[SETTINGS]).method, JSON.parse(storage[SETTINGS]).stage], ['group', 8]);
    });

    it('opens the setup when the stored value is not the exact flag', async () => {
        for (const bad of ['true', '0', '', 'abacus', '{"x":1}', '11']) {
            const harness = await boot({ [ABACUS]: bad });
            assert.ok(!shown(harness), `stored ${JSON.stringify(bad)} opened the abacus`);
        }
    });
});

async function finishWith(correct, { method = 'individual', stage = 1, storage = {} } = {}) {
    const harness = await boot(storage);

    harness.realm(`showStage(); runId = 1; session = { examples: new Array(10).fill({}), results: [], correctCount: ${correct}, method: '${method}', stage: ${stage}, startAt: 0 }; finishSession(1);`);
    await settle();

    const { data, isOpen } = harness.results.resultWindow;

    return {
        ...data,
        harness,
        isOpen,
        nextHidden: harness.document.getElementById('ma-next-stage-btn').hidden,
        passed: harness.realm('passedStages.includes(1)'),
        againPrimary: harness.document.getElementById('ma-again-btn').classList.contains('game-result__action--main'),
    };
}

describe('mental arithmetic stage result', () => {
    it('passes a stage at exactly 7 of 10 and offers the next one', async () => {
        const result = await finishWith(7);

        assert.equal(result.isOpen, true);
        assert.equal(result.passed, true);
        assert.equal(result.score, '7 / 10');
        assert.equal(result.title, 'Stage 1 passed');
        assert.equal(result.nextHidden, false);
        assert.equal(result.againPrimary, false, 'Play again is primary while a next stage exists');
        assert.match(result.message, /^Next: /);
        assert.equal(result.facts.level, null, 'a stage names its difficulty twice');
    });

    it('does not pass at 6 of 10 and states the pass mark', async () => {
        const result = await finishWith(6);

        assert.equal(result.passed, false);
        assert.equal(result.title, 'Stage 1 not passed yet');
        assert.equal(result.nextHidden, true);
        assert.equal(result.againPrimary, true, 'Play again is primary when there is no next stage');
        assert.equal(result.message, 'You need at least 7 correct answers to pass.');
    });

    it('takes the tone from the share of correct answers, and from nothing else in a class', async () => {
        for (const [correct, tone] of [[10, 'won'], [7, 'won'], [6, 'finished'], [4, 'finished'], [3, 'lost'], [0, 'lost']]) {
            assert.equal((await finishWith(correct)).tone, tone, `${correct} of 10`);
        }

        assert.equal((await finishWith(0, { method: 'group', stage: null })).tone, 'finished', 'a class');
    });

    it('shows no graded number after a class session, a record of this device included', async () => {
        const { score, facts, message, harness } = await finishWith(0, { method: 'group', storage: { 'edugames:free-games:mental-arithmetic:high-score': '90' } });

        assert.equal(score, null);
        assert.equal(message, 'Shown 10 of 10');
        harness.realm('applyPersonalBest({ score: 120 })');
        assert.deepEqual([facts.points, facts.level, harness.results.resultWindow.data.facts.record], [null, null, null]);
    });

    it('leaves out a record that does not exist and names the difficulty of a session without a stage', async () => {
        const { facts } = await finishWith(0, { stage: null });

        assert.equal(facts.record, null);
        assert.equal(facts.points, 0);
        assert.match(facts.level, /^\d+ \/ 10$/);
    });

    it('saves a result with the count of its own session when the next one has begun', async () => {
        const { harness } = await finishWith(7);
        const sent = [];

        globalThis.fetch = async (url, { body } = {}) => {
            sent.push(body);

            return { ok: true, status: 200, text: async () => JSON.stringify({ ok: true, rankings: [] }) };
        };
        harness.realm("mentalRoundToken = 'round-1'; submitScore(10, 0); session = { ...session, correctCount: 0 };");
        for (let pass = 0; pass < 20; pass += 1) await settle();

        assert.equal(sent.length, 1);
        assert.match(String(sent[0] instanceof FormData ? JSON.stringify(Object.fromEntries(sent[0])) : sent[0]), /correct_count\W+7\b/);
    });

    it('sends the result of a session that began before the previous save was answered', async () => {
        const { harness } = await finishWith(7);
        const sent = [];
        let answer;

        globalThis.fetch = (url, { body } = {}) => {
            sent.push(String(body instanceof FormData ? body.get('round_token') : JSON.parse(body).round_token));

            return new Promise((resolve) => {
                answer = () => resolve({ ok: true, status: 200, text: async () => JSON.stringify({ ok: true, rankings: [] }) });
            });
        };
        const settleAll = async () => { for (let pass = 0; pass < 20; pass += 1) await settle(); };

        harness.realm("mentalRoundToken = 'round-1'; submitScore(10, 0)");
        await settleAll();
        harness.realm("mentalRoundToken = 'round-2'");
        answer();
        await settleAll();
        harness.realm('submitScore(10, 0)');
        harness.realm('submitScore(10, 0)');
        await settleAll();

        assert.deepEqual(sent, ['round-1', 'round-2']);
    });

    it('keeps the answer to an earlier round out of the window of a later one', async () => {
        const reply = (status, body) => async () => ({ ok: status === 200, status, text: async () => JSON.stringify(body) });
        const answers = [
            ['saved', reply(200, { ok: true, updated: true, rankings: [] }), (shown) => shown.badge],
            ['refused', reply(503, {}), (shown) => shown.error],
        ];

        for (const [name, answer, read] of answers) {
            for (const late of [false, true]) {
                const { harness } = await finishWith(7);
                const errorNode = harness.document.getElementById('ma-submit-error');
                let asked = 0;

                globalThis.fetch = async () => {
                    asked += 1;
                    if (late) harness.realm('session = { ...session }');

                    return answer();
                };
                harness.realm("mentalRoundToken = 'round-1'; submitScore(10, 0)");
                for (let pass = 0; pass < 20; pass += 1) await settle();

                const shown = read({ badge: Boolean(harness.results.resultWindow.data.badge), error: Boolean(errorNode.textContent) });

                assert.ok(asked > 0, `${name}: nothing was sent`);
                assert.equal(shown, !late, `${name}, ${late ? 'a later round' : 'the same round'}`);
            }
        }
    });
});
