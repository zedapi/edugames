import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ORIGIN = 'https://lesson-check.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.woff2': 'font/woff2', '.mp3': 'audio/mpeg' };

export const SIZES = [[1920, 1080], [1600, 900], [1366, 768], [1024, 768], [768, 1024], [390, 844], [360, 740], [667, 331], [740, 360], [844, 340]];

function answer(html, missing) {
    return (route) => {
        const url = new URL(route.request().url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (url.pathname === '/lesson') {
            return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
        }

        const file = path.join(ROOT, 'public', url.pathname);

        if (existsSync(file) && statSync(file).isFile()) {
            return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] ?? 'application/octet-stream', body: readFileSync(file) });
        }

        missing.add(url.pathname);

        return route.fulfill({ status: 404, body: '' });
    };
}

async function walk({ only, smallest }) {
    const settle = () => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve, 0)));
    const frames = [...document.querySelectorAll('.lesson-slides > [data-slide]')];
    const forward = document.querySelector('[data-part="forward"]');
    const labels = '.ls-chip, .ls-mark, .ls-tag, .ls-home h3, .ls-cbtn, i';
    const found = [];

    const measure = (frame, state) => {
        const slide = frame.querySelector('.ls-slide');
        const panel = slide.querySelector('.ls-panel');
        const card = slide.querySelector('.ls-card');
        const unit = slide.getBoundingClientRect().width / 1600;
        const report = (text) => found.push({ slide: Number(frame.dataset.slide), state, text });
        const words = (node) => node.textContent.trim().replace(/\s+/g, ' ').slice(0, 40);
        const seen = (node) => node.getClientRects().length > 0;

        if (smallest === null) {
            const box = panel.getBoundingClientRect();
            const parts = [...panel.children].map((node) => node.getBoundingClientRect());
            const over = Math.max(box.top - Math.min(...parts.map((part) => part.top)), Math.max(...parts.map((part) => part.bottom)) - box.bottom) / unit;

            if (over > 2) {
                report(`the card is ${Math.round(over)} units taller than its free box`);
            }
        }

        const edge = card.getBoundingClientRect();
        const wide = [...panel.querySelectorAll('*')].find((node) => {
            if (node.closest('svg') || !seen(node)) {
                return false;
            }

            const box = node.getBoundingClientRect();

            return box.right > edge.right + 1 || box.left < edge.left - 1;
        });

        if (wide) {
            report(`runs out of the card sideways: ${words(wide)}`);
        }

        const cut = [...slide.querySelectorAll('.ls-formula, .ls-calc, .ls-piece, .ls-pair p, .ls-title, .ls-basket button')]
            .find((node) => getComputedStyle(node).display !== 'inline' && node.scrollWidth > node.clientWidth + 2);

        if (cut) {
            report(`text runs out of its box: ${words(cut)}`);
        }

        if (document.documentElement.scrollWidth > window.innerWidth) {
            report('the page scrolls sideways');
        }

        const small = smallest !== null && [...panel.querySelectorAll('*')].find((node) => seen(node) && !node.closest('svg') && !node.closest(labels)
            && [...node.childNodes].some((child) => child.nodeType === 3 && child.data.trim() !== '') && parseFloat(getComputedStyle(node).fontSize) < smallest);

        if (small) {
            report(`text is smaller than ${smallest} px: ${words(small)}`);
        }

        slide.querySelectorAll('[data-scene]:not(.ls-drawn)').forEach(() => report('the scene was not drawn'));
    };

    await Promise.all([500, 700].map((weight) => document.fonts.load(`${weight} 20px Onest`)));

    for (const frame of only === null ? frames : frames.slice(only)) {
        const number = Number(frame.dataset.slide);

        if (!frame.classList.contains('ls-on')) {
            location.hash = `#s=${number}`;

            while (!frame.classList.contains('ls-on')) {
                await settle();
            }
        }

        measure(frame, 'closed');

        for (const wrong of frame.querySelectorAll('[data-option]:not([data-right])')) {
            wrong.click();
            measure(frame, `after pressing ${wrong.querySelector('i').textContent}`);
        }

        for (let press = 0; press < 6 && frame.querySelector('.ls-later'); press += 1) {
            forward.click();
        }

        if (!frame.classList.contains('ls-on') || frame.querySelector('.ls-later')) {
            found.push({ slide: number, state: 'open', text: 'the slide does not open to its end' });
            continue;
        }

        measure(frame, 'open');
    }

    return found;
}

export async function measureLesson(browser, { full, cut, slides }, sizes = SIZES) {
    const problems = [];

    await Promise.all(sizes.flatMap(([width, height]) => [[full, null], [cut, -1]].filter(([html]) => html).map(async ([html, only]) => {
        const context = await browser.newContext({ viewport: { width, height }, reducedMotion: 'reduce' });
        const page = await context.newPage();
        const missing = new Set();
        const errors = new Set();
        page.on('pageerror', (error) => errors.add(String(error)));
        await page.addInitScript(() => localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999', analytics: false })));
        await page.route('**/*', answer(html, missing));
        await page.goto(`${ORIGIN}/lesson`);
        const ready = await page.waitForSelector('.lesson-ready', { state: 'attached', timeout: 10000 }).catch(() => null);
        const found = ready ? await page.evaluate(walk, { only, smallest: width <= 640 ? 18 : height <= 480 ? 16 : null }) : [{ slide: 0, state: 'closed', text: 'the presenter did not start' }];
        const name = (number) => (only === null ? slides[number - 1] ?? 'page' : 'the closed part');
        problems.push(...found.map(({ slide, state, text }) => ({ slide: name(slide), size: `${width}x${height}`, state, text })));
        [...missing].filter((file) => file.startsWith('/images/')).forEach((file) => problems.push({ slide: 'page', size: `${width}x${height}`, state: 'open', text: `there is no picture ${file}` }));
        errors.forEach((text) => problems.push({ slide: 'page', size: `${width}x${height}`, state: 'open', text }));
        await context.close();
    })));

    return problems;
}

export async function photograph(browser, { full, cut }, folder, sizes) {
    mkdirSync(folder, { recursive: true });

    const pages = [[full, false], [cut, true]].filter(([html]) => html);

    await Promise.all(sizes.flatMap(([width, height]) => pages.map(async ([html, closed]) => {
        const context = await browser.newContext({ viewport: { width, height }, reducedMotion: 'reduce' });
        const page = await context.newPage();
        await page.addInitScript(() => localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version: '9999', analytics: false })));
        await page.route('**/*', answer(html, new Set()));
        await page.goto(`${ORIGIN}/lesson`);
        await page.waitForSelector('.lesson-ready', { state: 'attached' });
        const count = await page.locator('.lesson-slides > [data-slide]').count();

        for (let number = closed ? count : 1; number <= count; number += 1) {
            await page.evaluate((target) => {
                location.hash = `#s=${target}`;
            }, number);
            await page.waitForSelector(`.ls-on[data-slide="${number}"]`);

            for (let press = 0; press < 6 && await page.locator('.ls-on .ls-later').count() > 0; press += 1) {
                await page.locator('[data-part="forward"]').click();
            }

            await page.waitForFunction(() => [...document.querySelectorAll('.ls-on img')].every((image) => image.complete));
            await page.locator('.ls-on .ls-slide').screenshot({ path: path.join(folder, `${width}-${closed ? 'lock' : String(number).padStart(2, '0')}.png`) });
        }

        await context.close();
    })));
}

export function renderLesson(file) {
    const php = process.env.PHP_BINARY || (existsSync('/www/server/php/83/bin/php') ? '/www/server/php/83/bin/php' : 'php');
    const run = spawnSync(php, [path.join(ROOT, 'scripts/render-lesson.php'), path.resolve(file)], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });

    if (run.status !== 0) {
        throw new Error(run.stderr.trim() || `render-lesson.php ended with ${run.status ?? run.signal}`);
    }

    return JSON.parse(run.stdout);
}

async function main(parameters) {
    const shots = parameters.indexOf('--shots');
    const folder = shots === -1 ? null : parameters[shots + 1];
    const files = parameters.filter((_, index) => shots === -1 || (index !== shots && index !== shots + 1));

    if (files.length === 0) {
        console.error('usage: node scripts/check-lesson.mjs <lesson.json> [more.json] [--shots <folder>]');

        return 2;
    }

    if (folder !== null && !path.relative(ROOT, path.resolve(folder)).startsWith('..')) {
        console.error('check-lesson: closed slides stay out of this public repository, name a folder outside it');

        return 2;
    }

    if (!existsSync(path.join(ROOT, 'public/build/manifest.json'))) {
        console.error('check-lesson: run `npm run build` first');

        return 2;
    }

    const { chromium } = await import('@playwright/test');
    const browser = await chromium.launch();
    let refused = 0;

    try {
        for (const file of files) {
            const lesson = renderLesson(file);
            const problems = await measureLesson(browser, lesson);
            refused += problems.length > 0 ? 1 : 0;
            console.log(`${path.basename(file)}: ${lesson.slides.length} slides at ${SIZES.length} sizes, ${problems.length === 0 ? 'fits' : `refused, ${problems.length} problems`}`);
            problems.forEach(({ slide, size, state, text }) => console.log(`  ${slide} ${size} ${state}: ${text}`));

            if (folder) {
                await photograph(browser, lesson, path.join(folder, path.basename(file, '.json')), [[1600, 900], [390, 844]]);
            }
        }
    } finally {
        await browser.close();
    }

    return refused === 0 ? 0 : 1;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    main(process.argv.slice(2)).then((code) => {
        process.exitCode = code;
    }).catch((error) => {
        console.error(`check-lesson: ${error.message}`);
        process.exitCode = 1;
    });
}
