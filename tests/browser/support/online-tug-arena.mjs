import { readFileSync } from 'node:fs';
import path from 'node:path';
import { ROOT, read, viteTags } from './play-page.mjs';

export const ORIGIN = 'https://online-tug-arena.test';
export const NAMES = ['scene', 'blue-pull', 'red-pull', 'blue-win', 'red-win'];

const MARKUP = JSON.parse(read('tests/browser/support/online-tug-arena.fixture.json'));
const TYPES = { '.css': 'text/css', '.js': 'text/javascript', '.webp': 'image/webp', '.woff2': 'font/woff2' };

const document = (markup, theme) => `<!doctype html>
<html lang="uz" class="${theme === 'dark' ? 'dark' : ''}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
${viteTags(['resources/css/app.css'], { scripts: false })}
<link rel="stylesheet" href="/arena.css">
<style>html,body{margin:0;padding:0}#box{width:100vw;height:100vh}</style>
</head>
<body>
<div id="box">${markup}</div>
<script type="module">
import { createArena } from '/arena.js';
window.failed = [];
window.arena = createArena(document.querySelector('[data-part="arena"]'), { onError: (error, name) => window.failed.push(name) });
</script>
</body>
</html>`;

export async function openArena(page, { markup = 'live', theme = 'light', broken = [] } = {}) {
    const requested = [];

    await page.route(`${ORIGIN}/**`, async (route) => {
        const { pathname } = new URL(route.request().url());

        requested.push(pathname);

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: document(MARKUP[markup], theme) });
        }

        if (broken.some((name) => pathname.includes(`/online-tug/${name}`))) {
            return route.fulfill({ status: 404, body: '' });
        }

        const file = pathname === '/arena.js' || pathname === '/arena.css'
            ? path.join(ROOT, 'resources/game-online/arena', pathname)
            : path.join(ROOT, 'public', pathname);

        try {
            return await route.fulfill({ contentType: TYPES[path.extname(file)], body: readFileSync(file) });
        } catch {
            return route.fulfill({ status: 404, body: '' });
        }
    });

    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => window.arena && document.querySelector('[data-frame="scene"]').complete);

    return requested;
}

export const resize = (page, width, height) => page.evaluate(([w, h]) => {
    const box = document.querySelector('#box');

    box.style.width = `${w}px`;
    box.style.height = `${h}px`;
}, [width, height]);

export const showPlates = (page) => page.evaluate(() => {
    const arena = document.querySelector('[data-part="arena"]');
    const narrow = arena.clientWidth < 640;

    document.querySelectorAll('.test-plate').forEach((plate) => plate.remove());

    for (const [side, color, score] of [['left', '#1d4ed8', 5], ['right', '#b42318', 2]]) {
        const plate = document.createElement('div');

        plate.className = 'test-plate';
        plate.style.cssText = `position:absolute;top:8px;${side}:8px;width:${narrow ? 120 : 200}px;height:${narrow ? 54 : 70}px;border-radius:20px;background:color-mix(in srgb, ${document.documentElement.classList.contains('dark') ? '#101828' : '#fff'} 90%, transparent);display:flex;justify-content:${side === 'left' ? 'flex-start' : 'flex-end'};padding:5px;box-sizing:border-box`;
        plate.innerHTML = `<b style="background:${color};color:#fff;font:800 24px sans-serif;border-radius:14px;width:${narrow ? 44 : 60}px;display:grid;place-items:center">${score}</b>`;
        arena.appendChild(plate);
    }
});
