import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
    COHORT, CONTEXT, EVENTS_URL, ID, VISIT, accepted, arrival, ignored, offline, openBrowser, reply, settle,
} from './support/home-cards-page.mjs';

const PATH = '/uz/games/colors';
const BOOT = { url: EVENTS_URL, game: 'colors', counted: true };
const CARD = { slot: 3, visit: VISIT };
const OTHER_COHORT = 'home-cards-2026-12|20261225';
const HOUR_MS = 60 * 60 * 1000;
const BEFORE_MIDNIGHT = Date.UTC(2026, 11, 24, 18, 59, 20);

async function openPlay({ at, answer, card = false, browser = openBrowser({ at, answer }), tab = browser.openTab(), entry, blocked = false, ...options } = {}) {
    if (card) tab.sessionStorage.setItem('home-card-visit', arrival(browser.clock, PATH, entry));

    browser.localStorage.blocked = blocked;
    tab.sessionStorage.blocked = blocked;

    const page = tab.open({ path: PATH, boot: BOOT, gate: true, ...options });
    const game = await page.bootCards();

    return {
        browser,
        tab,
        page,
        game,
        clock: browser.clock,
        count: (name) => browser.sent(name).length,
        async play(ms) {
            game.start();
            await browser.clock.advance(ms);
        },
        async reload(next = {}) {
            const state = await page.leave();

            return openPlay({ browser, tab, blocked, navigation: 'reload', state, ...options, ...next });
        },
    };
}

const bodies = (browser) => browser.requests.map(({ body }) => body);
const storedMs = (browser) => browser.localStorage.json('home-cards-active')?.ms.colors ?? 0;
const store = (browser, totals) => browser.localStorage.setItem('home-cards-active', JSON.stringify({ day: '20261224', cohort: COHORT, ms: {}, sent: {}, ...totals }));

function heldStart(answer) {
    let release;
    const first = new Promise((resolve) => { release = resolve; });

    return {
        answer: async (count, { names }) => {
            if (names[0] !== 'round_started') return accepted(count);

            await first;

            return answer(count);
        },
        async release() {
            release();
            await settle();
        },
    };
}

describe('home cards play: the messages', () => {
    it('tells every step of a card visit with the fields of the contract and no other', async () => {
        const { browser, game, play, clock } = await openPlay({ card: true });

        await play(60_000);
        game.finish();
        await clock.advance(0);

        const [{ round }] = browser.sent('round_started');

        assert.match(round, ID);
        assert.deepEqual(bodies(browser), [
            { context: CONTEXT, events: [{ event: 'arrived', ...CARD }] },
            { context: CONTEXT, events: [{ event: 'round_started', game: 'colors', round, ...CARD }] },
            { context: null, events: [{ event: 'played_60s', game: 'colors' }] },
            { context: CONTEXT, events: [{ event: 'card_played_60s', game: 'colors', ...CARD }] },
            { context: CONTEXT, events: [{ event: 'finished', game: 'colors', round, ...CARD }] },
        ]);
    });

    it('leaves the card out for a play that came another way', async () => {
        const { browser, game, play, clock } = await openPlay();

        await play(60_000);
        game.finish();
        await clock.advance(0);

        const [{ round }] = browser.sent('round_started');

        assert.deepEqual(bodies(browser), [
            { context: null, events: [{ event: 'round_started', game: 'colors', round }] },
            { context: null, events: [{ event: 'played_60s', game: 'colors' }] },
            { context: null, events: [{ event: 'finished', game: 'colors', round }] },
        ]);
    });

    it('says opened and nothing else for a game outside the five', async () => {
        const { browser, tab, game, play, clock } = await openPlay({ card: true, boot: { url: EVENTS_URL, game: 'flags', counted: false } });

        await play(120_000);
        game.finish({ roundMs: 60_000 });
        await clock.advance(0);

        assert.deepEqual(bodies(browser), [{ context: null, events: [{ event: 'opened', game: 'flags' }] }]);
        assert.equal(tab.sessionStorage.getItem('home-card-visit'), null);
    });

    it('does nothing without the script of the page', async () => {
        const { browser, page, tab, game, play, clock } = await openPlay({ card: true, boot: null });

        await play(120_000);
        game.pause();
        game.resume();
        game.finish();
        game.stop();
        await clock.advance(0);

        assert.deepEqual(browser.requests, []);
        assert.notEqual(tab.sessionStorage.getItem('home-card-visit'), null);
        assert.equal(page.history.state, null);
    });

    it('boots once', async () => {
        const { browser, game, play } = await openPlay({ card: true });

        game.boot();
        await play(60_000);

        assert.deepEqual(browser.names(), ['arrived', 'round_started', 'played_60s', 'card_played_60s']);
    });

    it('gives a replay another round in the same visit, and an unfinished round no end', async () => {
        const { browser, game, play } = await openPlay({ card: true });

        await play(1_000);
        game.finish();
        await play(1_000);
        await play(1_000);
        game.finish();
        await settle();

        const rounds = browser.sent('round_started').map(({ round }) => round);

        assert.equal(new Set(rounds).size, 3);
        assert.deepEqual(browser.sent('finished').map(({ round }) => round), [rounds[0], rounds[2]]);
        assert.deepEqual([...new Set(browser.sent('round_started').map(({ visit }) => visit))], [VISIT]);
    });

    it('ends nothing that does not run', async () => {
        const { browser, game, play } = await openPlay();

        game.finish();
        game.stop();
        await play(1_000);
        game.stop();
        game.finish();
        game.finish({ roundMs: 60_000 });
        await settle();

        assert.deepEqual(browser.names(), ['round_started']);
    });
});

describe('home cards play: the clock', () => {
    it('reaches the goal at 60 seconds in one round, not before, and once', async () => {
        const { game, play, clock, count } = await openPlay({ card: true });

        await play(59_999);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [0, 0]);
        await clock.advance(1);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [1, 1]);

        await clock.advance(200_000);
        game.finish();
        await play(100_000);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [1, 1]);
    });

    it('adds up 30 and 30 over two rounds and nothing in between', async () => {
        const { game, play, clock, count } = await openPlay({ card: true });

        await play(30_000);
        game.finish();
        await clock.advance(300_000);
        await play(29_999);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [0, 0]);
        await clock.advance(1);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [1, 1]);
    });

    it('is looked at once more when a round ends', async () => {
        const { browser, game, play, clock } = await openPlay();

        await play(33_000);
        game.finish();
        await clock.advance(0);
        assert.equal(browser.localStorage.json('home-cards-active').ms.colors, 33_000);

        await play(27_000);
        game.finish();
        await clock.advance(0);
        assert.deepEqual(browser.names(), ['round_started', 'finished', 'round_started', 'played_60s', 'finished']);
    });

    for (const [label, stand, run] of [
        ['in a hidden tab', ({ page }) => page.hide(), ({ page }) => page.show()],
        ['while the game is paused', ({ game }) => game.pause(), ({ game }) => game.resume()],
        ['under the guest window', ({ page }) => page.gate(200, { variant: 'soft', show_modal: true, blocked: false }), ({ page }) => page.gate(200, { variant: 'soft', show_modal: false, blocked: false })],
        ['in the back-forward cache', ({ page }) => page.dispatchWindow('pagehide', { persisted: true }), ({ page }) => page.dispatchWindow('pageshow', { persisted: true })],
    ]) {
        it(`stands still ${label}`, async () => {
            const opened = await openPlay({ card: true });

            await opened.play(40_000);
            await stand(opened);
            await opened.clock.advance(300_000);
            assert.equal(opened.count('played_60s'), 0);

            await run(opened);
            await opened.clock.advance(19_999);
            assert.deepEqual([opened.count('played_60s'), opened.count('card_played_60s')], [0, 0]);
            await opened.clock.advance(1);
            assert.deepEqual([opened.count('played_60s'), opened.count('card_played_60s')], [1, 1]);
        });
    }

    it('does not start under an open guest window or in a hidden tab', async () => {
        const gated = await openPlay();

        await gated.page.gate(200, { variant: 'soft', show_modal: true, blocked: false });
        await gated.play(120_000);
        assert.deepEqual(gated.browser.names(), ['round_started']);

        const hidden = await openPlay();

        await hidden.page.hide();
        await hidden.play(120_000);
        assert.deepEqual(hidden.browser.names(), ['round_started']);
    });

    it('takes at most 10 seconds from a computer that slept', async () => {
        const { play, clock, count } = await openPlay({ card: true });

        await play(5_000);
        clock.sleep(HOUR_MS);
        await clock.advance(0);
        await clock.advance(44_999);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [0, 0]);
        await clock.advance(1);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [1, 1]);
    });

    it('takes the full time limit of a round that never stood still', async () => {
        const { game, play, clock, count } = await openPlay({ card: true });

        await play(59_900);
        assert.equal(count('played_60s'), 0);
        game.finish({ roundMs: 60_000 });
        await clock.advance(0);

        assert.deepEqual([count('played_60s'), count('card_played_60s'), count('finished')], [1, 1, 1]);
    });

    it('takes the larger of the two', async () => {
        const { browser, game, play, clock } = await openPlay();

        await play(50_000);
        game.finish({ roundMs: 30_000 });
        await clock.advance(0);
        assert.equal(browser.localStorage.json('home-cards-active').ms.colors, 50_000);

        await play(2_000);
        game.finish({ roundMs: 5_000 });
        await clock.advance(0);
        assert.equal(browser.localStorage.json('home-cards-active').ms.colors, 55_000);
    });

    for (const [label, disturb] of [
        ['a pause', async ({ game, clock }) => { game.pause(); await clock.advance(1_000); game.resume(); }],
        ['a hidden tab', async ({ page }) => { await page.hide(); await page.show(); }],
        ['a sleep', async ({ clock }) => { clock.sleep(20_000); }],
        ['a sleep in which the page clock stopped', async ({ clock }) => { clock.suspend(HOUR_MS); }],
    ]) {
        it(`does not take the time limit after ${label}`, async () => {
            const opened = await openPlay();

            await opened.play(10_000);
            await disturb(opened);
            await opened.clock.advance(20_000);
            opened.game.finish({ roundMs: 60_000 });
            await opened.clock.advance(0);

            assert.deepEqual([opened.count('played_60s'), opened.count('finished')], [0, 1]);
        });
    }

    for (const [step, taken] of [[10_000, 1], [10_001, 0]]) {
        it(`${taken ? 'takes' : 'does not take'} the time limit when the wall clock alone went ${step} ms ahead`, async () => {
            const { game, play, clock, count } = await openPlay({ card: true });

            await play(10_000);
            clock.suspend(step);
            game.finish({ roundMs: 60_000 });
            await clock.advance(0);

            assert.deepEqual([count('played_60s'), count('card_played_60s'), count('finished')], [taken, taken, 1]);
        });
    }

    for (const [label, jump] of [['forward', HOUR_MS], ['backward', -HOUR_MS]]) {
        it(`loses no time and gains none when the wall clock is set ${label} in the middle of a round`, async () => {
            const { play, clock, count } = await openPlay({ card: true });

            await play(32_000);
            clock.suspend(jump);
            await clock.advance(27_999);
            assert.deepEqual([count('played_60s'), count('card_played_60s')], [0, 0]);
            await clock.advance(1);
            assert.deepEqual([count('played_60s'), count('card_played_60s')], [1, 1]);
        });
    }

    it('starts from zero after midnight in Tashkent, the visit does not', async () => {
        const { play, clock, count } = await openPlay({ at: BEFORE_MIDNIGHT, card: true });

        await play(40_000);
        await clock.advance(25_000);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [0, 1]);
        await clock.advance(40_000);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [1, 1]);
    });

    it('says played_60s once on each of two days', async () => {
        const { game, play, clock, count } = await openPlay();

        await play(70_000);
        game.finish();
        await clock.advance(12 * HOUR_MS);
        await play(50_000);
        assert.equal(count('played_60s'), 1);
        await clock.advance(10_000);
        assert.equal(count('played_60s'), 2);
        await clock.advance(70_000);
        assert.equal(count('played_60s'), 2);
    });
});

describe('home cards play: a round that waits', () => {
    const RECORD = { url: '/api/v1/games/set/plays', game: 'true-false', token: 'page-token', csrf: 'csrf' };

    async function openWaiting() {
        const browser = openBrowser();
        let settleRecord;

        browser.serve = () => new Promise((resolve) => {
            settleRecord = (status, body) => resolve(reply(status, body));
        });

        const opened = await openPlay({ browser, card: true, playRecord: RECORD });

        assert.equal(browser.others.length, 1);

        return {
            ...opened,
            async recorded(status, body) {
                settleRecord(status, body);
                await settle();
            },
        };
    }

    it('sends nothing until the play is recorded, then all of it in order', async () => {
        const { browser, game, play, recorded } = await openWaiting();

        await play(61_000);
        game.finish();
        await settle();
        assert.deepEqual(browser.names(), ['arrived']);
        assert.equal(storedMs(browser), 0);

        await recorded(200, { data: { counted: true } });
        assert.deepEqual(browser.events.map(({ event }) => event), ['arrived', 'round_started', 'played_60s', 'card_played_60s', 'finished']);
    });

    it('runs its clock while it waits', async () => {
        const { play, clock, count, recorded } = await openWaiting();

        await play(40_000);
        await recorded(200, { data: { counted: true } });
        assert.equal(count('round_started'), 1);
        await clock.advance(19_999);
        assert.equal(count('played_60s'), 0);
        await clock.advance(1);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [1, 1]);
    });

    it('is dropped with its time when the guest limit refuses it', async () => {
        const { browser, page, game, play, clock, recorded } = await openWaiting();

        await play(50_000);
        await recorded(403, { code: 'guest_round_quota', data: { guest_gate: { variant: 'hard', blocked: true } } });
        assert.equal(page.context.__guestGate.mode, 'hard');
        game.finish({ roundMs: 60_000 });
        await clock.advance(120_000);

        assert.deepEqual(browser.names(), ['arrived']);
        assert.equal(storedMs(browser), 0);
        assert.equal(page.history.state.homeCard.activeMs, 0);
    });

    it('sends its start alone when it was left before the answer', async () => {
        const { browser, game, play, recorded } = await openWaiting();

        await play(1_000);
        game.stop();
        await recorded(200, { data: { counted: true } });

        assert.deepEqual(browser.names(), ['arrived', 'round_started']);
    });

    it('starts at once on a page that records no play', async () => {
        const { browser, game } = await openPlay();

        game.start();
        await settle();
        assert.deepEqual(browser.names(), ['round_started']);
    });

    for (const [label, end] of [['answer', (request) => request()], ['end of the round', (_, game) => game.finish()]]) {
        it(`with its own request goes on the ${label}, whichever is first`, async () => {
            const { browser, game } = await openPlay();
            let answer;

            game.start({ until: new Promise((resolve) => { answer = resolve; }) });
            await settle();
            assert.deepEqual(browser.names(), []);

            end(answer, game);
            await settle();
            assert.equal(browser.names()[0], 'round_started');

            answer();
            await settle();
            assert.equal(browser.sent('round_started').length, 1);
        });
    }
});

describe('home cards play: a tab nobody has looked at', () => {
    it('reports a round only once the page has been visible', async () => {
        const { browser, page, play, clock, count } = await openPlay({ visible: false });

        await play(120_000);
        assert.deepEqual(browser.names(), []);

        await page.show();
        assert.deepEqual(browser.names(), ['round_started']);
        await clock.advance(59_999);
        assert.equal(count('played_60s'), 0);
        await clock.advance(1);
        assert.deepEqual(browser.names(), ['round_started', 'played_60s']);
    });

    it('says nothing of a round when it is closed unseen', async () => {
        const { browser, page, game, play } = await openPlay({ visible: false, card: true });

        await play(120_000);
        game.finish({ roundMs: 60_000 });
        game.start();
        await settle();
        await page.leave();
        await settle();

        assert.deepEqual(browser.names(), ['arrived']);
    });

    it('tells the rounds that ended unseen in their order once it is shown, without a minute for them', async () => {
        const { browser, page, game, play, clock } = await openPlay({ visible: false });

        await play(120_000);
        game.finish({ roundMs: 60_000 });
        await play(30_000);
        assert.deepEqual(browser.names(), []);

        await page.show();
        await page.hide();
        await page.show();
        assert.deepEqual(browser.events.map(({ event }) => event), ['round_started', 'finished', 'round_started']);

        const [first, second] = browser.sent('round_started').map(({ round }) => round);

        assert.notEqual(first, second);
        assert.equal(browser.sent('finished')[0].round, first);
        assert.equal(storedMs(browser), 0);

        await clock.advance(60_000);
        game.finish();
        await settle();
        assert.deepEqual(browser.events.slice(3).map(({ event }) => event), ['played_60s', 'finished']);
        assert.equal(browser.sent('finished')[1].round, second);

        await play(1_000);
        assert.equal(browser.sent('round_started').length, 3);
    });

    it('waits to be shown also with a round that ended before its own request was answered', async () => {
        const { browser, page, game } = await openPlay({ visible: false });

        game.start({ until: new Promise(() => {}) });
        game.finish();
        await settle();
        assert.deepEqual(browser.names(), []);

        await page.show();
        assert.deepEqual(browser.events.map(({ event }) => event), ['round_started', 'finished']);
    });

    for (const [label, end] of [['still runs', () => {}], ['has ended', (game) => game.finish({ roundMs: 60_000 })]]) {
        it(`says nothing of a refused round that ${label} when the page is shown`, async () => {
            const browser = openBrowser();

            browser.serve = () => reply(403, { code: 'guest_round_quota', data: { guest_gate: { variant: 'hard', blocked: true } } });

            const { page, game, play, clock } = await openPlay({ browser, visible: false, playRecord: { url: '/api/v1/games/set/plays', game: 'true-false', token: 'page-token', csrf: 'csrf' } });

            await play(30_000);
            end(game);
            await page.show();
            await clock.advance(120_000);
            assert.equal(page.context.__guestGate.mode, 'hard');
            assert.deepEqual(browser.names(), []);
            assert.equal(storedMs(browser), 0);
        });
    }
});

describe('home cards play: who is in the experiment', () => {
    it('says the minute once when the cohort comes after it', async () => {
        const start = heldStart((count) => accepted(count));
        const { browser, play, clock, count } = await openPlay({ answer: start.answer });

        await play(62_000);
        assert.deepEqual(browser.names(), ['round_started']);
        await start.release();
        assert.deepEqual(browser.names(), ['round_started', 'played_60s']);
        await clock.advance(1_000);
        assert.equal(browser.localStorage.json('home-cards-active').cohort, COHORT);
        await clock.advance(200_000);
        assert.equal(count('played_60s'), 1);
    });

    it('keeps the round that ended before its start brought the cohort', async () => {
        const start = heldStart((count) => accepted(count));
        const { browser, game, play, clock, count } = await openPlay({ answer: start.answer });

        await play(33_000);
        game.finish();
        await clock.advance(5_000);
        await start.release();
        assert.deepEqual(browser.names(), ['round_started', 'finished']);
        assert.equal(storedMs(browser), 33_000);

        await play(26_999);
        assert.equal(count('played_60s'), 0);
        await clock.advance(1);
        assert.equal(count('played_60s'), 1);
    });

    it('drops what was stored without a cohort and goes on with the round alone', async () => {
        for (const late of [0, 1_000, 7_000]) {
            const start = heldStart((count) => accepted(count));
            const browser = openBrowser({ answer: start.answer });

            store(browser, { cohort: null, ms: { colors: 58_000 } });

            const { game, play, clock, count } = await openPlay({ browser });

            await play(late);
            await start.release();
            await clock.advance(8_000 - late);
            game.finish();
            await clock.advance(20_000);
            assert.deepEqual([late, count('played_60s'), storedMs(browser)], [late, 0, 8_000]);

            await play(51_999);
            assert.equal(count('played_60s'), 0);
            await clock.advance(1);
            assert.equal(count('played_60s'), 1);
        }
    });

    it('drops the saved and the unsaved time when an ignored start names another cohort', async () => {
        const start = heldStart((count) => ignored(count, OTHER_COHORT));
        const browser = openBrowser({ answer: start.answer });

        store(browser, { ms: { colors: 20_000 } });

        const { play, clock, count } = await openPlay({ browser });

        await play(12_000);
        assert.equal(storedMs(browser), 30_000);
        await start.release();
        assert.equal(storedMs(browser), 0);
        assert.equal(browser.localStorage.json('home-cards-active').cohort, OTHER_COHORT);

        browser.answer = (length) => accepted(length, OTHER_COHORT);
        await clock.advance(59_999);
        assert.equal(count('played_60s'), 0);
        await clock.advance(1);
        assert.equal(count('played_60s'), 1);
    });

    it('takes the cohort from the minute itself when the answer to the start was lost, and says it once', async () => {
        const { browser, game, play, clock, count } = await openPlay({ answer: (length, { names }) => (names[0] === 'round_started' ? offline() : accepted(length)) });

        await play(60_000);
        assert.deepEqual(browser.names(), ['round_started', 'round_started', 'played_60s']);
        assert.equal(browser.localStorage.json('home-cards-active').cohort, COHORT);

        await clock.advance(100_000);
        game.finish();
        await play(100_000);
        assert.equal(count('played_60s'), 1);
    });

    it('keeps only the time of the new day when the cohort comes after midnight', async () => {
        const start = heldStart((count) => accepted(count));
        const { browser, game, play, clock, count } = await openPlay({ at: BEFORE_MIDNIGHT, answer: start.answer });

        await play(39_000);
        game.pause();
        await clock.advance(2_000);
        game.resume();
        await clock.advance(12_000);
        await start.release();
        await clock.advance(5_000);
        assert.deepEqual(browser.localStorage.json('home-cards-active'), { day: '20261225', cohort: COHORT, ms: { colors: 17_000 }, sent: {} });

        await clock.advance(42_999);
        assert.equal(count('played_60s'), 0);
        await clock.advance(1);
        assert.equal(count('played_60s'), 1);
    });

    for (const late of [2_000, 7_000]) {
        it(`keeps the round whose own start brought the cohort, ${late / 1_000} seconds later`, async () => {
            const answers = [];
            const { browser, play, clock, count } = await openPlay({ answer: (length) => new Promise((resolve) => { answers.push(() => resolve(accepted(length))); }) });

            await play(late);
            answers[0]();
            await clock.advance(60_000 - late - 1);
            assert.equal(browser.localStorage.json('home-cards-active').cohort, COHORT);
            assert.equal(count('played_60s'), 0);
            await clock.advance(1);
            assert.equal(count('played_60s'), 1);
        });
    }

    it('drops the time of a round whose start was ignored', async () => {
        const browser = openBrowser();
        const answers = [];

        browser.answer = (length) => new Promise((resolve) => { answers.push(() => resolve(ignored(length))); });
        browser.localStorage.setItem('home-cards-active', JSON.stringify({ day: '20261224', cohort: COHORT, ms: {}, sent: {} }));

        const { play, clock, count } = await openPlay({ browser });

        await play(2_000);
        answers[0]();
        await clock.advance(59_999);
        assert.equal(count('played_60s'), 0);
        await clock.advance(1);
        assert.equal(count('played_60s'), 1);
    });

    it('starts the day again when the goal is ignored, and may reach it once more', async () => {
        let answer = (count) => ignored(count);
        const { browser, play, clock, count } = await openPlay({ answer: (length) => answer(length) });

        await play(60_000);
        assert.equal(count('played_60s'), 1);
        assert.deepEqual(browser.localStorage.json('home-cards-active').sent, {});

        answer = accepted;
        await clock.advance(59_999);
        assert.equal(count('played_60s'), 1);
        await clock.advance(1);
        assert.equal(count('played_60s'), 2);
        await clock.advance(200_000);
        assert.equal(count('played_60s'), 2);
    });

    for (const [label, from, to] of [['another', COHORT, OTHER_COHORT], ['no', COHORT, null], ['the first', null, COHORT]]) {
        it(`starts the day again when an answer names ${label} cohort`, async () => {
            const browser = openBrowser({ answer: (length) => reply(200, { accepted: length, ignored: 0, refused: 0, cohort: to }) });

            browser.localStorage.setItem('home-cards-active', JSON.stringify({ day: '20261224', cohort: from, ms: { colors: 59_000 }, sent: {} }));

            const { play, clock, count } = await openPlay({ browser });

            await play(59_999);
            assert.equal(count('played_60s'), 0);
            assert.equal(browser.localStorage.json('home-cards-active').cohort, to);
            await clock.advance(1);
            assert.equal(count('played_60s'), 1);
        });
    }

    it('goes on with the stored time under the same cohort and after no answer', async () => {
        for (const answer of [(count) => accepted(count), () => reply(503, {})]) {
            const browser = openBrowser({ answer });

            browser.localStorage.setItem('home-cards-active', JSON.stringify({ day: '20261224', cohort: COHORT, ms: { colors: 50_000 }, sent: {} }));

            const { play } = await openPlay({ browser });

            await play(10_000);
            assert.equal(browser.localStorage.json('home-cards-active').sent.colors, true);
        }
    });

    it('does not say again what the day already has', async () => {
        const browser = openBrowser();

        browser.localStorage.setItem('home-cards-active', JSON.stringify({ day: '20261224', cohort: COHORT, ms: { colors: 70_000 }, sent: { colors: true } }));

        const { play, count } = await openPlay({ browser, card: true });

        await play(60_000);
        assert.deepEqual([count('played_60s'), count('card_played_60s')], [0, 1]);
    });

    it('does not lend a card the time played before it', async () => {
        const browser = openBrowser();
        const search = await openPlay({ browser });

        await search.play(40_000);
        await search.page.leave();

        const visit = await openPlay({ browser, card: true });

        await visit.play(25_000);
        assert.deepEqual([visit.count('played_60s'), visit.count('card_played_60s')], [1, 0]);
        await visit.clock.advance(35_000);
        assert.deepEqual([visit.count('played_60s'), visit.count('card_played_60s')], [1, 1]);
    });

    it('adds up two tabs of one game', async () => {
        const browser = openBrowser();
        const first = await openPlay({ browser });
        const second = await openPlay({ browser });

        first.game.start();
        second.game.start();
        await browser.clock.advance(25_000);
        assert.equal(browser.localStorage.json('home-cards-active').ms.colors, 50_000);
        assert.equal(first.count('played_60s'), 0);
        await browser.clock.advance(10_000);
        assert.equal(first.count('played_60s'), 1);
    });
});

describe('home cards play: the visit', () => {
    const homeCard = { context: CONTEXT, ...CARD, activeMs: 0, sent: false };

    it('moves the entry into the state of the page and leaves the rest of it and the address alone', async () => {
        const { page, tab } = await openPlay({ card: true, state: { scroll: 120 } });

        assert.equal(tab.sessionStorage.getItem('home-card-visit'), null);
        assert.deepEqual(page.history.state, { scroll: 120, homeCard });
        assert.deepEqual(page.history.addresses, [undefined]);
    });

    for (const [label, entry, arrives] of [
        ['60 seconds old', (now) => ({ at: now - 60_000 }), true],
        ['older than 60 seconds', (now) => ({ at: now - 60_001 }), false],
        ['for another path', () => ({ path: '/uz/games/memory' }), false],
        ['without a time', () => ({ at: undefined }), false],
    ]) {
        it(`${arrives ? 'takes' : 'throws away'} an entry ${label}`, async () => {
            const browser = openBrowser();
            const { tab, page, play } = await openPlay({ browser, card: true, entry: entry(browser.clock.now()) });

            await play(1_000);

            assert.equal(tab.sessionStorage.getItem('home-card-visit'), null);
            assert.deepEqual(browser.names(), arrives ? ['arrived', 'round_started'] : ['round_started']);
            assert.equal('visit' in browser.sent('round_started')[0], arrives);
            assert.equal(Boolean(page.history.state?.homeCard), arrives);
        });
    }

    it('lives through a reload with its seconds and arrives once', async () => {
        const first = await openPlay({ card: true });

        await first.play(33_000);

        const second = await first.reload();

        assert.equal(second.page.history.state.homeCard.activeMs, 33_000);
        await second.play(26_999);
        assert.equal(second.count('card_played_60s'), 0);
        await second.clock.advance(1);
        assert.deepEqual([second.count('arrived'), second.count('played_60s'), second.count('card_played_60s')], [1, 1, 1]);
        assert.deepEqual(second.browser.sent('round_started').map(({ visit }) => visit), [VISIT, VISIT]);

        const third = await second.reload();

        await third.play(70_000);
        assert.equal(third.count('card_played_60s'), 1);
    });

    it('saves the seconds every 5 seconds', async () => {
        const { browser, page, play, clock } = await openPlay({ card: true });

        await play(4_999);
        assert.equal(page.history.state.homeCard.activeMs, 0);
        await clock.advance(1);
        assert.equal(page.history.state.homeCard.activeMs, 5_000);
        assert.equal(browser.localStorage.json('home-cards-active').ms.colors, 5_000);
    });

    it('is not taken over by a new opening of the same address', async () => {
        const first = await openPlay({ card: true });

        await first.play(30_000);

        const next = await first.reload({ navigation: 'navigate' });

        await next.play(1_000);
        assert.equal('visit' in next.browser.sent('round_started')[1], false);
        assert.equal(next.browser.requests.at(-1).body.context, null);
        assert.equal(next.page.history.state.homeCard, null);
    });
});

describe('home cards play: sending', () => {
    it('keeps the order, one request at a time, and groups what waited', async () => {
        const answers = [];
        const { browser, game } = await openPlay({ card: true, answer: (count) => new Promise((resolve) => { answers.push(() => resolve(accepted(count))); }) });

        for (let round = 0; round < 12; round += 1) {
            game.start();
            await settle();
            game.finish();
            await settle();
        }

        assert.deepEqual(browser.names(), ['arrived']);
        answers.shift()();
        await settle();
        assert.equal(browser.requests.length, 2);
        assert.equal(browser.requests[1].names.length, 20);
        answers.shift()();
        await settle();
        assert.equal(browser.requests[2].names.length, 4);
        assert.deepEqual(browser.requests.slice(1).flatMap(({ names }) => names), Array.from({ length: 24 }, (_, index) => (index % 2 ? 'finished' : 'round_started')));
    });

    it('gives played_60s a request of its own', async () => {
        const answers = [];
        const { browser, game, play } = await openPlay({ card: true, answer: (count) => new Promise((resolve) => { answers.push(() => resolve(accepted(count))); }) });

        await play(60_000);
        game.finish();
        await settle();

        for (let index = 0; index < 4; index += 1) {
            answers[index]?.();
            await settle();
        }

        assert.deepEqual(browser.names(), ['arrived', 'round_started', 'played_60s', 'card_played_60s+finished']);
    });

    it('does not wait for an answer when the page is hidden or left', async () => {
        for (const go of [(page) => page.hide(), (page) => page.dispatchWindow('pagehide', { persisted: false })]) {
            const { browser, page, play } = await openPlay({ card: true, answer: () => new Promise(() => {}) });

            await play(60_000);
            assert.deepEqual(browser.names(), ['arrived']);
            await go(page);
            assert.deepEqual(browser.names(), ['arrived', 'round_started', 'played_60s', 'card_played_60s']);
        }
    });

    for (const [label, failure, attempts] of [
        ['429', () => reply(429, {}), 2],
        ['503', () => reply(503, {}), 2],
        ['no network', offline, 2],
        ['422', () => reply(422, { accepted: 0, ignored: 0, refused: 1, cohort: null }), 1],
        ['404', () => reply(404, {}), 1],
        ['a page that is not JSON', () => reply(200), 1],
    ]) {
        it(`goes on after ${label} in the same order, ${attempts} time(s) each`, async () => {
            const { browser, game, clock } = await openPlay({ card: true, answer: failure });

            game.start();
            await clock.advance(20_000);
            game.finish();
            await clock.advance(20_000);

            const expected = ['arrived', 'round_started', 'finished'].flatMap((name) => Array(attempts).fill(name));

            assert.deepEqual(browser.names(), expected);
            assert.deepEqual(browser.beacons, []);
        });
    }
});

describe('home cards play: a round left open', () => {
    it('is over after 48 hours, also for its end', async () => {
        for (const wake of [({ game }) => game.resume(), ({ page }) => page.show(), ({ page }) => page.dispatchWindow('pageshow', { persisted: true }), () => {}]) {
            const opened = await openPlay();

            await opened.play(1_000);
            opened.game.pause();
            await opened.page.hide();
            opened.clock.sleep(48 * HOUR_MS);
            await wake(opened);
            opened.game.finish({ roundMs: 60_000 });
            await opened.clock.advance(120_000);

            assert.deepEqual(opened.browser.names(), ['round_started']);
        }
    });

    it('counts up to 48 hours', async () => {
        const { browser, game, play, clock } = await openPlay();

        await play(1_000);
        game.pause();
        clock.sleep(48 * HOUR_MS - 1_000);
        game.finish();
        await settle();

        assert.deepEqual(browser.names(), ['round_started', 'finished']);
    });
});

describe('home cards play: nothing reaches the game', () => {
    const playThrough = async ({ page, game, clock }) => {
        for (const call of [() => game.start(), () => game.pause(), () => game.resume(), () => game.finish({ roundMs: 60_000 }), () => game.start(), () => game.stop(), () => game.finish()]) {
            assert.equal(call(), undefined);
            await clock.advance(30_000);
        }

        await page.hide();
        await page.show();
    };

    it('with storage blocked: the game plays and its totals live for the page', async () => {
        const opened = await openPlay({ blocked: true });

        await opened.play(30_000);
        opened.game.finish();
        await opened.play(30_000);
        assert.deepEqual(opened.browser.names(), ['round_started', 'finished', 'round_started', 'played_60s']);
        await playThrough(opened);
    });

    it('with a history that refuses to be written', async () => {
        const opened = await openPlay({ card: true });

        opened.page.history.replaceState = () => {
            throw new DOMException('Too many calls', 'SecurityError');
        };
        await opened.play(60_000);
        assert.deepEqual([opened.count('played_60s'), opened.count('card_played_60s')], [1, 1]);
        await playThrough(opened);
    });

    it('with no random numbers, no clock and a script that is not JSON', async () => {
        const noRandom = await openPlay({ globals: { crypto: undefined } });

        await playThrough(noRandom);
        assert.deepEqual(noRandom.browser.requests, []);

        const noClock = await openPlay({ globals: { performance: undefined } });

        await playThrough(noClock);

        const broken = await openPlay({ boot: '{broken' });

        await playThrough(broken);
        assert.deepEqual(broken.browser.requests, []);
    });

    for (const [label, answer] of [['no network', offline], ['503', () => reply(503, {})], ['an answer that never comes', () => new Promise(() => {})]]) {
        it(`with ${label}`, async () => {
            await playThrough(await openPlay({ card: true, answer }));
        });
    }
});
