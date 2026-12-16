import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT } from './support/play-page.mjs';

const ORIGIN = 'https://probe.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff' };

const requests = [];
const serve = (route) => {
    const url = new URL(route.request().url());
    requests.push(url.pathname);
    if (url.origin !== ORIGIN) return route.abort();
    if (url.pathname === '/colors') return route.fulfill({ status: 200, contentType: 'text/html', body: readFileSync('/tmp/fg-page-colors.html', 'utf8') });
    if (url.pathname.startsWith('/uz/api/') || url.pathname.startsWith('/api/')) return route.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true,"words":[]}' });
    const file = url.pathname.startsWith('/build/') ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length)) : path.join(ROOT, 'public', url.pathname);
    if (existsSync(file) && statSync(file).isFile()) return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    return route.fulfill({ status: 404, body: '' });
};

async function openMultiplayer(page, { count = 4, width = 1280, height = 900 } = {}) {
    await page.setViewportSize({ width, height });
    await page.route('**/*', serve);
    await page.goto(`${ORIGIN}/colors`, { waitUntil: 'load' });
    await page.waitForTimeout(600);
    await page.locator(`input[name="mp-count"][value="${count}"]`).check({ force: true });
    await page.waitForTimeout(250);
    await page.locator('#ready-btn').click();
    await page.waitForTimeout(700);
}

test('four panels start, tiles meet the floor, and the bar swaps', async ({ page }) => {
    await openMultiplayer(page, { count: 4 });
    const state = await page.evaluate(() => {
        const stage = document.querySelector('#mp-stage');
        const panels = [...document.querySelectorAll('#mp-stage section')];
        const tiles = panels.map((p) => {
            const t = p.querySelector('.color-tile');
            const r = t ? t.getBoundingClientRect() : null;
            return r ? Math.round(Math.min(r.width, r.height)) : null;
        });
        const vis = (s) => { const n = document.querySelector(s); if (!n) return 'missing'; const r = n.getBoundingClientRect(); return r.width > 0 && r.height > 0; };
        return {
            screen: document.querySelector('.free-game-app')?.dataset.screen,
            stageHidden: stage?.hidden,
            panels: panels.length,
            names: panels.map((p) => p.getAttribute('aria-label')),
            tiles,
            countdown: vis('#mp-countdown'),
            stop: vis('#mp-stop'),
            pills: vis('.colors-stat--score'),
            identity: vis('.free-game-identity'),
            countdownText: document.querySelector('#mp-countdown')?.textContent.trim().slice(0, 12),
        };
    });
    console.log('[start]', JSON.stringify(state));
    expect(state.panels, 'four panels').toBe(4);
    expect(state.screen).toBe('multiplayer');
    expect(state.countdown, 'countdown pill visible').toBe(true);
    expect(state.pills, 'single-player score pill hidden').toBe(false);
    expect(state.identity, 'identity hidden').toBe(false);
    expect(Math.min(...state.tiles), 'tile floor').toBeGreaterThanOrEqual(40);
});

test('two simultaneous touches score in their own panels only', async ({ page, browserName }) => {
    test.skip(browserName !== 'chromium', 'needs CDP');
    await openMultiplayer(page, { count: 4 });
    const cdp = await page.context().newCDPSession(page);

    const odd = await page.evaluate(() => [...document.querySelectorAll('#mp-stage section')].map((p) => {
        const tiles = [...p.querySelectorAll('.color-tile')];
        const counts = new Map();
        tiles.forEach((t) => { const c = getComputedStyle(t).backgroundColor; counts.set(c, (counts.get(c) || 0) + 1); });
        const rare = [...counts.entries()].sort((a, b) => a[1] - b[1])[0][0];
        const target = tiles.find((t) => getComputedStyle(t).backgroundColor === rare) || tiles[0];
        const r = target.getBoundingClientRect();
        return { x: Math.round(r.left + r.width / 2), y: Math.round(r.top + r.height / 2), isOdd: counts.get(rare) === 1, tiles: tiles.length };
    }));
    const score = () => page.evaluate(() => [...document.querySelectorAll('#mp-stage section')].map((p) => p.textContent.replace(/\s+/g, ' ').trim().slice(0, 60)));
    const before = await score();
    console.log('[targets]', JSON.stringify(odd));

    await cdp.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [
            { x: odd[0].x, y: odd[0].y, id: 1 },
            { x: odd[2].x, y: odd[2].y, id: 2 },
        ],
    });
    await page.waitForTimeout(120);
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await page.waitForTimeout(500);

    const after = await score();
    console.log('[before]', JSON.stringify(before));
    console.log('[after ]', JSON.stringify(after));
    expect(after[0], 'panel 1 changed').not.toBe(before[0]);
    expect(after[2], 'panel 3 changed').not.toBe(before[2]);
    expect(after[1], 'panel 2 untouched').toBe(before[1]);
    expect(after[3], 'panel 4 untouched').toBe(before[3]);
});

test('no scoring endpoint is called during a session', async ({ page }) => {
    requests.length = 0;
    await openMultiplayer(page, { count: 2 });
    await page.waitForTimeout(1200);
    const forbidden = requests.filter((p) => /rounds|progress|rankings|play-token/.test(p));
    const analytics = requests.filter((p) => /analytics/.test(p));
    console.log('[requests]', JSON.stringify({ forbidden, analytics: analytics.length }));
    expect(forbidden, 'no scoring endpoint').toEqual([]);
    expect(analytics.length, 'exactly one analytics call').toBe(1);
});

for (const [w, h, count] of [[320, 800, 2], [390, 844, 2], [768, 900, 4], [1024, 768, 4]]) {
    test(`layout at ${w}x${h} with ${count} panels`, async ({ page }) => {
        await openMultiplayer(page, { count, width: w, height: h });
        const r = await page.evaluate(() => ({
            panels: document.querySelectorAll('#mp-stage section').length,
            overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth,
            minTile: Math.min(...[...document.querySelectorAll('.color-tile')].map((t) => Math.round(Math.min(t.getBoundingClientRect().width, t.getBoundingClientRect().height)))),
            smallNote: (() => { const n = document.querySelector('[data-mp-small]'); return n ? !n.hidden && n.getBoundingClientRect().height > 0 : 'missing'; })(),
            boards: [...document.querySelectorAll('#mp-stage section')].map((p) => { const b = p.querySelector('.color-board, [class*=board]'); const r = b ? b.getBoundingClientRect() : null; return r ? `${Math.round(r.width)}x${Math.round(r.height)}` : 'none'; }),
            tileCount: document.querySelectorAll('#mp-stage .color-tile').length,
            tileSizes: [...document.querySelectorAll('#mp-stage .color-tile')].map((t) => { const r = t.getBoundingClientRect(); return `${Math.round(r.width)}x${Math.round(r.height)}`; }),
            boardPad: (() => { const b = document.querySelector('#mp-stage .color-board'); if (!b) return 'none'; const cs = getComputedStyle(b); return `pad=${cs.padding} gap=${cs.gap} cols=${cs.gridTemplateColumns.split(' ').length}`; })(),
        }));
        console.log(`[layout ${w}x${h}/${count}]`, JSON.stringify(r));
        expect(r.overflow, 'no horizontal overflow').toBe(false);
    });
}
