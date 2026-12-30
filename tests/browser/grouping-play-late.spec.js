import { expect, test } from '@playwright/test';
import { does, labelsOf, openBoard, playAll, press, sized, stubCheck, top, trays, variant } from './support/grouping-page.mjs';

const NOW = { check: 'now', time: 0, hearts: 0, teams: 1 };
const PICTURE = 'https://grouping-harness.test/images/games/grouping/sorted.webp';
const words = labelsOf('uz');
const windowOf = (page) => page.locator('#resultWindow');
const listOf = (page) => page.locator('[data-gg-list]');
const rulesOf = (page) => page.locator('[data-rules]');
const plain = (page) => page.evaluate(() => document.documentElement.classList.contains('gg-plain'));

const late = async (page, board, answer, { size = [390, 844], rules = {}, theme = 'light', groups = 2 } = {}) => {
    const asked = [];

    await page.setViewportSize({ width: size[0], height: size[1] });
    await openBoard(page, board, { rules: { ...NOW, ...rules }, theme });
    await page.route('**/build/assets/{grouping-dialogs,lists}-*', (route) => answer(route, asked.push(route.request().url())));
    await stubCheck(page, groups);
    await page.reload({ waitUntil: 'commit' });
    await does(page, 'start').waitFor();
    await page.waitForTimeout(260);

    return asked;
};

const hang = () => new Promise(() => {});
const after = (ms) => async (route) => {
    await new Promise((resolve) => setTimeout(resolve, ms));
    await route.fallback();
};
const twice = (route, count) => (count <= 2 ? route.abort() : route.fallback());

const pictures = (cards) => variant(`uz_pictures_${cards}`, (payload) => {
    payload.groups = payload.groups.slice(0, 2).map((group, index) => ({ ...group, id: 100 + index, key: `group-${index}` }));
    payload.elements = Array.from({ length: cards }, (_, index) => ({
        id: 200 + index, type: 'image', text: index % 3 ? '' : 'Quti', image_url: PICTURE, image_thumb_url: PICTURE, image_srcset: '', image_unavailable: false,
    }));
    payload.second_order = payload.elements.map(({ id }) => id).reverse();
});

const tableOf = (page) => page.evaluate(() => [...document.querySelectorAll('.gg-chip, .gg-chip__pic, .gg-sign, .gg-card, .gg-tray__count, .gg-streak')].map((node) => {
    const { x, y, width, height } = node.getBoundingClientRect();
    const { color, backgroundColor, boxShadow, fontSize } = getComputedStyle(node);

    return [String(node.className), node.hidden, [x, y, width, height].map(Math.round), color, backgroundColor, boxShadow, fontSize].join('|');
}));

test('the table looks the same before and after the late styles come @engines', async ({ page }) => {
    let let_go;
    const held = new Promise((resolve) => {
        let_go = resolve;
    });

    await late(page, pictures(12), async (route) => {
        await held;
        await route.fallback();
    }, { size: [1280, 720] });
    await does(page, 'start').click();
    for (const right of [true, true, true, true, true]) {
        await press(page, 2, { right });
        await page.waitForTimeout(260);
    }
    await page.waitForTimeout(1300);
    await expect(page.locator('.gg-streak')).toBeVisible();

    for (const chip of await page.locator('.gg-tray .gg-chip[data-id]').all()) {
        if (! await chip.isVisible()) continue;

        const { width, height } = await chip.boundingBox();

        expect(height).toBeLessThan(60);
        expect(width).toBeLessThan(260);
    }

    const before = await tableOf(page);

    let_go();
    await page.waitForTimeout(500);
    expect(await tableOf(page)).toEqual(before);
    expect(await plain(page)).toBe(false);
});

test('without the late styles the list and its cards still open, and each window asks for them again @engines', async ({ page }) => {
    const asked = await late(page, sized(2, 4), twice);

    await does(page, 'start').click();
    await press(page, 2);
    await page.waitForTimeout(500);
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-groups]').click();
    await expect(listOf(page)).toBeVisible();
    await expect(listOf(page)).toContainText('Mushuk');
    expect(await plain(page)).toBe(true);
    await page.locator('[data-modal-cancel]:visible').click();
    await expect(listOf(page)).toBeHidden();
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-groups]').click();
    await expect(listOf(page)).toBeVisible();
    await expect(page.locator('.gg-list__cards').first()).toHaveCSS('display', 'flex');
    expect(await plain(page)).toBe(false);
    expect(asked).toHaveLength(3);
});

for (const [name, answer] of [['hangs', hang], ['fails', (route) => route.abort()]]) {
    for (const theme of ['light', 'dark']) {
        for (const size of [[390, 844], [568, 320]]) {
            test(`the result opens over the whole table and can be pressed when the late file ${name}, ${theme} ${size.join('x')}`, async ({ page }) => {
                await late(page, sized(2, 2), answer, { theme, size });
                await does(page, 'start').click();
                await playAll(page, 2);
                await expect(windowOf(page)).toBeVisible({ timeout: 3000 });
                await expect(windowOf(page).locator('[data-play-again]')).toBeFocused();
                await page.waitForTimeout(300);
                expect(await page.evaluate(() => {
                    const root = document.querySelector('#resultWindow');
                    const { left, top: over, width, height } = root.getBoundingClientRect();
                    const spots = [[0.02, 0.02], [0.5, 0.05], [0.5, 0.5], [0.98, 0.5], [0.3, 0.9]];

                    return [left, over, width, height, spots.every(([x, y]) => root.contains(document.elementFromPoint(innerWidth * x, innerHeight * y)))];
                })).toEqual([0, 0, size[0], size[1], true]);
                expect(await page.evaluate(() => {
                    const [red, green, blue] = getComputedStyle(document.querySelector('#resultWindow')).backgroundColor.match(/[\d.]+/g).map(Number);
                    const text = getComputedStyle(document.querySelector('#resultWindow [data-result-title]')).color.match(/[\d.]+/g).map(Number);

                    return Math.abs(text[0] - red) > 180 && Math.abs(text[1] - green) > 180 && Math.abs(text[2] - blue) > 180;
                })).toBe(true);

                const again = windowOf(page).locator('[data-play-again]');

                expect((await again.boundingBox()).height).toBeGreaterThanOrEqual(44);
                await again.click();
                await expect(windowOf(page)).toBeHidden();
                await expect(top(page)).toBeVisible();
            });
        }
    }
}

test('rules asked for while the late file hangs open within two seconds and show what is chosen', async ({ page }) => {
    await late(page, sized(2, 4), hang);
    await does(page, 'rules').click();
    await expect(rulesOf(page)).toBeVisible({ timeout: 2300 });

    const look = (value) => page.locator(`[data-rule="check"] [data-value="${value}"]`).evaluate((node) => {
        const { backgroundColor, outlineStyle, boxShadow, borderTopColor } = getComputedStyle(node);

        return [backgroundColor, outlineStyle, boxShadow, borderTopColor].join();
    });

    expect(await look('now')).not.toBe(await look('end'));
    await page.locator('[data-rule="check"] [data-value="end"]').click();
    await expect(page.locator('[data-rule="check"] [data-value="end"]')).toHaveAttribute('aria-pressed', 'true');
    for (const button of await page.locator('[data-rules] button').all()) expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await page.locator('[data-rules-start]').click();
    await expect(rulesOf(page)).toBeHidden();
    await expect(page.locator('.gg-board.is-idle')).toHaveCount(0);
});

for (const [name, answer] of [['hangs', hang], ['comes late', after(1200)]]) {
    test(`rules asked for before Start do not open over the round when the late file ${name}`, async ({ page }) => {
        await late(page, sized(2, 4), answer);
        await does(page, 'rules').click();
        await does(page, 'start').click();
        await press(page, 2);
        await page.waitForTimeout(2600);
        await expect(rulesOf(page)).toBeHidden();
        await expect(page.locator('[role="dialog"]:visible')).toHaveCount(0);
        await expect(page.locator('[data-left]')).toHaveText('3');
    });
}

test('the sheet prints although the late file never came', async ({ page }) => {
    await late(page, sized(2, 4), hang);
    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await page.emulateMedia({ media: 'print' });
    await expect(page.locator('.gg-print__groups > li')).toHaveCount(2);
    await expect(page.locator('.gg-print__cards > li').first()).toBeVisible();
    await expect(page.locator('.gg-stage')).toBeHidden();
    await expect(page.locator('.gg-print__groups > li').first()).toHaveCSS('border-top-width', '2px');
});

test('an empty set shows the way back although the late file never came', async ({ page }) => {
    await page.route('**/build/assets/grouping-dialogs-*', hang);
    await openBoard(page, variant('uz_late_empty', (payload) => {
        payload.elements = [];
    }), { ready: false });
    await page.route('**/build/assets/grouping-dialogs-*', hang);
    await page.reload({ waitUntil: 'commit' });
    await expect(page.locator('.gg-empty__back')).toBeVisible({ timeout: 3500 });
    expect((await page.locator('.gg-empty__back').boundingBox()).height).toBeGreaterThanOrEqual(24);
    await expect(page.locator('.gg-empty')).not.toContainText(words.hint);
    await expect(trays(page)).toHaveCount(0);
});
