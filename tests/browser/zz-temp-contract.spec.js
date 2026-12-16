import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { test } from '@playwright/test';
import { BUILD_DIR, ROOT } from './support/play-page.mjs';

const ORIGIN = 'https://colors-check.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.woff': 'font/woff' };
const PAGES = { colors: '/tmp/fg-page-colors.html', 'mental-arithmetic': '/tmp/fg-page-mental-arithmetic.html' };

const serve = (route) => {
    const url = new URL(route.request().url());
    if (url.origin !== ORIGIN) return route.abort();
    const view = url.pathname.slice(1);
    if (PAGES[view]) return route.fulfill({ status: 200, contentType: 'text/html', body: readFileSync(PAGES[view], 'utf8') });
    const file = url.pathname.startsWith('/build/') ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length)) : path.join(ROOT, 'public', url.pathname);
    if (existsSync(file) && statSync(file).isFile()) return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
    return route.fulfill({ status: 404, body: '' });
};

const contract = () => {
    const bar = document.querySelector('.game-play-topbar');
    const box = bar.getBoundingClientRect();
    const brand = bar.querySelector('.game-play-topbar__brand').getBoundingClientRect();
    const shown = (node) => node.getClientRects().length > 0 && getComputedStyle(node).visibility !== 'hidden';
    const cells = [...bar.querySelectorAll('.game-play-topbar__start > *, .game-play-topbar__end > *, .game-play-topbar__group > *')].filter(shown);
    const controls = [...bar.querySelectorAll('button, a[href]')].filter(shown);
    const extent = (selector) => {
        const rects = [...bar.querySelectorAll(`${selector} *`)].filter(shown).map((n) => n.getBoundingClientRect()).filter((r) => r.width > 1);
        return rects.length ? { left: Math.min(...rects.map((r) => r.left)), right: Math.max(...rects.map((r) => r.right)) } : null;
    };
    const start = extent('.game-play-topbar__start');
    const end = extent('.game-play-topbar__end');
    return {
        height: Math.round(box.height),
        headings: document.querySelectorAll('h1').length,
        offRow: cells.filter((n) => { const r = n.getBoundingClientRect(); return r.top < box.top - 0.5 || r.bottom > box.bottom + 0.5; }).map((n) => n.className || n.tagName),
        unnamed: controls.filter((n) => !(n.getAttribute('aria-label') || n.getAttribute('title') || n.textContent.trim())).map((n) => n.id || n.className),
        small: controls.filter((n) => { const r = n.getBoundingClientRect(); return r.width < 40 || r.height < 40; }).map((n) => `${n.id || n.className}:${Math.round(n.getBoundingClientRect().width)}x${Math.round(n.getBoundingClientRect().height)}`),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        brandOffset: Math.round(Math.abs(brand.left + brand.width / 2 - innerWidth / 2)),
        startClearance: Math.round(start ? brand.left - start.right : 999),
        endClearance: Math.round(end ? end.left - brand.right : 999),
    };
};

for (const view of ['colors', 'mental-arithmetic']) {
    for (const width of [320, 360, 390, 768, 1024]) {
        test(`${view} contract at ${width}`, async ({ page }) => {
            await page.setViewportSize({ width, height: 800 });
            await page.route('**/*', serve);
            await page.goto(`${ORIGIN}/${view}`, { waitUntil: 'domcontentloaded' });
            await page.waitForTimeout(350);
            console.log(`[${view} ${width}]`, JSON.stringify(await page.evaluate(contract)));
        const extra = await page.evaluate(() => {
            const about = document.querySelector('.free-game-about') || document.querySelector('body > section');
            const r = about ? about.getBoundingClientRect() : null;
            return { aboutLeft: r ? Math.round(r.left) : null, aboutWidth: r ? Math.round(r.width) : null };
        });
        console.log(`[${view} ${width} about]`, JSON.stringify(extra));
        const play = await page.evaluate(() => {
            const root = document.querySelector('.free-game-app');
            if (root) root.dataset.screen = 'play';
            return true;
        });
        await page.waitForTimeout(150);
        const c2 = await page.evaluate(contract);
        console.log(`[${view} ${width} PLAY-state (DOM diagnostic)]`, JSON.stringify({ brandOffset: c2.brandOffset, small: c2.small, offRow: c2.offRow, overflow: c2.overflow }));
        const pills = await page.evaluate(() => [...document.querySelectorAll('.game-play-topbar__start > *, .game-play-topbar__end > *')]
            .filter((n) => n.getClientRects().length && getComputedStyle(n).visibility !== 'hidden')
            .map((n) => `${(n.className||n.tagName).toString().slice(0,34)}|${Math.round(n.getBoundingClientRect().width)}|${(n.textContent||'').trim().slice(0,12)}`));
        console.log(`[${view} ${width} pills]`, JSON.stringify(pills));
        const c3 = await page.evaluate(() => {
            const id = document.querySelector('.free-game-identity');
            if (id) id.style.display = 'none';
            return true;
        });
        await page.waitForTimeout(120);
        const c4 = await page.evaluate(contract);
        console.log(`[${view} ${width} PLAY + identity display:none]`, JSON.stringify({ brandOffset: c4.brandOffset }));
        });
    }
}
