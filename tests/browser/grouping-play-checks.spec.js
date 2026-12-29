import { expect, test } from '@playwright/test';
import { board, does, json, labelsOf, openBoard, playAll, press, sized, start, stubCheck, top, topId, trays, variant } from './support/grouping-page.mjs';

const NOW = { check: 'now', time: 0, hearts: 0, teams: 1 };
const words = labelsOf('uz');
const pill = (page, name) => page.locator(`[data-${name}]`);
const windowOf = (page, id = 'resultWindow') => page.locator(`#${id}`);
const fact = (page, name) => windowOf(page).locator(`[data-result-fact="${name}"]`);
const chips = (page, team = 1) => board(page, team).locator('.gg-chip[data-id]');
const deckSize = (page) => pill(page, 'left').textContent().then(Number);

const ready = async (page, groups, { cards = 8, size = [1280, 640], rules = {}, reply = null, clock = false } = {}) => {
    await page.setViewportSize({ width: size[0], height: size[1] });
    if (clock) await page.clock.install();
    await openBoard(page, sized(groups, cards), { rules: { ...NOW, ...rules } });

    const requests = await stubCheck(page, groups, reply);

    if (clock) {
        await page.clock.runFor(400);
        await does(page, 'start').click();
        await page.clock.runFor(400);
    } else {
        await start(page);
    }

    return requests;
};

test('a right card stays with a tick, a wrong one comes back under the deck and counts as a mistake @engines', async ({ page }) => {
    await ready(page, 2, { cards: 4 });

    const wrong = await press(page, 2, { right: false });

    await expect(page.locator('.gg-chip.is-bad .gg-sign svg')).toBeVisible();
    await expect(chips(page)).toHaveCount(0);
    await expect(pill(page, 'left')).toHaveText('4');
    await press(page, 2);
    await expect(page.locator('.gg-chip.is-ok .gg-sign svg')).toBeVisible();
    await expect(pill(page, 'score')).toHaveText('25');
    await playAll(page, 2);
    await expect(windowOf(page)).toBeVisible();
    await expect(windowOf(page)).toContainText('3 / 4');
    await expect(windowOf(page)).toContainText('75');
    expect(wrong).toBeGreaterThan(0);
});

test('a tray without room for chips shows the sign on its badge, with less motion too', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await ready(page, 8, { size: [320, 568], cards: 16 });

    for (const [right, kind] of [[false, 'bad'], [true, 'ok']]) {
        await press(page, 8, { right });
        await expect(page.locator(`.gg-tray__count[data-sign="${kind}"] svg`)).toBeVisible();
        await expect(page.locator('.gg-tray__count[data-sign]:not([data-sign=""])')).toHaveCount(0, { timeout: 3000 });
    }
});

test('the next card can be placed while answers are on the way, three at most', async ({ page }) => {
    let open = 0;
    let most = 0;

    await ready(page, 2, {
        cards: 12,
        reply: async ({ accept }) => {
            open += 1;
            most = Math.max(most, open);
            await new Promise((resolve) => setTimeout(resolve, 400));
            open -= 1;
            await accept();
        },
    });
    for (let index = 0; index < 8; index += 1) {
        await press(page, 2);
        await page.waitForTimeout(30);
    }
    await expect(pill(page, 'score')).toHaveText('67');
    expect(most).toBe(3);
});

test('answers in any order give one score', async ({ page }) => {
    await ready(page, 2, {
        cards: 5,
        reply: async ({ accept, index }) => {
            await new Promise((resolve) => setTimeout(resolve, [600, 300, 20][index] ?? 10));
            await accept();
        },
    });
    await press(page, 2);
    await press(page, 2, { right: false });
    await press(page, 2);
    await expect(pill(page, 'score')).toHaveText('40');
    await playAll(page, 2);
    await expect(windowOf(page)).toContainText('4 / 5');
});

for (const [name, reply] of [
    ['a lost connection', ({ route }) => route.abort()],
    ['a server error', ({ route }) => json(route, 500, {})],
    ['a page instead of an answer', ({ route }) => route.fulfill({ status: 200, contentType: 'text/html', body: '<html></html>' })],
    ['an answer without a verdict', ({ route }) => json(route, 200, { data: { correct: 'yes' } })],
]) {
    test(`${name} grades nothing, keeps the card and shows the line with "Try again" after the repeats`, async ({ page }) => {
        let broken = true;
        const requests = await ready(page, 2, { cards: 4, clock: true, reply: (call) => (broken ? reply(call) : call.accept()) });

        await press(page, 2);
        for (let index = 0; index < 40 && ! await page.locator('.gg-line').isVisible(); index += 1) {
            await page.clock.runFor(500);
            await page.waitForTimeout(15);
        }
        await expect(page.locator('.gg-line')).toContainText(words.request_failed);
        expect(requests).toHaveLength(5);
        expect(new Set(requests.map(({ body }) => body.element_id)).size).toBe(1);
        await expect(page.locator('.gg-chip.is-wait')).toHaveCount(1);
        await expect(pill(page, 'score')).toHaveText('0');

        const second = await topId(page);

        await press(page, 2);
        await page.clock.runFor(400);
        expect(await topId(page)).not.toBe(second);

        broken = false;
        await page.locator('.gg-line__again').click();
        await page.clock.runFor(1500);
        await expect(pill(page, 'score')).toHaveText('50');
        await expect(page.locator('.gg-line')).toBeHidden();
        expect(await page.evaluate(() => document.activeElement === document.body)).toBe(false);
    });
}

test('an answer that never ends is given up after fifteen seconds and asked again', async ({ page }) => {
    let hang = true;
    const requests = await ready(page, 2, { clock: true, reply: ({ accept }) => (hang ? new Promise(() => {}) : accept()) });

    await press(page, 2);
    await expect.poll(() => requests.length).toBe(1);
    await page.clock.runFor(14500);
    expect(requests).toHaveLength(1);
    hang = false;
    await page.clock.runFor(2200);
    await expect.poll(() => requests.length).toBe(2);
    await page.clock.runFor(500);
    await expect(pill(page, 'score')).toHaveText('13');
});

for (const [name, header, wait] of [['seconds', () => '5', 5000], ['a date', () => new Date(Date.now() + 6000).toUTCString(), 4000], ['no header', () => null, 2000]]) {
    test(`a refusal for too many requests with ${name} rests the queue and loses no card`, async ({ page }) => {
        let refuse = true;
        const requests = await ready(page, 2, {
            reply: ({ route, accept }) => {
                if (! refuse) return accept();

                const value = header();

                return json(route, 429, {}, value === null ? {} : { 'Retry-After': value });
            },
        });

        await press(page, 2);
        await expect(page.locator('.gg-line')).toContainText(words.busy);
        refuse = false;
        await page.waitForTimeout(Math.max(0, wait - 900));
        expect(requests).toHaveLength(1);
        await expect(pill(page, 'score')).toHaveText('13', { timeout: 5000 });
        expect(requests).toHaveLength(2);
        expect(requests[1].at - requests[0].at).toBeGreaterThanOrEqual(wait);
    });
}

for (const [status, body, line] of [
    [409, { code: 'set_changed' }, words.set_changed],
    [409, { code: 'statement_day_closed' }, words.check_stale],
    [403, {}, words.check_stale],
    [404, {}, words.check_stale],
    [422, {}, words.check_stale],
]) {
    test(`an answer ${status} ${body.code ?? ''} stops the round with one line, a reload button and no repeats`, async ({ page }) => {
        const requests = await ready(page, 2, { reply: ({ route }) => json(route, status, body) });

        await press(page, 2);
        await expect(page.locator('.gg-seat[data-kind="stopped"]')).toContainText(line);
        await expect(does(page, 'reload')).toBeVisible();
        await page.waitForTimeout(1500);
        expect(requests).toHaveLength(1);
        await expect(windowOf(page)).toBeHidden();
        await expect(pill(page, 'score')).toHaveText('0');
        await trays(page).first().click({ position: { x: 20, y: 20 } });
        await page.waitForTimeout(200);
        expect(requests).toHaveLength(1);
    });
}

test('several expired tokens wait for one new token and then go through', async ({ page }) => {
    let fresh = 0;
    let both;
    const together = new Promise((resolve) => {
        both = resolve;
    });
    const requests = await ready(page, 2, {
        reply: async ({ route, accept, index }) => {
            if (route.request().headers()['x-csrf-token'] === 'new-token') return accept();
            if (index === 1) both();
            await together;

            return json(route, 419, { message: 'CSRF token mismatch.' });
        },
    });

    await page.route(/session-token/, (route) => {
        if (route.request().url().includes('/check')) return route.fallback();
        fresh += 1;

        return json(route, 200, { token: 'new-token' });
    });
    await press(page, 2);
    await press(page, 2);
    await expect(pill(page, 'score')).toHaveText('25');
    expect(fresh).toBe(1);
    expect(requests.length).toBe(4);
});

test('at the end: an answer that names other cards grades nothing and is asked again', async ({ page }) => {
    let wrong = true;
    const requests = await ready(page, 2, { cards: 3, rules: { check: 'end' }, reply: ({ route, accept }) => {
        if (! wrong) return accept();
        wrong = false;

        return json(route, 200, { data: { results: [901, 902, 903].map((id) => ({ element_id: id, correct: true })), correct_count: 3, incorrect_count: 0, all_correct: true } });
    } });

    await playAll(page, 2);
    await page.waitForTimeout(300);
    await does(page, 'check').click();
    await expect.poll(() => requests.length).toBe(1);
    await page.waitForTimeout(150);
    await expect(pill(page, 'score')).toHaveText('0');
    await expect(windowOf(page)).toBeVisible();
    expect(requests).toHaveLength(2);
    expect(requests[1].body.placements).toEqual(requests[0].body.placements);
});

for (const [name, day] of [['a statement board sends the day of its page with every card', '2030-01-01'], ['a plain board sends no day', undefined]]) {
    test(name, async ({ page }) => {
        await openBoard(page, variant(`uz_day_${day}`, (payload) => {
            if (day) payload.statement_day = day;
            else delete payload.statement_day;
        }, sized(2, 4)));

        const requests = await stubCheck(page, 2);

        await start(page);
        await press(page, 2);
        await press(page, 2);
        await expect.poll(() => requests.length).toBe(2);
        expect(requests.map(({ body }) => body.statement_day)).toEqual([day, day]);
    });
}

test('a restart drops a late answer and keeps no card of the old round', async ({ page }) => {
    let let_go;
    const held = new Promise((resolve) => {
        let_go = resolve;
    });

    await ready(page, 2, { cards: 4, reply: async ({ accept, index }) => {
        await (index === 0 ? held : new Promise(() => {}));
        await accept().catch(() => {});
    } });
    await press(page, 2);
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-restart]').click();
    await expect(does(page, 'start')).toBeFocused();
    await expect(pill(page, 'left')).toHaveText('4');
    await expect(chips(page)).toHaveCount(0);
    await start(page);
    await press(page, 2, { right: false });
    let_go();
    await page.waitForTimeout(400);
    await expect(pill(page, 'score')).toHaveText('0');
    await expect(page.locator('.gg-chip.is-ok')).toHaveCount(0);
});

test('at the end: one request with every card, right ones stay, wrong ones return, the first check counts @engines', async ({ page }) => {
    const requests = await ready(page, 2, { cards: 6, rules: { check: 'end' } });

    await playAll(page, 2, { wrong: (index) => index === 1 || index === 4 });
    await expect(does(page, 'check')).toBeVisible();
    expect(requests).toHaveLength(0);
    await page.waitForTimeout(260);
    await does(page, 'check').click();
    await expect.poll(() => requests.length).toBe(1);
    expect(requests[0].body.placements).toHaveLength(6);
    expect(requests[0].body.scope).toBeUndefined();
    await expect(page.locator('.gg-chip.is-ok')).toHaveCount(4);
    await expect.poll(() => deckSize(page)).toBe(2);
    await expect(pill(page, 'score')).toHaveText('67');
    await page.waitForTimeout(400);
    await playAll(page, 2);
    await page.waitForTimeout(300);
    await does(page, 'check').click();
    await expect(windowOf(page)).toBeVisible();
    expect(requests).toHaveLength(2);
    expect(requests[1].body.placements).toHaveLength(6);
    await expect(windowOf(page)).toContainText('4 / 6');
});

test('at the end: a press on "Check" the moment it appears does nothing, a later one sends once', async ({ page }) => {
    const requests = await ready(page, 2, { cards: 2, rules: { check: 'end' } });

    await page.evaluate(() => new MutationObserver((_, watcher) => {
        const button = document.querySelector('[data-do="check"]');

        if (! button) return;

        watcher.disconnect();
        button.click();
        document.body.dataset.early = '1';
    }).observe(document.querySelector('.gg-stage'), { childList: true, subtree: true }));
    await playAll(page, 2);
    await expect(page.locator('body')).toHaveAttribute('data-early', '1');
    expect(requests).toHaveLength(0);
    await does(page, 'check').click();
    await expect(windowOf(page)).toBeVisible();
    expect(requests).toHaveLength(1);
});

test('at the end: "Back" returns the last card and the list any card', async ({ page }) => {
    await ready(page, 2, { cards: 5, size: [390, 844], rules: { check: 'end' } });

    const first = await press(page, 2);

    await page.waitForTimeout(250);

    const second = await press(page, 2);

    await page.waitForTimeout(350);
    await page.locator('.gg-tools .gg-tool').first().click();
    await page.waitForTimeout(300);
    expect(await topId(page)).toBe(second);
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-groups]').click();
    await page.locator('.gg-list__back').click();
    await expect(page.locator('.gg-list__back')).toHaveCount(0);
    await page.locator('[data-modal-cancel]:visible').click();
    await expect(chips(page)).toHaveCount(0);
    expect(await topId(page)).toBe(first);
    await expect(pill(page, 'left')).toHaveText('5');
});

test('a second quick press after the last card opens nothing and sends nothing', async ({ page }) => {
    const requests = await ready(page, 2, { cards: 2, reply: async ({ accept }) => {
        await new Promise((resolve) => setTimeout(resolve, 500));
        await accept();
    } });

    await press(page, 2);
    await press(page, 2);
    await trays(page).last().click({ position: { x: 20, y: 20 } });
    await page.waitForTimeout(100);
    await expect(page.locator('[data-gg-list]')).toBeHidden();
    await expect(windowOf(page)).toBeVisible();
    expect(requests).toHaveLength(2);
});

for (const [placed, requestsMade, scope] of [[0, 0, null], [8, 1, 'partial'], [12, 1, undefined]]) {
    test(`time over at the end of the round with ${placed} of 12 placed`, async ({ page }) => {
        const requests = await ready(page, 2, {
            cards: 12, clock: true, rules: { check: 'end', time: 1 },
        });

        for (let index = 0; index < placed; index += 1) {
            await press(page, 2, { right: index % 3 !== 2 });
            await page.clock.runFor(100);
        }
        await page.clock.runFor(61000);
        await expect(windowOf(page)).toBeVisible({ timeout: 8000 }).catch(async () => {
            await page.clock.runFor(2000);
            await expect(windowOf(page)).toBeVisible();
        });
        expect(requests).toHaveLength(requestsMade);
        if (placed) {
            expect(requests[0].body.scope).toBe(scope);
            expect(requests[0].body.placements).toHaveLength(placed);
        }
        await expect(windowOf(page)).toContainText(words.time_over);
        await expect(windowOf(page)).toContainText(`${Math.ceil(placed * 2 / 3)} / 12`);
    });
}

test('time over at once: open answers are awaited, a late one still counts and no result shows before', async ({ page }) => {
    let let_go;
    const held = new Promise((resolve) => {
        let_go = resolve;
    });

    await ready(page, 2, { cards: 12, clock: true, rules: { time: 1 }, reply: async ({ accept, index }) => {
        if (index === 7) await held;
        await accept();
    } });
    for (let index = 0; index < 8; index += 1) {
        if (index === 7) await page.clock.runFor(54000);
        await press(page, 2);
        await page.clock.runFor(250);
        await page.waitForTimeout(20);
    }
    await page.clock.runFor(4500);
    await expect(page.locator('.gg-seat[data-kind="awaited"]')).toContainText(words.time_over_checking.replace(':count', '1'));
    await expect(windowOf(page)).toBeHidden();
    await expect(does(page, 'again')).toHaveCount(0);
    await page.clock.runFor(9000);
    let_go();
    await page.waitForTimeout(100);
    await page.clock.runFor(1500);
    await expect(windowOf(page)).toBeVisible();
    await expect(windowOf(page)).toContainText('67');
    await expect(windowOf(page)).toContainText('8 / 12');
});

test('a card still held when the time is over is not placed', async ({ page }) => {
    const requests = await ready(page, 2, { clock: true, rules: { time: 1 } });
    const box = await top(page).boundingBox();
    const tray = await trays(page).first().boundingBox();

    await page.mouse.move(box.x + 50, box.y + 50);
    await page.mouse.down();
    await page.mouse.move(tray.x + 60, tray.y + 90, { steps: 4 });
    await page.clock.runFor(61000);
    await page.mouse.up();
    await page.clock.runFor(1200);
    expect(requests).toHaveLength(0);
    await expect(windowOf(page)).toBeVisible();
    await expect(windowOf(page)).toContainText('0 / 8');
});

test('three wrong moves take three hearts and end the round', async ({ page }) => {
    await ready(page, 2, { rules: { hearts: 3 } });
    await expect(pill(page, 'hearts')).toHaveText('3');

    for (const left of ['2', '1']) {
        await press(page, 2, { right: false });
        await expect(pill(page, 'hearts')).toHaveText(left);
        await page.waitForTimeout(900);
    }

    await press(page, 2, { right: false });
    await expect(windowOf(page)).toContainText(words.hearts_over);
    await expect(windowOf(page)).toContainText('0 / 8');
});

test('the clock stands still while settings, the list or a hidden page is over the game', async ({ page }) => {
    await ready(page, 2, { clock: true });
    await page.clock.runFor(2000);
    await page.locator('[data-view-settings]').click();

    const before = await pill(page, 'time').textContent();

    await page.clock.runFor(5000);
    await page.locator('[data-groups]').click();
    await page.clock.runFor(5000);
    await expect(pill(page, 'time')).toHaveText(before);
    await page.locator('[data-modal-cancel]:visible').click();
    await page.evaluate(() => {
        Object.defineProperty(document, 'hidden', { configurable: true, get: () => true });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await page.clock.runFor(5000);
    await expect(pill(page, 'time')).toHaveText(before);
    await page.evaluate(() => {
        delete document.hidden;
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await page.clock.runFor(3000);
    await expect(pill(page, 'time')).not.toHaveText(before);
});

test('two teams: a finished side waits without a button, the higher score wins', async ({ page }) => {
    await ready(page, 2, { cards: 4, size: [1366, 768], rules: { teams: 2 } });
    await playAll(page, 2, { team: 1 });

    const seat = board(page, 1).locator('.gg-seat');

    await expect(seat).toHaveAttribute('data-kind', 'ready');
    await expect(seat.locator('button')).toHaveCount(0);
    await press(page, 2, { team: 2, right: false });
    await expect(board(page, 2).locator('.gg-chip.is-bad')).toHaveCount(0, { timeout: 3000 });
    await page.waitForTimeout(700);
    await playAll(page, 2, { team: 2 });
    await expect(windowOf(page, 'teamsWindow')).toBeVisible();
    await expect(windowOf(page, 'teamsWindow')).toContainText(words.team[0]);
    await expect(windowOf(page, 'teamsWindow')).toContainText('100');
    await expect(windowOf(page, 'teamsWindow')).toContainText('75');
    await expect(windowOf(page)).toBeHidden();

    for (const [team, plate, edge] of [[1, 'rgb(217, 45, 32)', 'rgb(251, 113, 133)'], [2, 'rgb(35, 64, 230)', 'rgb(56, 189, 248)']]) {
        await expect(board(page, team).locator('.gg-plate')).toHaveCSS('background-color', plate);
        await expect(windowOf(page, 'teamsWindow').locator(`.game-result__team--${team}`)).toHaveCSS('border-top-color', edge);
    }
});

test('two teams: equal scores are parted by the last needed move, and the restart asks once', async ({ page }) => {
    await ready(page, 2, { cards: 3, size: [1366, 768], rules: { teams: 2 } });
    await press(page, 2, { team: 1 });
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-restart]').click();
    await expect(page.locator('[data-answer="restart"]')).toBeVisible();
    await page.locator('[data-modal-cancel]:visible').click();
    await expect(chips(page, 1)).toHaveCount(1);
    await playAll(page, 2, { team: 2 });
    await playAll(page, 2, { team: 1 });
    await expect(windowOf(page, 'teamsWindow').locator('[data-result-title]')).toHaveText(words.team[1]);
    await expect(windowOf(page, 'teamsWindow')).toContainText(`${words.team[0]}: 0`);
});

test('two teams: a window made smaller stops both sides, a larger one goes on by one button', async ({ page }) => {
    await ready(page, 2, { cards: 6, size: [1366, 768], rules: { teams: 2, time: 1 } });
    await press(page, 2, { team: 1 });
    await page.setViewportSize({ width: 900, height: 768 });
    await expect(page.locator('.gg-seat[data-kind="small"]')).toContainText(words.enlarge_screen);

    const time = await pill(page, 'time').textContent();

    await page.waitForTimeout(1500);
    await expect(pill(page, 'time')).toHaveText(time);
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.waitForTimeout(400);
    await does(page, 'go-on').click();
    await expect(chips(page, 1)).toHaveCount(1);
    await expect(pill(page, 'time')).not.toHaveText(time);
});

test('two teams: number keys send nothing', async ({ page }) => {
    const requests = await ready(page, 2, { size: [1366, 768], rules: { teams: 2 } });

    await board(page, 1).press('1');
    await page.waitForTimeout(200);
    expect(requests).toHaveLength(0);
});

test('without the internet the time that is over offers "Try again" and "Leave without a result", which asks once', async ({ page }) => {
    await ready(page, 2, { clock: true, rules: { time: 1 }, reply: ({ route }) => route.abort() });
    await press(page, 2);
    for (let index = 0; index < 80; index += 1) {
        await page.clock.runFor(1000);
        await page.waitForTimeout(8);
    }

    const seat = page.locator('.gg-seat[data-kind="awaited"]');

    await expect(seat).toContainText(words.need_internet.replace(':count', '1'));
    await expect(windowOf(page)).toBeHidden();
    await does(page, 'leave').click();
    await page.clock.runFor(500);
    await page.locator('[data-answer="leave"]').click();
    await page.clock.runFor(500);
    await expect(does(page, 'start')).toBeVisible();
    await expect(windowOf(page)).toBeHidden();
});

test('a double press on Start, a held Enter and a press on the opening window make one round', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 640 });
    await openBoard(page, sized(2, 2));

    const requests = await stubCheck(page, 2);

    await page.waitForTimeout(300);
    await does(page, 'start').dblclick();
    await expect(does(page, 'start')).toHaveCount(0);
    await press(page, 2);
    await page.waitForTimeout(100);
    await press(page, 2);
    await expect(windowOf(page)).toBeVisible();
    await page.evaluate(() => document.querySelector('#resultWindow [data-play-again]').click());
    await page.waitForTimeout(100);
    await expect(windowOf(page)).toBeVisible();
    await page.keyboard.down('Enter');
    for (let index = 0; index < 6; index += 1) await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    await page.waitForTimeout(900);
    if (await windowOf(page).isVisible()) await windowOf(page).locator('[data-play-again]').dblclick();
    await expect(windowOf(page)).toBeHidden();
    await expect(pill(page, 'left')).toHaveText('2');
    await expect(pill(page, 'score')).toHaveText('0');
    expect(await page.evaluate(() => document.activeElement.classList.contains('gg-board'))).toBe(true);
    expect(requests).toHaveLength(2);
});
