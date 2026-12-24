import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { COHORT, CONTEXT, EVENTS_URL, ID, NOON, accepted, offline, openBrowser, reply, settle } from './support/home-cards-page.mjs';

const HOME = 'resources/js/home-cards.js';
const PATHS = Array.from({ length: 12 }, (_, index) => (index === 4 ? '/uz/games/colors' : `/uz/games/tug-of-war/demo-${index + 1}`));
const DAY_MS = 24 * 60 * 60 * 1000;

function cardLink(slot) {
    const listeners = [];

    return {
        dataset: { homeCardSlot: String(slot) },
        href: `https://edugames.uz${PATHS[slot - 1]}?from=home#top`,
        addEventListener: (type, listener) => type === 'click' && listeners.push(listener),
        press(keys) {
            const event = { ctrlKey: false, metaKey: false, shiftKey: false, prevented: false, preventDefault: () => { event.prevented = true; }, ...keys };

            listeners.forEach((listener) => listener(event));

            return event;
        },
    };
}

async function openHome({ at, answer, day = '20261224', measured = true, leftOver = null, blocked = false } = {}) {
    const browser = openBrowser({ at, answer });
    const tab = browser.openTab();
    const links = PATHS.map((_, index) => cardLink(index + 1));

    if (leftOver !== null) tab.sessionStorage.setItem('home-card-visit', leftOver);
    tab.sessionStorage.blocked = blocked;

    const page = tab.open({
        path: '/uz',
        section: measured
            ? {
                dataset: { homeCards: CONTEXT, homeCardsDay: day, homeCardsUrl: EVENTS_URL },
                querySelectorAll: (selector) => (selector === '[data-home-card-slot]' ? links : []),
            }
            : null,
    });

    page.load(HOME);
    await settle();

    const observer = page.observers[0];

    return {
        browser,
        page,
        observer,
        entry: () => tab.sessionStorage.json('home-card-visit'),
        async scroll(...entries) {
            observer.callback(entries.map(([slot, ratio]) => ({ isIntersecting: true, intersectionRatio: ratio, target: links[slot - 1] })));
            await settle();
        },
        async press(slot, keys) {
            const event = links[slot - 1].press(keys);

            await settle();

            return event;
        },
    };
}

const slotsSeen = (browser) => browser.sent('seen').map(({ slots }) => slots);

describe('home cards: what was on the screen', () => {
    it('does nothing on a page without the section', async () => {
        const { browser, page } = await openHome({ measured: false, leftOver: '{"slot":1}' });

        assert.equal(page.observers.length, 0);
        assert.deepEqual(browser.requests, []);
    });

    it('says exposed once, when a card first touches the screen', async () => {
        const { browser, observer, scroll } = await openHome();

        assert.equal(observer.targets.size, 12);
        observer.callback([{ isIntersecting: false, intersectionRatio: 0, target: { dataset: { homeCardSlot: '1' } } }]);
        await browser.clock.advance(10_000);
        assert.deepEqual(browser.requests, []);

        await scroll([1, 0], [2, 0]);
        await scroll([3, 0.1]);
        await browser.clock.advance(10_000);

        assert.deepEqual(browser.requests.map(({ body }) => body), [{ context: CONTEXT, events: [{ event: 'exposed' }] }]);
    });

    it('collects the cards that were half on screen and sends them every 2 seconds, each once', async () => {
        const { browser, observer, scroll } = await openHome();

        assert.deepEqual([...observer.options.threshold], [0, 0.5]);
        await scroll([1, 0.5], [2, 0.49]);
        await browser.clock.advance(1_000);
        await scroll([2, 0.8]);
        await browser.clock.advance(999);
        assert.deepEqual(slotsSeen(browser), []);

        await browser.clock.advance(1);
        assert.deepEqual(browser.requests.at(-1).body, { context: CONTEXT, events: [{ event: 'seen', slots: [1, 2] }] });

        await scroll([1, 1], [2, 1], [3, 1]);
        await browser.clock.advance(2_000);
        assert.deepEqual(slotsSeen(browser), [[1, 2], [3]]);

        await browser.clock.advance(60_000);
        assert.deepEqual(browser.names(), ['exposed', 'seen', 'seen']);
    });

    for (const [label, happen] of [
        ['hidden', (page) => page.hide()],
        ['left', (page) => page.dispatchWindow('pagehide', { persisted: true })],
    ]) {
        it(`sends the collected cards at once when the page is ${label}`, async () => {
            const { browser, page, scroll } = await openHome();

            await scroll([1, 1], [2, 1]);
            await happen(page);
            assert.deepEqual(slotsSeen(browser), [[1, 2]]);
            assert.equal(browser.clock.monotonic(), 0);

            await browser.clock.advance(10_000);
            assert.deepEqual(slotsSeen(browser), [[1, 2]]);
        });
    }

    it('gives slot 12 to the visitor who scrolls to the end only', async () => {
        const stays = await openHome();
        const scrolls = await openHome();

        for (const home of [stays, scrolls]) await home.scroll([1, 1], [2, 1], [3, 1], [4, 1]);
        await scrolls.scroll([9, 1], [10, 1], [11, 1], [12, 1]);
        for (const home of [stays, scrolls]) await home.browser.clock.advance(2_000);

        assert.deepEqual(slotsSeen(stays.browser), [[1, 2, 3, 4]]);
        assert.deepEqual(slotsSeen(scrolls.browser), [[1, 2, 3, 4, 9, 10, 11, 12]]);
    });
});

describe('home cards: a click', () => {
    it('keeps the visit for the play page and tells the server the same one', async () => {
        const { browser, entry, scroll, press } = await openHome();

        await scroll([5, 1]);
        await browser.clock.advance(2_000);

        const event = await press(5);
        const visit = entry();

        assert.match(visit.visit, ID);
        assert.deepEqual(visit, { context: CONTEXT, path: '/uz/games/colors', at: NOON + 2_000, visit: visit.visit, slot: 5 });
        assert.deepEqual(browser.requests.at(-1).body, { context: CONTEXT, events: [{ event: 'click', slot: 5, visit: visit.visit }] });
        assert.equal(event.prevented, false);
    });

    it('carries exposed and seen, its own card with them, when it comes first', async () => {
        const { browser, scroll, press, entry } = await openHome();

        await press(5);
        assert.deepEqual(browser.requests.map(({ body }) => body), [{
            context: CONTEXT,
            events: [{ event: 'exposed' }, { event: 'seen', slots: [5] }, { event: 'click', slot: 5, visit: entry().visit }],
        }]);

        await scroll([5, 1], [6, 1]);
        await browser.clock.advance(2_000);
        assert.deepEqual(browser.names(), ['exposed+seen+click', 'seen']);
        assert.deepEqual(slotsSeen(browser), [[5], [6]]);
    });

    it('carries what is still collected, once', async () => {
        const { browser, scroll, press } = await openHome();

        await scroll([1, 1], [2, 1]);
        await browser.clock.advance(500);
        await press(2);
        await browser.clock.advance(10_000);

        assert.deepEqual(browser.names(), ['exposed', 'seen+click']);
        assert.deepEqual(slotsSeen(browser), [[1, 2]]);
    });

    it('carries again what was sent and never answered', async () => {
        let answer = offline;
        const { browser, scroll, press } = await openHome({ answer: (count) => answer(count) });

        await scroll([1, 1]);
        await browser.clock.advance(20_000);
        assert.deepEqual(browser.names(), ['exposed', 'seen', 'exposed', 'seen']);

        answer = accepted;
        await press(1);
        assert.equal(browser.names().at(-1), 'exposed+seen+click');
        await press(1);
        assert.equal(browser.names().at(-1), 'click');
    });

    for (const key of ['ctrlKey', 'metaKey', 'shiftKey']) {
        it(`with ${key} is told and keeps nothing for a play page`, async () => {
            const { browser, entry, press } = await openHome();

            const event = await press(5, { [key]: true });
            await press(5, { [key]: true });

            const clicks = browser.sent('click');

            assert.equal(entry(), null);
            assert.equal(event.prevented, false);
            assert.deepEqual(clicks.map(({ slot }) => slot), [5, 5]);
            assert.match(clicks[0].visit, ID);
            assert.notEqual(clicks[0].visit, clicks[1].visit);
        });
    }

    it('twice on one card is one opening until the page is shown again', async () => {
        const { browser, page, entry, press } = await openHome();
        const visits = () => browser.sent('click').map(({ visit }) => visit);

        await press(5);
        await press(5);
        await press(6);
        assert.equal(visits()[1], visits()[0]);
        assert.notEqual(visits()[2], visits()[0]);
        assert.equal(entry().visit, visits()[2]);

        await page.dispatchWindow('pageshow', { persisted: true });
        await press(5);
        assert.notEqual(visits()[3], visits()[0]);
        assert.equal(entry().visit, visits()[3]);
    });

    it('keeps nothing once the day after the context has passed in Tashkent', async () => {
        const lastMoment = Date.UTC(2026, 11, 25, 19) - 1;
        const { browser, entry, press } = await openHome({ at: lastMoment });

        await press(5);
        assert.equal(entry().at, lastMoment);

        await browser.clock.advance(1);
        await press(6);
        assert.equal(entry().slot, 5);

        const late = await openHome({ at: NOON + 2 * DAY_MS });
        const event = await late.press(5);

        assert.equal(late.entry(), null);
        assert.equal(event.prevented, false);
        assert.equal(late.browser.sent('click').length, 1);
    });
});

describe('home cards: what is left behind and what fails', () => {
    it('deletes a left-over entry when the page opens and when it comes back from the cache', async () => {
        const { page, entry, press } = await openHome({ leftOver: '{"slot":1}' });

        assert.equal(entry(), null);
        await press(5);
        assert.equal(entry().slot, 5);
        await page.dispatchWindow('pageshow', { persisted: true });
        assert.equal(entry(), null);
    });

    it('starts the totals of the day again under the cohort an answer names', async () => {
        const { browser, scroll } = await openHome();

        browser.localStorage.setItem('home-cards-active', JSON.stringify({ day: '20261224', cohort: null, ms: { colors: 50_000 }, sent: {} }));
        await scroll([1, 0]);

        assert.deepEqual(browser.localStorage.json('home-cards-active'), { day: '20261224', cohort: COHORT, ms: {}, sent: {} });
    });

    for (const [label, options] of [
        ['blocked storage', { blocked: true }],
        ['no network', { answer: offline }],
        ['503', { answer: () => reply(503, {}) }],
        ['429', { answer: () => reply(429, {}) }],
        ['422', { answer: () => reply(422, {}) }],
    ]) {
        it(`never stops a click for ${label}`, async () => {
            const { browser, scroll, press } = await openHome(options);

            await scroll([1, 1]);
            const event = await press(5);
            await browser.clock.advance(30_000);

            assert.equal(event.prevented, false);
            assert.equal(browser.sent('click')[0].slot, 5);
        });
    }
});
