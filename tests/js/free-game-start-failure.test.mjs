import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { afterEach, describe, it } from 'node:test';

import { loadFreeGame, settle } from './support/free-game-harness.mjs';

const originalFetch = globalThis.fetch;

afterEach(() => {
    globalThis.fetch = originalFetch;
});

const MESSAGE = 'Localized start failure';
const NETWORK_ERROR = 'Failed to fetch';
const SETUP_ALERT = /<x-menu\.icon name="warning"[^>]*\/>\s*<p \{\{ \(\$alert/;

const gameConfig = (game) => (game === 'flags' ? { dataset: Array.from({ length: 200 }, (_, index) => ({ code: `c${index}`, name: `Country ${index}`, image: `/c${index}.svg` })) } : {});

async function failFirstStart(game, failure) {
    const fetch = async (url) => {
        if (String(url).startsWith('/round') && failure === 'network') {
            throw new TypeError(NETWORK_ERROR);
        }

        if (String(url).startsWith('/round')) {
            return { ok: false, status: 403, text: async () => '{"ok":false,"error":"Round IP mismatch"}', json: async () => ({ ok: false, error: 'Round IP mismatch' }) };
        }

        return { ok: true, status: 200, text: async () => '{"ok":true,"words":[]}', json: async () => ({ ok: true, words: [] }) };
    };
    const harness = loadFreeGame(game, { fetch, config: gameConfig(game), i18n: { roundBlocked: MESSAGE, startFailed: MESSAGE } });

    for (let pass = 0; pass < 5; pass += 1) await settle();

    harness.click(game === 'mental-arithmetic' ? 'ma-start-btn' : 'ready-btn');

    for (let pass = 0; pass < 10; pass += 1) await settle();

    const rendered = [...harness.elements.values()];

    return {
        shown: rendered.filter((element) => element.textContent === MESSAGE).map((element) => ({ element, visible: harness.isVisible(element) })),
        leaked: rendered.filter((element) => element.textContent.includes(NETWORK_ERROR)),
        nodes: harness.nodes,
    };
}

async function refuseFirstStartByGate(game) {
    const fetch = async (url) => {
        if (String(url).startsWith('/round')) {
            const body = { ok: false, code: 'guest_round_quota', guest_gate: { mode: 'hard', remaining: 0 } };

            return { ok: false, status: 403, text: async () => JSON.stringify(body), json: async () => body };
        }

        return { ok: true, status: 200, text: async () => '{"ok":true,"words":[]}', json: async () => ({ ok: true, words: [] }) };
    };
    const harness = loadFreeGame(game, { fetch, i18n: { roundBlocked: MESSAGE } });

    for (let pass = 0; pass < 5; pass += 1) await settle();

    harness.click('ma-start-btn');

    for (let pass = 0; pass < 10; pass += 1) await settle();

    return harness;
}

describe('mental arithmetic guest gate refusal', () => {
    it('stops the intro music the start gesture began', async () => {
        const harness = await refuseFirstStartByGate('mental-arithmetic');
        const played = harness.audio.filter((track) => track.plays > 0);

        assert.ok(played.length > 0, 'the start gesture began a track');
        assert.deepEqual(played.filter((track) => !track.paused), [], 'no track is left playing over the gate');
    });
});

describe('free game first start failure', () => {
    for (const game of ['colors', 'memory', 'flags', 'mental-arithmetic']) {
        for (const failure of ['refused', 'network']) {
            it(`shows the localized start failure on the ${game} start screen when the round is ${failure}`, async () => {
                const { shown, leaked, nodes } = await failFirstStart(game, failure);
                const visible = shown.find((entry) => entry.visible);

                assert.equal(leaked.length, 0, 'the browser error text is never rendered');
                assert.ok(visible, 'the failure message sits in a visible element');
                assert.equal(nodes[visible.element.node].role, 'alert', 'the failure message is announced');

                if (nodes[visible.element.node].tag === 'x-slot') {
                    assert.match(readFileSync(new URL('../../resources/views/components/game/setup-steps.blade.php', import.meta.url), 'utf8'), SETUP_ALERT);

                    return;
                }

                const wrapper = nodes[visible.element.node].parent;
                const icon = nodes.find((node) => node.tag === 'x-menu.icon' && node.parent !== null && nodes[node.parent].parent === wrapper);

                assert.equal(icon?.name, 'warning', 'the failure message carries the warning icon');
            });
        }
    }
});

const QUOTA_BODY = {
    ok: false,
    code: 'guest_round_quota',
    message: "Today's free games are used up (3).",
    guest_gate: {
        variant: 'hard',
        limit: 3,
        used: 3,
        remaining: 0,
        blocked: true,
        show_modal: true,
        resets_at: '2026-12-07T00:00:00+05:00',
        google_url: '/uz/games/continue/google',
        register_url: '/uz/games/continue/register',
        login_url: '/uz/games/continue/login',
    },
};

async function quotaRefusedStart(game) {
    const fetch = async (url) => {
        if (String(url).startsWith('/round')) {
            return {
                ok: false,
                status: 403,
                text: async () => JSON.stringify(QUOTA_BODY),
                json: async () => QUOTA_BODY,
                clone() {
                    return this;
                },
            };
        }

        return { ok: true, status: 200, text: async () => '{"ok":true,"words":[]}', json: async () => ({ ok: true, words: [] }) };
    };

    const harness = loadFreeGame(game, { fetch, config: gameConfig(game), i18n: { roundBlocked: MESSAGE, startFailed: MESSAGE } });

    for (let pass = 0; pass < 5; pass += 1) await settle();

    harness.click(game === 'mental-arithmetic' ? 'ma-start-btn' : 'ready-btn');

    for (let pass = 0; pass < 10; pass += 1) await settle();

    const rendered = [...harness.elements.values()];

    return rendered.filter((element) => element.textContent === MESSAGE && harness.isVisible(element));
}

describe('free game quota refusal', () => {
    for (const game of ['colors', 'memory', 'flags', 'mental-arithmetic']) {
        it(`shows no reload notice when the ${game} round is refused by the quota`, async () => {
            const shown = await quotaRefusedStart(game);

            assert.equal(shown.length, 0, 'the generic reload notice must not render for a quota refusal');
        });
    }
});

const startScreenState = (harness) => ({
    stageHidden: harness.document.getElementById('ma-stage').hidden,
    settingsHidden: harness.document.getElementById('ma-settings').hidden,
    screen: harness.realm('appRoot.dataset.screen'),
});

async function refusedFromBoard({ fetch, playerName = 'Player', before = '' }) {
    const harness = loadFreeGame('mental-arithmetic', { fetch, i18n: { roundBlocked: MESSAGE, startFailed: MESSAGE }, playerName });

    for (let pass = 0; pass < 5; pass += 1) await settle();

    harness.realm(`${before}; showStage();`);
    harness.click('ma-start-btn');

    for (let pass = 0; pass < 10; pass += 1) await settle();

    return { harness, ...startScreenState(harness) };
}

const quotaFetch = async (url) => (String(url).startsWith('/round')
    ? { ok: false, status: 403, text: async () => JSON.stringify(QUOTA_BODY), json: async () => QUOTA_BODY, clone() { return this; } }
    : { ok: true, status: 200, text: async () => '{"ok":true,"words":[]}', json: async () => ({ ok: true, words: [] }) });
const okFetch = async () => ({ ok: true, status: 200, text: async () => '{"ok":true,"words":[]}', json: async () => ({ ok: true, words: [] }) });

function assertStartScreen(state, label) {
    assert.equal(state.stageHidden, true, `${label}: the board is still showing`);
    assert.equal(state.settingsHidden, false, `${label}: the start screen is hidden`);
    assert.equal(state.screen, 'settings', `${label}: the screen marker is not the start screen`);
}

describe('mental arithmetic start refusals land on the start screen', () => {
    it('after a guest quota refusal', async () => {
        assertStartScreen(await refusedFromBoard({ fetch: quotaFetch }), 'quota');
    });

    it('after the generator throws', async () => {
        const state = await refusedFromBoard({ fetch: okFetch, before: "generateSession = () => { throw new Error('unsupported chain'); }" });

        assertStartScreen(state, 'generator');
        assert.equal(state.harness.realm('comboFeasibility.get(comboSignature())'), false, 'the combination was not marked unavailable');
    });

    it('for a missing name, with the name dialog opened', async () => {
        const state = await refusedFromBoard({ fetch: okFetch, playerName: '' });

        assertStartScreen(state, 'missing name');
        assert.equal(state.harness.document.getElementById('name-modal').classList.contains('is-open'), true, 'the name dialog did not open');
    });

    it('for a refused name, with the name dialog opened', async () => {
        const state = await refusedFromBoard({ fetch: okFetch, before: "serverRefusedNames.set('Player', 'forbidden')" });

        assertStartScreen(state, 'refused name');
        assert.equal(state.harness.document.getElementById('name-modal').classList.contains('is-open'), true, 'the name dialog did not open');
    });
});

async function refusedFromResult(trigger, { stageBefore = null } = {}) {
    const fetch = async (url) => {
        if (String(url).startsWith('/round')) {
            return { ok: false, status: 403, text: async () => '{"ok":false,"error":"Round IP mismatch"}', json: async () => ({ ok: false, error: 'Round IP mismatch' }) };
        }

        return { ok: true, status: 200, text: async () => '{"ok":true,"words":[]}', json: async () => ({ ok: true, words: [] }) };
    };
    const harness = loadFreeGame('mental-arithmetic', { fetch, i18n: { roundBlocked: MESSAGE } });

    for (let pass = 0; pass < 5; pass += 1) await settle();

    harness.realm(`showStage(); session = { examples: [], results: [], correctCount: 0, method: 'individual', stage: 1, nextStage: ${stageBefore} }; resultUi.open({});`);
    harness.click(trigger);

    for (let pass = 0; pass < 10; pass += 1) await settle();

    const rendered = [...harness.elements.values()];
    const alert = rendered.find((element) => element.textContent === MESSAGE && harness.isVisible(element));

    return {
        alertShown: Boolean(alert),
        stageHidden: harness.document.getElementById('ma-stage').hidden,
        settingsHidden: harness.document.getElementById('ma-settings').hidden,
        screen: harness.realm('appRoot ? appRoot.dataset.screen : null'),
        selectedStage: harness.realm('settings.stage'),
    };
}

describe('mental arithmetic start refused from the result screen', () => {
    it('lands on the start screen with a visible alert when Play again is refused', async () => {
        const state = await refusedFromResult('ma-again-btn');

        assert.equal(state.stageHidden, true, 'the finished board is still showing');
        assert.equal(state.settingsHidden, false, 'the start screen is hidden');
        assert.equal(state.alertShown, true, 'the refusal is not visible');
    });

    it('lands on the start screen with the next stage selected when Next stage is refused', async () => {
        const state = await refusedFromResult('ma-next-stage-btn', { stageBefore: 2 });

        assert.equal(state.stageHidden, true, 'the finished board is still showing');
        assert.equal(state.settingsHidden, false, 'the start screen is hidden');
        assert.equal(state.alertShown, true, 'the refusal is not visible');
        assert.equal(state.selectedStage, 2, 'the next stage was not applied before the start');
    });
});
