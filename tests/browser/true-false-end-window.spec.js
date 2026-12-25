import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const RESOURCES = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../resources');
const ORIGIN = 'https://true-false-end-harness.test';
const SERVED = /^\/(true-false|js\/lib|css\/components)\/[\w.-]+\.(js|css)$/;
const NOTICE = { height: 74, gap: 12 };

const ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12l6 6L20 6"/></svg>';
const stat = (label, id) => `<div class="stat-item">${ICON}<div class="stat-info"><span class="stat-label">${label}</span><span class="stat-value" id="${id}">0</span></div></div>`;

const harness = () => `<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>true false end window harness</title>
<link rel="stylesheet" href="/true-false/style.css">
<style>
  *, *::before, *::after { transition: none !important; animation: none !important; }
  * { box-sizing: border-box; }
  .edugames-cookie-consent { position: fixed; inset: auto ${NOTICE.gap}px ${NOTICE.gap}px; z-index: 100110; height: ${NOTICE.height}px; background: #fff; }
</style>
<script>window.__TRUE_FALSE__ = ${JSON.stringify({
    questions: [{ id: 1, type: 'text', content: 'Statement', caption: null }],
    checkUrl: '/check',
    restartUrl: '/restart',
})};</script>
<script type="module" src="/true-false/script.js"></script>
</head>
<body>
<template data-icon-template="x">${ICON}</template>
<template data-icon-template="check">${ICON}</template>
<div class="zoom-wrapper"><main class="game-container"><div class="game-wrapper" id="cardStack"></div></main></div>
<div class="edugames-cookie-consent" id="cookieConsentBanner"></div>
<div class="overlay" id="overlay">
  <div class="win-modal" id="winModal">
    <div class="confetti" id="confetti"></div>
    <div class="trophy-icon">${ICON}</div>
    <h2>Раунд завершён</h2>
    <div class="stats-grid">${stat('Очки', 'finalScore')}${stat('Время', 'finalTime')}</div>
    <button class="replay-btn" id="replayBtn">${ICON} Играть снова</button>
  </div>
  <div class="game-over-modal" id="gameOverModal">
    <div class="game-over-icon">${ICON}</div>
    <h2>Игра завершена</h2>
    <p class="game-over-text">К сожалению, не дано ни одного правильного ответа</p>
    <div class="stats-grid">${stat('Время', 'gameOverTime')}</div>
    <button class="replay-btn" id="gameOverReplayBtn">${ICON} Играть снова</button>
  </div>
</div>
<script>document.documentElement.style.setProperty('--app-cookie-consent-reserve', '${NOTICE.height + NOTICE.gap}px');</script>
</body></html>`;

async function playToTheEnd(page, [width, height], correct) {
    await page.setViewportSize({ width, height });
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/play') {
            return route.fulfill({ contentType: 'text/html', body: harness() });
        }

        if (pathname === '/check' || pathname === '/restart') {
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ data: { correct } }) });
        }

        return SERVED.test(pathname)
            ? route.fulfill({
                contentType: pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
                path: path.join(RESOURCES, pathname),
            })
            : route.fulfill({ status: 404, body: '' });
    });
    await page.goto(`${ORIGIN}/play`);
    await expect(page.locator('#cookieConsentBanner')).toBeVisible();
    await page.locator('#yesBtn').click();
}

test.describe('True or false: the end of a round with the cookie notice open', () => {
    for (const { name, correct, modal, replay } of [
        { name: 'win', correct: true, modal: '#winModal', replay: '#replayBtn' },
        { name: 'game-over', correct: false, modal: '#gameOverModal', replay: '#gameOverReplayBtn' },
    ]) {
        for (const [width, height] of [
            [320, 454], [320, 568], [360, 470], [390, 844], [480, 320], [568, 320], [667, 375], [740, 300], [740, 360],
            [812, 375], [844, 340], [844, 390], [932, 430], [1366, 641],
        ]) {
            test(`the replay button of the ${name} window is whole and free at ${width}x${height}`, async ({ page }) => {
                await playToTheEnd(page, [width, height], correct);
                await expect(page.locator(modal)).toBeVisible();

                const button = await page.locator(replay).boundingBox();
                const covered = await page.locator(replay).evaluate((element) => {
                    const { left, right, top, bottom } = element.getBoundingClientRect();

                    return [top + 2, (top + bottom) / 2, bottom - 2]
                        .some((y) => ! element.contains(document.elementFromPoint((left + right) / 2, y)));
                });

                expect(covered).toBe(false);
                expect(button.y).toBeGreaterThanOrEqual(0);
                expect(button.y + button.height).toBeLessThanOrEqual(height);
                expect(button.height).toBeGreaterThanOrEqual(40);
            });

            test(`the longest result stays inside the ${name} window at ${width}x${height}`, async ({ page }) => {
                await playToTheEnd(page, [width, height], correct);
                await expect(page.locator(modal)).toBeVisible();

                const { outside, bottom } = await page.locator(modal).evaluate((element) => {
                    const values = [...element.querySelectorAll('.stat-value')];
                    values.forEach((value) => { value.textContent = value.id === 'finalScore' ? '1,200,000' : '59:59'; });
                    const frame = element.getBoundingClientRect();

                    return {
                        outside: [...element.querySelectorAll('h2, .stat-item, .stat-value, .replay-btn')].filter((part) => {
                            const { left, right } = part.getBoundingClientRect();

                            return left < frame.left || right > frame.right;
                        }).length,
                        bottom: element.querySelector('.replay-btn').getBoundingClientRect().bottom,
                    };
                });

                expect(outside).toBe(0);
                expect(bottom).toBeLessThanOrEqual(height);
            });
        }
    }

    test('the notice comes back with the next round', async ({ page }) => {
        await playToTheEnd(page, [844, 390], true);
        await expect(page.locator('#winModal')).toBeVisible();
        await expect(page.locator('#cookieConsentBanner')).toBeHidden();

        await page.locator('#replayBtn').click();

        await expect(page.locator('#winModal')).toBeHidden();
        await expect(page.locator('#cookieConsentBanner')).toBeVisible();
        await expect(page.locator('#yesBtn')).toBeEnabled();
    });
});
