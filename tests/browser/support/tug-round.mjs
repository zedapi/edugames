import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect } from '@playwright/test';
import { gateMarkup } from './guest-gate-markup.mjs';
import { BUILD_DIR, ROOT, playPage, read } from './play-page.mjs';

const ORIGIN = 'https://tug-landscape-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.mp3': 'audio/mpeg', '.mp4': 'video/mp4', '.woff2': 'font/woff2' };
const CONSENTS = JSON.parse(readFileSync(new URL('./speed-reading-board.fixture.json', import.meta.url), 'utf8')).consents;
const DECIDED = JSON.stringify({ version: '9999-12-31', analytics: true, decidedAt: '2026-12-25T00:00:00.000Z' });
export const QUIZ = {
    uz: ['Amir Temur davrida qaysi shahar davlat poytaxti bo\'lgan?', ['Industrializatsiya', 'Samarqand viloyati', 'Shahrisabz', 'Buxoro amirligi']],
    ru: ['Как называется наука о природе и поверхности Земли?', ['Естествознание', 'Электрификация', 'География', 'Промышленность']],
    de: ['Welche Wissenschaft untersucht die Oberfläche der Erde?', ['Naturwissenschaft', 'Geografie', 'Bundesverfassung', 'Elektrizitätswerk']],
};

export const hash = (text) => {
    let value = 5381;

    for (const char of String(text)) {
        value = (value << 5) + value + char.charCodeAt(0);
    }

    return (value >>> 0).toString(36);
};

const dictionary = (locale) => {
    const entries = {};

    for (const [, key, value] of read(`lang/${locale}/tug_of_war.php`).matchAll(/'([a-zA-Z0-9_]+)'\s*=>\s*'((?:\\'|[^'])*)'/g)) {
        entries[key] = value.replace(/\\'/g, "'");
    }

    return entries;
};

const boot = (locale, mode, server) => `
window.__EDUGAMES_SECURITY__ = { enabled: false, threshold: 160 };
window.__GAME_CONFIG__ = ${JSON.stringify({
    questionsUrl: `${ORIGIN}/questions`,
    homeUrl: `${ORIGIN}/`,
    playToken: null,
    playTokenUrl: null,
    startRoundUrl: server ? `${ORIGIN}/start` : null,
    submitResultUrl: server ? `${ORIGIN}/results` : null,
    roundTtlSeconds: 600,
    resultViewer: null,
    previousResultViewers: [],
    securityEnabled: false,
    mode,
    demoSlug: null,
    feedbackSounds: { correct: `${ORIGIN}/true.mp3`, wrong: `${ORIGIN}/false.mp3` },
})};
window.__TUG_AUDIO_PANEL__ = { tracks: [] };
window.__TUG_I18N__ = ${JSON.stringify(Object.fromEntries(['uz', 'en', 'ru', 'de', 'es'].map((name) => [name, dictionary(name)])))};
`;

export async function openPage(page, { locale = 'uz', mode = 'quiz', notice = false, question = QUIZ[locale], image = '', formulaDelay = 0, server = null, shape = (html) => html } = {}) {
    const html = shape(playPage('tug-of-war', boot(locale, mode, server), {
        notice: CONSENTS[locale],
        bodyTag: (opening) => opening.replace(/\{\{.*?\}\}/, mode),
    })
        .replace('<html lang="en">', `<html lang="${locale}">`)
        .replace('id="resultCreateBtn" href=""', `id="resultCreateBtn" href="/${locale}/games/create?game=tug_of_war"`)
        .replace('</body>', `${server ? gateMarkup(null) : ''}</body>`));
    const questions = [{ question: question[0], options: question[1], h: hash(question[1][0]), ...(image ? { imageUrl: image } : {}) }];

    await page.context().route('**/*', async (route) => {
        const url = new URL(route.request().url());

        if (url.pathname === '/') {
            return route.fulfill({ status: 200, contentType: 'text/html', body: html });
        }

        if (url.pathname === '/questions') {
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(questions) });
        }

        if (server && ['/start', '/results', '/rounds'].includes(url.pathname) && server[url.pathname.slice(1)]) {
            const { status = 200, body = {} } = await server[url.pathname.slice(1)]();

            return route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
        }

        if (url.pathname.endsWith('/MathJax.js') && formulaDelay) {
            await new Promise((resolve) => setTimeout(resolve, formulaDelay));
        }

        const file = url.pathname.startsWith('/build/')
            ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
            : path.join(ROOT, 'public', url.pathname);

        return existsSync(file) && statSync(file).isFile()
            ? route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) })
            : route.fulfill({ status: 404, body: '' });
    });

    // Without `notice` the visitor has answered it on an earlier page.
    if (! notice) {
        await page.addInitScript((value) => window.localStorage.setItem('edugames:cookie-consent', value), DECIDED);
    }

    await page.goto(`${ORIGIN}/`);
    await page.locator('#startScreen').waitFor();
    await expect(page.locator('#cookieConsentBanner')).toBeVisible({ visible: notice });
}

const hurryCountdown = (page) => page.evaluate(() => {
    for (const [name, delay] of [['setInterval', 1000], ['setTimeout', 800]]) {
        const real = window[name];

        window[name] = (run, wait, ...rest) => {
            if (wait !== delay) {
                return real(run, wait, ...rest);
            }

            window[name] = real;

            return real(run, 60, ...rest);
        };
    }
});

export async function openRound(page, { operation = '', hurry = true, ...options } = {}) {
    await openPage(page, options);

    for (let step = 0; step < 6 && await page.locator('#setupNextBtn').isVisible(); step += 1) {
        const wanted = page.locator(`.operation-btn[data-op="${operation}"]`);

        if (operation && await wanted.isVisible()) {
            if (await wanted.getAttribute('aria-pressed') !== 'true') {
                await wanted.tap();
            }

            for (const other of await page.locator(`.operation-btn.active:not([data-op="${operation}"])`).all()) {
                await other.tap();
            }

            await expect(page.locator('.operation-btn.active')).toHaveCount(1);
        }

        await page.locator('#setupNextBtn').tap();
        await page.waitForTimeout(120);
    }

    if (hurry) {
        await hurryCountdown(page);
    }

    await page.locator('#startGameBtn').tap();
    await expect(page.locator('#startScreen')).toBeHidden();
    await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(400);
}

export const insideTheScreen = (page, selector) => page.evaluate((css) => [...document.querySelectorAll(css)]
    .filter((node) => node.offsetParent !== null || getComputedStyle(node).position === 'fixed')
    .map((node) => {
        const box = node.getBoundingClientRect();
        const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

        return {
            id: node.id || node.textContent.trim(),
            whole: box.top >= 0 && box.left >= 0 && box.bottom <= window.innerHeight && box.right <= window.innerWidth,
            reached: Boolean(hit) && node.contains(hit),
        };
    }), selector);
