import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { openRoom } from './support/online-tug-room.mjs';
import { QUIZ, insideTheScreen, openRound } from './support/tug-round.mjs';

const PLAY_AGAIN = { uz: 'Qayta o\'ynash', ru: 'Играть снова', de: 'Nochmal spielen', es: 'Jugar de nuevo', en: 'Play again' };
const CREATE = { uz: 'Yaratish', ru: 'Создать', de: 'Erstellen', es: 'Crear', en: 'Create' };
const PHONES = [[568, 320], [640, 360], [667, 375], [734, 343], [740, 360], [812, 375], [844, 390], [878, 412], [932, 430]];
const OFFER_PHONES = [[800, 360], [870, 345], [877, 411], [896, 360], [915, 363], [932, 350]];
const CARD_PHONES = [[812, 375], [844, 390], [877, 411], [878, 412], [932, 430]];

const box = (page, selector) => page.locator(selector).evaluate((node) => {
    const { left, top, right, bottom } = node.getBoundingClientRect();

    return { left, top, right, bottom };
});

const panels = (page) => page.locator('.calculator-panel').evaluateAll((nodes) => nodes.map((node) => {
    const { left, top, right, bottom } = node.getBoundingClientRect();

    return { left, top, right, bottom };
}));

const expectSameEdges = (one, other, edges, name) => {
    for (const edge of edges) {
        expect(Math.abs(one[edge] - other[edge]), `${name} ${edge}`).toBeLessThanOrEqual(1);
    }
};

const offerShape = (page) => page.locator('#winnerDisplay [data-result-offer]').evaluate((offer) => {
    const title = offer.querySelector('strong');

    return {
        short: 'compact' in offer.dataset,
        under: offer.querySelector('.game-result__create').getBoundingClientRect().top >= title.getBoundingClientRect().bottom,
        lines: Math.round(title.offsetHeight / parseFloat(getComputedStyle(title).lineHeight)),
    };
});

const apart = (one, other) => one.right <= other.left || other.right <= one.left || one.bottom <= other.top || other.bottom <= one.top;

const darkness = async (page, points) => {
    const picture = (await page.screenshot({ scale: 'css' })).toString('base64');

    return page.evaluate(async ([data, spots]) => {
        const image = await createImageBitmap(await (await fetch(`data:image/png;base64,${data}`)).blob());
        const canvas = document.createElement('canvas');
        canvas.width = image.width;
        canvas.height = image.height;
        const context = canvas.getContext('2d');
        context.drawImage(image, 0, 0);

        return spots.map(([x, y]) => Math.max(...context.getImageData(x, y, 1, 1).data.slice(0, 3)));
    }, [picture, points]);
};

const litCard = (page) => page.locator('#winnerDisplay').evaluate((root) => {
    const hole = getComputedStyle(root, '::before');
    const top = parseFloat(hole.top);
    const side = (window.innerWidth - parseFloat(hole.width)) / 2;

    return { left: side, top, right: side + parseFloat(hole.width), bottom: top + parseFloat(hole.height) };
});

const expectLitArena = async (page) => {
    const arena = await box(page, '.arena-container');
    const lit = await litCard(page);

    for (const edge of ['left', 'top', 'right', 'bottom']) {
        expect(Math.abs(lit[edge] - arena[edge]), edge).toBeLessThanOrEqual(1);
    }

    const [middle, left, right] = await darkness(page, [
        [Math.round((arena.left + arena.right) / 2), Math.round(arena.bottom - 6)],
        [Math.round(arena.left - 12), Math.round(arena.bottom - 6)],
        [Math.round(arena.right + 12), Math.round(arena.bottom - 6)],
    ]);
    expect(middle).toBeGreaterThan(200);
    expect(Math.max(left, right)).toBeLessThan(90);

    return arena;
};

const winRound = async (page) => {
    const right = page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] });

    await expect(async () => {
        await right.tap({ timeout: 300 }).catch(() => {});
        await expect(page.locator('#winnerDisplay')).toBeVisible({ timeout: 100 });
    }).toPass({ timeout: 20_000 });
};

const brokenWords = (page, selector) => page.locator(selector).evaluateAll((nodes) => nodes.flatMap((node) => {
    const range = document.createRange();
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    const { left, right } = node.getBoundingClientRect();
    const bad = [];

    while (walker.nextNode()) {
        if (getComputedStyle(walker.currentNode.parentElement).clipPath === 'inset(50%)') {
            continue;
        }

        for (const word of walker.currentNode.data.matchAll(/\S+/g)) {
            range.setStart(walker.currentNode, word.index);
            range.setEnd(walker.currentNode, word.index + word[0].length);
            const rects = [...range.getClientRects()];

            if (new Set(rects.map((rect) => Math.round(rect.top))).size > 1 || rects.some((rect) => rect.left < left || rect.right > right)) {
                bad.push(word[0]);
            }
        }
    }

    return bad;
}));

for (const [width, height] of [...PHONES, ...OFFER_PHONES]) {
    test.describe(`tug of war on a phone held sideways, ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            test(`leaves the winners uncovered between the score and the buttons${notice ? ', with the cookie notice unanswered' : ''}`, async ({ page }) => {
                await openRound(page, { notice });
                const inPlay = await box(page, '#homeBtn');
                const arenaInPlay = await box(page, '.arena-container');
                const [left, right] = await panels(page);
                await winRound(page);
                await page.waitForTimeout(500);

                expect(await box(page, '#homeBtn')).toEqual(inPlay);
                const arena = await expectLitArena(page);
                expectSameEdges(arena, arenaInPlay, ['left', 'top', 'right', 'bottom'], 'the picture');
                await expect(page.locator('#winnerDisplay .game-result__trophy')).toBeVisible({ visible: height >= 350 });

                for (const locale of Object.keys(PLAY_AGAIN)) {
                    await page.evaluate((name) => window.i18n.selectLanguage(name), locale);
                    await expect(page.locator('#playAgainText')).toHaveText(PLAY_AGAIN[locale]);

                    for (const [part, panel] of [['.game-result__summary', left], ['.game-result__choices', right]]) {
                        const card = page.locator(`#winnerDisplay ${part}`);

                        expectSameEdges(await box(page, `#winnerDisplay ${part}`), panel, ['left', 'top', 'right', 'bottom'], `${locale} ${part}`);
                        await expect(card).toHaveCSS('background-color', 'rgb(26, 34, 51)');
                        await expect(card).toHaveCSS('border-top-width', '1px');
                    }

                    await expect(page.locator('#winnerDisplay [data-result-offer]'), locale).toBeVisible({ visible: height > 340 });
                    await expect(page.locator('#resultCreateBtn'), locale).toHaveAccessibleName(height > 340 ? CREATE[locale] : '');

                    if (height > 340) {
                        const offer = await offerShape(page);

                        expect(offer.lines, locale).toBeLessThanOrEqual(2);
                        expect(offer.under, locale).toBe(! offer.short);

                        if (width < 800 || CARD_PHONES.some((size) => size.join() === [width, height].join())) {
                            expect(offer.short, locale).toBe(width < 800);
                        }
                    }

                    const heights = await page.locator('#winnerDisplay .game-result__action, #winnerDisplay .game-result__link').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().height));
                    expect(heights, locale).toHaveLength(6);
                    expect(Math.min(...heights), locale).toBeGreaterThanOrEqual(40);

                    const controls = await insideTheScreen(page, '.game-result__action, .game-result__link, .game-result__create, .game-result__team, #winnerDisplay [data-result-title], #homeBtn, #viewSettingsBtn, #langToggle');
                    expect(controls.length, locale).toBeGreaterThanOrEqual(12);
                    expect(controls.filter((control) => ! control.whole || ! control.reached), locale).toEqual([]);
                    expect(await brokenWords(page, '.game-result__action, .game-result__link, .game-result__offer-copy strong, .game-result__create, .game-result__team-name, #winnerDisplay [data-result-title]'), locale).toEqual([]);
                    expect(await page.locator('#winnerDisplay').evaluate((root) => root.scrollHeight - root.clientHeight), locale).toBeLessThanOrEqual(0);
                }
            });
        }
    });
}

test.describe('tug of war on a phone held sideways', () => {
    test.use({ viewport: { width: 740, height: 360 }, hasTouch: true, isMobile: true });

    test('lights the whole arena when the teacher has made the board smaller', async ({ page }) => {
        await openRound(page);
        const full = await box(page, '.arena-container');
        await page.evaluate(() => {
            for (let step = 0; step < 4; step += 1) {
                document.getElementById('zoomOutBtn').click();
            }
        });
        await page.waitForTimeout(400);
        expect((await box(page, '.arena-container')).right - full.right).toBeLessThan(-4);
        await winRound(page);
        await page.waitForTimeout(500);
        await expectLitArena(page);
    });

    for (const [width, height] of [[568, 320], [667, 375], [740, 360], [800, 360], [812, 375], [844, 390]]) {
        test(`keeps the word for a draw whole at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await page.clock.install();
            await openRound(page);
            await page.clock.fastForward(61_000);
            await expect(page.locator('#winnerDisplay')).toBeVisible({ timeout: 2_000 });

            for (const locale of Object.keys(PLAY_AGAIN)) {
                await page.evaluate((name) => window.i18n.selectLanguage(name), locale);
                await expect(page.locator('#playAgainText')).toHaveText(PLAY_AGAIN[locale]);
                expect(await brokenWords(page, '#winnerDisplay [data-result-title]'), locale).toEqual([]);
            }
        });
    }

    for (const [width, height] of [[740, 360], [870, 345]]) {
        test(`the short offer opens the builder from its title and its button at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openRound(page);
            await winRound(page);
            await page.evaluate(() => window.i18n.selectLanguage('de'));
            await page.waitForTimeout(500);
            expect((await offerShape(page)).short).toBe(true);

            const seen = await page.locator('#winnerDisplay [data-result-offer]').evaluate((offer) => {
                const link = offer.querySelector('#resultCreateBtn');
                const title = offer.querySelector('strong').getBoundingClientRect();

                return {
                    width: link.getBoundingClientRect().width,
                    title: link.contains(document.elementFromPoint((title.left + title.right) / 2, (title.top + title.bottom) / 2)),
                };
            });
            expect(seen).toEqual({ width: 44, title: true });
        });
    }

    for (const [width, height] of [[568, 280], [640, 280], [740, 280]]) {
        test(`shows the four actions without scrolling at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openRound(page);
            await winRound(page);
            await page.waitForTimeout(500);
            const controls = await insideTheScreen(page, '#winnerDisplay .game-result__action, #homeBtn, #viewSettingsBtn, #langToggle');
            expect(controls).toHaveLength(7);
            expect(controls.filter((control) => ! control.whole || ! control.reached)).toEqual([]);
            expect(await page.locator('#winnerDisplay').evaluate((root) => root.scrollHeight - root.clientHeight)).toBeLessThanOrEqual(0);
        });
    }

    for (const [width, height] of [[568, 320], [640, 360], [667, 375], [734, 343], [740, 360], [800, 360], [878, 412]]) {
        test(`keeps the notice about saving off the actions, which stand still, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openRound(page);
            await winRound(page);
            await page.evaluate(() => window.i18n.selectLanguage('de'));
            await page.waitForTimeout(500);
            const actions = await box(page, '#winnerDisplay .game-result__actions');
            await page.evaluate(() => {
                document.getElementById('winnerSaveNoticeText').textContent = window.i18n.t('resultSaveBlocked');
                document.getElementById('winnerSaveNotice').hidden = false;
            });
            await page.waitForTimeout(500);
            const notice = await box(page, '#winnerSaveNotice');
            expect(await box(page, '#winnerDisplay .game-result__actions')).toEqual(actions);

            for (const part of ['.game-result__summary', '.game-result__choices']) {
                expect(apart(notice, await box(page, `#winnerDisplay ${part}`)), part).toBe(true);
            }

            const bar = await box(page, '.game-play-topbar');
            expect(notice.top).toBeGreaterThanOrEqual(bar.top);
            expect(notice.bottom).toBeLessThanOrEqual(bar.bottom);
            expect(notice.left).toBeGreaterThanOrEqual(0);
            expect(notice.right).toBeLessThanOrEqual(width);
        });
    }
});

test.describe('online tug of war on a phone held sideways', () => {
    test.beforeAll(() => {
        test.setTimeout(150_000);
        gamePages();
    });

    for (const size of [[568, 320], [667, 375], [740, 360], [844, 390], [878, 412]]) {
        test(`leaves the middle to the players at ${size.join('x')}`, async ({ page }) => {
            const names = ['Максимилиан Воскресенский', 'Александра Константинова'];
            await openRoom(page, { status: 'finished', scores: [5, 2], winner: 'host', finishReason: 'rope', locale: 'ru', names, size });
            await expect(page.locator('#winnerModal')).toBeVisible();
            await page.waitForTimeout(500);

            const summary = await box(page, '#winnerModal .game-result__summary');
            const choices = await box(page, '#winnerModal .game-result__choices');
            expect(choices.left - summary.right).toBeGreaterThanOrEqual(size[0] * 0.24);
            expect(Math.abs((choices.left + summary.right - size[0]) / 2)).toBeLessThanOrEqual(1);

            for (const part of ['.game-result__summary', '.game-result__choices']) {
                await expect(page.locator(`#winnerModal ${part}`)).toHaveCSS('background-color', 'rgba(0, 0, 0, 0)');
                await expect(page.locator(`#winnerModal ${part}`)).toHaveCSS('border-top-width', '0px');
            }

            const controls = await insideTheScreen(page, '#winnerModal .game-result__action, #winnerModal .game-result__team, #viewCollapseBtn, #languageMenuBtn');
            expect(controls).toHaveLength(6);
            expect(controls.filter((control) => ! control.whole || ! control.reached)).toEqual([]);

            for (const corner of ['#viewCollapseBtn', '#languageMenuBtn']) {
                expect(apart(await box(page, corner), summary), corner).toBe(true);
            }
        });
    }
});
