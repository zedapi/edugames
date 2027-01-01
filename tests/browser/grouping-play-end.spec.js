import { expect, test } from '@playwright/test';
import { board, does, json, labelsOf, openBoard, playAll, press, sized, stubCheck, top, topId, trays } from './support/grouping-page.mjs';

const NOW = { check: 'now', time: 0, hearts: 0, teams: 1 };
const TEAMS = { size: [1366, 768], rules: { teams: 2 } };
const words = labelsOf('uz');
const listOf = (page) => page.locator('[data-gg-list]');
const windowOf = (page, id = 'resultWindow') => page.locator(`#${id}`);
const focusIn = (page, selector) => page.evaluate((query) => document.querySelector(query).contains(document.activeElement), selector);
const latch = () => {
    let open;
    const held = new Promise((resolve) => {
        open = resolve;
    });

    return { held, open };
};

const ready = async (page, groups, { cards = 2, size = [1280, 720], rules = {}, reply = null, clock = false } = {}) => {
    await page.setViewportSize({ width: size[0], height: size[1] });
    if (clock) await page.clock.install();
    await openBoard(page, sized(groups, cards), { rules: { ...NOW, ...rules } });

    const requests = await stubCheck(page, groups, reply);

    if (clock) await page.clock.runFor(400);
    else await page.waitForTimeout(260);
    await does(page, 'start').click();
    if (clock) await page.clock.runFor(400);

    return requests;
};

const ownTray = async (page) => {
    const [x, y] = await trays(page).nth((await topId(page) - 200) % 2).evaluate((node) => {
        const box = node.getBoundingClientRect();

        return [box.x + 20, box.y + 20];
    });

    return () => page.mouse.click(x, y);
};

const openSettings = (page) => page.locator('[data-view-settings]').click();

for (const [width, height] of [[1280, 720], [390, 844]]) {
    test(`a double tap on the last card opens nothing and one Escape closes the result at ${width}x${height} @engines`, async ({ page }) => {
        const requests = await ready(page, 2, { size: [width, height] });

        await press(page, 2);
        await page.waitForTimeout(200);

        const tap = await ownTray(page);

        await tap();
        await page.waitForTimeout(160);
        await tap();
        await expect(windowOf(page)).toBeVisible();
        await expect(listOf(page)).toBeHidden();
        expect(requests).toHaveLength(2);
        expect(await focusIn(page, '#resultWindow')).toBe(true);
        await page.waitForTimeout(300);
        await page.keyboard.press('Escape');
        await expect(windowOf(page)).toBeHidden();
        await expect(listOf(page)).toBeHidden();
        await trays(page).first().click({ position: { x: 20, y: 20 } });
        await expect(listOf(page)).toBeVisible();
    });
}

test('a press on a tray between the last answer and the result opens nothing', async ({ page }) => {
    await ready(page, 2, { reply: async ({ accept, index }) => {
        if (index === 1) await new Promise((resolve) => setTimeout(resolve, 550));
        await accept();
    } });
    await press(page, 2);
    await press(page, 2);
    await expect(page.locator('[data-score]')).toHaveText('100');
    await page.waitForTimeout(150);
    await trays(page).first().click({ position: { x: 20, y: 20 } });
    await page.waitForTimeout(100);
    await expect(listOf(page)).toBeHidden();
    await expect(windowOf(page)).toBeVisible();
    await expect(listOf(page)).toBeHidden();
});

test('at the end: a double tap on the last card opens nothing, a later press opens the list', async ({ page }) => {
    const requests = await ready(page, 2, { rules: { check: 'end' } });

    await press(page, 2);
    await page.waitForTimeout(200);

    const tap = await ownTray(page);

    await tap();
    await page.waitForTimeout(160);
    await tap();
    await page.waitForTimeout(450);
    await expect(listOf(page)).toBeHidden();
    await expect(does(page, 'check')).toBeVisible();
    await page.waitForTimeout(100);
    await tap();
    await expect(listOf(page)).toBeVisible();
    expect(requests).toHaveLength(0);
});

test('at the end: a double press on a winning check sends once and leaves one window to close', async ({ page }) => {
    const requests = await ready(page, 2, { rules: { check: 'end' } });

    await playAll(page, 2);
    await page.waitForTimeout(260);
    await does(page, 'check').dblclick();
    await expect(windowOf(page)).toBeVisible();
    await page.waitForTimeout(300);
    expect(requests).toHaveLength(1);
    await expect(page.locator('[role="dialog"]:visible')).toHaveCount(1);
    await page.keyboard.press('Escape');
    await expect(page.locator('[role="dialog"]:visible')).toHaveCount(0);
});

test('at the end: while a check runs a second press on it, on a tray or by a key sends nothing', async ({ page }) => {
    const { held, open } = latch();
    const requests = await ready(page, 2, { rules: { check: 'end' }, reply: async ({ accept }) => {
        await held;
        await accept();
    } });

    await playAll(page, 2);
    await page.waitForTimeout(260);
    await page.evaluate(() => {
        const button = document.querySelector('[data-do="check"]');

        button.click();
        button.click();
    });
    await page.waitForTimeout(600);
    await trays(page).first().click({ position: { x: 20, y: 20 } });
    await page.keyboard.press('1');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(100);
    expect(requests).toHaveLength(1);
    await expect(listOf(page)).toBeHidden();
    open();
    await expect(windowOf(page)).toBeVisible();
    expect(requests).toHaveLength(1);
});

test('an Enter held from the check presses neither the result nor the board behind it', async ({ page }) => {
    const requests = await ready(page, 2, { rules: { check: 'end' } });

    await playAll(page, 2);
    await page.waitForTimeout(260);
    await does(page, 'check').focus();
    await page.keyboard.down('Enter');
    await expect(windowOf(page).locator('[data-play-again]')).toBeFocused();
    await page.waitForTimeout(300);
    for (let index = 0; index < 4; index += 1) await page.keyboard.down('Enter');
    await expect(windowOf(page)).toBeVisible();
    await expect(page.locator('[data-left]')).toHaveText('0');
    await page.keyboard.up('Enter');
    await windowOf(page).locator('[data-result-close]').focus();
    await page.keyboard.down('Enter');
    await expect(windowOf(page)).toBeHidden();
    for (let index = 0; index < 4; index += 1) await page.keyboard.down('Enter');
    await page.waitForTimeout(100);
    await expect(page.locator('[data-left]')).toHaveText('0');
    await page.keyboard.up('Enter');
    expect(requests).toHaveLength(1);
});

for (const [name, options, act] of [
    ['the list', {}, async (page) => {
        await openSettings(page);
        await page.locator('[data-groups]').click();
        await expect(listOf(page)).toBeVisible();
    }],
    ['the settings', {}, async (page) => {
        await openSettings(page);
        await expect(page.locator('[data-groups]')).toBeVisible();
    }],
    ['"Restart"', TEAMS, async (page) => {
        await openSettings(page);
        await page.locator('[data-restart]').click();
        await expect(page.locator('[data-answer="restart"]')).toBeVisible();
    }],
    ['"Leave"', TEAMS, async (page) => {
        await page.setViewportSize({ width: 900, height: 700 });
        await page.waitForTimeout(300);
        await does(page, 'leave').click();
        await expect(page.locator('[data-answer="leave"]')).toBeVisible();
    }],
]) {
    for (const reducedMotion of ['no-preference', 'reduce']) {
        test(`${name} open at the last answer closes before the result, motion ${reducedMotion}`, async ({ page }) => {
            const { held, open } = latch();
            const teams = options.rules?.teams ?? 1;
            const id = teams > 1 ? 'teamsWindow' : 'resultWindow';

            await page.emulateMedia({ reducedMotion });
            await ready(page, 2, { ...options, reply: async ({ accept, index }) => {
                if (index === teams * 2 - 1) await held;
                await accept();
            } });
            for (let team = 1; team <= teams; team += 1) {
                await press(page, 2, { team });
                await page.waitForTimeout(250);
                await press(page, 2, { team });
                await page.waitForTimeout(250);
            }
            await act(page);
            open();
            await expect(windowOf(page, id)).toBeVisible();
            await page.waitForTimeout(400);
            await expect(page.locator('[data-modal-cancel]:visible')).toHaveCount(0);
            await expect(page.locator('[data-view-settings]')).toHaveAttribute('aria-expanded', 'false');
            await expect(page.locator('[role="dialog"]:visible')).toHaveCount(1);
            await expect(windowOf(page, id).locator('[data-play-again]')).toBeFocused();
            await windowOf(page, id).locator('[data-play-again]').click();
            await expect(windowOf(page, id)).toBeHidden();
        });
    }
}

test('two teams: the times shown leave out a pause between the two finishes', async ({ page }) => {
    await ready(page, 2, { ...TEAMS, clock: true });
    await page.clock.runFor(2700);
    for (const team of [1, 2]) {
        for (let index = 0; index < 2; index += 1) {
            await press(page, 2, { team });
            await page.clock.runFor(300);
            await page.waitForTimeout(40);
        }
        if (team === 1) {
            await openSettings(page);
            await page.clock.runFor(9000);
            await openSettings(page);
            await page.clock.runFor(2000);
        }
    }
    for (let index = 0; index < 20 && ! await windowOf(page, 'teamsWindow').isVisible(); index += 1) {
        await page.clock.runFor(200);
        await page.waitForTimeout(20);
    }
    await expect(windowOf(page, 'teamsWindow')).toContainText(`${words.team[0]}: 00:03 · ${words.team[1]}: 00:06`);
    await expect(windowOf(page, 'teamsWindow').locator('[data-result-title]')).toHaveText(words.team[0]);
});

test('a restart does not shorten the rest the server asked for', async ({ page }) => {
    const requests = await ready(page, 2, { cards: 6, clock: true, reply: ({ route, index, accept }) => (index === 0
        ? json(route, 429, { message: 'x' }, { 'Retry-After': '30' })
        : accept()) });

    await press(page, 2);
    await page.waitForTimeout(80);
    await page.clock.runFor(300);
    await expect(page.locator('.gg-line')).toBeVisible();
    await openSettings(page);
    await page.locator('[data-restart]').click();
    await page.clock.runFor(1000);
    await does(page, 'start').click();
    await page.clock.runFor(300);
    await press(page, 2);
    await page.clock.runFor(25000);
    await page.waitForTimeout(60);
    expect(requests).toHaveLength(1);
    await expect(page.locator('.gg-line')).toContainText(words.busy);
    await page.clock.runFor(5000);
    await expect.poll(() => requests.length).toBe(2);
    await page.waitForTimeout(60);
    expect(requests).toHaveLength(2);
    await page.clock.runFor(1500);
    await expect(page.locator('[data-left]')).toHaveText('5');
});

test('after the hearts are gone "Not placed" and the list show the same number', async ({ page }) => {
    await ready(page, 2, { cards: 6, rules: { hearts: 3 } });
    for (let index = 0; index < 3; index += 1) {
        await press(page, 2, { right: false });
        await page.waitForTimeout(900);
    }
    await expect(windowOf(page)).toBeVisible();
    await page.waitForTimeout(300);
    await page.keyboard.press('Escape');

    const said = Number((await page.locator('.gg-seat[data-kind="over"]').textContent()).match(/\d+/)[0]);

    await trays(page).first().click({ position: { x: 20, y: 20 } });
    await expect(page.locator('.gg-list__group').last().locator('.gg-list__name')).toHaveText(words.not_placed);
    await expect(page.locator('.gg-list__group').last().locator('.gg-list__card')).toHaveCount(said);
});

test('two teams: a side that lost its hearts says so and shows no tick', async ({ page }) => {
    await ready(page, 2, { cards: 6, size: TEAMS.size, rules: { teams: 2, hearts: 3 } });
    for (let index = 0; index < 3; index += 1) {
        await press(page, 2, { right: false });
        await page.waitForTimeout(900);
    }

    const seat = board(page, 1).locator('.gg-seat');

    await expect(seat).toHaveText(words.hearts_over);
    await expect(seat.locator('svg')).toHaveCount(0);
    await expect(seat.locator('button')).toHaveCount(0);
});

test('two teams: a round that ends in a window too small is not left dimmed and its trays open the list', async ({ page }) => {
    const { held, open } = latch();

    await ready(page, 2, { ...TEAMS, reply: async ({ accept, index }) => {
        if (index === 3) await held;
        await accept();
    } });
    for (const team of [1, 2]) {
        await press(page, 2, { team });
        await page.waitForTimeout(200);
        await press(page, 2, { team });
        await page.waitForTimeout(200);
    }
    await page.setViewportSize({ width: 900, height: 700 });
    await expect(page.locator('.gg-seat[data-kind="small"]')).toBeVisible();
    open();
    await expect(windowOf(page, 'teamsWindow')).toBeVisible();
    await page.waitForTimeout(300);
    await page.keyboard.press('Escape');
    await expect(page.locator('.gg-board.is-still')).toHaveCount(0);
    await trays(page, 1).first().click({ position: { x: 20, y: 20 } });
    await expect(listOf(page)).toBeVisible();
});

test('a round that ends on a late answer is not left dimmed', async ({ page }) => {
    await ready(page, 2, { reply: async ({ accept, index }) => {
        if (index === 1) await new Promise((resolve) => setTimeout(resolve, 2000));
        await accept();
    } });
    await press(page, 2);
    await page.waitForTimeout(200);
    await press(page, 2);
    await expect(page.locator('.gg-board.is-still')).toHaveCount(1);
    await expect(windowOf(page)).toBeVisible();
    await expect(page.locator('.gg-board.is-still')).toHaveCount(0);
});

test('number keys go on after "Later" and "Back" without a press on the board @engines', async ({ page }) => {
    await ready(page, 2, { cards: 6, rules: { check: 'end' } });

    const [back, later] = [0, 1].map((index) => page.locator('.gg-tools .gg-tool').nth(index));
    const left = page.locator('[data-left]');

    await later.click();
    await page.keyboard.press('1');
    await expect(left).toHaveText('5');
    await page.waitForTimeout(300);
    await back.click();
    await expect(left).toHaveText('6');
    await page.keyboard.press('2');
    await expect(left).toHaveText('5');
    await later.focus();
    await page.keyboard.press('Enter');
    await expect(later).toBeFocused();
    await page.keyboard.press('1');
    await expect(left).toHaveText('4');
    for (const count of [3, 2]) {
        await page.keyboard.press('1');
        await expect(left).toHaveText(String(count));
    }
    await later.focus();
    await page.keyboard.press('1');
    await expect(left).toHaveText('1');
    await expect(later).toBeHidden();
    await page.keyboard.press('2');
    await expect(left).toHaveText('0');
});

test('a move made before the time was over counts when it is heard after it, a later one does not', async ({ page }) => {
    for (const [early, left] of [[120, '3'], [-1, '4']]) {
        await page.unrouteAll({ behavior: 'ignoreErrors' });

        const requests = await ready(page, 2, { cards: 4, clock: true, rules: { time: 1 } });

        const own = (await topId(page) - 200) % 2;

        await trays(page).nth(own).evaluate((node, before) => {
            const time = document.querySelector('[data-time]');

            new MutationObserver((records, observer) => {
                if (time.textContent !== '00:00') return;

                observer.disconnect();

                const event = new MouseEvent('click', { bubbles: true, cancelable: true });

                Object.defineProperty(event, 'timeStamp', { value: performance.now() - before });
                node.dispatchEvent(event);
            }).observe(time, { childList: true, characterData: true, subtree: true });
        }, early);
        await page.clock.runFor(61000);
        await page.waitForTimeout(60);
        await page.clock.runFor(300);
        await page.waitForTimeout(60);
        await page.clock.runFor(1500);
        await expect(windowOf(page)).toBeVisible();
        await expect(page.locator('[data-left]')).toHaveText(left);
        expect(requests).toHaveLength(4 - Number(left));
        await expect(windowOf(page)).toContainText(words.time_over);
    }
});

test('leaving the page asks first only while an answer is open', async ({ page }) => {
    const { held, open } = latch();
    const asked = [];

    page.on('dialog', async (dialog) => {
        asked.push(dialog.type());
        await dialog.dismiss();
    });
    await ready(page, 2, { cards: 4, reply: async ({ accept }) => {
        await held;
        await accept();
    } });
    await press(page, 2);
    await page.waitForTimeout(200);
    await page.close({ runBeforeUnload: true });
    await expect.poll(() => asked).toEqual(['beforeunload']);
    expect(page.isClosed()).toBe(false);
    open();
    await expect(board(page).locator('.gg-chip[data-id]')).toHaveCount(1);
    await page.waitForTimeout(400);
    await page.close({ runBeforeUnload: true });
    await expect.poll(() => page.isClosed()).toBe(true);
    expect(asked).toHaveLength(1);
});

test('two teams at the end: a window made smaller while wrong cards are read loses no card and no time', async ({ page }) => {
    await ready(page, 2, { cards: 4, size: TEAMS.size, rules: { teams: 2, check: 'end', time: 1 } });
    await playAll(page, 2, { wrong: (index) => index < 2 });
    await page.waitForTimeout(260);
    await does(page, 'check').click();
    await expect(board(page, 1).locator('.gg-tray .is-bad')).toHaveCount(2);

    const time = await page.locator('[data-time]').textContent();

    await page.setViewportSize({ width: 900, height: 700 });
    await expect(page.locator('.gg-seat[data-kind="small"]')).toBeVisible();
    await page.waitForTimeout(2600);
    await expect(board(page, 1).locator('.gg-tray .is-bad')).toHaveCount(0);
    await expect(page.locator('[data-time]')).toHaveText(time);
    await page.setViewportSize({ width: TEAMS.size[0], height: TEAMS.size[1] });
    await page.waitForTimeout(400);
    await does(page, 'go-on').click();
    await expect(top(page)).toBeVisible();
    await playAll(page, 2);
    await page.waitForTimeout(260);
    await does(page, 'check').click();
    await expect(board(page, 1).locator('.gg-seat')).toHaveAttribute('data-kind', 'ready');
    await expect(board(page, 1).locator('.gg-tray .gg-chip[data-id]')).toHaveCount(4);
});

test('at the end with one wrong card and no card left the list has no empty "Not placed"', async ({ page }) => {
    await ready(page, 2, { cards: 4, clock: true, rules: { check: 'end', time: 1 } });
    for (let index = 0; index < 4; index += 1) {
        await press(page, 2, { right: index > 0 });
        await page.clock.runFor(250);
    }
    await page.clock.runFor(61000);
    for (let index = 0; index < 20 && ! await windowOf(page).isVisible(); index += 1) {
        await page.clock.runFor(200);
        await page.waitForTimeout(20);
    }
    await expect(windowOf(page)).toBeVisible();
    await page.clock.runFor(400);
    await page.keyboard.press('Escape');
    await page.clock.runFor(400);
    await trays(page).first().click({ position: { x: 20, y: 20 } });
    await expect(listOf(page)).toBeVisible();
    await expect(listOf(page).locator('.gg-list__card')).toHaveCount(4);
    await expect(listOf(page)).not.toContainText(words.not_placed);
});

test('two teams: "Later" leaves with the last heart of its side', async ({ page }) => {
    await ready(page, 2, { cards: 6, size: TEAMS.size, rules: { teams: 2, hearts: 3 } });

    const later = (team) => board(page, team).locator('.gg-tools .gg-tool').last();

    for (let index = 0; index < 3; index += 1) {
        await expect(later(1)).toBeVisible();
        await press(page, 2, { right: false });
        await page.waitForTimeout(1300);
    }
    await expect(board(page, 1).locator('.gg-seat')).toHaveText(words.hearts_over);
    await expect(later(1)).toBeHidden();
    await expect(later(2)).toBeVisible();
});

test('"Back" in the list hands the focus to the next one, at last to the list @engines', async ({ page }) => {
    await ready(page, 2, { cards: 6, rules: { check: 'end' } });
    for (let index = 0; index < 3; index += 1) {
        await press(page, 2);
        await page.waitForTimeout(260);
    }
    await openSettings(page);
    await page.locator('[data-groups]').click();

    const backs = listOf(page).locator('.gg-list__back');

    await expect(backs).toHaveCount(3);

    const names = await backs.evaluateAll((nodes) => nodes.map((node) => node.getAttribute('aria-label')));

    await page.waitForTimeout(300);
    await backs.nth(1).focus();
    await page.keyboard.press('Enter');
    await expect(backs).toHaveCount(2);
    await expect(backs.nth(1)).toBeFocused();
    await expect(backs.nth(1)).toHaveAttribute('aria-label', names[2]);
    await page.keyboard.press('Enter');
    await expect(backs).toHaveCount(1);
    await expect(backs.first()).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(backs).toHaveCount(0);
    await expect(listOf(page)).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(listOf(page)).toBeHidden();
    await expect(page.locator('[data-left]')).toHaveText('6');
});

test('a slow opening of the list leaves the focus on the "Back" already reached', async ({ page }) => {
    await ready(page, 2, { cards: 6, rules: { check: 'end' } });
    for (let index = 0; index < 3; index += 1) {
        await press(page, 2);
        await page.waitForTimeout(260);
    }
    await openSettings(page);
    await page.locator('[data-groups]').focus();
    await page.evaluate(() => {
        const held = [];
        const next = window.requestAnimationFrame;

        window.requestAnimationFrame = (run) => held.push(run);
        window.oneFrame = () => held.splice(0).forEach((run) => run(performance.now()));
        window.freeFrames = () => {
            window.requestAnimationFrame = next;
            window.oneFrame();
        };
    });
    await page.keyboard.press('Enter');

    const backs = listOf(page).locator('.gg-list__back');

    await expect(backs).toHaveCount(3);
    await expect.poll(() => page.evaluate(() => {
        window.oneFrame();

        return document.querySelector('.gg-list__back').getClientRects().length;
    })).toBe(1);
    await backs.nth(1).focus();
    await page.keyboard.press('Enter');
    await expect(backs).toHaveCount(2);
    await expect(backs.nth(1)).toBeFocused();
    await page.evaluate(() => window.freeFrames());
    await expect(backs.nth(1)).toBeFocused();
});
