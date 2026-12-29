import fs from 'node:fs';
import { expect, test } from '@playwright/test';
import { barabanBand, coveredControls, scrollEveryScrollerToEnd } from './clearance-probes.js';

const CONSENT_KEY = 'edugames:cookie-consent';

const DEFAULT_PAGES = {
    'true-false': '/uz/games/true-false/00c30f4d-97e3-4886-8138-f9d2c1bd6044',
    'tug-of-war': '/uz/games/tug-of-war/0e9250ad-5b92-4c19-93fa-771be88da8cc',
    'online-quiz': '/uz/games/online-quiz/live',
    grouping: '/uz/games/grouping/2c33cba3-7c68-5d0a-9d00-57096e14c040',
    jeopardy: '/uz/games/jeopardy/01753674-2140-4f2b-b099-30c25fc51fd6',
    'match-pairs': '/uz/games/match-pairs/0e9250ad-5b92-4c19-93fa-771be88da8cc',
    tickets: '/uz/games/tickets/0e9250ad-5b92-4c19-93fa-771be88da8cc',
    baraban: '/uz/games/baraban/0e9250ad-5b92-4c19-93fa-771be88da8cc',
};

const PAGES = process.env.PLAY_VIEW_CONTROLS_PAGES
    ? { ...DEFAULT_PAGES, ...JSON.parse(fs.readFileSync(process.env.PLAY_VIEW_CONTROLS_PAGES, 'utf8')) }
    : DEFAULT_PAGES;

const FIXED_SURFACES = {
    'true-false': '.question-card[data-index="0"]',
    jeopardy: '.zk-board',
    grouping: '.gg-deck',
};

const NARROW_SURFACES = { grouping: '.gg-boards' };

const DOCUMENT_SURFACES = ['online-quiz', 'match-pairs', 'tickets'];

async function open(page, slug, { consent = true } = {}) {
    if (consent) {
        await page.addInitScript((key) => {
            window.localStorage.setItem(key, JSON.stringify({
                version: '9999-12-31',
                analytics: true,
                decidedAt: new Date(0).toISOString(),
            }));
        }, CONSENT_KEY);
    }

    await page.goto(PAGES[slug], { waitUntil: 'load' });
    await page.waitForFunction(() => document.querySelector('.view-controls') !== null);
    await page.waitForTimeout(1200);
}

for (const [slug, surface] of Object.entries(FIXED_SURFACES)) {
    test(`T4: ${slug} keeps every control clear of the view-controls cluster`, async ({ page }) => {
        await open(page, slug);
        expect(await page.evaluate(coveredControls)).toEqual([]);

        await scrollEveryScrollerToEnd(page);
        expect(await page.evaluate(coveredControls)).toEqual([]);
    });

    test(`D15: ${slug} reserves the cluster band once, with the consent banner shown`, async ({ page }) => {
        await open(page, slug, { consent: false });
        await expect(page.locator('#cookieConsentBanner')).toBeVisible();

        const narrow = page.viewportSize().width < 640 ? NARROW_SURFACES[slug] : undefined;
        const geometry = await page.evaluate((selector) => {
            const cluster = document.querySelector('.view-controls').getBoundingClientRect();
            const banner = document.querySelector('#cookieConsentBanner .edugames-cookie-consent__card').getBoundingClientRect();
            const board = document.querySelector(selector).getBoundingClientRect();

            return { clusterTop: cluster.top, clusterBottom: cluster.bottom, bannerTop: banner.top, boardBottom: board.bottom };
        }, narrow ?? surface);

        expect(geometry.clusterBottom).toBeLessThanOrEqual(geometry.bannerTop);
        expect(geometry.clusterTop - geometry.boardBottom).toBeGreaterThanOrEqual(0);
        expect(geometry.clusterTop - geometry.boardBottom).toBeLessThanOrEqual(32);
        expect(await page.evaluate(coveredControls)).toEqual([]);
    });
}

test('T4: true-false answer buttons are fully tappable', async ({ page }) => {
    await open(page, 'true-false');

    for (const id of ['noBtn', 'yesBtn']) {
        const free = await page.evaluate((buttonId) => {
            const button = document.getElementById(buttonId);
            const rect = button.getBoundingClientRect();
            const points = [];

            const samples = [[0.06, 0.5], [0.94, 0.5], [0.5, 0.06], [0.5, 0.94], [0.25, 0.2], [0.75, 0.2], [0.25, 0.8], [0.75, 0.8], [0.5, 0.5]];

            for (const [fx, fy] of samples) {
                const hit = document.elementFromPoint(rect.left + rect.width * fx, rect.top + rect.height * fy);
                points.push(Boolean(hit && button.contains(hit)));
            }

            return points;
        }, id);

        expect(free).toEqual(Array(9).fill(true));
        await page.locator(`#${id}`).tap({ trial: true });
    }
});

test('D15: tug-of-war keeps the setup modal clear of the visible cluster', async ({ page }) => {
    await open(page, 'tug-of-war');
    await expect(page.locator('body')).toHaveClass(/tug-modal-open/);
    await expect(page.locator('.view-controls')).toBeVisible();
    expect(await page.evaluate(coveredControls)).toEqual([]);
    await scrollEveryScrollerToEnd(page);
    expect(await page.evaluate(coveredControls)).toEqual([]);

    await page.locator('#setupNextBtn').tap();
    await expect(page.locator('#setupBackBtn')).toBeEnabled();
    await page.locator('#setupBackBtn').tap({ trial: true });
    expect(await page.evaluate(coveredControls)).toEqual([]);

    const width = page.viewportSize().width;
    await page.locator('#teamLeftName').tap();
    await page.setViewportSize({ width, height: 420 });
    await page.waitForTimeout(300);
    await expect(page.locator('.view-controls')).toBeVisible();
    expect(await page.evaluate(coveredControls)).toEqual([]);

    await page.locator('#teamRightName').tap();
    await page.waitForTimeout(300);
    await expect(page.locator('#teamRightName')).toBeInViewport({ ratio: 0.99 });
    expect(await page.evaluate(coveredControls)).toEqual([]);
    await scrollEveryScrollerToEnd(page);
    expect(await page.evaluate(coveredControls)).toEqual([]);
});

test('D15: tug-of-war keeps the setup modal clear of the cluster above the consent banner', async ({ page }) => {
    await open(page, 'tug-of-war', { consent: false });
    await expect(page.locator('#cookieConsentBanner')).toBeVisible();
    await expect(page.locator('.view-controls')).toBeVisible();
    expect(await page.evaluate(coveredControls)).toEqual([]);
    await scrollEveryScrollerToEnd(page);
    expect(await page.evaluate(coveredControls)).toEqual([]);
});

for (const slug of DOCUMENT_SURFACES) {
    test(`T4: ${slug} lets the last controls scroll clear of the cluster`, async ({ page }) => {
        await open(page, slug);
        await scrollEveryScrollerToEnd(page);
        expect(await page.evaluate(coveredControls)).toEqual([]);
    });
}

for (const consent of [true, false]) {
    const state = consent ? 'without' : 'with';

    test(`D15: baraban reserves the cluster band ${state} the consent banner`, async ({ page }) => {
        await open(page, 'baraban', { consent });
        await expect(page.locator('#cookieConsentBanner')).toBeVisible({ visible: !consent });
        await expect(page.locator('.view-controls')).toBeVisible();
        expect(await page.evaluate(coveredControls)).toEqual([]);

        const band = await barabanBand(page);

        if (!consent) {
            expect(band.clusterBottom).toBeLessThanOrEqual(band.bannerTop);

            const reserve = () => page.locator('#barabanShell').evaluate((node) => getComputedStyle(node).paddingBottom);
            const loaded = await reserve();
            await page.locator('#rosterManageBtn').tap();
            await expect(page.locator('#cookieConsentBanner')).toBeHidden();
            expect(await reserve()).toBe(loaded);
            await page.locator('#closeRosterModalBtn').tap();
            await expect(page.locator('#cookieConsentBanner')).toBeVisible();
            expect(await reserve()).toBe(loaded);
        }

        expect(band.clusterTop - band.contentBottom).toBeGreaterThanOrEqual(0);
        expect(band.clusterTop - band.contentBottom).toBeLessThanOrEqual(32);

        await scrollEveryScrollerToEnd(page);
        expect(await page.evaluate(coveredControls)).toEqual([]);

        await page.setViewportSize({ width: page.viewportSize().width, height: 560 });
        await page.waitForTimeout(400);
        await scrollEveryScrollerToEnd(page);
        expect(await page.evaluate(coveredControls)).toEqual([]);
    });
}

test('T6c: jeopardy team cards share the strip equally', async ({ page }) => {
    await open(page, 'jeopardy');

    const cards = await page.locator('.zk-team-card').evaluateAll((nodes) => nodes.map((node) => ({
        width: node.getBoundingClientRect().width,
        overflow: node.scrollWidth - node.clientWidth,
    })));

    expect(cards.length).toBeGreaterThanOrEqual(2);
    const strip = await page.locator('.zk-team-list-stage').evaluate((node) => node.scrollWidth <= node.clientWidth);

    if (strip) {
        expect(Math.max(...cards.map((card) => card.width)) - Math.min(...cards.map((card) => card.width))).toBeLessThanOrEqual(1);
    }

    for (const card of cards) {
        expect(card.overflow).toBeLessThanOrEqual(0);
    }
});
