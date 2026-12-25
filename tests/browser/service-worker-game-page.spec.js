import { existsSync, readFileSync, statSync } from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { ROOT, playPage, read } from './support/play-page.mjs';

const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2', '.mp3': 'audio/mpeg' };
const INCLUDE = "@include('partials.service-worker')";
const BOOT = `window.__TRUE_FALSE__ = ${JSON.stringify({ questions: [{ id: 1, type: 'text', content: 'Ikki karra ikki - to\'rt.', caption: null }], checkUrl: '/check' })};`;

const gamePage = () => {
    const registration = read('resources/views/pages/games/true-false.blade.php').includes(INCLUDE)
        ? read('resources/views/partials/service-worker.blade.php')
        : '';

    return playPage('true-false', BOOT).replace('</head>', () => `${registration}</head>`);
};

let server;
let origin;
let requests;

test.beforeEach(async () => {
    requests = [];
    server = http.createServer((request, response) => {
        const { pathname } = new URL(request.url, 'http://origin.invalid');
        let body = '';

        request.on('data', (chunk) => { body += chunk; });
        request.on('end', () => {
            requests.push({ method: request.method, pathname, body });

            if (pathname === '/uz/games/true-false/set') {
                response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }).end(gamePage());
            } else if (pathname === '/check') {
                response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify({ received: body }));
            } else {
                const file = path.join(ROOT, 'public', path.normalize(pathname));
                const found = existsSync(file) && statSync(file).isFile();

                response.writeHead(found ? 200 : 404, { 'Content-Type': TYPES[path.extname(file)] || 'application/octet-stream' }).end(found ? readFileSync(file) : '');
            }
        });
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
});

test.afterEach(async () => {
    server.closeAllConnections();
    await new Promise((resolve) => server.close(resolve));
});

const state = (page) => page.evaluate(async () => ({
    workers: (await navigator.serviceWorker.getRegistrations()).map(({ scope, active }) => [new URL(scope).pathname, new URL(active.scriptURL).pathname]),
    caches: await Promise.all((await caches.keys()).map(async (name) => (await (await caches.open(name)).keys()).map(({ url }) => url))),
    controlled: navigator.serviceWorker.controller !== null,
}));

test('a first visit straight to a game page registers one worker that stores nothing and leaves the round alone', async ({ page }) => {
    const documents = () => requests.filter(({ pathname }) => pathname.startsWith('/uz/')).length;

    await page.goto(`${origin}/uz/games/true-false/set`);
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null, null, { timeout: 10_000 });

    const settled = { workers: [['/', '/sw.js']], caches: [], controlled: true };

    expect(await state(page)).toEqual(settled);
    expect(documents()).toBe(1);

    const answer = await page.evaluate(() => fetch('/check', { method: 'POST', body: 'round=1' }).then((response) => response.json()));

    expect(answer).toEqual({ received: 'round=1' });
    expect(requests.filter(({ pathname }) => pathname === '/check')).toEqual([{ method: 'POST', pathname: '/check', body: 'round=1' }]);

    await page.reload();
    await page.waitForLoadState('load');

    expect(await state(page)).toEqual(settled);
    expect(documents()).toBe(2);
});
