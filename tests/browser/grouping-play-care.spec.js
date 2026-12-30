import { expect, test } from '@playwright/test';
import { board, card, does, frames, json, labelsOf, openBoard, playAll, press, sized, start, stubCheck, top, topId, trays, variant } from './support/grouping-page.mjs';

const NOW = { check: 'now', time: 0, hearts: 0, teams: 1 };
const LANGUAGES = ['uz', 'en', 'ru', 'de', 'es'];
const NAMES = ['Uy hayvonlari', 'Yovvoyi hayvonlar', 'Suv hayvonlari', 'Qushlar', 'Sudralib yuruvchilar', 'Hasharotlar', 'Mevalar', 'Sabzavotlar'];
const words = labelsOf('uz');
const bad = (page) => page.locator('.gg-tray .gg-chip.is-bad[data-id]');

const ready = async (page, groups, { cards = 8, size = [1280, 640], rules = {}, reply = null, clock = false, notice = false, ...options } = {}) => {
    await page.setViewportSize({ width: size[0], height: size[1] });
    if (clock) await page.clock.install();
    await openBoard(page, sized(groups, cards, { names: NAMES, ...options }), { rules: { ...NOW, ...rules }, notice });

    const requests = await stubCheck(page, groups, reply);

    if (clock) await page.clock.runFor(400);
    else await page.waitForTimeout(260);
    await does(page, 'start').click();
    if (clock) await page.clock.runFor(400);

    return requests;
};

const inkOf = (page, selector) => page.evaluate((query) => {
    const range = document.createRange();

    range.selectNodeContents(document.querySelector(query));

    const { left, right, top: over, bottom } = range.getBoundingClientRect();

    return { left, right, top: over, bottom };
}, selector);

const apart = (one, two) => one.right <= two.left + 0.5 || two.right <= one.left + 0.5 || one.bottom <= two.top + 0.5 || two.bottom <= one.top + 0.5;
const boxOf = (locator) => locator.evaluate((node) => {
    const { left, right, top: over, bottom } = node.getBoundingClientRect();

    return { left, right, top: over, bottom };
});

for (const [name, reply, title] of [
    ['no answer', ({ route }) => route.abort(), (labels) => labels.request_failed],
    ['too many requests', ({ route }) => json(route, 429, { message: 'x' }, { 'Retry-After': '60' }), (labels) => labels.busy],
]) {
    for (const [width, height] of [[320, 568], [390, 844], [740, 360], [568, 320]]) {
        test(`the line for ${name} leaves the card and the groups readable at ${width}x${height}`, async ({ page }) => {
            test.setTimeout(120000);
            for (const base of LANGUAGES) {
                await page.unrouteAll({ behavior: 'ignoreErrors' });
                await ready(page, 4, { base, size: [width, height], reply, clock: true });
                await press(page, 4);

                const line = page.locator('.gg-line');

                for (let index = 0; index < 40 && ! await line.isVisible(); index += 1) {
                    await page.clock.runFor(1000);
                    await page.waitForTimeout(8);
                }
                if (name === 'no answer') {
                    for (let index = 0; index < 20 && ! await page.locator('.gg-line__again').isVisible(); index += 1) {
                        await page.clock.runFor(1000);
                        await page.waitForTimeout(8);
                    }
                    await expect(page.locator('.gg-line__again')).toHaveText(labelsOf(base).retry);
                }
                await page.waitForTimeout(100);
                await expect(line).toContainText(title(labelsOf(base)));

                const box = await boxOf(line);

                expect(apart(box, await inkOf(page, '.gg-card[data-pos="0"] .gg-card__text')), `${base}: the word on the card`).toBe(true);
                for (const node of await page.locator('.gg-tray__head').all()) expect(apart(box, await boxOf(node)), `${base}: a name`).toBe(true);
                expect(await line.evaluate((node) => [node, ...node.querySelectorAll('button')].every((part) => part.scrollWidth <= part.clientWidth + 1)), `${base}: whole words`).toBe(true);
                expect(box.left).toBeGreaterThanOrEqual(0);
                expect(box.right).toBeLessThanOrEqual(width);
            }
        });
    }
}

test('the first visit on a low screen keeps both buttons of the start panel inside it', async ({ page }) => {
    await page.setViewportSize({ width: 568, height: 320 });

    for (const base of LANGUAGES) {
        await page.unrouteAll({ behavior: 'ignoreErrors' });
        await openBoard(page, sized(4, 6, { base, names: NAMES }), { rules: NOW, notice: true });
        await page.waitForTimeout(300);

        const panel = await boxOf(page.locator('.gg-panel'));
        const dock = await boxOf(page.locator('.view-home-btn'));

        for (const name of ['start', 'rules']) {
            const button = does(page, name);
            const box = await boxOf(button);

            expect(box.bottom, `${base} ${name}`).toBeLessThanOrEqual(panel.bottom);
            expect(apart(box, dock), `${base} ${name}`).toBe(true);
            expect(await button.evaluate((node) => node.scrollWidth <= node.clientWidth), `${base} ${name}`).toBe(true);
        }
    }
});

const stopGhosts = (page) => page.evaluate(() => {
    const animate = Element.prototype.animate;

    Element.prototype.animate = function (...given) {
        const flight = animate.apply(this, given);

        if (this.classList.contains('gg-ghost')) {
            flight.pause();
            flight.currentTime = 70;
        }

        return flight;
    };
});

for (const [width, height, groups] of [[1440, 900, 2], [740, 360, 4], [390, 844, 4], [320, 568, 8]]) {
    test(`a wrong card flies back with its whole word at ${width}x${height}`, async ({ page }) => {
        await ready(page, groups, { size: [width, height] });
        await stopGhosts(page);

        const id = await press(page, groups, { right: false });
        const size = await page.waitForFunction((key) => {
            const chip = document.querySelector(`.gg-chip.is-bad[data-id="${key}"]`);

            return chip && { font: getComputedStyle(chip).fontSize, width: chip.offsetWidth };
        }, id).then((found) => found.jsonValue());

        await expect(page.locator('.gg-ghost')).toHaveCount(1);

        const ghost = await page.evaluate(() => {
            const root = document.querySelector('.gg-ghost');
            const chip = root.matches('.gg-chip') ? root : root.querySelector('.gg-chip');
            const text = chip.querySelector('span');

            return { font: getComputedStyle(chip).fontSize, width: chip.offsetWidth, whole: text.scrollWidth <= text.clientWidth && text.clientWidth > 0, left: chip.getBoundingClientRect().left, right: chip.getBoundingClientRect().right };
        });

        expect(ghost.whole).toBe(true);
        expect(ghost.left).toBeGreaterThanOrEqual(0);
        expect(ghost.right).toBeLessThanOrEqual(width);
        if (size.width) expect(ghost).toMatchObject(size);
    });
}

test('the start panel says how to play where it fits, and the board says it to a screen reader', async ({ page }) => {
    test.setTimeout(90000);

    for (const base of LANGUAGES) {
        const { hint } = labelsOf(base);

        for (const [width, height, shown] of [[1440, 900, true], [1024, 600, true], [390, 844, true], [360, 640, true], [820, 860, true], [320, 568, null], [740, 360, false]]) {
            await page.unrouteAll({ behavior: 'ignoreErrors' });
            await page.setViewportSize({ width, height });
            await openBoard(page, sized(4, 6, { base, names: NAMES }));
            await expect(page.locator('.gg-board')).toHaveAttribute('aria-description', hint);

            const line = page.locator('.gg-panel__hint');

            await expect(line).toHaveText(hint);
            if (shown !== null) expect(await line.isVisible(), `${base} ${width}`).toBe(shown);

            const fits = await page.evaluate(() => {
                const panel = document.querySelector('.gg-panel');
                const seat = panel.parentElement;

                return panel.scrollHeight <= panel.clientHeight && panel.offsetHeight <= seat.clientHeight && [...panel.querySelectorAll('button')].every((node) => node.scrollWidth <= node.clientWidth);
            });

            expect(fits, `${base} ${width}x${height}`).toBe(true);
        }
    }
});

const checkEnd = async (page, groups, wrong) => {
    await playAll(page, groups, { wrong });
    await page.waitForTimeout(260);
    await does(page, 'check').click();
};

test('at the end: wrong cards stay readable before they go back, without stars @engines', async ({ page }) => {
    await ready(page, 2, { cards: 6, rules: { check: 'end' } });
    await playAll(page, 2, { wrong: (index) => index < 2 });
    await page.waitForTimeout(260);
    await page.evaluate(() => {
        window.reading = new Promise((done) => {
            const seen = { from: 0, most: 0, right: 0, stars: 0 };
            const watcher = new MutationObserver(() => {
                const now = performance.now();
                const wrong = document.querySelectorAll('.gg-tray .gg-chip.is-bad').length;

                seen.most = Math.max(seen.most, wrong);
                seen.right = Math.max(seen.right, document.querySelectorAll('.gg-chip.is-ok').length);
                seen.stars = Math.max(seen.stars, document.querySelectorAll('.tf-stars').length);
                if (wrong && ! seen.from) seen.from = now;
                if (wrong || ! seen.from) return;

                watcher.disconnect();
                done({ ...seen, lasted: now - seen.from });
            });

            watcher.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] });
        });
    });
    await does(page, 'check').click();

    const { most, right, stars, lasted } = await page.evaluate(() => window.reading);

    expect({ most, right, stars }).toEqual({ most: 2, right: 4, stars: 0 });
    expect(lasted).toBeGreaterThan(1500);
    await expect(top(page)).toBeVisible();
    await playAll(page, 2);
    await page.waitForTimeout(260);
    await does(page, 'check').click();
    await expect(page.locator('.tf-stars')).toHaveCount(1);
});

test('at the end: wrong cards hidden behind "+N" come to the front to be read', async ({ page }) => {
    await ready(page, 4, { cards: 20, size: [390, 844], rules: { check: 'end' }, texts: ["Fotosintez yashil o'simliklarda quyosh nuri yordamida kechadi", 'Ot', 'Mushuk'] });
    await playAll(page, 4, { wrong: (index) => index < 2 });

    const hidden = await page.evaluate(() => [...document.querySelectorAll('.gg-chip[data-id]')].filter((chip) => chip.hidden).map((chip) => chip.dataset.id));

    expect(hidden).toContain('200');
    await page.waitForTimeout(260);
    await does(page, 'check').click();
    await expect(bad(page)).toHaveCount(2);
    for (const chip of await bad(page).all()) await expect(chip).toBeVisible();
    await expect(page.locator('.gg-tray:has(.is-bad) .gg-tray__count[data-sign="ok"]')).toHaveCount(0);
    await page.waitForTimeout(250);
    expect(await page.evaluate(() => [...document.querySelectorAll('.gg-tray .gg-chip:not([hidden]) .gg-sign')].filter((sign) => {
        const { left, top: over, width, height } = sign.getBoundingClientRect();

        sign.closest('.gg-tray').querySelectorAll('.gg-tray__chips, .gg-tray__chips *').forEach((node) => {
            node.style.pointerEvents = 'auto';
        });

        return ! [[0.5, 0.2], [0.5, 0.8], [0.8, 0.5]].every(([x, y]) => sign.contains(document.elementFromPoint(left + width * x, over + height * y)));
    }).length)).toBe(0);
    await expect(bad(page)).toHaveCount(0);
    await expect(page.locator('[data-left]')).toHaveText('2');
    await expect(top(page)).toBeVisible();
});

test('at the end: a tray without chips shows its cross as long as a wrong card is read', async ({ page }) => {
    await ready(page, 8, { cards: 16, size: [320, 568], rules: { check: 'end' } });
    await checkEnd(page, 8, (index) => index === 0);
    await expect(page.locator('.gg-tray__count[data-sign="bad"]')).toHaveCount(1);
    await page.waitForTimeout(1200);
    await expect(page.locator('.gg-tray__count[data-sign="bad"]')).toHaveCount(1);
    await expect(page.locator('.gg-tray__count[data-sign="bad"]')).toHaveCount(0);
});

test('at the end: the clock does not run while wrong cards are read, and a press meanwhile sends nothing', async ({ page }) => {
    const requests = await ready(page, 2, { cards: 4, clock: true, rules: { check: 'end', time: 1 } });
    const time = page.locator('[data-time]');

    for (let index = 0; index < 4; index += 1) {
        await press(page, 2, { right: index > 0 });
        await page.clock.runFor(400);
    }
    await page.clock.runFor(400);
    await does(page, 'check').click();
    await page.waitForTimeout(100);
    await page.clock.runFor(200);
    await expect(bad(page)).toHaveCount(1);

    const shown = await time.textContent();

    await page.clock.runFor(1200);
    await expect(bad(page)).toHaveCount(1);
    await expect(time).toHaveText(shown);
    await trays(page).first().click({ position: { x: 20, y: 20 } });
    await page.keyboard.press('1');
    await expect(page.locator('[data-gg-list]')).toBeHidden();
    await page.clock.runFor(800);
    await page.waitForTimeout(50);
    await page.clock.runFor(300);
    await expect(top(page)).toHaveAttribute('data-id', '200');
    expect(requests).toHaveLength(1);
    await page.clock.runFor(3000);
    await expect(time).not.toHaveText(shown);
});

test('at the end: a restart while wrong cards are read leaves nothing of the old round', async ({ page }) => {
    await ready(page, 2, { cards: 4, rules: { check: 'end', time: 1 } });
    await checkEnd(page, 2, (index) => index < 2);
    await expect(bad(page)).toHaveCount(2);
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-restart]').click();
    await start(page);
    await press(page, 2);
    await page.waitForTimeout(2200);
    await expect(page.locator('.gg-chip[data-id]')).toHaveCount(1);
    await expect(page.locator('[data-left]')).toHaveText('3');
    await expect(bad(page)).toHaveCount(0);
    await expect(page.locator('[data-time]')).not.toHaveText('01:00');
});

test('two teams at the end: the other side goes on while wrong cards are read', async ({ page }) => {
    await ready(page, 2, { cards: 4, size: [1366, 768], rules: { check: 'end', time: 2, teams: 2 } });
    await playAll(page, 2, { wrong: (index) => index === 0 });
    await page.waitForTimeout(260);

    const card = await top(page, 2).boundingBox();
    const tray = await trays(page, 2).first().boundingBox();

    await page.locator('.gg-board[data-team="1"] [data-do="check"]').click();
    await expect(bad(page)).toHaveCount(1);
    await page.mouse.move(card.x + 60, card.y + 40);
    await page.mouse.down();
    await page.mouse.move(tray.x + 60, tray.y + 60, { steps: 5 });
    await expect(page.locator('.gg-card.is-held')).toHaveCount(1);
    await expect(bad(page)).toHaveCount(0);
    await expect(page.locator('.gg-card.is-held')).toHaveCount(1);
    await page.mouse.up();
    await expect(board(page, 2).locator('.gg-chip[data-id]')).toHaveCount(1);
    await expect(top(page, 1)).toBeVisible();
});

test('two teams: a finished side shows no streak, and after the closed result both sides offer another round', async ({ page }) => {
    await ready(page, 2, { cards: 4, size: [1366, 768], rules: { teams: 2 } });
    await playAll(page, 2);
    await expect(page.locator('.gg-seat[data-kind="ready"]')).toBeVisible();
    await expect(board(page, 1).locator('.gg-streak')).toBeHidden();
    await playAll(page, 2, { team: 2 });
    await expect(page.locator('#teamsWindow')).toBeVisible();
    await page.waitForTimeout(700);
    await page.keyboard.press('Escape');
    await expect(page.locator('#teamsWindow')).toBeHidden();
    await expect(does(page, 'again')).toHaveCount(2);
    await page.waitForTimeout(260);
    await does(page, 'again').last().dblclick();
    await expect(does(page, 'again')).toHaveCount(0);
    for (const team of [1, 2]) {
        await expect(board(page, team).locator('.gg-chip[data-id]')).toHaveCount(0);
        await expect(top(page, team)).toBeVisible();
    }
    expect(await page.evaluate(() => document.activeElement.classList.contains('gg-board'))).toBe(true);
});

test('after the time is over no empty card stands behind the panel', async ({ page }) => {
    await ready(page, 2, { size: [390, 844], clock: true, rules: { time: 1 } });
    await press(page, 2);
    await page.clock.runFor(61000);
    await page.waitForTimeout(50);
    await page.clock.runFor(1500);
    await expect(page.locator('#resultWindow')).toBeVisible();
    await page.clock.runFor(700);
    await page.keyboard.press('Escape');
    await page.clock.runFor(700);
    await expect(does(page, 'again')).toBeVisible();
    await expect(page.locator('.gg-seat[data-kind="over"]')).toContainText(`${words.not_placed}: 7`);
    await expect(page.locator('.gg-card:visible')).toHaveCount(0);
});

test('the facts of the result stay on their line and inside their frame on a low phone', async ({ page }) => {
    test.setTimeout(90000);

    for (const base of LANGUAGES) {
        await page.unrouteAll({ behavior: 'ignoreErrors' });
        await ready(page, 2, { base, cards: 2, size: [568, 320] });
        await playAll(page, 2);
        await expect(page.locator('#resultWindow')).toBeVisible();
        await page.waitForTimeout(600);

        const broken = await page.evaluate(() => {
            const frame = document.querySelector('#resultWindow .game-result__facts').getBoundingClientRect();

            return [...document.querySelectorAll('#resultWindow .game-result__fact')].flatMap((fact) => {
                const range = document.createRange();
                const value = fact.querySelector('dd');

                range.selectNodeContents(fact);

                const { left, right } = range.getBoundingClientRect();

                range.selectNodeContents(value);

                return left < frame.left + 3 || right > frame.right - 3 || range.getClientRects().length > 1 ? [fact.textContent.trim()] : [];
            });
        });

        expect(broken, base).toEqual([]);
    }
});

test('the sign of a card covers no letter of it and no count', async ({ page }) => {
    for (const [width, height, groups] of [[390, 844, 4], [320, 568, 4], [1440, 900, 2]]) {
        await page.unrouteAll({ behavior: 'ignoreErrors' });
        await ready(page, groups, { cards: 6, size: [width, height] });
        await playAll(page, groups);
        await expect(page.locator('#resultWindow')).toBeVisible();
        await expect(page.locator('.gg-seat[data-kind="over"]')).toHaveCount(1);

        const covered = await page.evaluate(() => [...document.querySelectorAll('.gg-chip[data-id]')].filter((chip) => chip.offsetWidth).flatMap((chip) => {
            const range = document.createRange();

            range.selectNodeContents(chip.querySelector('span'));

            const text = range.getBoundingClientRect();
            const sign = chip.querySelector('.gg-sign').getBoundingClientRect();

            const count = chip.closest('.gg-tray').querySelector('.gg-tray__count').getBoundingClientRect();
            const onCount = sign.left < count.right && count.left < sign.right && sign.top < count.bottom && count.top < sign.bottom;

            return onCount || (sign.left < text.right - 0.5 && sign.bottom > text.top + 0.5) ? [chip.textContent.trim()] : [];
        }));

        expect(covered).toEqual([]);
    }
});

test('the aimed tray is told from a focused one by its plate', async ({ page }) => {
    await ready(page, 4, { size: [1440, 900] });

    const plate = trays(page).first().locator('.gg-tray__head');
    const before = await plate.evaluate((node) => getComputedStyle(node).backgroundColor);
    const card = await top(page).boundingBox();
    const tray = await trays(page).first().boundingBox();

    await trays(page).first().focus();
    expect(await plate.evaluate((node) => getComputedStyle(node).backgroundColor)).toBe(before);
    await page.mouse.move(card.x + 60, card.y + 40);
    await page.mouse.down();
    await page.mouse.move(tray.x + 90, tray.y + 90, { steps: 5 });
    await frames(page, 3);
    await expect(trays(page).first()).toHaveClass(/is-aim/);
    expect(await plate.evaluate((node) => getComputedStyle(node).backgroundColor)).not.toBe(before);
    await page.mouse.up();
});

test('"Check" and "Play again" stand on one line in a narrow column', async ({ page }) => {
    test.setTimeout(90000);

    const lines = (name) => does(page, name).evaluate((node) => {
        const range = document.createRange();

        range.selectNodeContents(node.lastChild);

        return range.getClientRects().length;
    });

    for (const base of LANGUAGES) {
        await page.unrouteAll({ behavior: 'ignoreErrors' });
        await ready(page, 4, { base, cards: 4, size: [740, 360], rules: { check: 'end' } });
        await playAll(page, 4);
        expect(await lines('check'), base).toBe(1);
        await page.waitForTimeout(260);
        await does(page, 'check').click();
        await expect(page.locator('#resultWindow')).toBeVisible();
        await expect(does(page, 'again')).toHaveCount(1);
        expect(await lines('again'), base).toBe(1);
    }
});

test('two lines of a name stay inside the plate of the smallest tray, clear of its count', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 568 });
    await openBoard(page, sized(8, 8, { names: NAMES }));

    const wrong = await page.evaluate(() => [...document.querySelectorAll('.gg-tray')].flatMap((tray) => {
        const range = document.createRange();
        const head = tray.querySelector('.gg-tray__head').getBoundingClientRect();
        const count = tray.querySelector('.gg-tray__count').getBoundingClientRect();

        range.selectNodeContents(tray.querySelector('.gg-tray__name'));

        return [...range.getClientRects()].filter((line) => line.top < head.top || line.bottom > head.bottom
            || (line.bottom > count.top + 2 && line.right > count.left)).map(() => tray.getAttribute('aria-label'));
    }));

    expect(wrong).toEqual([]);
});

test('only a word that cannot fit its line may be divided, by the language of the set', async ({ page }) => {
    await page.setViewportSize({ width: 568, height: 320 });
    await openBoard(page, sized(4, 6, { base: 'de', names: ['Wasserbewohner', 'Vögel', 'Haustiere', 'Wilde Tiere'] }));

    const ways = await page.locator('.gg-tray__name').evaluateAll((nodes) => nodes.map((node) => [node.textContent, getComputedStyle(node).hyphens, node.lang]));

    expect(ways.sort()).toEqual([['Haustiere', 'manual', 'de'], ['Vögel', 'manual', 'de'], ['Wasserbewohner', 'auto', 'de'], ['Wilde Tiere', 'manual', 'de']]);
    for (const tray of await page.locator('.gg-tray').all()) {
        expect(await tray.evaluate((node) => {
            const name = node.querySelector('.gg-tray__name');

            return name.scrollHeight <= name.clientHeight + 1;
        })).toBe(true);
    }
});

test('a long German name that divided would be cut stays whole', async ({ page }) => {
    const names = ['Landwirtschaftsmaschinen', 'Wasserbewohner', 'Naturwissenschaften', 'Straßenverkehrsordnung', 'Lebensmittelgeschäfte', 'Vögel', 'Geschwindigkeiten', 'Wilde Tiere'];

    for (const [width, height, groups] of [[320, 568, 4], [320, 568, 8], [568, 320, 4], [390, 844, 8]]) {
        await page.unrouteAll({ behavior: 'ignoreErrors' });
        await page.setViewportSize({ width, height });
        await openBoard(page, sized(groups, 8, { base: 'de', names }), { rules: NOW });
        await page.waitForTimeout(200);

        const cut = await page.locator('.gg-tray__name').evaluateAll((nodes) => nodes.filter((node) => {
            const range = document.createRange();

            range.selectNodeContents(node);

            const last = [...range.getClientRects()].at(-1);
            const line = parseFloat(getComputedStyle(node).lineHeight);

            return node.scrollHeight > node.clientHeight + line / 2 || last.top + last.height / 2 > node.getBoundingClientRect().bottom;
        }).map((node) => node.textContent));

        expect(cut, `${width}x${height} ${groups}`).toEqual([]);
        for (const [index, node] of (await page.locator('.gg-tray').all()).entries()) {
            expect(await node.locator('.gg-tray__name').textContent(), `${width}x${height} ${groups}`).toBe(await page.evaluate((at) => document.querySelectorAll('.gg-tray')[at].getAttribute('aria-label').replace(/^\d+\. | \(\d+\)$/g, ''), index));
        }
    }
});

const PICTURE = '/images/late.webp';
const SORTED = new URL('../../public/images/games/grouping/sorted.webp', import.meta.url).pathname;
const pictured = (cards = 2, text = '') => variant(`uz_care_${cards}${text}`, (payload) => {
    payload.elements = Array.from({ length: cards }, (_, index) => card(index * 2, text, PICTURE));
    payload.second_order = payload.elements.map(({ id }) => id);
});
const hearts = (page, team) => board(page, team).locator('.gg-plate span').nth(1).locator('i');
const wrongAndBack = async (page, team = 1) => {
    await press(page, 2, { team, right: false });
    await expect(board(page, team).locator('.gg-tray .gg-chip.is-bad')).toHaveCount(1);
    await expect(board(page, team).locator('.gg-tray .gg-chip[data-id]')).toHaveCount(0);
};

test('two teams: a picture loaded again on one side leaves the failed one of the other side free of charge', async ({ page }) => {
    let broken = true;

    await page.setViewportSize({ width: 1366, height: 768 });
    await openBoard(page, pictured(), { rules: { ...NOW, hearts: 3, teams: 2 }, files: (path) => (path === PICTURE && ! broken ? SORTED : null) });
    await stubCheck(page, 2);
    await start(page);
    if (await topId(page, 1) !== await topId(page, 2)) await board(page, 2).getByRole('button', { name: words.later }).click();
    await expect(top(page, 2)).toHaveAttribute('data-id', String(await topId(page, 1)));
    for (const team of [1, 2]) await expect(top(page, team)).toContainText(words.image_unavailable);

    broken = false;
    await top(page, 1).locator('.gg-card__more').click();
    await expect.poll(() => top(page, 1).locator('img').evaluate((node) => node.naturalWidth)).toBeGreaterThan(0);
    await expect(top(page, 2)).toContainText(words.image_unavailable);
    await wrongAndBack(page, 2);
    await expect(hearts(page, 2)).toHaveText('3');
    await wrongAndBack(page, 1);
    await expect(hearts(page, 1)).toHaveText('2');
    await expect(hearts(page, 2)).toHaveText('3');
});

test('a wrong answer while a failed picture loads again costs no heart, and a second failure offers the button again', async ({ page }) => {
    const waiting = [];
    let slow = false;

    await openBoard(page, pictured(), { rules: { ...NOW, hearts: 3 } });
    await page.route(`**${PICTURE}`, (route) => (slow ? waiting.push(route) : route.fulfill({ status: 404, body: '' })));
    await stubCheck(page, 2);
    await start(page);
    await expect(top(page)).toContainText(words.image_unavailable);

    slow = true;
    await top(page).locator('.gg-card__more').click();
    await expect.poll(() => waiting.length).toBeGreaterThan(0);
    await expect(top(page).locator('img')).toHaveCount(1);
    await Promise.all(waiting.splice(0).map((route) => route.fulfill({ status: 404, body: '' })));
    await expect(top(page)).toContainText(words.image_unavailable);
    await expect(top(page).locator('.gg-card__more')).toHaveText(words.load_again);

    await top(page).locator('.gg-card__more').click();
    await expect.poll(() => waiting.length).toBeGreaterThan(0);
    await press(page, 2, { right: false });
    await expect(page.locator('.gg-tray .gg-chip.is-bad')).toHaveCount(1);
    await expect(page.locator('.gg-tray .gg-chip[data-id]')).toHaveCount(0);
    await expect(page.locator('[data-hearts]')).toHaveText('3');
});

test('a picture the server called unavailable is an ordinary one after it has loaded', async ({ page }) => {
    const set = variant('uz_care_unavailable', (payload) => {
        payload.elements = [0, 2].map((id) => ({ ...card(id, '', PICTURE), image_unavailable: true }));
        payload.second_order = payload.elements.map(({ id }) => id);
    });

    await openBoard(page, set, { rules: { ...NOW, hearts: 3 }, files: (path) => (path === PICTURE ? SORTED : null) });
    await stubCheck(page, 2);
    await start(page);
    await expect(top(page)).toContainText(words.image_unavailable);

    const id = await topId(page);

    await top(page).locator('.gg-card__more').click();
    await expect.poll(() => top(page).locator('img').evaluate((node) => node.naturalWidth)).toBeGreaterThan(0);
    await wrongAndBack(page);
    await expect(page.locator('[data-hearts]')).toHaveText('2');
    await press(page, 2);
    await expect(top(page)).toHaveAttribute('data-id', String(id));
    await expect(top(page).locator('img')).toHaveCount(1);
});

test('a picture that fails leaves no broken image in the tray, the list, the reading window or the sheet', async ({ page }) => {
    const long = 'Bu matn ancha uzun va karta ustiga sig‘maydi. '.repeat(8);
    const broken = (selector) => page.locator(`${selector} img`);
    let gone = false;

    await page.setViewportSize({ width: 390, height: 844 });
    await openBoard(page, pictured(4, long), { rules: { ...NOW, check: 'end' }, files: (path) => (path === PICTURE && ! gone ? SORTED : null) });
    await start(page);
    await expect(top(page).locator('img')).toBeVisible();

    gone = true;
    await page.evaluate((path) => {
        window.failed = 0;
        const { set } = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'src');

        Object.defineProperty(HTMLImageElement.prototype, 'src', {
            configurable: true,
            set(value) {
                this.addEventListener('error', () => {
                    window.failed += 1;
                });
                set.call(this, value === path ? `${value}?again` : value);
            },
        });
    }, PICTURE);

    const failed = () => page.evaluate(() => window.failed);

    await top(page).locator('.gg-card__more').click();
    await expect(page.locator('[data-gg-read]')).toBeVisible();
    await expect.poll(failed).toBe(1);
    await expect(broken('[data-gg-read]')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(page.locator('[data-gg-read]')).toBeHidden();

    await press(page, 2);
    await expect.poll(failed).toBe(2);
    await expect(broken('.gg-chip')).toHaveCount(0);

    await page.locator('[data-view-settings]').click();
    await page.locator('[data-groups]').click();
    await expect(page.locator('.gg-list__card')).toHaveCount(1);
    await expect.poll(failed).toBe(3);
    await expect(broken('[data-gg-list]')).toHaveCount(0);
    await expect(page.locator('.gg-list__card')).toContainText('Bu matn');

    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await expect.poll(failed).toBe(7);
    await expect(broken('.gg-print')).toHaveCount(0);
    await expect(page.locator('.gg-print__cards > li')).toHaveCount(4);
});

test('chips whose picture failed show their names side by side, none over another', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await openBoard(page, pictured(6), { rules: { ...NOW, check: 'end' } });
    await start(page);
    for (let index = 0; index < 6; index += 1) {
        await expect(top(page)).toContainText(words.image_unavailable);
        await press(page, 2);
        await page.waitForTimeout(250);
    }
    await expect(page.locator('.gg-chip img')).toHaveCount(0);

    const { names, crossed } = await page.evaluate(() => {
        const chips = [...document.querySelectorAll('.gg-chip[data-id]')].filter((chip) => chip.offsetWidth);
        const boxes = chips.map((chip) => chip.getBoundingClientRect());

        return {
            names: chips.map((chip) => chip.textContent.trim()),
            crossed: boxes.flatMap((one, index) => boxes.slice(index + 1).filter((two) => one.left < two.right - 1 && two.left < one.right - 1 && one.top < two.bottom - 1 && two.top < one.bottom - 1)).length,
        };
    });

    expect(names).toEqual(Array.from({ length: 6 }, (_, index) => words.card_number.replace(':number', String(index + 1))));
    expect(crossed).toBe(0);
});

test('"Back" waits behind the open settings card and goes on working in the list of groups', async ({ page }) => {
    await ready(page, 2, { cards: 4, rules: { check: 'end' } });
    await press(page, 2);
    await page.waitForTimeout(300);

    const left = page.locator('[data-left]');
    const chips = page.locator('.gg-tray .gg-chip[data-id]');
    const back = page.getByRole('button', { name: words.undo, exact: true });

    await page.locator('[data-view-settings]').click();
    await expect(page.locator('[data-view-panel]')).toBeVisible();
    await back.click();
    await page.waitForTimeout(300);
    await expect(left).toHaveText('3');
    await expect(chips).toHaveCount(1);

    await expect(page.locator('[data-view-panel]')).toBeHidden();
    await page.locator('[data-view-settings]').click();
    await page.locator('[data-groups]').click();
    await page.locator('.gg-list__back').click();
    await expect(page.locator('.gg-list__back')).toHaveCount(0);
    await expect(left).toHaveText('4');
    await expect(chips).toHaveCount(0);
    await page.locator('[data-modal-cancel]:visible').click();

    await press(page, 2);
    await expect(left).toHaveText('3');
    await page.waitForTimeout(300);
    await back.click();
    await expect(left).toHaveText('4');
});

test('rules chosen on a device that cannot store them are the rules of the round and of the next one', async ({ page }) => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.clock.install();
    await openBoard(page, sized(2, 2));
    await page.evaluate(() => {
        Storage.prototype.setItem = () => {
            throw new DOMException('full', 'QuotaExceededError');
        };
    });

    const requests = await stubCheck(page, 2);
    const boards = page.locator('.gg-board');
    const time = page.locator('[data-time]');

    await page.clock.runFor(400);
    await does(page, 'rules').click();
    await page.clock.runFor(400);
    for (const [row, value] of [['check', 'end'], ['time', '1'], ['teams', '2']]) await page.locator(`[data-rule="${row}"] [data-value="${value}"]`).click();
    await page.locator('[data-modal-cancel]:visible').click();
    await page.clock.runFor(400);
    await expect(boards).toHaveCount(2);
    await expect(time).toHaveText('01:00');
    await does(page, 'start').click();
    await page.clock.runFor(400);
    await press(page, 2);
    await page.clock.runFor(1500);
    await expect(board(page, 1).locator('.gg-chip[data-id]')).toHaveCount(1);
    expect(requests).toHaveLength(0);

    for (let index = 0; index < 70 && ! await page.locator('#teamsWindow').isVisible(); index += 1) {
        await page.clock.runFor(1000);
        await page.waitForTimeout(10);
    }
    await page.clock.runFor(700);
    await page.locator('#teamsWindow [data-play-again]').click();
    await page.clock.runFor(400);
    await expect(boards).toHaveCount(2);
    await expect(time).toHaveText('01:00');
    requests.length = 0;
    await press(page, 2);
    await page.clock.runFor(1500);
    await expect(board(page, 1).locator('.gg-chip[data-id]')).toHaveCount(1);
    expect(requests).toHaveLength(0);
});

test('two teams at the end: equal scores are a draw without times when the clock sent the cards of one side', async ({ page }) => {
    const requests = await ready(page, 2, { cards: 2, size: [1366, 768], clock: true, rules: { check: 'end', time: 1, teams: 2 } });
    const windowOf = page.locator('#teamsWindow');

    for (const team of [1, 2]) {
        for (let index = 0; index < 2; index += 1) {
            await press(page, 2, { team });
            await page.clock.runFor(400);
        }
    }
    await board(page, 1).locator('[data-do="check"]').click();
    await expect.poll(() => requests.length).toBe(1);
    await page.clock.runFor(3000);
    await expect(board(page, 1).locator('.gg-seat')).toHaveAttribute('data-kind', 'ready');
    for (let index = 0; index < 70 && ! await windowOf.isVisible(); index += 1) {
        await page.clock.runFor(1000);
        await page.waitForTimeout(10);
    }
    expect(requests).toHaveLength(2);
    await expect(windowOf.locator('[data-result-title]')).toHaveText(words.draw);
    await expect(windowOf).toContainText('100');
    expect(await windowOf.textContent()).not.toMatch(/\d\d:\d\d/);
});
