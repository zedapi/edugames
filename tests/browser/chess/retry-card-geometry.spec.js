import { expect, test } from '@playwright/test';
import { BASE, QA, dismissConsent } from './support.js';

const SIZES = [[320, 568], [360, 640], [390, 844]];
// ru joins uz as the locale ui-rules.md names as the first to clip.
const LOCALES = ['uz', 'de', 'ru'];
const USER = process.env.CHESS_CLEARANCE_USER || 'temur_a';

async function boardWithRetryCard(browser, locale, width, height, { notice }) {
    const context = await browser.newContext({ storageState: `${QA}/state-${USER}.json`, viewport: { width, height } });
    const page = await context.newPage();
    // The engine never answers, which is the state the card exists for.
    await page.route('**/assets/chess/engine/**', (route) => route.abort());
    await page.goto(`${BASE}/${locale}/games/chess/bot?level=1&color=black&hint=1&warn=1&take=1`);

    if (notice) {
        await page.evaluate(() => window.edugamesCookieConsent?.reset?.());
        await page.reload();
        await expect(page.locator('#cookieConsentBanner')).toBeVisible();
    } else {
        await dismissConsent(page);
    }

    // The shell's preloader covers the page for its first 350 ms and would answer
    // elementFromPoint for every control under it.
    await page.waitForFunction(() => {
        const pre = document.querySelector('.z-999999');

        return !pre || getComputedStyle(pre).display === 'none';
    });
    await page.waitForSelector('.chess-coach .chess-coach__buttons button', { timeout: 30000 });

    return { context, page };
}

test('the retry card leaves the action row reachable with the notice standing', async ({ browser }) => {
    for (const locale of LOCALES) {
        for (const [width, height] of SIZES) {
            const { context, page } = await boardWithRetryCard(browser, locale, width, height, { notice: true });
            const label = `${locale} ${width}x${height}`;

            const row = await page.evaluate(() => {
                const actions = document.querySelector('.chess-play__actions');
                const banner = document.querySelector('#cookieConsentBanner:not([hidden])');

                return {
                    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                    actionsHeight: actions ? actions.getBoundingClientRect().height : 0,
                    buttons: actions ? [...actions.querySelectorAll('button')].map((node) => {
                        const box = node.getBoundingClientRect();

                        return { w: Math.round(box.width), h: Math.round(box.height) };
                    }) : [],
                    bannerTop: banner ? banner.getBoundingClientRect().top : null,
                };
            });

            expect(row.overflow, `${label} horizontal overflow`).toBeLessThanOrEqual(1);
            expect(row.actionsHeight, `${label} action row has height`).toBeGreaterThan(0);

            // At maximum scroll every control of the row must be clickable: nothing of the
            // page's own chrome, and not the notice, may sit on top of it.
            await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
            await page.waitForTimeout(150);

            const blocked = await page.evaluate(() => [...document.querySelectorAll('.chess-play__actions button')]
                .filter((node) => {
                    const box = node.getBoundingClientRect();

                    if (box.width === 0 || box.height === 0) {
                        return true;
                    }

                    const top = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);

                    return !top || !node.contains(top) && top !== node;
                })
                .map((node) => node.textContent.trim()));

            expect(blocked, `${label} unreachable controls at maximum scroll`).toEqual([]);

            // Reachability is not wrapping: ui-rules.md asks for scrollWidth against
            // clientWidth per element, which a document-level reading never sees.
            const clipped = await page.evaluate(() => [...document.querySelectorAll('.chess-coach, .chess-coach__buttons, .chess-play__actions, .chess-play__strip, .chess-btn')]
                .filter((node) => {
                    const box = node.getBoundingClientRect();

                    return box.width > 0 && node.scrollWidth > node.clientWidth + 1;
                })
                .map((node) => `${node.className}:${node.scrollWidth}>${node.clientWidth}`));

            expect(clipped, `${label} clipped content`).toEqual([]);

            for (const button of row.buttons) {
                expect(button.h, `${label} control height`).toBeGreaterThanOrEqual(40);
            }

            await context.close();
        }
    }
});

test('the retry control is the strongest thing on its card', async ({ browser }) => {
    const { context, page } = await boardWithRetryCard(browser, 'uz', 390, 844, { notice: false });

    const weights = await page.evaluate(() => {
        const button = document.querySelector('.chess-coach .chess-coach__buttons button');

        return { classes: button.className, label: button.textContent.trim() };
    });

    expect(weights.classes, 'the retry control carries the primary weight').toContain('chess-btn--primary');
    expect(weights.label.length, 'the retry control is labelled').toBeGreaterThan(0);

    await context.close();
});

// A worker that loads and answers the handshake but never returns a move: the state
// a slow engine and a hung one share, and the only one in which the card's promise
// and the waiting note are reachable.
const SILENT_ENGINE = `
self.onmessage = (event) => {
    const data = event.data;
    if (data && data.progressPort) { return; }
    const text = String(data || '');
    if (text === 'uci') { self.postMessage('uciok'); return; }
    if (text === 'isready') { self.postMessage('readyok'); return; }
};
`;

async function boardWithSilentEngine(browser, locale, width, height) {
    const context = await browser.newContext({ storageState: `${QA}/state-${USER}.json`, viewport: { width, height } });
    const page = await context.newPage();
    await page.route('**/assets/chess/engine/**', (route) => route.fulfill({
        status: 200,
        contentType: 'application/javascript',
        body: SILENT_ENGINE,
    }));
    await page.goto(`${BASE}/${locale}/games/chess/bot?level=1&color=black&hint=1&warn=1&take=1`);
    await dismissConsent(page);
    await page.waitForFunction(() => {
        const pre = document.querySelector('.z-999999');

        return !pre || getComputedStyle(pre).display === 'none';
    });

    return { context, page };
}

test('a computer that has not answered yet says so before its card appears', async ({ browser }) => {
    const { context, page } = await boardWithSilentEngine(browser, 'uz', 390, 844);

    await page.waitForSelector('.chess-coach', { timeout: 20000 });
    const first = await page.evaluate(() => ({
        text: document.querySelector('.chess-coach__title')?.textContent.trim() || '',
        warn: !!document.querySelector('.chess-coach--warn'),
        buttons: document.querySelectorAll('.chess-coach__buttons button').length,
    }));

    // The waiting note comes first, in the neutral tone and with nothing to press,
    // and only then the refusal with its control.
    expect(first.warn, 'the waiting note is not a warning').toBe(false);
    expect(first.buttons, 'the waiting note offers no control').toBe(0);
    expect(first.text.length, 'the waiting note is labelled').toBeGreaterThan(0);

    await page.waitForSelector('.chess-coach--warn .chess-coach__buttons button', { timeout: 30000 });
    const second = await page.evaluate(() => ({
        text: document.querySelector('.chess-coach__title')?.textContent.trim() || '',
        label: document.querySelector('.chess-coach__buttons button')?.textContent.trim() || '',
    }));

    expect(second.text, 'the refusal replaces the waiting note').not.toBe(first.text);
    expect(second.label.length, 'the refusal carries a control').toBeGreaterThan(0);

    await context.close();
});
