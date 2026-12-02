import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const MANIFEST = path.resolve(HERE, '../../public/build/manifest.json');
const FIXTURE = path.resolve(HERE, 'support/pagination.fixture.html');

const appCss = () => path.resolve(
    HERE,
    '../../public/build',
    JSON.parse(fs.readFileSync(MANIFEST, 'utf8'))['resources/css/app.css'].file,
);

const ORIGIN = 'https://pagination-harness.test';

const page_ = (body) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>pagination harness</title>
<link rel="stylesheet" href="/app.css"><style>body{margin:0;font-family:system-ui,sans-serif}</style>
</head><body>${body}</body></html>`;

async function open(page, width) {
    const body = fs.readFileSync(FIXTURE, 'utf8');

    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/list') {
            return route.fulfill({ contentType: 'text/html', body: page_(body) });
        }

        if (pathname === '/app.css') {
            return route.fulfill({ contentType: 'text/css', path: appCss() });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.setViewportSize({ width, height: 800 });
    await page.goto(`${ORIGIN}/list`);
    await page.waitForTimeout(60);
}

const state = (page) => page.evaluate(() => {
    const nav = document.querySelector('nav[aria-label]');
    const list = nav.querySelector('ul');
    const items = Array.from(list.children).filter((item) => window.getComputedStyle(item).display !== 'none');
    const boxes = items.map((item) => item.firstElementChild.getBoundingClientRect());

    return {
        controls: items.length,
        rows: new Set(boxes.map((box) => Math.round(box.top))).size,
        height: Math.round(nav.getBoundingClientRect().height),
        smallestTarget: Math.min(...boxes.map((box) => Math.min(box.width, box.height))),
        navOverflow: list.scrollWidth - list.clientWidth,
        pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    };
});

test.describe('pagination control', () => {
    for (const width of [320, 375, 390]) {
        test(`a 223-page set stays one row at ${width}px`, async ({ page }) => {
            await open(page, width);

            const result = await state(page);

            expect(result.rows).toBe(1);
            expect(result.controls, 'first, previous, position, next, last').toBe(5);
            expect(result.height).toBeLessThanOrEqual(56);
            expect(result.smallestTarget).toBeGreaterThanOrEqual(40);
            expect(result.navOverflow).toBeLessThanOrEqual(1);
            expect(result.pageOverflow).toBeLessThanOrEqual(1);
        });
    }

    for (const width of [640, 768, 1440]) {
        test(`the numeric window stays one row at ${width}px`, async ({ page }) => {
            await open(page, width);

            const result = await state(page);

            expect(result.rows).toBe(1);
            expect(result.controls).toBeLessThanOrEqual(9);
            expect(result.controls).toBeGreaterThanOrEqual(5);
            expect(result.height).toBeLessThanOrEqual(56);
            expect(result.smallestTarget).toBeGreaterThanOrEqual(40);
            expect(result.pageOverflow).toBeLessThanOrEqual(1);
        });
    }
});
