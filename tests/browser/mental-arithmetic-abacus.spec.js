import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const GAME = 'mental-arithmetic';
const STORE = `edugames:free-games:${GAME}`;
const SIZES = [[320, 568], [360, 640], [390, 844], [480, 479], [480, 480], [568, 320], [740, 360], [767, 700], [768, 700], [844, 390], [820, 1180], [1366, 641], [1918, 1078]];
const ABACUS = '.ma-abacus--interactive';
const TOTAL = '#ma-abacus-total';

const open = async (page, { rods = null, ...options } = {}) => {
    await page.addInitScript(({ store, count }) => {
        if (sessionStorage.getItem('seeded')) {
            return;
        }

        sessionStorage.setItem('seeded', '1');
        localStorage.setItem(`${store}:abacus`, '1');

        if (count) {
            localStorage.setItem(`${store}:abacus-rods`, String(count));
        }
    }, { store: STORE, count: rods });
    const opened = await openGame(page, { game: GAME, size: [1366, 641], ...options });
    await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'abacus');
    await expect(page.locator('body > .fixed.z-999999')).toBeHidden();

    return opened;
};

const rod = (page, place) => page.locator(`${ABACUS} [data-rod="${place}"]`);
const rods = (page) => page.locator(`${ABACUS} [data-rod]`);
const bead = (page, place, name) => page.locator(`${ABACUS} [data-rod="${place}"] [data-bead="${name}"] .ma-abacus__hit`);

const middle = async (locator) => {
    const { x, y, width, height } = await locator.boundingBox();

    return { x: x + width / 2, y: y + height / 2, height };
};

const press = async (page, place, name) => {
    const at = await middle(bead(page, place, name));
    await page.mouse.click(at.x, at.y);
};

const setNumber = async (page, digits) => {
    for (const [index, digit] of [...digits].reverse().entries()) {
        await rod(page, index).focus();
        await page.keyboard.press(digit);
    }
};

const atRest = (page) => page.evaluate((selector) => new Promise((resolve) => {
    const beads = [...document.querySelectorAll(`${selector} [data-bead]`)];
    const read = () => beads.map((node) => node.style.transform).join();
    let before = read();
    let still = 0;
    const look = () => {
        const now = read();
        still = now === before ? still + 1 : 0;
        before = now;

        if (still >= 5) {
            resolve();
        } else {
            requestAnimationFrame(look);
        }
    };
    requestAnimationFrame(look);
}), ABACUS);

const layoutProblems = (page) => page.evaluate((selector) => {
    const box = (node) => node.getBoundingClientRect();
    const svg = document.querySelector(selector);
    const parts = {
        abacus: svg,
        total: document.querySelector('#ma-abacus-total'),
        remove: document.querySelector('#ma-abacus-rod-remove'),
        add: document.querySelector('#ma-abacus-rod-add'),
        clear: document.querySelector('#ma-abacus-clear'),
        label: document.querySelector('#ma-abacus-rods-label'),
        home: document.querySelector('.view-home-btn'),
        gear: document.querySelector('.view-settings-btn'),
        bar: document.querySelector('.game-play-topbar'),
        notice: document.querySelector('#cookieConsentBanner:not([hidden])'),
    };
    const problems = [];
    const entries = Object.entries(parts).filter(([, node]) => node);

    entries.forEach(([name, node], index) => {
        const a = box(node);

        if (a.left < -0.5 || a.top < -0.5 || a.right > innerWidth + 0.5 || a.bottom > innerHeight + 0.5) {
            problems.push(`${name} off the screen`);
        }

        entries.slice(index + 1).forEach(([other, second]) => {
            const b = box(second);

            if (a.left < b.right - 0.5 && b.left < a.right - 0.5 && a.top < b.bottom - 0.5 && b.top < a.bottom - 0.5) {
                problems.push(`${name} over ${other}`);
            }
        });
    });
    ['remove', 'add', 'clear', 'home', 'gear'].forEach((name) => {
        if (box(parts[name]).width < 44 || box(parts[name]).height < 44) {
            problems.push(`${name} under 44 px`);
        }
    });
    ['label', 'clear'].forEach((name) => {
        if (parseFloat(getComputedStyle(parts[name]).fontSize) < 16) {
            problems.push(`${name} too small`);
        }

        if (parts[name].scrollWidth > parts[name].clientWidth + 1 && name === 'clear') {
            problems.push(`${name} cut`);
        }
    });

    const bead = box(svg.querySelector('.ma-abacus__hit'));

    if (bead.width < 39.9) {
        problems.push('a rod under 40 px');
    }

    const text = document.createRange();
    text.selectNodeContents(parts.total);
    const total = text.getBoundingClientRect();

    if (total.left < 0 || total.right > innerWidth) {
        problems.push(`the total runs ${Math.round(total.right - innerWidth)} px off the screen`);
    }

    if (parseFloat(getComputedStyle(parts.total).fontSize) < 40 && total.width < box(document.querySelector('#ma-abacus-panel')).width * 0.8) {
        problems.push('total smaller than its room');
    }

    if (bead.height < 23) {
        problems.push('a bead under 23 px');
    }

    const panel = document.querySelector('#ma-abacus-panel');
    const beside = box(parts.clear).top < box(svg).bottom - 1;
    const under = beside ? 0 : box(panel).bottom - box(document.querySelector('.ma-abacus-panel__tools')).top;
    const over = beside ? 0 : box(document.querySelector('.ma-abacus-panel__total')).height;

    if (beside !== (innerHeight < 480 && innerWidth >= 480)) {
        problems.push('the buttons stand on the wrong side');
    }

    if (box(svg).width < box(document.querySelector('#ma-abacus-board')).width - 2 && box(svg).height < box(panel).height - under - over - 2) {
        problems.push('the abacus is smaller than its room');
    }

    if (document.documentElement.scrollWidth > innerWidth) {
        problems.push('the page scrolls sideways');
    }

    return problems;
}, ABACUS);

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('mental arithmetic: the abacus', () => {
    test('a dragged bead pushes its neighbours, counts on the way and is announced once at rest', async ({ page }) => {
        const { errors, requests } = await open(page, { rods: 5 });
        await page.evaluate(() => {
            window.__spoken = [];
            const node = document.getElementById('ma-abacus-spoken');
            new MutationObserver(() => window.__spoken.push(node.textContent)).observe(node, { childList: true });
        });
        const start = await middle(bead(page, 1, 3));
        const second = await middle(bead(page, 1, 2));

        await page.mouse.move(start.x, start.y);
        await page.mouse.down();
        await page.mouse.move(start.x, start.y - 12, { steps: 3 });
        await expect.poll(async () => Math.round((await middle(bead(page, 1, 3))).y - start.y)).toBe(-12);
        expect(Math.round((await middle(bead(page, 1, 2))).y - second.y)).toBe(-12);
        await expect(page.locator(TOTAL)).toHaveText('0');

        await page.mouse.move(start.x, start.y - start.height, { steps: 6 });
        await expect(page.locator(TOTAL)).toHaveText('30');
        await atRest(page);
        expect(await page.evaluate(() => window.__spoken), 'announced under the finger').toEqual([]);
        await page.mouse.up();
        await expect.poll(() => page.evaluate(() => window.__spoken)).toEqual(['Abakusda 30']);
        await expect(rod(page, 1)).toHaveAttribute('aria-valuetext', '30');
        expect(requests.filter(({ method }) => method === 'POST')).toEqual([]);
        expect(errors).toEqual([]);
    });

    test('a press switches a bead, the right button does not, and nothing is selected', async ({ page }) => {
        await open(page, { rods: 9 });
        await press(page, 1, 'upper');
        await press(page, 1, 2);
        await press(page, 0, 'upper');
        await press(page, 0, 1);
        await expect(page.locator(TOTAL)).toHaveText('76');
        await press(page, 3, 1);
        await expect(page.locator(TOTAL)).toHaveText('1 076');

        await atRest(page);
        const at = await middle(bead(page, 0, 1));
        await page.mouse.click(at.x, at.y, { button: 'right' });
        await page.mouse.dblclick(at.x, at.y);
        await expect(page.locator(TOTAL)).toHaveText('1 076');
        expect(await page.evaluate(() => String(getSelection()))).toBe('');
        expect(await page.locator(ABACUS).evaluate((node) => node.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true })))).toBe(false);

        await page.locator('#ma-abacus-clear').click();
        await expect(page.locator(TOTAL)).toHaveText('0');
        await expect(page.locator('#ma-abacus-clear')).toHaveAttribute('aria-disabled', 'true');
    });

    test('arrows, digits, Home and End move the rod in focus', async ({ page }) => {
        await open(page);
        await expect(rods(page)).toHaveCount(9);
        await rod(page, 0).focus();
        await page.keyboard.press('ArrowUp');
        await page.keyboard.press('ArrowUp');
        await expect(page.locator(TOTAL)).toHaveText('2');
        await page.keyboard.press('ArrowDown');
        await expect(page.locator(TOTAL)).toHaveText('1');
        await page.keyboard.press('End');
        await expect(page.locator(TOTAL)).toHaveText('9');
        await page.keyboard.press('Home');
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('7');
        await expect(page.locator(TOTAL)).toHaveText('70');
    });

    test('a new rod slides in at the left with the number and the buttons where they were', async ({ page }) => {
        await open(page, { rods: 3 });
        await setNumber(page, '605');
        await atRest(page);
        const add = page.locator('#ma-abacus-rod-add');
        const spot = await add.boundingBox();
        const widths = await page.evaluate((selector) => new Promise((resolve) => {
            const seen = [];
            const from = performance.now();
            const look = () => {
                seen.push([performance.now() - from, document.querySelector(selector).getBoundingClientRect().width]);

                if (performance.now() - from < 500) {
                    requestAnimationFrame(look);
                } else {
                    resolve(seen);
                }
            };
            document.getElementById('ma-abacus-rod-add').click();
            look();
        }), ABACUS);
        const last = widths.at(-1)[1];
        const settled = widths.find(([, width]) => Math.abs(width - last) < 1)[0];

        expect(widths[0][1], 'the rod stood there at once').toBeLessThan(last - 20);
        expect(settled).toBeGreaterThan(90);
        expect(settled).toBeLessThan(400);
        await expect(rods(page)).toHaveCount(4);
        await expect(page.locator(TOTAL)).toHaveText('605');
        await expect(page.locator('#ma-abacus-spoken')).toHaveText('4 ta xona');
        expect(await add.boundingBox()).toEqual(spot);

        await setNumber(page, '9605');
        await page.locator('#ma-abacus-rod-remove').click();
        await expect(rods(page)).toHaveCount(3);
        await expect(page.locator(TOTAL)).toHaveText('605');
        expect(await page.evaluate((store) => localStorage.getItem(`${store}:abacus-rods`), STORE)).toBe('3');
    });

    test('the rods stop at one and at as many as fit, and the button says so in place', async ({ page }) => {
        await open(page, { rods: 2, size: [390, 844] });
        const remove = page.locator('#ma-abacus-rod-remove');
        const add = page.locator('#ma-abacus-rod-add');
        await remove.click();
        await expect(remove).toHaveAttribute('aria-disabled', 'true');
        await remove.click({ force: true });
        await expect(rods(page)).toHaveCount(1);

        for (let count = 2; count <= 8; count += 1) {
            await expect(add).toHaveAttribute('aria-disabled', 'false');
            await add.click();
        }

        await expect(rods(page)).toHaveCount(8);
        await expect(add).toHaveAttribute('aria-disabled', 'true');
        await add.click({ force: true });
        await expect(rods(page)).toHaveCount(8);
    });

    test('a resize keeps the number and the rods that carry it, and gives the others back', async ({ page }) => {
        await open(page, { rods: 13 });
        await expect(rods(page)).toHaveCount(13);
        await setNumber(page, '1234567890');
        await page.setViewportSize({ width: 390, height: 844 });
        await expect(rods(page)).toHaveCount(10);
        await expect(page.locator(TOTAL)).toHaveText('1 234 567 890');
        await page.setViewportSize({ width: 1366, height: 641 });
        await expect(rods(page)).toHaveCount(13);
        await expect(page.locator(TOTAL)).toHaveText('1 234 567 890');

        await page.locator('#ma-abacus-clear').click();
        await setNumber(page, '276');
        await page.setViewportSize({ width: 390, height: 844 });
        await expect(rods(page)).toHaveCount(8);
        await expect(page.locator(TOTAL)).toHaveText('276');
    });

    test('a long number stays whole on the screen when the phone is turned upright', async ({ page }) => {
        await open(page, { rods: 13, size: [844, 390] });
        await setNumber(page, '9'.repeat(13));

        for (const [width, height] of [[390, 844], [412, 915], [360, 640], [820, 1180], [844, 390]]) {
            await page.setViewportSize({ width, height });
            await expect(page.locator(TOTAL)).toHaveText('9 999 999 999 999');
            await expect.poll(() => layoutProblems(page).then((found) => found.filter((problem) => problem.includes('total'))), `${width}x${height}`).toEqual([]);
        }
    });

    test('a reload keeps the abacus and its rods, the cross leads back to the setup for good', async ({ page }) => {
        await open(page, { size: [390, 844] });
        await expect(rods(page)).toHaveCount(5);
        await page.locator('#ma-abacus-rod-add').click();
        await page.reload();
        await expect(rods(page)).toHaveCount(6);
        await expect(page.locator('#ma-settings')).toBeHidden();
        await expect(page.locator('.ma-stat, .free-game-identity').filter({ visible: true })).toHaveCount(0);

        await page.locator('#ma-back-abort').click();
        await expect(page.locator('#ma-abacus-panel')).toBeHidden();
        await expect(page.locator('#ma-settings')).toBeVisible();
        await expect(page.locator('#ma-back')).toBeVisible();
        await page.reload();
        await expect(page.locator('.free-game-app')).toHaveAttribute('data-screen', 'settings');
        await expect(page.locator('#ma-abacus-panel')).toBeHidden();
    });

    test('beads jump with less motion', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await open(page, { rods: 5 });
        const steps = await page.evaluate((selector) => new Promise((resolve) => {
            const node = document.querySelector(`${selector} [data-rod="0"] [data-bead="4"]`);
            const seen = new Set([node.style.transform]);
            let frames = 0;
            node.closest('[data-rod]').dispatchEvent(new KeyboardEvent('keydown', { key: '4', bubbles: true }));
            const look = () => {
                seen.add(node.style.transform);
                frames += 1;

                if (frames < 12) {
                    requestAnimationFrame(look);
                } else {
                    resolve(seen.size);
                }
            };
            requestAnimationFrame(look);
        }), ABACUS);

        expect(steps).toBe(2);
    });

    for (const [locale, count] of [['de', 1], ['ru', 5], ['es', 9], ['uz', 13]]) {
        test(`everything stands whole and apart at every size with ${count} rods in ${locale}`, async ({ page }) => {
            await open(page, { rods: count, locale, theme: count === 5 ? 'dark' : 'light' });
            await setNumber(page, '9'.repeat(count));

            for (const [width, height] of SIZES) {
                await page.evaluate(() => document.getElementById('ma-abacus-clear').click());
                await page.setViewportSize({ width, height });
                await page.waitForTimeout(100);
                const shown = await rods(page).count();
                expect(shown, `${width}x${height}`).toBeLessThanOrEqual(count);
                await setNumber(page, '9'.repeat(shown));
                await expect.poll(() => layoutProblems(page), { message: `${width}x${height}` }).toEqual([]);
            }
        });
    }

    for (const locale of ['uz', 'ru', 'en', 'de', 'es']) {
        test(`the cookie notice leaves the abacus and its three buttons whole in ${locale}`, async ({ page }) => {
            await open(page, { rods: 5, locale, consent: 'open' });
            await expect(page.locator('#cookieConsentBanner')).toBeVisible();
            await setNumber(page, '99999');

            for (const [width, height] of [[320, 568], [360, 600], [360, 640], [375, 553], [375, 667], [390, 664], [390, 844], [568, 320], [740, 360]]) {
                await page.setViewportSize({ width, height });
                await expect.poll(() => layoutProblems(page), { message: `${width}x${height}` }).toEqual([]);
                await expect.poll(() => page.locator('#ma-abacus-panel').evaluate((node) => node.scrollHeight - node.clientHeight), `${width}x${height}: hidden below`).toBeLessThanOrEqual(1);
                await expect(page.locator('#ma-abacus-clear')).toHaveAccessibleName(/\S/);
            }
        });
    }
});

test.describe('mental arithmetic: the abacus under fingers', () => {
    test.use({ hasTouch: true, isMobile: true });

    const touch = (cdp, type, points) => cdp.send('Input.dispatchTouchEvent', { type, touchPoints: points.map(({ x, y }, id) => ({ x, y, id })) });

    test('two fingers move two rods, the page stays, and a swipe beside the abacus scrolls to the text', async ({ page }) => {
        await open(page, { rods: 5, size: [390, 844] });
        const cdp = await page.context().newCDPSession(page);
        const one = await middle(bead(page, 0, 'upper'));
        const two = await middle(bead(page, 3, 4));
        const moved = (part) => [{ x: one.x, y: one.y + one.height * part }, { x: two.x, y: two.y - two.height * part }];

        await touch(cdp, 'touchStart', [one, two]);

        for (const part of [0.25, 0.5, 0.75, 1, 1.2]) {
            await touch(cdp, 'touchMove', moved(part));
        }

        await expect(page.locator(TOTAL)).toHaveText('4 005');
        await touch(cdp, 'touchEnd', []);
        await expect(page.locator(TOTAL)).toHaveText('4 005');
        expect(await page.evaluate(() => scrollY)).toBe(0);
        expect(await page.locator(ABACUS).evaluate((node) => getComputedStyle(node).touchAction)).toBe('none');

        const total = await middle(page.locator(TOTAL));
        await cdp.send('Input.synthesizeScrollGesture', { x: Math.round(total.x), y: Math.round(total.y), yDistance: -160, speed: 1200 });
        await expect.poll(() => page.evaluate(() => scrollY)).toBeGreaterThan(80);
        await expect(page.locator(TOTAL)).toHaveText('4 005');
    });
});
