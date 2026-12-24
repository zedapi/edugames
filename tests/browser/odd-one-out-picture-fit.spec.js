import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ODD_ONE_OUT_CSS = path.resolve(HERE, '../../resources/odd-one-out/style.css');
const VIEW_CONTROLS_CSS = path.resolve(HERE, '../../resources/css/components/game-view-controls.css');
const PLAY_TOPBAR_CSS = path.resolve(HERE, '../../resources/css/components/game-play-topbar.css');

const ORIGIN = 'https://odd-one-out-harness.test';
const PICTURE = 'data:image/svg+xml;utf8,'
    + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 300"><rect width="400" height="300" fill="#8bc34a"/></svg>');

// The bar above the stage is a spacer of the play topbar's own block, because what
// `--oo-stage-h` subtracts is that height, not the bar itself.
const HARNESS_HTML = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>odd one out picture harness</title>
<link rel="stylesheet" href="/odd-one-out/style.css">
<style>
  *, *::before, *::after { transition: none !important; animation: none !important; }
  .harness-topbar { height: var(--game-play-topbar-block); }
</style>
</head>
<body>
<div class="harness-topbar"></div>
<div class="zoom-wrapper" id="stageWrapper">
  <main class="game-container"><div class="game-wrapper" id="questionStage"></div></main>
</div>
<script type="module" src="/boot.js"></script>
</body></html>`;

const BOOT_SCRIPT = `
const stage = document.getElementById('questionStage');
const PICTURE = ${JSON.stringify(PICTURE)};

const element = (tag, className, parent) => {
    const node = document.createElement(tag);
    node.className = className;
    parent?.appendChild(node);
    return node;
};

window.__harness = {
    // Mirrors renderQuestion(): a card is a picture card when the question or any
    // option carries a picture, and only then does the grid take the stage's leftover.
    build({ pictures = true, optionPictures = pictures, prompt = 'Which one is the odd one out?', optionText = '', options = 4 } = {}) {
        const card = element('section', pictures ? 'oo-card oo-card--images' : 'oo-card', null);
        element('span', 'oo-card__badge', card);
        const heading = element('h2', 'oo-prompt', card);
        heading.id = 'questionPrompt';
        heading.textContent = prompt;

        if (pictures && !optionPictures) {
            const image = element('img', 'oo-image', card);
            image.src = PICTURE;
            image.alt = '';
        }

        const grid = element('div', pictures ? 'oo-grid oo-grid--images' : 'oo-grid', card);
        grid.setAttribute('role', 'group');
        grid.setAttribute('aria-labelledby', heading.id);

        for (let position = 0; position < options; position += 1) {
            const button = element('button', optionPictures ? 'oo-item oo-item--with-image' : 'oo-item', grid);
            button.type = 'button';
            element('span', 'oo-item__badge', button).textContent = String(position + 1);

            if (optionPictures) {
                const image = element('img', 'oo-item__image', button);
                image.src = PICTURE;
                image.alt = '';
            }

            if (optionText || !optionPictures) {
                element('span', 'oo-item__text', button).textContent = optionText || 'word ' + (position + 1);
            }

            element('span', 'oo-item__mark', button);
        }

        stage.replaceChildren(card);
    },
    notice(reservePx) {
        document.documentElement.style.setProperty('--app-cookie-consent-reserve', reservePx + 'px');
    },
    geometry() {
        const container = document.querySelector('.game-container');
        const grid = document.querySelector('.oo-grid');
        const items = [...document.querySelectorAll('.oo-item')];
        const box = container.getBoundingClientRect();

        return {
            columns: window.getComputedStyle(grid).gridTemplateColumns.split(' ').length,
            overflow: container.scrollHeight - container.clientHeight,
            inside: items.filter((item) => {
                const rect = item.getBoundingClientRect();
                return rect.top >= box.top - 1 && rect.bottom <= box.bottom + 1;
            }).length,
            clipped: items.filter((item) => item.scrollHeight > item.clientHeight + 1).length,
            spilled: items.filter((item) => {
                const text = item.querySelector('.oo-item__text')?.getBoundingClientRect();
                const rect = item.getBoundingClientRect();
                return text !== undefined && (text.left < rect.left || text.right > rect.right);
            }).length,
            shortestPicture: Math.min(...[...document.querySelectorAll('.oo-item__image')]
                .map((image) => Math.round(image.getBoundingClientRect().height)), Infinity),
            gridShare: grid.getBoundingClientRect().height / container.clientHeight,
            promptFontPx: Number.parseFloat(window.getComputedStyle(document.querySelector('.oo-prompt')).fontSize),
            total: items.length,
        };
    },
};
document.documentElement.dataset.harnessReady = '1';
`;

async function openHarness(page) {
    await page.route(`${ORIGIN}/**`, (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/play') {
            return route.fulfill({ contentType: 'text/html', body: HARNESS_HTML });
        }

        if (pathname === '/odd-one-out/style.css') {
            return route.fulfill({ contentType: 'text/css', path: ODD_ONE_OUT_CSS });
        }

        if (pathname === '/css/components/game-view-controls.css') {
            return route.fulfill({ contentType: 'text/css', path: VIEW_CONTROLS_CSS });
        }

        if (pathname === '/css/components/game-play-topbar.css') {
            return route.fulfill({ contentType: 'text/css', path: PLAY_TOPBAR_CSS });
        }

        if (pathname === '/boot.js') {
            return route.fulfill({ contentType: 'text/javascript', body: BOOT_SCRIPT });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/play`);
    await page.waitForFunction(() => document.documentElement.dataset.harnessReady === '1');
}

const read = (page, options, reservePx) => page.evaluate(([build, reserve]) => {
    window.__harness.notice(reserve);
    window.__harness.build(build);

    return window.__harness.geometry();
}, [options, reservePx]);

const PHONES = [
    { name: '320x568', width: 320, height: 568 },
    { name: '360x640', width: 360, height: 640 },
    { name: '390x844', width: 390, height: 844 },
    { name: '412x915', width: 412, height: 915 },
];

test.describe('Odd One Out picture question fits the stage', () => {
    for (const phone of PHONES) {
        for (const reserve of [0, 150]) {
            test(`${phone.name} with the cookie notice ${reserve ? 'standing' : 'dismissed'} shows all four cards`, async ({ page }) => {
                await page.setViewportSize({ width: phone.width, height: phone.height });
                await openHarness(page);

                const geometry = await read(page, {}, reserve);

                expect(geometry.columns).toBe(2);
                expect(geometry.overflow).toBe(0);
                expect(geometry.inside).toBe(geometry.total);
                expect(geometry.clipped).toBe(0);
                expect(geometry.shortestPicture).toBeGreaterThan(0);
                expect(geometry.gridShare).toBeGreaterThan(0.5);
            });
        }
    }

    test('a desktop window keeps two columns and the whole card', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await openHarness(page);

        const geometry = await read(page, {}, 0);

        expect(geometry.columns).toBe(2);
        expect(geometry.overflow).toBe(0);
        expect(geometry.inside).toBe(geometry.total);
    });

    test('a short desktop window keeps two columns, because four is for a hand-held screen', async ({ page }) => {
        await page.setViewportSize({ width: 853, height: 533 });
        await openHarness(page);

        const geometry = await read(page, {}, 0);

        expect(geometry.columns).toBe(2);
        expect(geometry.overflow).toBe(0);
    });

    test('an option that also carries words never hides the words or loses the picture', async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 568 });
        await openHarness(page);

        const geometry = await read(page, { optionText: 'o'.repeat(500) }, 0);

        expect(geometry.clipped).toBe(0);
        expect(geometry.shortestPicture).toBeGreaterThan(0);
    });

    for (const phone of PHONES) {
        test(`${phone.name} wraps the words of an option inside its card when only the question has a picture`, async ({ page }) => {
            await page.setViewportSize({ width: phone.width, height: phone.height });
            await openHarness(page);

            for (const optionText of ['Samarqand viloyati', 'Konstitutsiyaviy monarxiya davlati']) {
                const geometry = await read(page, { optionPictures: false, optionText }, 0);

                expect(geometry.spilled).toBe(0);
                expect(geometry.clipped).toBe(0);
            }
        });
    }

    test('the question keeps a readable size and a word question is untouched', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 640 });
        await openHarness(page);

        const pictures = await read(page, {}, 0);

        expect(pictures.promptFontPx).toBeGreaterThanOrEqual(17);

        const words = await read(page, { pictures: false }, 0);

        expect(words.columns).toBe(1);
        expect(words.overflow).toBe(0);
    });
});

test.describe('Odd One Out picture question on a hand-held screen held sideways', () => {
    test.use({ hasTouch: true, isMobile: true, viewport: { width: 740, height: 360 } });

    test('lays the four cards in one row', async ({ page }) => {
        await openHarness(page);

        const geometry = await read(page, {}, 0);

        expect(geometry.columns).toBe(4);
        expect(geometry.overflow).toBe(0);
        expect(geometry.inside).toBe(geometry.total);
    });

    test('keeps two columns for options that are words, so a word has room for its letters', async ({ page }) => {
        await openHarness(page);

        const geometry = await read(page, { optionPictures: false, optionText: 'Samarqand viloyati' }, 0);

        expect(geometry.columns).toBe(2);
        expect(geometry.spilled).toBe(0);
        expect(geometry.clipped).toBe(0);
    });
});
