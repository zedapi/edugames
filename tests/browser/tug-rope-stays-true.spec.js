import { expect, test } from '@playwright/test';
import { QUIZ, openRound } from './support/tug-round.mjs';

/**
 * The rope tells the score on every screen: its pull is measured for the arena it stands in, and
 * for a visitor who wants less motion it moves without a film.
 */
const pull = (page) => page.locator('#ropeContainer').evaluate((node) => {
    const [, sign, pixels] = node.style.transform.match(/([+-]) ([\d.]+)px/);

    return { share: Number(`${sign}${pixels}`) / node.parentElement.clientWidth, pixels: Number(pixels) };
});

const score = (page, value) => expect(page.locator('#leftScore')).toHaveText(String(value));

async function answerRight(page, value) {
    await page.locator('#leftQuizKeypad .quiz-btn:not([disabled])', { hasText: QUIZ.uz[1][0] }).tap();
    await score(page, value);
    await page.waitForTimeout(1_000);
}

test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

test('a phone that is turned keeps the pull in proportion and the typed answer', async ({ page }) => {
    await openRound(page);
    await answerRight(page, 1);
    await answerRight(page, 2);
    await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
    const upright = await pull(page);
    expect(upright.share).toBeLessThan(0);

    await page.setViewportSize({ width: 844, height: 390 });
    await expect.poll(async () => Math.abs((await pull(page)).share - upright.share)).toBeLessThan(0.005);

    await page.setViewportSize({ width: 390, height: 844 });
    await expect.poll(async () => (await pull(page)).pixels).toBeCloseTo(upright.pixels, 1);
    await score(page, 2);
});

test('a maths answer half typed survives the turn', async ({ page }) => {
    await openRound(page, { mode: 'math', operation: '+' });
    await page.locator('#leftMathKeypad [data-value="1"]').tap();
    await page.locator('#leftMathKeypad [data-value="2"]').tap();
    const question = await page.locator('#leftProblemText').textContent();
    await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());

    for (const [width, height] of [[390, 744], [844, 390], [390, 844]]) {
        await page.setViewportSize({ width, height });
        await page.waitForTimeout(400);
        await expect(page.locator('#leftMathAnswerDisplay')).toHaveText('12');
        await expect(page.locator('#leftProblemText')).toHaveText(question);
    }
});

test('less motion means no film at all, a still that stays and a rope that moves', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const films = [];
    page.on('request', (request) => /\/main\.[^/]*mp4$/.test(request.url()) && films.push(request.url()));
    await openRound(page);
    await answerRight(page, 1);

    expect(films).toEqual([]);
    expect(await page.locator('#ropeVideo').evaluate((film) => ({ paused: film.paused, source: film.hasAttribute('src'), still: Boolean(film.poster), shown: film.getClientRects().length > 0 })))
        .toEqual({ paused: true, source: false, still: true, shown: true });
    expect((await pull(page)).share).toBeLessThan(0);
});
