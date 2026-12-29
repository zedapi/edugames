import { expect, test } from '@playwright/test';
import { openGame } from './support/game-pages.mjs';
import { board, card, does, frames, group, labelsOf, openBoard, payloadOf, playAll, press, sized, start, stubCheck, top, topId, trays, variant } from './support/grouping-page.mjs';

const NOW = { check: 'now', time: 0, hearts: 0, teams: 1 };
const LANGUAGES = ['uz', 'en', 'ru', 'de', 'es'];
const SCREENS = [[1440, 900], [1280, 640], [1024, 768], [820, 860], [768, 1024], [390, 844], [320, 568], [740, 360], [667, 375], [844, 390], [568, 320]];
const FORTY = ['Tabiatda uchraydigan yovvoyi hayvonlar', 'Odamlar uyida boqiladigan uy hayvonlari', 'Suvda yashaydigan baliqlar va mollyuska', 'Osmonda uchadigan katta va kichik qush'];
const LONG = 'Bu matn ancha uzun: unda bir nechta gap bor va o\'quvchi uni oxirigacha o\'qib, keyin qaysi guruhga tegishli ekanini o\'ylab topishi kerak. ';
const resultWindow = (page) => page.locator('#resultWindow');
const settings = async (page) => {
    await page.locator('[data-view-settings]').click();
    await expect(page.locator('[data-view-panel]')).toBeVisible();
};

const crossings = (page) => page.evaluate(() => {
    const box = (node) => node.getBoundingClientRect();
    const shown = (node) => box(node).width > 0 && getComputedStyle(node).visibility !== 'hidden';
    const controls = [...document.querySelectorAll('.view-home-btn, .view-settings-btn, .gg-tool, .gg-plate')].filter(shown);
    const fields = [...document.querySelectorAll('.gg-tray, .gg-pile, .gg-panel, #cookieConsentBanner .edugames-cookie-consent__card')].filter(shown);
    const cross = (a, b) => Math.min(a.right, b.right) - Math.max(a.left, b.left) > 1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 1;
    const view = document.querySelector('.gg-boards').getBoundingClientRect();
    const clip = (node) => {
        const { left, right, top, bottom } = box(node);

        return node.closest('.gg-boards') ? { left, right, top: Math.max(top, view.top), bottom: Math.min(bottom, view.bottom) } : { left, right, top, bottom };
    };
    const found = [];

    controls.forEach((control) => fields.forEach((field) => {
        if (cross(clip(control), clip(field))) found.push(`${control.className} x ${field.className} ${field.getAttribute('aria-label') ?? ''}`);
    }));
    controls.forEach((control, index) => controls.slice(index + 1).forEach((other) => {
        if (cross(box(control), box(other))) found.push(`${control.className} x ${other.className}`);
    }));
    [...controls, ...fields].forEach((node) => {
        const { left, right } = box(node);

        if (left < -0.5 || right > innerWidth + 0.5) found.push(`${node.className} leaves the screen`);
    });
    if (document.documentElement.scrollWidth > innerWidth) found.push('the page scrolls sideways');

    return found;
});

for (const check of ['now', 'end']) {
    test(`controls cross no tray, card or notice at any size, checked ${check === 'now' ? 'at once' : 'at the end'}`, async ({ page }) => {
        test.setTimeout(180000);

        for (const notice of [false, true]) {
            for (const groups of [2, 3, 5, 8]) {
                await openBoard(page, sized(groups, 12), { notice, rules: { ...NOW, check } });
                await stubCheck(page, groups);
                await start(page);
                await press(page, groups);
                for (const [width, height] of SCREENS) {
                    await page.setViewportSize({ width, height });
                    await frames(page, 5);
                    expect(await crossings(page), `${groups} groups ${width}x${height} notice ${notice}`).toEqual([]);
                }
                await page.unrouteAll({ behavior: 'ignoreErrors' });
            }
        }
    });
}

test('the board scrolls only when the floors do not fit, and Start is whole in the first view', async ({ page }) => {
    for (const notice of [false, true]) {
        for (const groups of [2, 3, 4, 6, 8]) {
            await openBoard(page, sized(groups, 12), { notice });

            for (const [width, height] of SCREENS) {
                await page.setViewportSize({ width, height });
                await frames(page, 5);

                const state = await page.evaluate(() => {
                    const boards = document.querySelector('.gg-boards');
                    const view = boards.getBoundingClientRect();
                    const buttons = [...document.querySelectorAll('.gg-panel button')].map((node) => node.getBoundingClientRect());
                    const panel = document.querySelector('.gg-panel');

                    return {
                        scrolls: boards.scrollHeight > boards.clientHeight + 1,
                        whole: buttons.length === 2 && buttons.every((box) => box.top >= view.top && box.bottom <= view.bottom + 0.5 && box.height >= 44),
                        fits: panel.scrollHeight <= panel.clientHeight + 1,
                        low: Math.min(...[...document.querySelectorAll('.gg-tray')].map((node) => node.offsetHeight)),
                        deck: document.querySelector('.gg-deck').offsetHeight,
                    };
                });
                const name = `${groups} groups ${width}x${height} notice ${notice}`;

                expect(state.whole, name).toBe(true);
                expect(state.fits, name).toBe(true);
                expect(state.low, name).toBeGreaterThanOrEqual(44);
                expect(state.deck, name).toBeGreaterThanOrEqual(104);
                if (! notice) expect(state.scrolls, name).toBe(false);
            }

            await page.unrouteAll({ behavior: 'ignoreErrors' });
        }
    }
});

for (const [width, height] of [[568, 320], [667, 375], [740, 360], [844, 390], [1024, 768], [390, 844], [320, 568]]) {
    test(`the open settings card is whole inside the screen at ${width}x${height}`, async ({ page }) => {
        await page.setViewportSize({ width, height });

        for (const [groups, check] of [[4, 'now'], [4, 'end'], [3, 'now']]) {
            await openBoard(page, sized(groups, 12), { rules: { ...NOW, check } });
            await settings(page);
            await page.waitForTimeout(300);

            const box = await page.locator('[data-view-panel]').evaluate((node) => {
                const { left, right, top, bottom } = node.getBoundingClientRect();

                return { left, right, top, bottom, hidden: node.scrollHeight - node.clientHeight, gear: document.querySelector('.view-settings-btn').getBoundingClientRect().top };
            });

            expect(box.left).toBeGreaterThanOrEqual(0);
            expect(box.top).toBeGreaterThanOrEqual(0);
            expect(box.right).toBeLessThanOrEqual(width);
            expect(box.bottom).toBeLessThanOrEqual(box.gear);
            expect(box.hidden, `${groups} groups ${check}`).toBeLessThanOrEqual(1);
            await page.unrouteAll({ behavior: 'ignoreErrors' });
        }
    });
}

const names = (page) => page.evaluate(() => [...document.querySelectorAll('.gg-tray')].map((tray) => {
    const name = tray.querySelector('.gg-tray__name');
    const range = document.createRange();
    const badge = tray.querySelector('.gg-tray__count').getBoundingClientRect();
    const head = tray.querySelector('.gg-tray__head').getBoundingClientRect();
    const chips = [...tray.querySelectorAll('.gg-chip')].map((chip) => chip.getBoundingClientRect()).filter((box) => box.width > 0);
    const box = tray.getBoundingClientRect();

    range.selectNodeContents(name);

    const lines = [...range.getClientRects()];

    return {
        text: name.textContent,
        cut: name.scrollHeight > name.clientHeight + 2 || name.scrollWidth > name.clientWidth + 1,
        crossed: lines.some((line) => Math.min(line.right, badge.right) - Math.max(line.left, badge.left) > 1 && Math.min(line.bottom, badge.bottom) - Math.max(line.top, badge.top) > 5),
        outside: head.top < box.top - 0.5 || head.bottom > box.bottom + 0.5 || badge.bottom > box.bottom + 0.5,
        under: chips.some((chip) => chip.top < head.bottom - 0.5 || chip.bottom > box.bottom + 0.5),
    };
}));

test('names of 40 characters are whole at 390x844 with two to four groups and 24 at 320x568 with eight', async ({ page }) => {
    for (const [groups, width, height, list] of [[2, 390, 844, FORTY], [3, 390, 844, FORTY], [4, 390, 844, FORTY], [8, 320, 568, ['Uy va yovvoyi hayvonlar', 'Sut va sut mahsulotlari']]]) {
        await page.setViewportSize({ width, height });
        await openBoard(page, sized(groups, 12, { names: list }));

        for (const [index, tray] of (await names(page)).entries()) {
            expect(list, `${groups} groups: ${tray.text}`).toContain(tray.text);
            expect(tray, `${groups} groups, tray ${index}`).toMatchObject({ cut: false, crossed: false, outside: false });
        }
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('a word that fits its tray is never broken', async ({ page }) => {
    const list = ['Dushanba', 'Chorshanba', 'Hasharotlar', 'Payshanba', 'Sabzavotlar', 'Shirinliklar', 'Yakshanba', 'Antarktida'];

    for (const [groups, width, height] of [[7, 568, 320], [8, 568, 320], [8, 667, 375], [7, 320, 568], [8, 390, 844], [5, 740, 360]]) {
        await page.setViewportSize({ width, height });
        await openBoard(page, sized(groups, 12, { names: list }));
        expect(await page.locator('.gg-tray__name').evaluateAll((nodes) => nodes.filter((node) => {
            const range = document.createRange();

            range.selectNodeContents(node);

            return new Set([...range.getClientRects()].map((box) => Math.round(box.top))).size > 1;
        }).map((node) => node.textContent)), `${groups} groups ${width}x${height}`).toEqual([]);
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('a name that cannot fit ends in "…", twins keep their ends, and the whole name is in the label and the list', async ({ page }) => {
    const wide = (end) => `${'W'.repeat(12)} `.repeat(9).trim() + ` ${end}`;
    const list = [wide('BIR'), wide('IKKI'), 'Qisqa', 'Kalta'];

    for (const [width, height] of [[390, 844], [320, 568], [740, 360], [1280, 640]]) {
        await page.setViewportSize({ width, height });
        await openBoard(page, sized(4, 12, { names: list }));

        const seen = await names(page);

        expect(seen.map(({ text }) => text).filter((text) => text.startsWith('…')).map((text) => text.split(' ').at(-1)).sort(), `${width}x${height}`).toEqual(['BIR', 'IKKI']);
        seen.forEach((tray) => expect(tray, `${width}x${height}`).toMatchObject({ cut: false, crossed: false, outside: false }));
        expect(await trays(page).evaluateAll((nodes) => nodes.map((node) => node.getAttribute('aria-label')).sort()[0])).toContain(list[0]);
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }

    await settings(page);
    await page.locator('[data-groups]').click();
    await expect(page.locator('[data-gg-list]')).toContainText(list[1]);
});

test('chips never run under the plate or out of the tray, and what does not fit is counted', async ({ page }) => {
    test.setTimeout(90000);

    for (const [groups, width, height] of [[2, 320, 568], [4, 390, 844], [4, 740, 360], [8, 1440, 900]]) {
        await page.setViewportSize({ width, height });
        await openBoard(page, sized(groups, 32, { texts: ['Yo\'lbars', 'Bo\'ri', 'Dengiz toshbaqasi'] }), { rules: { ...NOW, check: 'end' } });
        await start(page);
        await playAll(page, groups);
        await page.waitForTimeout(500);

        const seen = await names(page);

        seen.forEach((tray) => expect(tray, `${groups} groups ${width}x${height}`).toMatchObject({ under: false, crossed: false }));

        const counts = await trays(page).evaluateAll((nodes) => nodes.map((node) => {
            const all = node.querySelectorAll('.gg-chip[data-id]').length;
            const hidden = [...node.querySelectorAll('.gg-chip[data-id]')].filter((chip) => chip.hidden).length;
            const more = node.querySelector('.gg-chip--more:not([hidden])')?.textContent ?? '+0';

            return [all === 32 / nodes.length, Number(node.querySelector('.gg-tray__count').textContent) === all, more === `+${hidden}`];
        }));

        expect(counts.flat().every(Boolean), JSON.stringify(counts)).toBe(true);
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});

for (const [width, height] of [[320, 568], [740, 360], [390, 844], [1280, 640]]) {
    test(`texts of 200 and 323 characters stay readable or open whole at ${width}x${height}`, async ({ page }) => {
        await page.setViewportSize({ width, height });

        for (const length of [200, 323]) {
            const text = LONG.repeat(4).slice(0, length).trim();

            await openBoard(page, sized(3, 6, { texts: [text] }));
            await start(page);
            await page.waitForTimeout(250);

            const face = await top(page).evaluate((node) => {
                const words = node.querySelector('.gg-card__text');
                const box = node.getBoundingClientRect();
                const inner = [...node.children].map((child) => child.getBoundingClientRect());

                return {
                    size: parseFloat(getComputedStyle(words).fontSize),
                    cut: words.scrollHeight > words.clientHeight + 2,
                    more: Boolean(node.querySelector('.gg-card__more')),
                    inside: inner.every((child) => child.top >= box.top && child.bottom <= box.bottom),
                };
            });

            expect(face.size).toBeGreaterThanOrEqual(16);
            expect(face.inside).toBe(true);
            expect(face.cut).toBe(face.more);

            if (face.more) {
                await top(page).locator('.gg-card__more').click();
                await expect(page.locator('[data-gg-read]')).toHaveText(text);
                await page.locator('[data-modal-cancel]:visible').click();
                await expect(page.locator('[data-gg-read]')).toBeHidden();
            }
            await page.unrouteAll({ behavior: 'ignoreErrors' });
        }
    });
}

test('every button label is whole in five languages at 320 px, in the panel, the tools, the rules and the result', async ({ page }) => {
    test.setTimeout(90000);
    await page.setViewportSize({ width: 320, height: 568 });

    const broken = () => page.evaluate(() => [...document.querySelectorAll('.gg-button, .gg-tool, .game-setup__option, .game-setup__start, .game-setup__cancel, .game-result__action, .game-settings__row, .game-play-topbar__pill')]
        .filter((node) => node.getBoundingClientRect().width > 0)
        .filter((node) => node.scrollWidth > node.clientWidth + 1 || node.getBoundingClientRect().right > innerWidth + 0.5 || node.getBoundingClientRect().left < -0.5)
        .map((node) => node.textContent.trim()));
    const crossed = () => page.evaluate(() => {
        const boxes = [...document.querySelectorAll('[data-rules] .game-setup__option')].map((node) => [node.textContent.trim(), node.getBoundingClientRect()]);

        return boxes.flatMap(([name, a], index) => boxes.slice(index + 1)
            .filter(([, b]) => a.left < b.right - 0.5 && b.left < a.right - 0.5 && a.top < b.bottom - 0.5 && b.top < a.bottom - 0.5)
            .map(([other]) => `${name} / ${other}`));
    });

    for (const base of LANGUAGES) {
        await openBoard(page, sized(4, 4, { base }), { rules: { ...NOW, check: 'end' } });
        await stubCheck(page, 4);
        expect(await broken(), `${base} start`).toEqual([]);
        await page.waitForTimeout(260);
        await does(page, 'rules').click();
        await expect(page.locator('[data-rules]')).toBeVisible();
        expect(await broken(), `${base} rules`).toEqual([]);
        expect(await crossed(), `${base} rules`).toEqual([]);
        await page.locator('[data-rules-start]').click();
        await expect(does(page, 'start')).toHaveCount(0);
        await press(page, 4);
        await page.waitForTimeout(100);
        expect(await broken(), `${base} tools`).toEqual([]);
        await playAll(page, 4);
        await page.waitForTimeout(300);
        expect(await broken(), `${base} check`).toEqual([]);
        await does(page, 'check').click();
        await expect(resultWindow(page)).toBeVisible();
        expect(await broken(), `${base} result`).toEqual([]);
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('the rules are kept on the device, a broken value falls back, and what cannot be is dimmed with its reason', async ({ page }) => {
    const words = labelsOf('uz');

    await page.setViewportSize({ width: 1366, height: 768 });
    await openBoard(page, sized(2, 6));
    await page.waitForTimeout(260);
    await does(page, 'rules').click();

    const option = (row, value) => page.locator(`[data-rule="${row}"] [data-value="${value}"]`);

    await expect(option('check', 'now')).toBeFocused();
    await option('hearts', '3').click();
    await option('teams', '2').click();
    await option('time', '2').click();
    await expect(option('hearts', '3')).toHaveAttribute('aria-pressed', 'true');
    await option('check', 'end').click();
    await expect(option('hearts', '3')).toHaveAttribute('aria-disabled', 'true');
    await expect(page.locator('#grouping-hint-hearts')).toHaveText(words.hearts_need_now);
    await page.locator('[data-modal-cancel]:visible').click();
    await expect(page.locator('.gg-board')).toHaveCount(2);
    await expect(does(page, 'rules')).toBeFocused();
    await page.reload();
    await expect(page.locator('.gg-board')).toHaveCount(2);
    await expect(page.locator('[data-time]')).toHaveText('02:00');

    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('.gg-board')).toHaveCount(1);
    await page.waitForTimeout(260);
    await does(page, 'rules').click();
    await expect(option('teams', '2')).toHaveAttribute('aria-disabled', 'true');
    await expect(page.locator('#grouping-hint-teams')).toHaveText(words.teams_need_screen);

    await page.evaluate(() => localStorage.setItem('edugames:grouping:rules', '{"check":"never","time":7,"hearts":-1,"teams":9}'));
    await page.reload();
    await expect(page.locator('[data-time]')).toHaveText('00:00');
    await expect(page.locator('.gg-board')).toHaveCount(1);
});

test('the first round deals the order of the server, the second team its own', async ({ page }) => {
    await page.setViewportSize({ width: 1366, height: 768 });

    const name = sized(2, 6);
    const { elements, second_order: second } = payloadOf(name);

    await openBoard(page, name, { rules: { ...NOW, teams: 2 } });
    await start(page);
    expect(await topId(page, 1)).toBe(elements[0].id);
    expect(await topId(page, 2)).toBe(second[0]);
});

test('without a second order the page still deals both teams', async ({ page }) => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await openBoard(page, variant('uz_no_second', (payload) => {
        delete payload.second_order;
        delete payload.play_revision;
    }, sized(2, 6)), { rules: { ...NOW, teams: 2 } });

    const requests = await stubCheck(page, 2);

    await start(page);
    await press(page, 2, { team: 2 });
    await expect.poll(() => requests.length).toBe(1);
    expect(requests[0].body.play_revision).toBeUndefined();
});

test('a tray whose picture is missing keeps its colour and still takes a card', async ({ page }) => {
    await openBoard(page, sized(2, 6, { picture: (index) => (index ? '/images/missing.webp' : '/images/games/29b63230-6348-5dfe-9a39-1e0c3122e1cb.webp') }));

    const requests = await stubCheck(page, 2);

    await expect(page.locator('.gg-tray.has-pic')).toHaveCount(1);
    await start(page);
    await press(page, 2);
    await press(page, 2);
    await expect.poll(() => requests.length).toBe(2);
});

test('a card picture that fails says so, can be loaded again, is sorted, and a wrong answer on it costs no heart', async ({ page }) => {
    let broken = true;
    const name = variant('uz_pictures', (payload) => {
        payload.elements = [card(0, 'Olma', '/images/late.webp'), card(1, '', '', true), card(2, 'Nok', '/images/late.webp')];
        payload.second_order = [202, 201, 200];
    });

    await openBoard(page, name, { rules: { ...NOW, hearts: 3 }, files: (path) => (path === '/images/late.webp' && ! broken ? new URL('../../public/images/games/grouping/sorted.webp', import.meta.url).pathname : null) });
    await stubCheck(page, 2);
    await start(page);
    await expect(top(page)).toContainText('Olma');
    await expect(top(page)).toContainText(labelsOf('uz').image_unavailable);
    broken = false;
    await top(page).locator('.gg-card__more').click();
    await expect(top(page).locator('img')).toBeVisible();
    await expect.poll(() => top(page).locator('img').evaluate((node) => node.naturalWidth)).toBeGreaterThan(0);
    await press(page, 2);
    await expect(top(page)).toContainText(labelsOf('uz').image_unavailable);
    await expect(top(page).locator('.gg-card__more')).toHaveCount(0);
    await press(page, 2, { right: false });
    await expect(page.locator('.gg-chip.is-bad')).toHaveCount(1);
    await page.waitForTimeout(900);
    await expect(page.locator('[data-hearts]')).toHaveText('3');
});

test('a picture without a caption is named by its position in the tray, the list and the live line', async ({ page }) => {
    const name = variant('uz_unnamed', (payload) => {
        payload.elements = [card(0, '', '/images/games/grouping/sorted.webp'), card(1, 'Nok')];
        payload.second_order = [201, 200];
    });
    const words = labelsOf('uz');
    const called = words.card_number.replace(':number', '1');

    await openBoard(page, name);
    await stubCheck(page, 2);
    await start(page);
    await expect(top(page).locator('img')).toHaveAttribute('alt', called);
    await press(page, 2);
    await expect(page.locator('[data-live]')).toContainText(`${called}: ${words.correct_state}`);
    await settings(page);
    await page.locator('[data-groups]').click();
    await expect(page.locator('.gg-list__card').first().locator('img')).toHaveAttribute('alt', called);
});

test('a picture on a card is never cropped', async ({ page }) => {
    const name = variant('uz_wide', (payload) => {
        payload.elements = payload.elements.slice(0, 4).map((item, index) => card(index, index ? '' : 'Yozuv', '/images/games/grouping/sorted.webp'));
    });

    for (const [width, height] of [[320, 568], [740, 360], [1440, 900]]) {
        await page.setViewportSize({ width, height });
        await openBoard(page, name);
        expect(await top(page).locator('img').evaluate((node) => {
            const box = node.getBoundingClientRect();
            const home = node.closest('.gg-card').getBoundingClientRect();

            return [getComputedStyle(node).objectFit, box.height > 30, box.bottom <= home.bottom];
        })).toEqual(['contain', true, true]);
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('formulas are set while the card is under the deck and the top card keeps its size', async ({ page }) => {
    await openBoard(page, sized(2, 6, { texts: ['`x^2 + 1`', 'Oddiy so\'z'] }));
    await start(page);
    await expect(top(page).locator('.mjx-chtml')).toBeVisible();

    const box = await top(page).evaluate((node) => [node.offsetWidth, node.offsetHeight]);

    await page.waitForTimeout(400);
    expect(await top(page).evaluate((node) => [node.offsetWidth, node.offsetHeight])).toEqual(box);
});

test('the result window: focus, Escape, the board stays as it ended, a tray opens the list @engines', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 640 });
    await openBoard(page, sized(2, 4));
    await stubCheck(page, 2);
    await start(page);
    await playAll(page, 2);
    await expect(resultWindow(page)).toBeVisible();
    await expect(resultWindow(page)).toContainText('100');
    await expect(page.locator('#teamsWindow')).toBeHidden();
    await page.waitForTimeout(700);
    await page.keyboard.press('Escape');
    await expect(resultWindow(page)).toBeHidden();
    await expect(page.locator('.gg-chip.is-ok')).toHaveCount(4);
    expect(await page.evaluate(() => document.activeElement.classList.contains('gg-board'))).toBe(true);
    await trays(page).first().click({ position: { x: 30, y: 30 } });
    await expect(page.locator('[data-gg-list] .gg-list__card.is-ok')).toHaveCount(4);
    await page.locator('[data-modal-cancel]:visible').click();
    await does(page, 'again').click();
    await expect(page.locator('.gg-chip[data-id]')).toHaveCount(0);
    await expect(page.locator('[data-score]')).toHaveText('0');
    expect(await topId(page)).toBeGreaterThan(0);
});

test('screen readers hear the card, how many are left and the verdict', async ({ page }) => {
    await openBoard(page, sized(2, 4));
    await stubCheck(page, 2);
    await start(page);

    const live = page.locator('[data-live]');
    const words = labelsOf('uz');

    await expect(live).toContainText(words.live_card.replace(':card', 'Mushuk').replace(':left', '4'));
    await press(page, 2);
    await expect(live).toContainText(`Mushuk: ${words.correct_state}`);
});

test('with less motion a round plays without flights and shaking', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await openBoard(page, sized(2, 4));
    await stubCheck(page, 2);
    await start(page);
    await press(page, 2, { right: false });
    expect(await page.evaluate(() => document.getAnimations().filter((item) => ! (item instanceof CSSTransition) && item.playState === 'running' && item.effect.target.closest('.gg-stage')).length)).toBe(0);
    await expect(page.locator('.gg-chip.is-bad .gg-sign')).toBeVisible();
    await page.waitForTimeout(700);
    await playAll(page, 2);
    await expect(resultWindow(page)).toBeVisible();
});

test('high contrast shows no picture behind text', async ({ page }) => {
    await page.emulateMedia({ contrast: 'more' });
    await openBoard(page, 'uz');
    for (const picture of await page.locator('.gg-tray__pic').all()) await expect(picture).toBeHidden();
});

test('a dark board prints a sheet of empty groups and all cards, dark on white', async ({ page }) => {
    await openBoard(page, 'uz', { theme: 'dark' });
    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await page.emulateMedia({ media: 'print' });
    await expect(page.locator('.gg-print__groups > li')).toHaveCount(2);
    await expect(page.locator('.gg-print__cards > li')).toHaveCount(payloadOf('uz').elements.length);
    await expect(page.locator('.gg-print__cards > li').first()).toBeVisible();
    for (const gone of ['.gg-stage', '.game-play-topbar', '.view-controls', '#cookieConsentBanner']) await expect(page.locator(gone)).toBeHidden();
    expect(await page.evaluate(() => [getComputedStyle(document.body).backgroundColor, getComputedStyle(document.querySelector('.gg-print')).color])).toEqual(['rgb(255, 255, 255)', 'rgb(16, 24, 40)']);
});

test('a closed guest gate makes the board, the start panel and the deck inert', async ({ page }) => {
    await openBoard(page, 'uz_gate');
    await expect(page.locator('[data-guest-gate-dialog]')).toBeVisible();
    expect(await page.locator('.gg-stage').evaluate((node) => node.inert || node.closest('[inert]') !== null)).toBe(true);
});

test('an empty set shows only the way back', async ({ page }) => {
    await openBoard(page, 'uz_empty', { ready: false });
    await expect(page.locator('.gg-empty')).toBeVisible();
    await expect(page.locator('.gg-stage')).toBeHidden();
    await expect(page.locator('.gg-empty__back')).toHaveAttribute('href', /\/games\//);
});

test('the note about left-out questions covers no tray', async ({ page }) => {
    for (const [width, height] of [[320, 568], [390, 844], [740, 360], [1440, 900]]) {
        await page.setViewportSize({ width, height });
        await openBoard(page, 'uz_note');
        await page.waitForTimeout(250);
        expect(await page.evaluate(() => {
            const note = document.querySelector('[data-game-projection-note]').getBoundingClientRect();

            return Math.min(...[...document.querySelectorAll('.gg-tray')].map((node) => node.getBoundingClientRect().top)) - note.bottom;
        }), `${width}x${height}`).toBeGreaterThanOrEqual(0);
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});

test('the rendered page of the server opens, plays and leaves by its home button', async ({ page }) => {
    test.setTimeout(120000);
    await page.setViewportSize({ width: 1280, height: 800 });
    await openGame(page, { game: 'grouping', size: [1280, 800], answer: { '/plays': { ok: true } } });
    await expect(does(page, 'start')).toBeVisible();
    await settings(page);
    for (const row of ['[data-sound]', '[data-fullscreen]', '[data-groups]', '[data-restart]']) await expect(page.locator(row)).toBeVisible();
    await page.locator('[data-sound]').click();
    await expect(page.locator('[data-sound]')).toHaveAttribute('aria-checked', 'false');
    await page.keyboard.press('Escape');
    await start(page);
    await expect(top(page)).toBeVisible();
    await expect(page.locator('.game-play-topbar__pill:visible')).toHaveCount(3);

    const home = new URL(await page.locator('.grouping-game').getAttribute('data-home-url'), page.url()).pathname;

    await Promise.all([page.waitForRequest((request) => request.isNavigationRequest() && new URL(request.url()).pathname === home), page.locator('[data-home]').click()]);
});
