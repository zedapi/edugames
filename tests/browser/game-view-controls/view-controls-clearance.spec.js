import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, playPage, read } from '../support/play-page.mjs';
import { barabanBand, coveredControls, scrollEveryScrollerToEnd } from './clearance-probes.js';

const ORIGIN = 'https://view-controls-harness.test';
const CONSENT_KEY = 'edugames:cookie-consent';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };

const barabanI18n = () => {
    const entries = {};

    for (const [, key, value] of read('lang/en/baraban.php').matchAll(/'([a-z0-9_]+)'\s*=>\s*'((?:\\'|[^'])*)'/g)) {
        entries[key] = value.replace(/\\'/g, "'");
    }

    return entries;
};

const PAGES = {
    '/true-false': () => playPage('true-false', `window.__TRUE_FALSE__ = ${JSON.stringify({
        locale: 'en',
        title: 'Harness set',
        questionCount: 3,
        questions: [1, 2, 3].map((id) => ({ id, type: 'text', content: `Statement ${id}`, caption: null })),
        checkUrl: `${ORIGIN}/check`,
        restartUrl: `${ORIGIN}/restart`,
        i18n: { answerTrue: 'True', answerFalse: 'False', questionAlt: 'Question', checkFailed: 'Could not check the answer.' },
        soundBase: `${ORIGIN}/sound`,
        homeUrl: `${ORIGIN}/`,
        hubUrl: `${ORIGIN}/hub`,
        setUrl: `${ORIGIN}/set`,
    })};`),
    '/baraban': () => playPage('baraban', `window.__BARABAN__ = ${JSON.stringify({
        locale: 'en',
        title: 'Harness set',
        questionsUrl: `${ORIGIN}/questions`,
        answerUrl: `${ORIGIN}/answer`,
        rostersIndexUrl: `${ORIGIN}/rosters`,
        rostersStoreUrl: `${ORIGIN}/rosters`,
        rosterUpdateUrlTemplate: `${ORIGIN}/rosters/__ROSTER__`,
        rosterDeleteUrlTemplate: `${ORIGIN}/rosters/__ROSTER__`,
        rosterDivideUrlTemplate: `${ORIGIN}/rosters/__ROSTER__/divide`,
        hubUrl: `${ORIGIN}/hub`,
        setUrl: `${ORIGIN}/set`,
        homeUrl: `${ORIGIN}/`,
        localeOptions: [],
        currentLocale: { code: 'en', label: 'English', flag: 'us', url: `${ORIGIN}/` },
        i18n: barabanI18n(),
    })};`),
};

const QUESTIONS = {
    success: true,
    answer_salt: 'harness-salt',
    questions: [1, 2, 3, 4].map((id) => ({
        id: `q${id}`,
        type: 'single_choice',
        prompt: `Prompt ${id}`,
        options: ['1', '2', '3', '4'].map((text) => ({ id: `q${id}-${text}`, text })),
        grade_token: `token-${id}`,
    })),
};

const serve = (route) => {
    const url = new URL(route.request().url());

    if (url.origin !== ORIGIN) {
        return route.abort();
    }

    if (PAGES[url.pathname]) {
        return route.fulfill({ status: 200, contentType: 'text/html', body: PAGES[url.pathname]() });
    }

    if (url.pathname === '/questions') {
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(QUESTIONS) });
    }

    if (url.pathname === '/rosters') {
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    }

    const file = url.pathname.startsWith('/build/')
        ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
        : path.join(ROOT, 'public', url.pathname);

    if (existsSync(file) && statSync(file).isFile()) {
        return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    }

    return route.fulfill({ status: 404, body: '' });
};

async function open(page, pathname, { consent = true } = {}) {
    await page.context().route('**/*', serve);

    if (consent) {
        await page.addInitScript((key) => {
            window.localStorage.setItem(key, JSON.stringify({ version: '9999-12-31', analytics: true, decidedAt: new Date(0).toISOString() }));
        }, CONSENT_KEY);
    }

    await page.goto(`${ORIGIN}${pathname}`);
    await expect(page.locator('.view-controls')).toBeVisible();
}

async function openTrueFalse(page, options) {
    await open(page, '/true-false', options);
    await expect(page.locator('#yesBtn')).toBeVisible();
    await page.waitForFunction(() => document.getAnimations().every((animation) => animation.playState !== 'running' || animation.effect?.getComputedTiming().iterations === Infinity));
}

for (const width of [320, 360, 390]) {
    test.describe(`${width}px touch`, () => {
        test.use({ viewport: { width, height: 800 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });

        test('T4: true-false keeps every control clear of the view-controls cluster', async ({ page }) => {
            await openTrueFalse(page);
            expect(await page.evaluate(coveredControls)).toEqual([]);

            await scrollEveryScrollerToEnd(page);
            expect(await page.evaluate(coveredControls)).toEqual([]);

            for (const id of ['noBtn', 'yesBtn']) {
                const free = await page.evaluate((buttonId) => {
                    const button = document.getElementById(buttonId);
                    const rect = button.getBoundingClientRect();
                    const samples = [[0.06, 0.5], [0.94, 0.5], [0.5, 0.06], [0.5, 0.94], [0.5, 0.5]];

                    return samples.map(([fx, fy]) => {
                        const hit = document.elementFromPoint(rect.left + rect.width * fx, rect.top + rect.height * fy);

                        return Boolean(hit && button.contains(hit));
                    });
                }, id);

                expect(free, id).toEqual(Array(5).fill(true));
            }
        });

        test('D15: true-false reserves the cluster band once, with the consent banner shown', async ({ page }) => {
            await openTrueFalse(page, { consent: false });
            await expect(page.locator('#cookieConsentBanner')).toBeVisible();

            const geometry = await page.evaluate(() => {
                const cluster = document.querySelector('.view-controls').getBoundingClientRect();
                const banner = document.querySelector('#cookieConsentBanner .edugames-cookie-consent__card').getBoundingClientRect();
                const board = Math.max(...[...document.querySelectorAll('.answer-btn')].map((button) => button.getBoundingClientRect().bottom));

                return { clusterTop: cluster.top, clusterBottom: cluster.bottom, bannerTop: banner.top, boardBottom: board };
            });

            expect(geometry.clusterBottom).toBeLessThanOrEqual(geometry.bannerTop);
            expect(geometry.clusterTop - geometry.boardBottom).toBeGreaterThanOrEqual(0);
            expect(geometry.clusterTop - geometry.boardBottom).toBeLessThanOrEqual(32);
            expect(await page.evaluate(coveredControls)).toEqual([]);
        });
    });
}

test.describe('baraban at 360px touch', () => {
    test.use({ viewport: { width: 360, height: 800 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });

    for (const consent of [true, false]) {
        test(`D15: baraban reserves the cluster band ${consent ? 'without' : 'with'} the consent banner`, async ({ page }) => {
            await open(page, '/baraban', { consent });
            await expect(page.locator('#spinButton')).toBeEnabled();
            await expect(page.locator('#cookieConsentBanner')).toBeVisible({ visible: !consent });
            expect(await page.evaluate(coveredControls)).toEqual([]);

            const band = await barabanBand(page);
            expect(band.clusterTop - band.contentBottom).toBeGreaterThanOrEqual(0);
            expect(band.clusterTop - band.contentBottom).toBeLessThanOrEqual(32);

            const toastBottom = await page.locator('.baraban-toast-stack').evaluate((node) => node.getBoundingClientRect().bottom);
            expect(toastBottom, 'toasts open above the cluster').toBeLessThanOrEqual(band.clusterTop);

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

            await scrollEveryScrollerToEnd(page);
            expect(await page.evaluate(coveredControls)).toEqual([]);
        });
    }
});

test.describe('baraban on a portrait tablet', () => {
    test.use({ viewport: { width: 768, height: 1024 } });

    test('D15: the portrait canvas fits between the header and the cluster with the consent banner shown', async ({ page }) => {
        await open(page, '/baraban', { consent: false });
        await expect(page.locator('#spinButton')).toBeEnabled();
        await expect(page.locator('#cookieConsentBanner')).toBeVisible();

        const stage = page.locator('.baraban-stage');
        await expect(stage).toHaveAttribute('style', /--game-scale/);
        await page.waitForTimeout(600);
        expect(parseFloat(await stage.evaluate((node) => node.style.getPropertyValue('--game-scale'))), 'the canvas fits without shrinking the wheel').toBeGreaterThanOrEqual(0.999);

        const band = await barabanBand(page);
        const board = await page.locator('.baraban-board').boundingBox();
        expect(board.y, 'board starts inside the shell').toBeGreaterThanOrEqual(await page.locator('#barabanShell').evaluate((node) => node.getBoundingClientRect().top));
        expect(board.y + board.height, 'board ends above the cluster').toBeLessThanOrEqual(band.clusterTop);
        expect(band.clusterBottom).toBeLessThanOrEqual(band.bannerTop);
    });
});
