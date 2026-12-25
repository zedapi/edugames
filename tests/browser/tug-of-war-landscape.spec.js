import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, playPage, read } from './support/play-page.mjs';

/**
 * A running round on a phone held sideways: every answer of both teams is on the screen,
 * can be pressed, and shows whole words. The cookie notice is the shipped one, open and
 * closed, because a first round is usually played with it open.
 */
const ORIGIN = 'https://tug-landscape-harness.test';
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.mp3': 'audio/mpeg', '.woff2': 'font/woff2' };
const CONSENTS = JSON.parse(readFileSync(new URL('./support/speed-reading-board.fixture.json', import.meta.url), 'utf8')).consents;
const DECIDED = JSON.stringify({ version: '9999-12-31', analytics: true, decidedAt: '2026-12-25T00:00:00.000Z' });
const SIZES = [[568, 320], [640, 360], [667, 375], [740, 360], [812, 375], [844, 390], [915, 412], [932, 430]];
const QUIZ = {
    uz: ['Amir Temur davrida qaysi shahar davlat poytaxti bo\'lgan?', ['Industrializatsiya', 'Samarqand viloyati', 'Shahrisabz', 'Buxoro amirligi']],
    ru: ['Как называется наука о природе и поверхности Земли?', ['Естествознание', 'Электрификация', 'География', 'Промышленность']],
    de: ['Welche Wissenschaft untersucht die Oberfläche der Erde?', ['Naturwissenschaft', 'Geografie', 'Bundesverfassung', 'Elektrizitätswerk']],
};

const hash = (text) => {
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

const boot = (locale, mode) => `
window.__EDUGAMES_SECURITY__ = { enabled: false, threshold: 160 };
window.__GAME_CONFIG__ = ${JSON.stringify({
    questionsUrl: `${ORIGIN}/questions`,
    homeUrl: `${ORIGIN}/`,
    playToken: null,
    playTokenUrl: null,
    startRoundUrl: null,
    submitResultUrl: null,
    roundTtlSeconds: 600,
    resultViewer: null,
    previousResultViewers: [],
    securityEnabled: false,
    mode,
    demoSlug: null,
    feedbackSounds: { correct: `${ORIGIN}/true.mp3`, wrong: `${ORIGIN}/false.mp3` },
})};
window.__TUG_AUDIO_PANEL__ = { tracks: [] };
window.__TUG_I18N__ = ${JSON.stringify({ [locale]: dictionary(locale), en: dictionary('en') })};
`;

async function openPage(page, { locale = 'uz', mode = 'quiz', notice = false, question = QUIZ[locale], image = '', formulaDelay = 0 } = {}) {
    const html = playPage('tug-of-war', boot(locale, mode), { drop: "@include('partials.cookie-consent')" })
        .replace('<html lang="en">', `<html lang="${locale}">`)
        .replace('</body>', `${CONSENTS[locale]}</body>`);
    const questions = [{ question: question[0], options: question[1], h: hash(question[1][0]), ...(image ? { imageUrl: image } : {}) }];

    await page.context().route('**/*', async (route) => {
        const url = new URL(route.request().url());

        if (url.pathname === '/') {
            return route.fulfill({ status: 200, contentType: 'text/html', body: html });
        }

        if (url.pathname === '/questions') {
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(questions) });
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

    // The setup window covers the notice, so only a visitor who has answered it before
    // starts a round without it.
    if (! notice) {
        await page.addInitScript((value) => window.localStorage.setItem('edugames:cookie-consent', value), DECIDED);
    }

    await page.goto(`${ORIGIN}/`);
    await page.locator('#startScreen').waitFor();
    await expect(page.locator('#cookieConsentBanner')).toBeVisible({ visible: notice });
}

async function openRound(page, { operation = '', ...options } = {}) {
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

    await page.locator('#startGameBtn').tap();
    await expect(page.locator('#startScreen')).toBeHidden();
    await expect(page.locator('#countdown')).toBeHidden({ timeout: 8_000 });
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(400);
}

const measure = (page, selector) => page.evaluate((css) => {
    const nodes = [...document.querySelectorAll(`#gameBoard ${css}`)].filter((node) => node.offsetParent !== null);

    return nodes.map((node) => {
        const box = node.getBoundingClientRect();
        const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
        const label = node.querySelector('.quiz-btn-text');
        const text = label?.textContent.trim() ?? '';
        const range = document.createRange();
        const broken = [];
        const walker = label ? document.createTreeWalker(label, NodeFilter.SHOW_TEXT) : null;

        while (walker?.nextNode()) {
            for (const word of walker.currentNode.data.matchAll(/[^\s-]+/g)) {
                range.setStart(walker.currentNode, word.index);
                range.setEnd(walker.currentNode, word.index + word[0].length);

                if (new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size > 1) {
                    broken.push(word[0]);
                }
            }
        }

        const inner = label?.getBoundingClientRect();

        return {
            text: text || node.textContent.trim(),
            reached: Boolean(hit) && node.contains(hit),
            height: Math.round(box.height * 10) / 10,
            width: Math.round(box.width * 10) / 10,
            font: label ? parseFloat(getComputedStyle(label).fontSize) : null,
            broken,
            cut: Boolean(label) && (inner.top < box.top - 0.5 || inner.bottom > box.bottom + 0.5 || label.scrollWidth > label.clientWidth + 1),
        };
    });
}, selector);

for (const [width, height] of SIZES) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            for (const locale of ['uz', 'ru', 'de']) {
                test(`every answer can be pressed and read in ${locale}, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                    await openRound(page, { locale, notice });
                    const answers = await measure(page, '.quiz-btn');

                    expect(answers).toHaveLength(8);
                    expect(answers.filter((answer) => ! answer.reached).map((answer) => answer.text)).toEqual([]);
                    expect(Math.min(...answers.map((answer) => answer.height))).toBeGreaterThanOrEqual(40);
                    expect(answers.flatMap((answer) => answer.broken)).toEqual([]);
                    expect(answers.filter((answer) => answer.cut).map((answer) => answer.text)).toEqual([]);
                    expect(Math.min(...answers.map((answer) => answer.font))).toBeGreaterThanOrEqual(12);
                    expect(new Set(answers.map((answer) => answer.font)).size).toBe(1);
                });
            }
        }
    });
}

const PICTURE = '/images/games/47988719-cbb8-56b1-83c8-d2563fad860d.webp';
const KINDS = [
    ['number keys', { mode: 'math', operation: '+' }, '.key-btn', 24],
    ['compare keys', { mode: 'math', operation: 'compare' }, '.compare-btn', 6],
    ['two answers', { question: ['Kuz faslida barglar to\'kiladimi?', ['Ha, albatta', 'Yo\'q, hech qachon']] }, '.quiz-btn', 4],
    ['three answers', { question: ['Kuz faslida barglar nima bo\'ladi?', ['Sarg\'ayadi', 'Ko\'karadi', 'O\'zgarmaydi']] }, '.quiz-btn', 6],
    ['a question with a picture', { image: PICTURE }, '.quiz-btn', 8],
];

const insideTheScreen = (page, selector) => page.evaluate((css) => [...document.querySelectorAll(css)]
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

for (const [width, height] of [[568, 320], [667, 375], [844, 390]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            for (const [name, options, selector, count] of KINDS) {
                test(`${name} can be pressed, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                    await openRound(page, { notice, ...options });
                    const targets = await measure(page, selector);

                    expect(targets).toHaveLength(count);
                    expect(targets.filter((target) => ! target.reached).map((target) => target.text)).toEqual([]);
                    expect(Math.min(...targets.map((target) => Math.min(target.width, target.height)))).toBeGreaterThanOrEqual(40);
                    expect(targets.filter((target) => target.cut).map((target) => target.text)).toEqual([]);

                    // One named limit: with a picture, the notice and 320px of height, a word of
                    // eighteen letters has no column wide enough at 12px.
                    const smallest = options.image && notice && height === 320;
                    expect([...new Set(targets.flatMap((target) => target.broken))]).toEqual(smallest ? ['Industrializatsiya'] : []);
                });
            }
        }

        test('the setup window keeps its buttons in view and clear of the round buttons', async ({ page }) => {
            await openPage(page, { mode: 'math', notice: true });

            for (let step = 0; step < 6; step += 1) {
                const buttons = await insideTheScreen(page, '#startScreen .setup-nav button, #homeBtn, #viewSettingsBtn, #langToggle');
                expect(buttons).toHaveLength(5);
                expect(buttons.filter((button) => ! button.whole || ! button.reached)).toEqual([]);

                if (! await page.locator('#setupNextBtn').isVisible()) {
                    break;
                }

                await page.locator('#setupNextBtn').tap();
                await page.waitForTimeout(120);
            }

            await expect(page.locator('#startGameBtn')).toBeVisible();
        });
    });
}

for (const [width, height] of [[568, 320], [844, 390]]) {
    test.describe(`the end of a round at ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            test(`shows the winner and every action, notice ${notice ? 'open' : 'closed'}`, async ({ page }) => {
                await openRound(page, { notice });
                const right = page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] });
                const winner = page.locator('#winnerDisplay');

                await expect(async () => {
                    if (! await winner.isVisible()) {
                        await right.tap({ timeout: 500 });
                    }

                    await expect(winner).toBeVisible({ timeout: 300 });
                }).toPass({ timeout: 20_000 });
                await page.waitForTimeout(500);

                const parts = await insideTheScreen(page, '#winnerDisplay .winner-action-btn, #homeBtn, #viewSettingsBtn, #langToggle');
                expect(parts.length).toBeGreaterThanOrEqual(7);
                expect(parts.filter((part) => ! part.whole || ! part.reached)).toEqual([]);
                const texts = await insideTheScreen(page, '#winnerName, #winnerScoreLeft, #winnerScoreRight');
                expect(texts.filter((text) => ! text.whole)).toEqual([]);
            });
        }
    });
}

test.describe('what the smallest sideways phones still show', () => {
    test.use({ viewport: { width: 640, height: 360 }, hasTouch: true, isMobile: true });

    test('a formula drawn late is measured again and stays whole', async ({ page }) => {
        await openRound(page, { question: ['Qaysi ifoda to\'liq kvadrat?', ['`x^2+2x+1`', '`x^2+2x+2`', '`x^2+3x+1`', '`x^2+4x+1`']], formulaDelay: 6_500 });
        await expect(page.locator('#leftQuizKeypad .MathJax_CHTML, #leftQuizKeypad .mjx-chtml').first()).toBeVisible({ timeout: 10_000 });
        await page.waitForTimeout(500);

        const over = await page.evaluate(() => [...document.querySelectorAll('.quiz-btn')].flatMap((button) => {
            const box = button.getBoundingClientRect();
            const drawn = button.querySelector('.quiz-formula-inline, .quiz-formula-block').getBoundingClientRect();

            return drawn.width > 0 && drawn.left >= box.left && drawn.right <= box.right && button.scrollWidth <= button.clientWidth + 1 ? [] : [button.textContent];
        }));
        expect(over).toEqual([]);
    });

    test('one overlong word does not break the shorter ones', async ({ page }) => {
        await openRound(page, { locale: 'ru', question: [QUIZ.ru[0], ['Дистиллированная', 'Электроотрицательность', 'Кислород', 'Водород']] });
        expect((await measure(page, '.quiz-btn')).flatMap((answer) => answer.broken)).toEqual([]);
    });

    test('the question can be read at its small size', async ({ page }) => {
        await openRound(page);
        const ratios = await page.evaluate(() => {
            const light = (rgb) => rgb.map((part) => part / 255).map((part) => (part <= 0.03928 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4))
                .reduce((sum, part, index) => sum + part * [0.2126, 0.7152, 0.0722][index], 0);
            const parse = (color) => color.match(/[\d.]+/g).slice(0, 3).map(Number);

            return [...document.querySelectorAll('.problem-display')].map((node) => {
                const [front, back] = [getComputedStyle(node).color, getComputedStyle(node).backgroundColor].map((color) => light(parse(color)) + 0.05);

                return Math.max(front, back) / Math.min(front, back);
            });
        });
        expect(ratios).toHaveLength(2);
        expect(Math.min(...ratios)).toBeGreaterThanOrEqual(4.5);
    });

    test('a sum stays on one line', async ({ page }) => {
        await page.setViewportSize({ width: 568, height: 320 });
        await openRound(page, { mode: 'math', operation: '+', notice: true });
        const lines = await page.evaluate(() => {
            const node = document.querySelector('#leftProblemText');
            node.textContent = '663 × 9 = ?';
            const range = document.createRange();
            range.selectNodeContents(node);

            return new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size;
        });
        expect(lines).toBe(1);
    });

    test('an upright phone with its keyboard open is not taken for a sideways one', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 250 });
        await openPage(page, { notice: true });
        await expect(page.locator('#startScreen .setup-header').first()).toHaveCSS('display', /flex|block|grid/);
        expect((await page.locator('.edugames-cookie-consent__card').boundingBox()).height).toBeGreaterThan(60);
    });

    for (const [width, height, above] of [[640, 360, 160], [844, 390, 170], [932, 430, 190]]) {
        test(`the team name being typed is seen above the keyboard at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openPage(page, { mode: 'math' });
            const field = page.locator('#startScreen .team-box input:visible').first();

            for (let step = 0; step < 6 && ! await field.isVisible(); step += 1) {
                await page.locator('#setupNextBtn').tap();
                await page.waitForTimeout(120);
            }

            await field.tap();
            await page.setViewportSize({ width, height: above });
            await page.keyboard.type('a');
            await page.waitForTimeout(200);

            const { input, bar } = await page.evaluate(() => ({
                input: document.activeElement.getBoundingClientRect().toJSON(),
                bar: document.querySelector('#startScreen .setup-nav').getBoundingClientRect().toJSON(),
            }));
            expect(input.top).toBeGreaterThanOrEqual(0);
            expect(input.bottom).toBeLessThanOrEqual(bar.top + 1);
        });
    }
});

test.describe('turning the phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('keeps the question, the answers, the score and the time', async ({ page }) => {
        await openRound(page);
        const read = () => page.evaluate(() => ({
            question: document.querySelector('#leftProblemText').textContent.trim(),
            answers: [...document.querySelectorAll('#leftQuizKeypad .quiz-btn-text')].map((node) => node.textContent.trim()),
            scores: ['leftScore', 'rightScore'].map((id) => document.getElementById(id).textContent.trim()),
            seconds: document.querySelector('.timer-display').textContent.match(/(\d+):(\d+)/).slice(1).reduce((sum, part) => sum * 60 + Number(part), 0),
        }));

        await page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] }).tap();
        await expect(page.locator('#leftScore')).not.toHaveText('0');
        await page.waitForTimeout(1_200);
        // A round opens full screen, and a full-screen window takes no new size in the test browser.
        await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
        const upright = await read();
        const uprightAnswers = await measure(page, '.quiz-btn');

        for (const [width, height] of [[844, 390], [390, 844], [844, 390]]) {
            await page.setViewportSize({ width, height });
            await page.waitForTimeout(500);
            const turned = await read();
            const answers = await measure(page, '.quiz-btn');

            expect({ ...turned, seconds: 0 }).toEqual({ ...upright, seconds: 0 });
            expect(turned.seconds).toBeLessThanOrEqual(upright.seconds);
            expect(turned.seconds).toBeGreaterThan(upright.seconds - 8);

            if (width < height) {
                expect(answers).toEqual(uprightAnswers);
            } else {
                expect(answers.filter((answer) => ! answer.reached || answer.cut || answer.broken.length > 0)).toEqual([]);
            }
        }
    });
});
