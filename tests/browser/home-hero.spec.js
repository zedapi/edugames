import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

const ORIGIN = 'https://home-hero.test';
const COUNT_URL = '/api/v1/home-cards/events';
const TURN_MS = 10000;
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };

const fixture = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/home-hero.fixture.json'), 'utf8'));
const VIEWPORT_META = /<meta name="viewport"[^>]*>/.exec(readFileSync(path.join(ROOT, 'resources/views/layouts/app.blade.php'), 'utf8'))[0];
const CONSENT_VERSION = /var consentVersion = "([^"]+)"/.exec(fixture.shell)[1];

const RESULTS = {
    total: 24,
    results: Array.from({ length: 8 }, (_, index) => ({
        title: `Mathematik ${index}`,
        url: `/de/games/mathematik-${index}`,
        type: 'games',
        type_label: 'Spiele',
        description: 'Aufgaben zum Rechnen mit Brüchen',
    })),
};

const pageOf = (hero, isCounted) => [
    `<!DOCTYPE html><html lang="${hero.slice(0, 2)}"><head><meta charset="utf-8">`,
    VIEWPORT_META,
    viteTags(fixture.entries),
    '</head>',
    fixture.shell.replace('{{hero}}', () => `${isCounted
        ? fixture.heroes[hero].replace('data-home-hero', `data-home-hero data-hero-count="${COUNT_URL}"`)
        : fixture.heroes[hero]}<div style="height:3000px"></div>`),
    '</body></html>',
].join('\n');

async function serve(context, { slow = () => null, sent = [], loaded = [] } = {}) {
    await context.route('**/*', async (route) => {
        const url = new URL(route.request().url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (url.pathname === '/api/search') {
            return route.fulfill({ json: RESULTS });
        }

        if (route.request().method() === 'POST') {
            sent.push(route.request().postDataJSON());

            return route.fulfill({ status: 422, json: {} });
        }

        const hero = url.pathname.slice(1);

        if (fixture.heroes[hero]) {
            return route.fulfill({ contentType: 'text/html', body: pageOf(hero, url.searchParams.has('count')) });
        }

        const file = url.pathname.startsWith('/build/')
            ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
            : path.join(ROOT, 'public', url.pathname);

        if (!existsSync(file) || !statSync(file).isFile()) {
            return route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><title>elsewhere</title>' });
        }

        await slow(url.pathname);

        const body = readFileSync(file);

        loaded.push([url.pathname, body.length]);

        return route.fulfill({ contentType: TYPES[path.extname(file)] || 'application/octet-stream', body });
    });
}

async function open(page, { hero = 'de', width = 1440, height = 900, notice = false, query = '', isLive = true, isUncovered = true } = {}) {
    await page.setViewportSize({ width, height });

    if (!notice) {
        await page.addInitScript((version) => {
            localStorage.setItem('edugames:cookie-consent', JSON.stringify({ version, analytics: false }));
        }, CONSENT_VERSION);
    }

    await page.goto(`${ORIGIN}/${hero}${query}`, { waitUntil: 'load' });

    if (isLive) {
        await expect(page.locator('.home-hero')).toHaveClass(/is-live/);
        await page.evaluate(() => document.fonts.ready.then(() => null));
    }

    if (isLive && isUncovered) {
        await expect(page.locator('body > .fixed.h-screen.w-screen')).toBeHidden();
    }
}

const WAITING_GAME = new RegExp(`(${[...fixture.heroes.de.split('<template>')[1].split('</template>')[0].matchAll(/data-src="\/(images\/games\/[^"]+)-480\.webp"/g)].map(([, file]) => file).join('|')})-(320|480)\\.webp$`);

function holdBack() {
    let release = null;
    const late = new Promise((done) => {
        release = done;
    });

    return { release: () => release(), slow: (file) => (WAITING_GAME.test(file) ? late : null) };
}

const row = (page, name) => page.locator(`[data-turn-row="${name}"]`);
const names = (page, name) => row(page, name).locator('.home-hero__card:not(.is-leaving)').evaluateAll((cards) => cards.map((card) => card.dataset.heroItem));
const bar = (page, name) => row(page, name).locator('[data-turn-bar]');
const barTime = (page, name) => bar(page, name).evaluate((node) => Math.max(...node.getAnimations().map(({ currentTime }) => currentTime)));
const seek = (page, name, time) => bar(page, name).evaluate((node, to) => {
    node.getAnimations().forEach((animation) => {
        animation.currentTime = to;
    });
}, time);
const settled = (page) => expect(page.locator('.home-hero__card.is-leaving, .home-hero__card.is-coming')).toHaveCount(0);

test.describe('the hero of the home page', () => {
    const FIRST_SCREENS = [
        { width: 390, height: 844, notice: false, whole: ['.home-hero__title', '.home-hero__text', '.home-hero__search form', '.home-hero__button', '[data-turn-row="games"] .home-hero__cover'], tallest: 1040 },
        { width: 390, height: 844, notice: true, whole: ['.home-hero__button--main'], tallest: 1040 },
        ...[[1366, 641, 560], [1440, 720, 560], [1440, 900, 680]].flatMap(([width, height, tallest]) => [
            { width, height, notice: false, whole: ['.home-hero__button', '[data-turn-row="games"]', '[data-turn-row="materials"]'], tallest },
            { width, height, notice: true, whole: ['.home-hero__button', '[data-turn-row="games"]'], tallest },
        ]),
    ];

    for (const { width, height, notice, whole, tallest } of FIRST_SCREENS) {
        test(`shows what it promises first at ${width}x${height}, notice ${notice ? 'open' : 'closed'}`, async ({ page, context }) => {
            await serve(context);

            for (const hero of ['de', 'uz']) {
                await open(page, { hero, width, height, notice });

                const seen = await page.evaluate((selectors) => {
                    const covers = [...document.querySelectorAll('.mobile-bottom-nav, .edugames-cookie-consent__card')]
                        .map((node) => node.getBoundingClientRect())
                        .filter((box) => box.height > 0);
                    const floor = Math.min(innerHeight, ...covers.map((box) => box.top));
                    const ceiling = document.querySelector('.app-header').getBoundingClientRect().bottom;
                    const boxes = selectors.map((selector) => [...document.querySelectorAll(selector)]
                        .map((node) => node.getBoundingClientRect())
                        .filter((box) => box.height > 0));

                    return {
                        covers: covers.length,
                        height: document.querySelector('.home-hero').offsetHeight,
                        found: boxes.every((group) => group.length > 0),
                        cut: boxes.flatMap((group, index) => group
                            .filter((box) => box.top < ceiling || box.bottom > floor)
                            .map((box) => `${selectors[index]} ${Math.round(box.top)}-${Math.round(box.bottom)} of ${Math.round(ceiling)}-${Math.round(floor)}`)),
                    };
                }, whole);

                expect(seen.covers).toBe((width < 1280 ? 1 : 0) + (notice ? 1 : 0));
                expect(seen.found).toBe(true);
                expect(seen.cut, hero).toEqual([]);
                expect(seen.height, hero).toBeLessThanOrEqual(tallest);
            }
        });
    }

    const WINDOWS = [
        ...[320, 340, 360, 375, 390, 414, 430, 480, 511, 540, 600, 640, 700, 768, 820, 900, 932, 942, 952, 960, 1023, 1024, 1100, 1200, 1279, 1280, 1366, 1440, 1535, 1536, 1680, 1727, 1728, 1920]
            .map((width) => [width, 900]),
        [568, 320], [667, 375], [740, 360], [844, 390],
    ];

    for (const hero of ['de', 'de-season', 'uz-season', 'ru']) {
        test(`fits every window, ${hero}`, async ({ page, context }) => {
            test.setTimeout(90000);
            await serve(context);

            const offenders = [];

            for (const [width, height] of WINDOWS) {
                await open(page, { hero, width, height, isUncovered: false });
                offenders.push(...await page.evaluate((size) => {
                    const root = document.querySelector('.home-hero');
                    const shown = (selector) => [...root.querySelectorAll(selector)].filter((node) => node.getClientRects().length > 0);
                    const lines = (node) => {
                        const text = document.createRange();

                        text.selectNodeContents(node);

                        return [...text.getClientRects()];
                    };
                    const faults = [];

                    if (document.documentElement.scrollWidth > innerWidth) {
                        faults.push(`${size}: the page scrolls sideways`);
                    }

                    shown('.home-hero__title, .home-hero__text, .home-hero__label, .home-hero__button, .home-hero__name').forEach((node) => {
                        const box = (node.closest('.home-hero__card') ?? root).getBoundingClientRect();

                        if (node.scrollWidth > node.clientWidth + 1 || lines(node).some((line) => line.left < box.left - 1 || line.right > box.right + 1 || line.bottom > box.bottom + 1)) {
                            faults.push(`${size}: "${node.textContent.trim()}" is cut`);
                        }
                    });

                    shown('a, button, input').filter((node) => !node.closest('.header-global-search__panel')).forEach((node) => {
                        if (node.offsetWidth < 44 || node.offsetHeight < 44) {
                            faults.push(`${size}: ${node.className} is ${node.offsetWidth}x${node.offsetHeight}`);
                        }
                    });

                    const [first, second] = shown('.home-hero__button').map((node) => node.getBoundingClientRect());

                    if (root.offsetWidth >= 480 && first.top !== second.top) {
                        faults.push(`${size}: the buttons stand one under the other`);
                    }

                    const words = shown('.home-hero__title, .home-hero__text').flatMap(lines);

                    shown('.home-hero__tree, .home-hero__bell').map((node) => node.getBoundingClientRect()).forEach((box) => {
                        if (words.some((line) => line.right > box.left && line.left < box.right && line.bottom > box.top && line.top < box.bottom)) {
                            faults.push(`${size}: a drawing lies over the words`);
                        }
                    });

                    return faults;
                }, `${width}x${height}`));
            }

            expect(offenders).toEqual([]);
        });
    }

    for (const [width, height] of [[320, 640], [1440, 900]]) {
        for (const notice of [false, true]) {
            test(`keeps every search answer within reach at ${width}x${height}, notice ${notice ? 'open' : 'closed'}`, async ({ page, context }) => {
                await serve(context);
                await open(page, { width, height, notice });

                const input = page.locator('#home-hero-search-input');
                const panel = page.locator('.home-hero .header-global-search__panel');

                await expect(input).not.toBeFocused();
                await input.click();
                await input.fill('mathe');
                await expect(panel.locator('[role="option"]')).toHaveCount(8);
                expect((await panel.boundingBox()).height).toBeGreaterThanOrEqual(200);
                expect((await input.boundingBox()).y).toBeGreaterThanOrEqual(await page.locator('.app-header').evaluate((node) => node.getBoundingClientRect().bottom));

                const answers = await panel.locator('a').all();

                expect(answers).toHaveLength(9);

                for (const answer of answers) {
                    await panel.evaluate((node, link) => {
                        const box = [node, ...node.querySelectorAll('*')].find((part) => part.scrollHeight > part.clientHeight && getComputedStyle(part).overflowY === 'auto');

                        box?.scrollBy(0, link.getBoundingClientRect().bottom - box.getBoundingClientRect().bottom);
                    }, await answer.elementHandle());
                    expect(await answer.evaluate((node) => {
                        const { left, width: wide, top, bottom } = node.getBoundingClientRect();
                        const reached = [top + 2, (top + bottom) / 2, bottom - 2].map((y) => node.contains(document.elementFromPoint(left + wide / 2, y)));

                        return reached.every(Boolean);
                    }), await answer.textContent()).toBe(true);
                }

                await answers.at(-1).click();
                await expect(page).toHaveTitle('elsewhere');
            });
        }
    }

    for (const [width, height, deviceScaleFactor] of [[390, 844, 3], [1440, 900, 2]]) {
        test(`stays light and still before the first turn at ${width}x${height}`, async ({ browser }) => {
            for (const hero of ['de', 'de-season']) {
                const context = await browser.newContext({ deviceScaleFactor });
                const page = await context.newPage();
                const loaded = [];
                const weigh = (isCounted) => loaded.filter(([file]) => isCounted(file)).reduce((sum, [, bytes]) => sum + bytes, 0) / 1024;

                await serve(context, { loaded });
                await open(page, { hero, width, height });
                await page.waitForLoadState('networkidle');

                const { largest, shifted } = await page.evaluate(() => new Promise((done) => {
                    let largestPaint = null;
                    const moved = [];

                    new PerformanceObserver((list) => {
                        largestPaint = list.getEntries().at(-1);
                    }).observe({ type: 'largest-contentful-paint', buffered: true });
                    new PerformanceObserver((list) => {
                        moved.push(...list.getEntries().flatMap(({ sources }) => sources.map(({ node }) => node)));
                    }).observe({ type: 'layout-shift', buffered: true });
                    setTimeout(() => done({
                        largest: largestPaint.element?.className,
                        shifted: moved.filter((node) => node && document.querySelector('.home-hero').contains(node)).length,
                    }), 200);
                }));

                const pictures = await page.locator('.home-hero img').evaluateAll((nodes) => nodes.map((node) => node.currentSrc && new URL(node.currentSrc).pathname));
                const isSeason = (file) => /season-(tree|garland)/.test(file);
                const season = weigh(isSeason);

                expect(weigh((file) => pictures.includes(file) && !isSeason(file))).toBeLessThanOrEqual(130);
                expect(season > 0).toBe(hero === 'de-season');
                expect(season).toBeLessThanOrEqual(95);
                expect(['home-hero__title', 'home-hero__text']).toContain(largest);
                expect(shifted).toBe(0);
                await context.close();
            }
        });
    }

    for (const [width, height, keyboard] of [[412, 780, 490], [360, 660, 380]]) {
        test(`gives the answers to a phone at ${width}x${keyboard} over the keyboard and an open notice`, async ({ browser }) => {
            const context = await browser.newContext({ hasTouch: true, isMobile: true });
            const page = await context.newPage();

            await serve(context);
            await open(page, { width, height, notice: true });
            await page.locator('#home-hero-search-input').tap();
            await page.setViewportSize({ width, height: keyboard });
            await page.locator('#home-hero-search-input').pressSequentially('mathe');
            await expect(page.locator('.home-hero [role="option"]')).toHaveCount(8);

            const reach = await page.locator('.home-hero .header-global-search__panel').evaluate((panel) => {
                const answers = [...panel.querySelectorAll('a')];
                const isPressable = (node) => {
                    const { left, width: wide, top, bottom } = node.getBoundingClientRect();

                    return [top + 4, bottom - 4].every((y) => node.contains(document.elementFromPoint(left + wide / 2, y)));
                };
                const atOnce = answers.filter(isPressable).length;

                panel.firstElementChild.scrollTop = panel.firstElementChild.scrollHeight;

                return { atOnce, last: isPressable(answers.at(-1)) };
            });

            expect(reach.atOnce).toBeGreaterThanOrEqual(2);
            expect(reach.last).toBe(true);
            await context.close();
        });
    }

    test('gives the answers the room it made for a keyboard', async ({ page, context }) => {
        await serve(context);
        await open(page, { width: 320, height: 640 });
        await page.locator('#home-hero-search-input').evaluate((node) => node.focus({ preventScroll: true }));
        await page.keyboard.type('mathe');
        await expect(page.locator('.home-hero [role="option"]')).toHaveCount(8);
        expect((await page.locator('.home-hero .header-global-search__panel').boundingBox()).height).toBeGreaterThan(300);
    });

    test('breaks no word of a card name that has room for it and keeps every name in its reserved height', async ({ page, context }) => {
        test.setTimeout(90000);
        await serve(context);

        const split = [];

        for (const hero of ['ru', 'de', 'uz']) {
            const markup = fixture.heroes[hero];
            const all = [...markup.slice(markup.indexOf('data-turn-row="materials"')).matchAll(/home-hero__name">([^<]+)</g)].map(([, name]) => name.replaceAll('&#039;', "'"));

            for (const width of [320, 360, 390, 430, 520, 540, 575, 580, 588, 600, 768, 932, 940, 952, 1024, 1280, 1366, 1440, 1920]) {
                await open(page, { hero, width, isUncovered: false });
                split.push(...await page.locator('[data-turn-row="materials"] .home-hero__name').first().evaluate((node, texts) => {
                    const { paddingLeft, paddingRight } = getComputedStyle(node);
                    const room = node.clientWidth - Number.parseFloat(paddingLeft) - Number.parseFloat(paddingRight);
                    const probe = document.createElement('span');

                    probe.style.cssText = 'position:absolute;white-space:nowrap;visibility:hidden';
                    node.after(probe);

                    const tall = texts.filter((text) => {
                        node.textContent = text;

                        return node.offsetHeight > Number.parseFloat(getComputedStyle(node).minHeight);
                    }).map((text) => `${document.documentElement.lang} ${innerWidth}: ${text} is too tall`);

                    return tall.concat(texts.flatMap((text) => text.split(' ').filter((word) => {
                        const first = text.indexOf(word);
                        const range = document.createRange();

                        node.textContent = text;
                        probe.style.font = getComputedStyle(node).font;
                        probe.style.letterSpacing = getComputedStyle(node).letterSpacing;
                        probe.textContent = word;
                        range.setStart(node.firstChild, first);
                        range.setEnd(node.firstChild, first + word.length);

                        return !word.includes('-') && probe.offsetWidth < room && range.getBoundingClientRect().height > 30;
                    }).map((word) => `${document.documentElement.lang} ${innerWidth}: ${word}`)));
                }, all));
            }
        }

        expect(split).toEqual([]);
    });

    test('keeps its words in their boxes when only the text is doubled', async ({ page, context }) => {
        await serve(context);

        for (const [width, height] of [[390, 844], [768, 1024], [1440, 900]]) {
            await open(page, { hero: 'ru', width, height });
            await page.addStyleTag({ content: '.home-hero .home-hero__name, .home-hero .header-global-search__submit { font-size: 32px; line-height: 40px; }' });
            expect(await page.locator('.home-hero__name, .home-hero .header-global-search__submit').evaluateAll((nodes) => nodes
                .filter((node) => node.scrollWidth > node.clientWidth + 1)
                .map((node) => node.textContent.trim())), `${width}`).toEqual([]);
        }
    });

    test('covers the solid button with the hint of a short query or leaves it alone', async ({ page, context }) => {
        await serve(context);

        for (const [width, height] of [[390, 844], [768, 1024], [1440, 900]]) {
            await open(page, { hero: 'uz', width, height });
            await page.locator('#home-hero-search-input').click();
            await page.keyboard.type('m');

            await expect(page.locator('.home-hero .header-global-search > p')).toBeVisible();

            const hint = await page.locator('.home-hero .header-global-search > p').boundingBox();
            const button = await page.locator('.home-hero__button--main').boundingBox();

            expect(hint.y + hint.height, `${width}`).toBeGreaterThanOrEqual(button.y + button.height);
        }
    });

    for (const scheme of ['light', 'dark']) {
        test(`names the suggestions in a readable colour in ${scheme}`, async ({ page, context }) => {
            await page.addInitScript((value) => localStorage.setItem('edugames:theme', value), scheme);
            await serve(context);
            await open(page);
            await page.locator('#home-hero-search-input').click();

            const heading = page.locator('.home-hero .header-global-search__panel [role="listbox"] p');

            await expect(heading).toBeVisible();
            expect(await heading.evaluate((node) => {
                const pen = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
                const light = (colour) => {
                    pen.fillStyle = colour;
                    pen.fillRect(0, 0, 1, 1);

                    const [red, green, blue] = [...pen.getImageData(0, 0, 1, 1).data].map((part) => part / 255).map((part) => (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4));

                    return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
                };
                const pair = [getComputedStyle(node).color, getComputedStyle(node.closest('.header-global-search__panel')).backgroundColor].map(light).sort((a, b) => b - a);

                return (pair[0] + 0.05) / (pair[1] + 0.05);
            })).toBeGreaterThanOrEqual(4.5);
        });
    }

    test('sends a search where Enter goes when the button is pressed', async ({ page, context }) => {
        await serve(context);
        await open(page);
        await page.locator('#home-hero-search-input').fill('mathe');
        await page.locator('.home-hero .header-global-search__submit').click();
        await expect(page).toHaveURL(/\/de\/search\?q=mathe$/);
    });
});

test.describe('the cards of the hero', () => {
    test('change when the bar is full and not before', async ({ page, context }) => {
        await serve(context);
        await open(page);

        const before = await names(page, 'games');

        expect(before).toHaveLength(3);
        await seek(page, 'games', TURN_MS - 1500);
        await page.waitForTimeout(700);
        expect(await names(page, 'games')).toEqual(before);
        await expect.poll(() => names(page, 'games')).not.toEqual(before);
        await settled(page);
        expect((await names(page, 'games')).filter((name) => before.includes(name))).toEqual([]);
        expect(await barTime(page, 'games')).toBeLessThan(TURN_MS / 2);
    });

    for (const [width, height, places] of [[390, 844, 2], [1440, 900, 3]]) {
        test(`never show one card twice through ten turns at ${places} places`, async ({ page, context }) => {
            await serve(context);
            await open(page, { width, height });

            for (const [name, kind] of [['games', 'game'], ['materials', 'material']]) {
                const known = fixture.heroes.de.split(`data-hero-item="${kind}:`).length - 1;
                const met = new Set();

                for (let turn = 0; turn <= 10; turn += 1) {
                    const shown = await names(page, name);

                    expect(shown).toHaveLength(places);
                    expect(new Set(shown).size).toBe(places);
                    shown.forEach((card) => met.add(card));
                    await seek(page, name, TURN_MS - 1);
                    await expect.poll(() => names(page, name)).not.toEqual(shown);
                    await settled(page);
                }

                expect(met.size).toBe(known);
            }
        });
    }

    test('go both ways with the arrows and start their own bar again', async ({ page, context }) => {
        await serve(context);
        await open(page);

        for (const [name, other] of [['games', 'materials'], ['materials', 'games']]) {
            const first = await names(page, name);

            await seek(page, name, 5000);
            await seek(page, other, 5000);
            await row(page, name).locator('[data-turn-arrow="1"]').click();
            await expect.poll(() => names(page, name)).not.toEqual(first);
            await settled(page);
            expect(await barTime(page, name)).toBeLessThan(5000);
            expect(await barTime(page, other)).toBeGreaterThanOrEqual(5000);

            const second = await names(page, name);

            await row(page, name).locator('[data-turn-arrow="-1"]').click();
            await expect.poll(() => names(page, name)).toEqual(first);
            await settled(page);
            await row(page, name).locator('[data-turn-arrow="1"]').click();
            await expect.poll(() => names(page, name)).toEqual(second);
            await settled(page);
            await page.mouse.move(2, 2);
        }
    });

    test('turn on a sideways swipe without opening the card', async ({ page, context }) => {
        await serve(context);
        await open(page);

        const before = await names(page, 'games');
        const card = await row(page, 'games').locator('.home-hero__card').first().boundingBox();
        const x = card.x + card.width / 2;
        const y = card.y + card.height / 2;

        for (const [way, expected] of [[-60, false], [60, true]]) {
            await page.mouse.move(x, y);
            await page.mouse.down();
            await page.mouse.move(x + way, y, { steps: 4 });
            await page.mouse.up();
            await expect.poll(async () => JSON.stringify(await names(page, 'games')) === JSON.stringify(before)).toBe(expected);
            await settled(page);
        }

        await expect(page).toHaveURL(`${ORIGIN}/de`);
        expect(await row(page, 'games').locator('[data-turn-cards]').evaluate((node) => getComputedStyle(node).touchAction)).toBe('pan-y');
    });

    const REASONS = {
        'the pointer is on them': {
            hold: (page) => row(page, 'games').locator('.home-hero__label').hover(),
            free: (page) => page.mouse.move(2, 2),
        },
        'the keyboard is on them': {
            hold: async (page) => {
                await page.locator('.home-hero__button--line').focus();
                await page.keyboard.press('Tab');
            },
            free: (page) => page.keyboard.press('Shift+Tab'),
        },
        'the tab is hidden': {
            hold: (page) => page.evaluate(() => {
                Object.defineProperty(document, 'hidden', { configurable: true, get: () => true });
                document.dispatchEvent(new Event('visibilitychange'));
            }),
            free: (page) => page.evaluate(() => {
                delete document.hidden;
                document.dispatchEvent(new Event('visibilitychange'));
            }),
        },
        'they are off the screen': {
            hold: (page) => page.evaluate(() => document.querySelector('main').lastElementChild.scrollIntoView({ block: 'end', behavior: 'instant' })),
            free: (page) => page.evaluate(() => document.querySelector('.home-hero').scrollIntoView({ block: 'center', behavior: 'instant' })),
        },
        'the search panel is open': {
            hold: async (page) => {
                await page.locator('#home-hero-search-input').click();
                await page.locator('#home-hero-search-input').fill('mathe');
                await expect(page.locator('.home-hero [role="option"]')).toHaveCount(8);
            },
            free: (page) => page.keyboard.press('Escape'),
        },
        'the pause is pressed': {
            hold: async (page) => {
                await page.locator('[data-turn-pause]').click();
                await page.mouse.move(2, 2);
            },
            free: async (page) => {
                await page.locator('[data-turn-pause]').click();
                await page.mouse.move(2, 2);
            },
        },
    };

    for (const [reason, { hold, free }] of Object.entries(REASONS)) {
        test(`stand still while ${reason} and go on from there`, async ({ page, context }) => {
            await serve(context);
            await open(page);
            await expect(page.locator('.home-hero')).not.toHaveClass(/is-held/);
            await seek(page, 'games', 4000);
            await seek(page, 'materials', 5000);
            await hold(page);
            await expect(page.locator('.home-hero')).toHaveClass(/is-held/);

            const times = async () => [await barTime(page, 'games'), await barTime(page, 'materials')];

            await page.waitForTimeout(100);

            const stood = await times();

            expect(stood[0]).toBeGreaterThanOrEqual(4000);
            await page.waitForTimeout(400);
            expect(await times()).toEqual(stood);

            await free(page);
            await expect(page.locator('.home-hero')).not.toHaveClass(/is-held/);

            const goesOn = await barTime(page, 'games');

            expect(goesOn).toBeGreaterThan(stood[0] - 50);
            expect(goesOn).toBeLessThan(stood[0] + 2000);
            await expect.poll(() => barTime(page, 'games')).toBeGreaterThan(goesOn);
        });
    }

    test('stand still for ten seconds after a touch', async ({ browser }) => {
        const context = await browser.newContext({ hasTouch: true });
        const page = await context.newPage();

        await serve(context);
        await page.clock.install();
        await open(page, { width: 390, height: 844 });
        await row(page, 'games').locator('.home-hero__label').tap();
        await expect(page.locator('.home-hero')).toHaveClass(/is-held/);
        await page.clock.runFor(8500);
        await expect(page.locator('.home-hero')).toHaveClass(/is-held/);
        await page.clock.runFor(1500);
        await expect(page.locator('.home-hero')).not.toHaveClass(/is-held/);
        await context.close();
    });

    test('say on the pause button what a press does', async ({ page, context }) => {
        await serve(context);
        await open(page);

        const pause = page.locator('[data-turn-pause]');

        await expect(pause).toHaveAccessibleName('Kartenwechsel anhalten');
        await pause.click();
        await expect(pause).toHaveAccessibleName('Kartenwechsel fortsetzen');
        await pause.click();
        await expect(pause).toHaveAccessibleName('Kartenwechsel anhalten');
    });

    test('wait for a picture that is late', async ({ page, context }) => {
        const waiting = /<template>.*?data-src="(\/images\/games\/[^"]+)-480\.webp/s.exec(fixture.heroes.de)[1];
        let release = null;
        const late = new Promise((done) => {
            release = done;
        });

        await serve(context, { slow: (file) => (file.startsWith(waiting) ? late : null) });
        await open(page);

        const before = await names(page, 'games');

        await seek(page, 'games', TURN_MS - 1);
        await page.waitForTimeout(700);
        expect(await names(page, 'games')).toEqual(before);
        release();
        await expect.poll(() => names(page, 'games')).not.toEqual(before);
        await settled(page);
        expect(await row(page, 'games').locator('img').evaluateAll((pictures) => pictures.every((picture) => picture.naturalWidth > 0))).toBe(true);
    });

    test('answer an arrow within about a second while the pictures are late', async ({ page, context }) => {
        const { release, slow } = holdBack();

        await serve(context, { slow });
        await open(page);

        const before = await names(page, 'games');

        await row(page, 'games').locator('[data-turn-arrow="1"]').click();
        await expect.poll(() => names(page, 'games'), { timeout: 2000 }).not.toEqual(before);
        await settled(page);

        const pictures = row(page, 'games').locator('.home-hero__card img');

        expect(await pictures.evaluateAll((nodes) => nodes.some((node) => node.naturalWidth > 0))).toBe(false);
        release();
        await expect.poll(() => pictures.evaluateAll((nodes) => nodes.every((node) => node.naturalWidth > 0))).toBe(true);
    });

    test('stay under the pointer that came while a picture was late', async ({ page, context }) => {
        const { release, slow } = holdBack();

        await serve(context, { slow });
        await open(page);

        const before = await names(page, 'games');

        await seek(page, 'games', TURN_MS - 1);
        await page.waitForTimeout(200);
        await row(page, 'games').locator('.home-hero__label').hover();
        await expect(page.locator('.home-hero')).toHaveClass(/is-held/);
        release();
        await page.waitForTimeout(700);
        expect(await names(page, 'games')).toEqual(before);
        await page.mouse.move(2, 2);
        await expect.poll(() => names(page, 'games')).not.toEqual(before);
    });

    test('come with their pictures when the phone is turned while they are late', async ({ page, context }) => {
        const { release, slow } = holdBack();

        await serve(context, { slow });
        await open(page, { width: 390, height: 844 });

        const before = await names(page, 'games');

        await seek(page, 'games', TURN_MS - 1);
        await page.waitForTimeout(200);
        await page.setViewportSize({ width: 844, height: 390 });
        await expect.poll(() => names(page, 'games')).toHaveLength(3);
        await page.evaluate(() => document.querySelector('[data-turn-row="games"]').scrollIntoView({ block: 'center', behavior: 'instant' }));
        release();
        await expect.poll(async () => (await names(page, 'games')).some((name) => before.includes(name))).toBe(false);
        await settled(page);
        await expect.poll(() => row(page, 'games').locator('.home-hero__card img').evaluateAll((pictures) => pictures.map((picture) => picture.naturalWidth > 0)), { timeout: 2000 }).toEqual([true, true, true]);
    });

    test('fill the places a new width has and leave none in a hidden one', async ({ page, context }) => {
        await serve(context);
        await open(page);

        const wide = await names(page, 'games');

        expect(wide).toHaveLength(3);
        await page.setViewportSize({ width: 390, height: 844 });
        await expect.poll(() => names(page, 'games')).toEqual(wide.slice(0, 2));
        await page.setViewportSize({ width: 1440, height: 900 });
        await expect.poll(() => names(page, 'games')).toEqual(wide);
    });

    test('open with Enter after a swipe that made no click', async ({ page, context }) => {
        await serve(context);
        await open(page);

        const before = await names(page, 'games');
        const card = await row(page, 'games').locator('.home-hero__card').first().boundingBox();
        const label = await row(page, 'games').locator('.home-hero__label').boundingBox();

        await page.mouse.move(card.x + card.width - 10, card.y + card.height / 2);
        await page.mouse.down();
        await page.mouse.move(label.x + 5, label.y + 5, { steps: 4 });
        await page.mouse.up();
        await expect.poll(() => names(page, 'games')).not.toEqual(before);
        await settled(page);
        await row(page, 'games').locator('.home-hero__card').first().focus();
        await page.keyboard.press('Enter');
        await expect(page).toHaveTitle('elsewhere');
    });

    test('take a press in the middle of a turn to the new card only', async ({ page, context }) => {
        await serve(context);
        await open(page);
        await page.evaluate(() => {
            const place = document.querySelector('[data-turn-place]');

            new MutationObserver((_, observer) => {
                const leaving = place.querySelector('.is-leaving');

                if (!leaving) {
                    return;
                }

                observer.disconnect();

                const box = place.getBoundingClientRect();
                const at = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

                window.pressed = { inert: leaving.inert, opensNew: place.querySelector('.is-coming').contains(at) };
            }).observe(place, { childList: true, subtree: true, attributes: true });
        });
        await seek(page, 'games', TURN_MS - 1);
        await expect.poll(() => page.evaluate(() => window.pressed)).toEqual({ inert: true, opensNew: true });
    });

    test('change only by the arrows, and at once, under reduced motion', async ({ browser }) => {
        const context = await browser.newContext({ reducedMotion: 'reduce' });
        const page = await context.newPage();
        const running = () => page.locator('.home-hero').evaluate((node) => node.getAnimations({ subtree: true }).length);

        await serve(context);
        await open(page, { hero: 'de-season' });
        await expect(page.locator('[data-turn-pause]')).toBeHidden();
        await expect(page.locator('.home-hero__time').first()).toBeHidden();
        expect(await running()).toBe(0);

        const before = await names(page, 'games');

        await page.evaluate(() => {
            const list = document.querySelector('[data-turn-cards]');

            window.together = 0;
            new MutationObserver(() => {
                window.together = Math.max(window.together, list.querySelectorAll('.home-hero__card').length);
            }).observe(list, { childList: true, subtree: true });
        });
        await row(page, 'games').locator('[data-turn-arrow="1"]').click();
        await expect.poll(() => names(page, 'games')).not.toEqual(before);
        expect(await page.evaluate(() => window.together)).toBe(3);
        expect(await running()).toBe(0);
        await context.close();
    });

    test('stop moving as soon as reduced motion is switched on', async ({ page, context }) => {
        await serve(context);
        await open(page);
        await page.emulateMedia({ reducedMotion: 'reduce' });

        const before = await names(page, 'games');

        await page.evaluate(() => {
            const list = document.querySelector('[data-turn-cards]');

            window.together = 0;
            new MutationObserver(() => {
                window.together = Math.max(window.together, list.querySelectorAll('.home-hero__card').length);
            }).observe(list, { childList: true, subtree: true });
        });
        await row(page, 'games').locator('[data-turn-arrow="1"]').click();
        await expect.poll(() => names(page, 'games')).not.toEqual(before);
        expect(await page.evaluate(() => window.together)).toBe(3);
        await expect(page.locator('.home-hero__bell')).not.toHaveClass(/is-ringing/);
    });

    test('leave the first cards and both buttons without JavaScript', async ({ browser }) => {
        const context = await browser.newContext({ javaScriptEnabled: false });
        const page = await context.newPage();

        await serve(context);
        await open(page, { isLive: false, notice: true });
        await expect(page.locator('.home-hero__card')).toHaveCount(6);
        await expect(page.locator('.home-hero__card').last()).toBeVisible();
        await expect(page.locator('.home-hero__button--main')).toBeVisible();
        await expect(page.locator('.home-hero__button--line')).toBeVisible();
        await expect(page.locator('.home-hero__controls').first()).toBeHidden();
        await expect(page.locator('.home-hero__controls').last()).toBeHidden();
        await context.close();
    });
});

test.describe('the decoration under the hand', () => {
    const PIECES = '.home-hero__tree, .home-hero__garland i';
    const awake = (page) => page.locator(PIECES).evaluateAll((nodes) => nodes.flatMap((node, index) => (node.classList.contains('is-awake') ? [node.matches('.home-hero__tree') ? 'tree' : `swag ${index + 1}`] : [])));
    const restless = (page) => page.locator(':is(.home-hero__tree, .home-hero__garland i):is(.is-awake, .is-swinging)').count();
    const middle = (page, selector, down = 0.6) => page.locator(selector).evaluate((node, part) => {
        const { left, top, width, height } = node.getBoundingClientRect();

        return [left + width / 2, top + height * part];
    }, down);
    const TREE = '.home-hero__tree';
    const SECOND = '.home-hero__garland i:nth-child(2)';

    test('wakes the piece the cursor is on and lets it rest afterwards', async ({ page, context }) => {
        await serve(context);
        await open(page, { hero: 'uz-season' });
        expect(await awake(page)).toEqual([]);

        await page.mouse.move(...await middle(page, TREE));
        await expect.poll(() => awake(page)).toEqual(['tree']);
        expect(await page.locator(`${TREE} .home-hero__sparks > span`).count()).toBe(8);

        await page.mouse.move(...await middle(page, SECOND, 0.4), { steps: 8 });
        await expect.poll(() => awake(page)).toEqual(['swag 2']);

        await page.mouse.move(2, 2);
        await expect.poll(() => restless(page), { timeout: 2000 }).toBe(0);
    });

    test('rings the bell and runs the lights of the whole garland once', async ({ page, context }) => {
        await serve(context);
        await open(page, { hero: 'uz-season' });
        await page.mouse.move(...await middle(page, '.home-hero__bell', 0.5));
        await expect(page.locator('.home-hero__bell')).toHaveClass(/is-ringing/);
        await expect.poll(async () => (await awake(page)).length).toBe(6);
        await expect.poll(() => restless(page), { timeout: 4000 }).toBe(0);
    });

    test('answers while the cards are paused and is calm again after it', async ({ page, context }) => {
        await serve(context);
        await open(page, { hero: 'uz-season' });
        await page.locator('[data-turn-pause]').click();
        await page.mouse.move(...await middle(page, TREE));
        await expect.poll(() => awake(page)).toEqual(['tree']);
        await page.mouse.move(2, 2);
        await expect.poll(() => restless(page), { timeout: 2000 }).toBe(0);
        expect(await page.locator(PIECES).evaluateAll((nodes) => nodes.flatMap((node) => node.getAnimations({ subtree: true })).filter(({ playState }) => playState === 'running').length)).toBe(0);
    });

    const watchLights = (page, selector) => page.evaluate((piece) => {
        const node = document.querySelector(piece);
        const lamps = node.matches('.home-hero__tree')
            ? [[node.children[1]], [node.children[2]], [node, '::before']]
            : [[node, '::before'], [node, '::after'], [document.querySelector('.home-hero__halos').children[1]]];
        const seen = lamps.map(() => ({ way: 0, edge: null }));
        const watch = (now) => {
            lamps.forEach(([lamp, part], index) => {
                const lit = Number(getComputedStyle(lamp, part).opacity);
                const last = seen[index];

                last.edge ??= lit;

                const way = Math.sign(lit - last.edge);

                if (way === last.way) {
                    last.edge = lit;
                } else if (Math.abs(lit - last.edge) > 0.1) {
                    window.turns[index].push(now);
                    seen[index] = { way, edge: lit };
                }
            });
            requestAnimationFrame(watch);
        };

        window.turns = lamps.map(() => []);
        requestAnimationFrame(watch);
    }, selector);
    const mostTurns = async (page) => (await page.evaluate(() => window.turns))
        .map((times) => Math.max(0, ...times.map((from) => times.filter((time) => time >= from && time < from + 1000).length)));
    const TWO_FLASHES = 4;
    const calmStart = async (context) => {
        const page = await context.newPage();

        await open(page, { hero: 'uz-season' });
        await seek(page, 'games', 0);

        return page;
    };

    for (const [over, away] of [[300, 450], [300, 600], [500, 600], [700, 700], [300, 900], [300, 1000], [500, 1100]]) {
        test(`flashes no light more than twice in a second, ${over} ms over a piece and ${away} ms away`, async ({ context }) => {
            await serve(context);

            const cases = [[TREE, 0.6, false], [TREE, 0.6, true], [SECOND, 0.4, false], [SECOND, 0.4, true]];
            const most = await Promise.all(cases.map(async ([selector, down, isPressed]) => {
                const page = await calmStart(context);
                const at = await middle(page, selector, down);

                await watchLights(page, selector);

                for (let round = 0; round < 5; round += 1) {
                    await page.mouse.move(...at);
                    await page.waitForTimeout(over / 2);

                    if (isPressed) {
                        await page.mouse.click(...at);
                    }

                    await page.waitForTimeout(over / 2);
                    await page.mouse.move(2, 2);
                    await page.waitForTimeout(away);
                }

                return mostTurns(page);
            }));

            most.forEach(([first, second, halo]) => {
                expect(Math.min(first, second)).toBeGreaterThan(0);
                expect(Math.max(first, second, halo)).toBeLessThanOrEqual(TWO_FLASHES);
            });
        });
    }

    test('flashes no light more than twice in a second when the bell is pressed over a waking swag', async ({ context }) => {
        await serve(context);

        const most = await Promise.all([[300, 450], [700, 700], [500, 1600]].map(async ([over, away]) => {
            const page = await calmStart(context);
            const swag = await middle(page, SECOND, 0.4);
            const bell = await middle(page, '.home-hero__bell', 0.4);

            await watchLights(page, SECOND);

            for (let round = 0; round < 4; round += 1) {
                await page.mouse.move(...swag);
                await page.waitForTimeout(over);
                await page.mouse.click(...bell);
                await page.waitForTimeout(away);
            }

            return mostTurns(page);
        }));

        expect(Math.min(...most.map(([first, second]) => Math.min(first, second)))).toBeGreaterThan(0);
        expect(Math.max(...most.flat())).toBeLessThanOrEqual(TWO_FLASHES);
    });

    test('selects no words when a piece is pressed twice, and still selects the words themselves', async ({ page, context }) => {
        await serve(context);

        const selected = () => page.evaluate(() => getSelection().toString().trim());

        for (const [width, height] of [[390, 844], [768, 1024], [1100, 800], [1440, 900]]) {
            await open(page, { hero: 'uz-season', width, height });

            for (const [selector, down] of [[TREE, 0.6], [SECOND, 0.4]]) {
                for (const clickCount of [2, 3]) {
                    await page.mouse.click(...await middle(page, selector, down), { clickCount });
                    expect(await selected(), `${width} ${selector} ${clickCount}`).toBe('');
                }
            }

            const [start, end] = await page.locator('.home-hero__title').evaluate((node) => {
                const words = document.createRange();

                words.selectNodeContents(node);

                const lines = [...words.getClientRects()];

                return [[lines[0].left + 12, lines[0].top + lines[0].height / 2], [lines[1].left + 90, lines[1].top + lines[1].height / 2]];
            });

            await page.mouse.dblclick(...start);
            expect(await selected(), `${width}`).toBe('Dars');
            await page.mouse.click(start[0], end[1] + 200);
            await page.mouse.move(...start);
            await page.mouse.down();
            await page.mouse.move(...end, { steps: 4 });
            await page.mouse.up();
            expect((await selected()).length, `${width}`).toBeGreaterThan(8);
        }
    });

    test('leaves the links and the search field to themselves', async ({ page, context }) => {
        await serve(context);
        await open(page, { hero: 'uz-season' });

        const field = page.locator('#home-hero-search-input');
        const card = page.locator('.home-hero__card').first();

        await page.mouse.move(...await middle(page, TREE));
        await field.click();
        await page.keyboard.type('mathe');
        await expect(field).toHaveValue('mathe');
        await expect(page.locator('.home-hero [role="option"]')).toHaveCount(8);
        await page.keyboard.press('Escape');

        await page.evaluate(() => {
            const link = document.querySelector('.home-hero__card').getBoundingClientRect();

            Object.assign(document.querySelector('.home-hero__tree').style, { position: 'fixed', top: `${link.top - 40}px`, left: `${link.left}px`, right: 'auto', width: `${link.width}px`, zIndex: '3' });
        });
        await page.mouse.move(2, 2);
        await expect.poll(() => restless(page)).toBe(0);
        await card.hover();
        await page.waitForTimeout(150);
        expect(await awake(page)).toEqual([]);
        await card.click();
        await expect(page).toHaveTitle('elsewhere');
    });

    test('answers a tap on a phone for a moment', async ({ browser }) => {
        const context = await browser.newContext({ hasTouch: true, isMobile: true });
        const page = await context.newPage();

        await serve(context);
        await open(page, { hero: 'uz-season', width: 390, height: 844 });

        for (const [selector, down, name] of [[TREE, 0.6, 'tree'], ['.home-hero__garland i:nth-child(1)', 0.5, 'swag 1']]) {
            await page.touchscreen.tap(...await middle(page, selector, down));
            await expect.poll(() => awake(page)).toEqual([name]);
            await expect(page.locator(`${selector} .home-hero__sparks`)).toHaveClass(/is-many/);
            await expect.poll(() => restless(page), { timeout: 4000 }).toBe(0);
        }

        const [x, y] = await middle(page, TREE);
        const hand = await context.newCDPSession(page);

        await page.evaluate((selector) => {
            window.woken = 0;
            new MutationObserver(() => {
                window.woken += 1;
            }).observe(document.querySelector(selector), { attributeFilter: ['class'] });
        }, TREE);
        await hand.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });

        for (let moved = 20; moved <= 160; moved += 20) {
            await hand.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x, y: y - moved }] });
        }

        await hand.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        expect(await page.locator('.app-shell-main').evaluate((node) => node.scrollTop)).toBeGreaterThan(50);
        expect(await page.evaluate(() => window.woken)).toBe(0);
        await context.close();
    });

    test('only lights up fully under reduced motion', async ({ browser }) => {
        const context = await browser.newContext({ reducedMotion: 'reduce' });
        const page = await context.newPage();

        await serve(context);
        await open(page, { hero: 'uz-season' });
        await page.mouse.click(...await middle(page, TREE));
        await expect.poll(() => awake(page)).toEqual(['tree']);
        expect(await page.locator('.home-hero').evaluate((node) => node.getAnimations({ subtree: true }).length)).toBe(0);
        expect(await page.locator(`${TREE} .home-hero__lights`).evaluateAll((lamps) => lamps.map((lamp) => getComputedStyle(lamp).opacity))).toEqual(['1', '1']);
        expect(await page.locator('.home-hero__sparks > span').first().evaluate((spark) => getComputedStyle(spark).opacity)).toBe('0');
        await context.close();
    });

    test('is not there out of season', async ({ page, context }) => {
        const faults = [];

        page.on('pageerror', (error) => faults.push(error.message));
        await serve(context);
        await open(page, { hero: 'uz' });
        await page.evaluate(() => {
            window.ringing = 0;
            new MutationObserver(() => {
                window.ringing += 1;
            }).observe(document.querySelector('.home-hero__bell'), { attributeFilter: ['class'] });
        });
        await page.mouse.click(...await middle(page, '.home-hero__bell', 0.5));
        await page.waitForTimeout(150);
        expect(await page.evaluate(() => window.ringing)).toBe(0);
        expect(faults).toEqual([]);
    });
});

test.describe('the count of presses', () => {
    const items = (sent) => sent.map(({ context, events }) => {
        expect(context).toBe(null);

        return events.map((event) => {
            expect(Object.keys(event).sort()).toEqual(['event', 'item']);
            expect(event.event).toBe('hero_pressed');

            return event.item;
        });
    });

    test('names each thing that leaves the page at once and stays silent when it fails', async ({ page, context }) => {
        const sent = [];
        const faults = [];

        page.on('pageerror', (error) => faults.push(error.message));
        await serve(context, { sent });

        for (const [selector, item] of [
            ['.home-hero__button--main', 'games'],
            ['.home-hero__button--line', 'materials'],
            ['[data-hero-item="game:baraban"]', 'game:baraban'],
            ['[data-hero-item="material:math-crossword"]', 'material:math-crossword'],
        ]) {
            sent.length = 0;
            await open(page, { query: '?count' });
            await page.locator(selector).click();
            await expect(page).toHaveTitle('elsewhere');
            await expect.poll(() => items(sent)).toEqual([[item]]);
        }

        sent.length = 0;
        await open(page, { query: '?count' });
        await page.locator('#home-hero-search-input').fill('mathe');
        await page.keyboard.press('Enter');
        await expect(page).toHaveTitle('elsewhere');
        await expect.poll(() => items(sent)).toEqual([['search']]);
        expect(faults).toEqual([]);
    });

    test('counts one search while Enter is held', async ({ page, context }) => {
        const sent = [];

        await serve(context, { sent });
        await open(page, { query: '?count' });
        await page.locator('#home-hero-search-input').fill('mathe');
        await page.locator('#home-hero-search-input').evaluate((field) => {
            [false, true, true].forEach((repeat) => field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', repeat, bubbles: true, cancelable: true })));
        });
        await expect(page).toHaveTitle('elsewhere');
        await page.waitForTimeout(300);
        expect(items(sent)).toEqual([['search']]);
    });

    test('sends a card at once when it opens beside the page', async ({ page, context }) => {
        const sent = [];

        await serve(context, { sent });
        await open(page, { query: '?count' });
        await page.locator('[data-hero-item="game:baraban"]').click({ modifiers: ['ControlOrMeta'] });
        await expect.poll(() => items(sent), { timeout: 1200 }).toEqual([['game:baraban']]);
    });

    test('sends the presses that stay on the page together', async ({ page, context }) => {
        const sent = [];
        const press = (selector, times) => page.locator(selector).first().evaluate((node, count) => {
            for (let index = 0; index < count; index += 1) {
                node.click();
            }
        }, times);

        await serve(context, { sent });
        await open(page, { query: '?count' });
        await press('[data-turn-arrow="1"]', 5);
        await press('[data-turn-pause]', 1);
        await page.waitForTimeout(700);
        expect(sent).toHaveLength(0);
        await expect.poll(() => items(sent)).toEqual([[...Array(5).fill('arrow'), 'pause']]);

        sent.length = 0;
        await press('[data-turn-arrow="1"]', 23);
        await expect.poll(() => items(sent).map((group) => group.length)).toEqual([20]);
        await page.evaluate(() => {
            Object.defineProperty(document, 'hidden', { configurable: true, get: () => true });
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await expect.poll(() => items(sent).map((group) => group.length), { timeout: 1500 }).toEqual([20, 3]);
    });

    test('sends a card with the presses before it in one request', async ({ page, context }) => {
        const sent = [];

        await serve(context, { sent });
        await open(page, { query: '?count' });
        await page.locator('[data-turn-pause]').click();
        await page.locator('[data-hero-item="game:baraban"]').click();
        await expect(page).toHaveTitle('elsewhere');
        await expect.poll(() => items(sent)).toEqual([['pause', 'game:baraban']]);
    });

    test('asks nothing of the server when the page does not carry it', async ({ page, context }) => {
        const sent = [];

        await serve(context, { sent });
        await open(page);
        await page.locator('.home-hero__button--main').click();
        await expect(page).toHaveTitle('elsewhere');
        expect(sent).toEqual([]);
    });
});
