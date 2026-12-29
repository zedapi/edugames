import { expect, test } from '@playwright/test';
import { DRAG } from '../../resources/js/grouping/constants.js';
import { board, card, does, frames, group, json, middle, openBoard, playAll, press, sized, start, stubCheck, top, topId, trays, variant } from './support/grouping-page.mjs';

const landed = (page, team = 1) => board(page, team).locator('.gg-chip[data-id]').evaluateAll((nodes) => nodes.map((node) => Number(node.dataset.id)));
const lit = (page) => page.locator('.gg-tray').evaluateAll((nodes) => nodes.findIndex((node) => node.classList.contains('is-aim')));

const ready = async (page, groups, { cards = 12, size = [1280, 640], rules = null, ...rest } = {}) => {
    await page.setViewportSize({ width: size[0], height: size[1] });
    await openBoard(page, sized(groups, cards), { rules, ...rest });

    const requests = await stubCheck(page, groups);

    await start(page);
    await page.waitForTimeout(250);

    return requests;
};

const pointer = (page, type, target, x, y, { id = 7, kind = 'touch' } = {}) => page.evaluate(([name, selector, clientX, clientY, pointerId, pointerType]) => {
    document.querySelector(selector).dispatchEvent(new PointerEvent(name, { bubbles: true, cancelable: true, clientX, clientY, pointerId, pointerType, isPrimary: pointerId === 7, button: name === 'pointermove' ? -1 : 0, buttons: name === 'pointerup' ? 0 : 1 }));
}, [type, target, x, y, id, kind]);

test('a held card moves by exactly the way of the pointer from the first pixels @engines', async ({ page }) => {
    await ready(page, 2);

    const box = await top(page).boundingBox();
    const [x, y] = [box.x + 40, box.y + 30];
    const under = () => page.evaluate(() => {
        const node = document.querySelector('.gg-card.is-held');
        const matrix = new DOMMatrix(getComputedStyle(node).transform);
        const [ox, oy] = getComputedStyle(node).transformOrigin.split(' ').map(parseFloat);
        const home = node.parentNode.getBoundingClientRect();

        return [home.left + node.offsetLeft + ox + matrix.e, home.top + node.offsetTop + oy + matrix.f];
    });

    await page.mouse.move(x, y);
    await page.mouse.down();
    await frames(page, 2);

    for (const [dx, dy] of [[0, 0], [1, 0], [4, 3], [30, -12], [120, 40]]) {
        await page.mouse.move(x + dx, y + dy);
        await frames(page, 2);

        const [px, py] = await under();

        expect(Math.abs(px - (x + dx)), `${dx},${dy}`).toBeLessThanOrEqual(0.6);
        expect(Math.abs(py - (y + dy)), `${dx},${dy}`).toBeLessThanOrEqual(0.6);
    }

    await page.mouse.up();
});

for (const groups of [2, 3, 4, 6, 8]) {
    test(`the lit tray is the one that takes the card, with ${groups} groups @engines`, async ({ page }) => {
        const requests = await ready(page, groups, { size: groups > 4 ? [1440, 900] : [1280, 640] });

        for (let index = 0; index < groups; index += 1) {
            const id = await topId(page);
            const [x, y] = await middle(top(page));
            const [tx, ty] = await middle(trays(page).nth(index));

            await page.mouse.move(x, y);
            await page.mouse.down();
            await page.mouse.move(tx, ty, { steps: 12 });
            await frames(page, 2);
            expect(await lit(page)).toBe(index);
            await page.mouse.up();
            await expect.poll(() => requests.at(-1)?.body.element_id).toBe(id);

            const name = await trays(page).nth(index).getAttribute('aria-label');

            expect(requests.at(-1).body.group_key).toBe(`group-${Number(name.split('.')[0]) - 1}`);
            expect(await lit(page)).toBe(-1);
            await page.waitForTimeout(700);
        }
    });
}

test('a card pulled a third of the way lights its tray, brought back it goes home and sends nothing', async ({ page }) => {
    const requests = await ready(page, 2);
    const id = await topId(page);
    const [x, y] = await middle(top(page));
    const [tx] = await middle(trays(page).first());

    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x + (tx - x) * (DRAG.pull + 0.05), y, { steps: 8 });
    await frames(page, 2);
    expect(await lit(page)).toBe(0);
    await page.mouse.move(x, y, { steps: 6 });
    await page.waitForTimeout(150);
    await page.mouse.move(x + 1, y);
    await frames(page, 2);
    expect(await lit(page)).toBe(-1);
    await page.mouse.up();
    await page.waitForTimeout(DRAG.backMs + 150);
    expect(await topId(page)).toBe(id);
    expect(await top(page).evaluate((node) => getComputedStyle(node).transform)).toMatch(/^(none|matrix\(1, 0, 0, 1, 0, 0\))$/);
    expect(requests).toHaveLength(0);
});

test('with six groups a card let go between the trays goes home', async ({ page }) => {
    const requests = await ready(page, 6, { size: [1440, 900] });
    const id = await topId(page);
    const [x, y] = await middle(top(page));

    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x, y - 160, { steps: 3 });
    await page.mouse.up();
    await page.waitForTimeout(350);
    expect(await topId(page)).toBe(id);
    expect(requests).toHaveLength(0);
});

for (const [name, act] of [
    ['"Later" by keyboard', async (page) => page.locator('.gg-tools .gg-tool:visible').last().press('Enter')],
    ['a number key', async (page) => board(page).press('2')],
    ['a press on a tray by keyboard', async (page) => trays(page).nth(1).press('Enter')],
]) {
    test(`${name} does nothing while a card is held, and the held card is sent once @engines`, async ({ page }) => {
        const requests = await ready(page, 4);
        const id = await topId(page);
        const [x, y] = await middle(top(page));
        const [tx, ty] = await middle(trays(page).first());

        await page.mouse.move(x, y);
        await page.mouse.down();
        await page.mouse.move(tx, ty, { steps: 8 });
        await act(page);
        await page.waitForTimeout(80);
        expect(requests).toHaveLength(0);
        await page.mouse.up();
        await page.waitForTimeout(500);
        expect(requests.map(({ body }) => body.element_id)).toEqual([id]);
        expect(await page.locator('.gg-card[data-pos="0"]').count()).toBe(1);
        expect(await landed(page)).toEqual([id]);
    });
}

for (const [name, act] of [
    ['Escape', async (page) => page.keyboard.press('Escape')],
    ['a window that loses focus', async (page) => page.evaluate(() => window.dispatchEvent(new Event('blur')))],
    ['a turned screen', async (page) => page.setViewportSize({ width: 640, height: 1000 })],
    ['a lost pointer', async (page) => page.evaluate(() => document.querySelector('.gg-card.is-held').dispatchEvent(new PointerEvent('lostpointercapture', { pointerId: 1, bubbles: true })))],
]) {
    test(`${name} returns the held card and sends nothing @engines`, async ({ page }) => {
        const requests = await ready(page, 4);
        const id = await topId(page);
        const [x, y] = await middle(top(page));
        const [tx, ty] = await middle(trays(page).first());

        await page.mouse.move(x, y);
        await page.mouse.down();
        await page.mouse.move(tx, ty, { steps: 8 });
        await act(page);
        await page.waitForTimeout(400);
        expect(await page.locator('.gg-card.is-held').count()).toBe(0);
        await page.mouse.up();
        await page.waitForTimeout(300);
        expect(requests).toHaveLength(0);
        expect(await topId(page)).toBe(id);
        expect(await lit(page)).toBe(-1);
    });
}

test.describe('a touch screen', () => {
    test.use({ hasTouch: true });

    test('a finger drags without a wait, a second finger returns the card, and no click follows', async ({ page }) => {
        const requests = await ready(page, 2, { size: [390, 844] });
        const client = await page.context().newCDPSession(page);
        const touch = (type, points) => client.send('Input.dispatchTouchEvent', { type, touchPoints: points.map(([x, y], id) => ({ x, y, id })) });
        const id = await topId(page);
        const [x, y] = await middle(top(page));
        const [tx, ty] = await middle(trays(page).first());

        await touch('touchStart', [[x, y]]);
        await touch('touchMove', [[x, y - 40]]);
        await frames(page, 2);
        await expect(page.locator('.gg-card.is-held')).toHaveCount(1);
        await touch('touchStart', [[x, y - 40], [tx, ty]]);
        await page.waitForTimeout(350);
        await expect(page.locator('.gg-card.is-held')).toHaveCount(0);
        await touch('touchEnd', []);
        await page.waitForTimeout(350);
        expect(requests).toHaveLength(0);
        expect(await topId(page)).toBe(id);

        await touch('touchStart', [[x, y]]);
        for (let step = 1; step <= 6; step += 1) await touch('touchMove', [[x + (tx - x) * step / 6, y + (ty - y) * step / 6]]);
        await touch('touchEnd', []);
        await page.waitForTimeout(700);
        expect(requests.map(({ body }) => body.element_id)).toEqual([id]);
    });

    test('a quick throw reaches its tray with four groups', async ({ page }) => {
        const requests = await ready(page, 4, { size: [390, 844] });
        const client = await page.context().newCDPSession(page);
        const [x, y] = await middle(top(page));
        const at = Date.now() / 1000;

        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y, id: 1 }], timestamp: at });
        for (let step = 1; step <= 4; step += 1) {
            await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x - 11 * step, y: y - 15 * step, id: 1 }], timestamp: at + step * 0.016 });
        }
        await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [], timestamp: at + 0.066 });
        await expect.poll(() => requests.length).toBe(1);
        expect(requests[0].body.group_key).toBe('group-0');
    });

    test('a tapped tray takes one card for one tap', async ({ page }) => {
        const requests = await ready(page, 4, { size: [390, 844] });

        for (let index = 0; index < 4; index += 1) {
            await trays(page).nth(index).tap();
            await page.waitForTimeout(120);
        }

        await page.waitForTimeout(300);
        expect(requests).toHaveLength(4);
        expect(new Set(requests.map(({ body }) => body.element_id)).size).toBe(4);
    });

    test('two pointers drag on two boards at the same time and each lands on its own side', async ({ page }) => {
        const requests = await ready(page, 2, { size: [1366, 768], rules: { check: 'now', time: 0, hearts: 0, teams: 2 } });
        const client = await page.context().newCDPSession(page);
        const ids = [await topId(page, 1), await topId(page, 2)];
        const from = [await middle(top(page, 1)), await middle(top(page, 2))];
        const to = [await middle(trays(page, 1).first()), await middle(trays(page, 2).last())];
        const at = (share) => from.map(([x, y], id) => ({ id, x: x + (to[id][0] - x) * share, y: y + (to[id][1] - y) * share }));

        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [at(0)[0]] });
        await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: at(0) });
        for (let step = 1; step <= 8; step += 1) await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: at(step / 8) });
        await expect(page.locator('.gg-card.is-held')).toHaveCount(2);
        await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        await expect.poll(() => requests.length).toBe(2);
        await expect.poll(async () => [await landed(page, 1), await landed(page, 2)]).toEqual([[ids[0]], [ids[1]]]);
    });
});

test('a press on a tray sends the top card there once, by mouse @engines', async ({ page }) => {
    const requests = await ready(page, 4);
    const id = await topId(page);

    await trays(page).nth(2).click({ position: { x: 30, y: 80 } });
    await expect.poll(() => requests.length).toBe(1);
    await page.waitForTimeout(300);
    expect(requests).toHaveLength(1);
    expect(requests[0].body).toMatchObject({ element_id: id, play_revision: 'harness-revision' });
});

test('number keys work from Start without a press, a held key acts once and keys stay silent in windows @engines', async ({ page }) => {
    const requests = await ready(page, 4);

    await page.keyboard.press('2');
    await expect.poll(() => requests.length).toBe(1);
    expect(requests[0].body.group_key).toBe('group-1');

    await page.keyboard.down('3');
    for (let index = 0; index < 5; index += 1) await page.keyboard.down('3');
    await page.keyboard.up('3');
    await page.waitForTimeout(200);
    expect(requests).toHaveLength(2);

    await page.keyboard.press('7');
    await page.locator('[data-view-settings]').click();
    await page.keyboard.press('1');
    await page.locator('[data-groups]').click();
    await expect(page.locator('[data-gg-list]')).toBeVisible();
    await page.keyboard.press('1');
    await page.waitForTimeout(200);
    expect(requests).toHaveLength(2);
});

test('behind the open settings card the board takes no press and no drag', async ({ page }) => {
    const requests = await ready(page, 2, { size: [1440, 900] });

    await page.locator('[data-view-settings]').click();

    const [x, y] = await middle(trays(page).first());

    await page.evaluate(() => document.querySelector('.gg-tray').click());
    await page.waitForTimeout(150);
    expect(requests).toHaveLength(0);
    await page.keyboard.press('Escape');
    await page.mouse.click(x, y);
    await expect.poll(() => requests.length).toBe(1);
});

test('a whole round by keyboard: Tab order follows the table and focus stays on the tray @engines', async ({ page }) => {
    const requests = await ready(page, 4, { cards: 6, size: [390, 844] });
    const order = [];

    await board(page).focus();
    for (let index = 0; index < 4; index += 1) {
        await page.keyboard.press(test.info().project.name === 'grouping-webkit' ? 'Alt+Tab' : 'Tab');
        order.push(await page.evaluate(() => document.activeElement.getAttribute('aria-label')?.split('.')[0]));
    }
    expect(order).toEqual(['1', '2', '3', '4']);
    await page.keyboard.press('Enter');
    await expect.poll(() => requests.length).toBe(1);
    expect(await page.evaluate(() => document.activeElement.classList.contains('gg-tray'))).toBe(true);

    for (let index = 0; index < 14 && await top(page).waitFor({ timeout: 1300 }).then(() => true, () => false); index += 1) {
        const id = await topId(page);

        await board(page).press(String((id - 200) % 4 + 1));
        await page.waitForTimeout(120);
    }

    await expect(page.locator('#resultWindow')).toBeVisible();
});

test('"Later" puts the card at the bottom and leaves with the last card but keeps its place', async ({ page }) => {
    await ready(page, 2, { cards: 3 });

    const later = page.locator('.gg-tools .gg-tool').last();
    const first = await topId(page);
    const place = await later.boundingBox();

    await later.click();
    await page.waitForTimeout(250);
    expect(await topId(page)).not.toBe(first);
    await later.click();
    await page.waitForTimeout(250);
    await later.click();
    await page.waitForTimeout(250);
    expect(await topId(page)).toBe(first);
    await press(page, 2);
    await press(page, 2);
    await page.waitForTimeout(100);
    await expect(later).toBeHidden();
    expect(await later.boundingBox().catch(() => place)).toEqual(place);
});

test('markup in a group, a card and the list is shown as text', async ({ page }) => {
    const markup = '<img src=x onerror="window.hit=1"><b>x</b>';
    const name = variant('uz_markup', (payload) => {
        payload.groups = [group(0, markup), group(1, 'B')];
        payload.elements = [card(0, markup), card(1, 'b')];
        payload.second_order = [201, 200];
    });

    await openBoard(page, name);
    await stubCheck(page, 2);
    await expect(top(page).locator('.gg-card__text')).toHaveText(markup);
    await start(page);
    await press(page, 2);
    await page.waitForTimeout(300);
    await expect(page.locator('.gg-chip[data-id]').first()).toHaveText(markup);
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-groups]').click();
    await expect(page.locator('[data-gg-list] .gg-list__name').first()).toContainText(markup);
    expect(await page.evaluate(() => [window.hit, document.querySelectorAll('.gg-stage b, [data-gg-list] img').length])).toEqual([undefined, 0]);
});
