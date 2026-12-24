import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { COHORT, CONTEXT, EVENTS_URL, ID, accepted, offline, openBrowser, reply } from './support/home-cards-page.mjs';

const LIBRARY = 'resources/js/lib/home-cards-events.js';
const OTHER_COHORT = 'home-cards-2026-12|20261225';

function openLibrary(options) {
    const browser = openBrowser(options);
    const tab = browser.openTab();
    const page = tab.open();

    return { browser, tab, library: page.load(LIBRARY) };
}

async function send(browser, library, ms = 10_000) {
    let answer;
    const sending = library.sendEvents(EVENTS_URL, CONTEXT, [{ event: 'exposed' }]).then((value) => {
        answer = value;
    });

    await browser.clock.advance(ms);
    await sending;

    return answer === null ? null : { ...answer };
}

describe('home card events: one message', () => {
    it('is a keepalive JSON request of the page itself, never a beacon', async () => {
        const { browser, library } = openLibrary();

        await send(browser, library);

        const [{ options, body }] = browser.requests;

        assert.equal(browser.requests.length, 1);
        assert.deepEqual({ ...options, headers: { ...options.headers } }, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ context: CONTEXT, events: [{ event: 'exposed' }] }),
        });
        assert.deepEqual(body, { context: CONTEXT, events: [{ event: 'exposed' }] });
        assert.deepEqual(browser.beacons, []);
    });

    for (const [label, failure] of [
        ['429', () => reply(429, { message: 'Too Many Attempts.' })],
        ['500', () => reply(500, {})],
        ['503', () => reply(503, { success: false })],
        ['no network', offline],
    ]) {
        it(`is sent once more, unchanged, 3 seconds after ${label}`, async () => {
            const { browser, library } = openLibrary({ answer: (count) => (browser.requests.length === 1 ? failure() : accepted(count)) });

            const answer = await send(browser, library);

            assert.deepEqual(browser.requests.map(({ at }) => at), [0, 3000]);
            assert.equal(browser.requests[1].options.body, browser.requests[0].options.body);
            assert.equal(browser.requests[1].options.keepalive, true);
            assert.deepEqual(answer, { accepted: 1, ignored: 0, refused: 0, cohort: COHORT });
        });

        it(`is given up quietly after a second ${label}`, async () => {
            const { browser, library } = openLibrary({ answer: failure });

            assert.equal(await send(browser, library, 60_000), null);
            assert.equal(browser.requests.length, 2);
        });
    }

    it('is not repeated after 422, and its answer still names the cohort', async () => {
        const { browser, library } = openLibrary({ answer: () => reply(422, { accepted: 0, ignored: 0, refused: 1, cohort: COHORT }) });

        assert.deepEqual(await send(browser, library), { accepted: 0, ignored: 0, refused: 1, cohort: COHORT });
        assert.equal(browser.requests.length, 1);
    });

    for (const [label, answer] of [
        ['a malformed body', () => reply(422, { message: 'The events field is required.' })],
        ['a switched-off experiment', () => reply(404, { message: '' })],
        ['a page that is not JSON', () => reply(200)],
    ]) {
        it(`has no answer after ${label} and is not repeated`, async () => {
            const { browser, library } = openLibrary({ answer });

            assert.equal(await send(browser, library), null);
            assert.equal(browser.requests.length, 1);
        });
    }
});

describe('home card events: days, ids and the visit entry', () => {
    it('takes the day in Tashkent, five hours ahead of UTC', () => {
        const { library } = openLibrary();

        assert.equal(library.tashkentDay(Date.UTC(2026, 11, 24, 18, 59, 59, 999)), '20261224');
        assert.equal(library.tashkentDay(Date.UTC(2026, 11, 24, 19)), '20261225');
        assert.equal(library.tashkentDay(Date.UTC(2026, 11, 31, 19)), '20270101');
        assert.equal(library.tashkentDay(), '20261224');
    });

    it('steps over the end of a month and a year', () => {
        const { library } = openLibrary();

        assert.equal(library.nextDay('20261224'), '20261225');
        assert.equal(library.nextDay('20261231'), '20270101');
        assert.equal(library.nextDay('20280228'), '20280229');
        assert.equal(library.nextDay('20270228'), '20270301');
    });

    it('makes ids of 32 lower-case hex digits, each time another', () => {
        const { library } = openLibrary();
        const ids = Array.from({ length: 50 }, () => library.randomId());

        ids.forEach((id) => assert.match(id, ID));
        assert.equal(new Set(ids).size, 50);
    });

    it('hands the visit entry out once, and a broken one as nothing', () => {
        const { tab, library } = openLibrary();

        tab.sessionStorage.setItem('home-card-visit', JSON.stringify({ slot: 3 }));
        assert.deepEqual({ ...library.takeVisit() }, { slot: 3 });
        assert.equal(tab.sessionStorage.getItem('home-card-visit'), null);
        assert.equal(library.takeVisit(), null);

        tab.sessionStorage.setItem('home-card-visit', '{broken');
        assert.equal(library.takeVisit(), null);
        assert.equal(tab.sessionStorage.getItem('home-card-visit'), null);

        tab.sessionStorage.blocked = true;
        assert.equal(library.takeVisit(), null);
    });
});

describe('home card events: the totals of the day', () => {
    const stored = (browser) => browser.localStorage.json('home-cards-active');

    it('are kept for each game with their day and cohort', () => {
        const { browser, library } = openLibrary();

        library.adoptCohort({ cohort: COHORT });
        library.addActive('colors', 20_000);
        library.addActive('colors', 5_000);
        library.addActive('jeopardy', 7_000);
        library.setActiveSent('jeopardy');

        assert.deepEqual(stored(browser), {
            day: '20261224',
            cohort: COHORT,
            ms: { colors: 25_000, jeopardy: 7_000 },
            sent: { jeopardy: true },
        });
        assert.deepEqual({ ...library.activeTotal('colors') }, { ms: 25_000, sent: false });
        assert.deepEqual({ ...library.activeTotal('jeopardy') }, { ms: 7_000, sent: true });

        library.clearActive('jeopardy');
        assert.deepEqual({ ...library.activeTotal('jeopardy') }, { ms: 0, sent: false });
        assert.deepEqual({ ...library.activeTotal('colors') }, { ms: 25_000, sent: false });
    });

    it('start from zero on the next Tashkent day and stay in the cohort', async () => {
        const { browser, library } = openLibrary({ at: Date.UTC(2026, 11, 24, 18, 59) });

        library.adoptCohort({ cohort: COHORT });
        library.addActive('colors', 59_000);
        library.setActiveSent('colors');
        await browser.clock.advance(59_000);
        assert.deepEqual({ ...library.activeTotal('colors') }, { ms: 59_000, sent: true });

        await browser.clock.advance(1_000);
        assert.deepEqual({ ...library.activeTotal('colors') }, { ms: 0, sent: false });
        library.addActive('colors', 1_000);
        assert.deepEqual(stored(browser), { day: '20261225', cohort: COHORT, ms: { colors: 1_000 }, sent: {} });
    });

    it('start from zero under another cohort and under none, and not under the same or no answer', () => {
        const { browser, library } = openLibrary();

        for (const [answer, isNew] of [
            [{ cohort: COHORT }, true],
            [{ cohort: COHORT }, false],
            [null, false],
            [{ cohort: OTHER_COHORT }, true],
            [{ cohort: null }, true],
            [{ cohort: null }, false],
        ]) {
            library.addActive('colors', 40_000);
            library.setActiveSent('colors');

            assert.equal(library.adoptCohort(answer), isNew, JSON.stringify(answer));
            assert.equal(library.activeTotal('colors').sent, !isNew, JSON.stringify(answer));

            if (isNew) assert.deepEqual(stored(browser), { day: '20261224', cohort: answer.cohort, ms: {}, sent: {} });
        }
    });

    it('live for the page alone when storage is blocked, and are read back from no broken value', () => {
        const { browser, tab, library } = openLibrary();

        browser.localStorage.setItem('home-cards-active', '{broken');
        assert.deepEqual({ ...library.activeTotal('colors') }, { ms: 0, sent: false });

        browser.localStorage.blocked = true;
        library.addActive('colors', 30_000);
        library.addActive('colors', 10_000);
        assert.deepEqual({ ...library.activeTotal('colors') }, { ms: 40_000, sent: false });
        assert.deepEqual({ ...tab.open().load(LIBRARY).activeTotal('colors') }, { ms: 0, sent: false });
    });
});
