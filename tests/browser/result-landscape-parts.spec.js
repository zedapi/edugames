import { expect, test } from '@playwright/test';
import { apart, box, brokenWords, expectLitArena, offerShape, PLAY_AGAIN, winRound } from './support/result-landscape.mjs';
import { insideTheScreen, openRound } from './support/tug-round.mjs';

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
