import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, ROOT, viteTags } from './support/play-page.mjs';

// The guest header carries the sign-in label, the widest string in the utility row. At 360px
// in Spanish it squeezed the burger, mark and search icon out of their track, so the row is
// measured in every locale at every width below the xl boundary the header layout owns. The
// signed-in row adds the notification bell, which made it 42px wider and overflowed 320px, so
// both roles are measured, and in both schemes, because the band and its edge are per-scheme.
const ORIGIN = 'https://home-guest-header.test';
const LOCALES = ['en', 'uz', 'ru', 'de', 'es'];
const WIDTHS = [320, 360, 375, 390, 425, 640, 768, 1024, 1279];
const ROLES = ['headers', 'signedIn'];
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };

const fixture = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/home-guest-header.fixture.json'), 'utf8'));

const VIEWPORT_META = /<meta name="viewport"[^>]*>/.exec(readFileSync(path.join(ROOT, 'resources/views/layouts/app.blade.php'), 'utf8'))[0];

const SCROLLED_PAGE = (header) => `<div class="app-shell min-h-screen"><div class="app-shell-main" :inert="$store.sidebar.isMobileOpen && !$store.sidebar.isDesktop">${header}<div class="app-shell-content"><div style="height:4000px"></div></div></div></div>`;

const document = (role, locale, scrolled) => [
    '<!DOCTYPE html>',
    `<html lang="${locale}" class="${scrolled ? 'h-full' : 'min-h-screen'}">`,
    '<head><meta charset="utf-8">',
    VIEWPORT_META,
    viteTags(fixture.entries),
    '</head>',
    // The shipped page boots the sidebar store and the chrome metrics from its own body, and
    // without them the theme control collapses to zero width and the row measures 46px narrow.
    '<body x-data="{ loaded: true }" x-init="$store.sidebar.init(); window.__syncAppChromeMetrics?.();">',
    scrolled ? SCROLLED_PAGE(fixture[role][locale]) : fixture[role][locale],
    '</body></html>',
].join('\n');

test.beforeEach(async ({ context }) => {
    await context.route('**/*', (route) => {
        const url = new URL(route.request().url());

        if (url.origin !== ORIGIN) {
            return route.abort();
        }

        if (url.pathname.startsWith('/api/') || url.pathname.includes('/search')) {
            return route.fulfill({ status: 200, contentType: 'application/json', body: '{"data":[],"groups":[],"results":[]}' });
        }

        const route_ = /^\/(headers|signedIn)\/(\w\w)(\/scrolled)?$/.exec(url.pathname);

        if (route_ && fixture[route_[1]][route_[2]]) {
            return route.fulfill({ status: 200, contentType: 'text/html', body: document(route_[1], route_[2], Boolean(route_[3])) });
        }

        const file = url.pathname.startsWith('/build/')
            ? path.join(BUILD_DIR, url.pathname.slice('/build/'.length))
            : path.join(ROOT, 'public', url.pathname);

        if (existsSync(file) && statSync(file).isFile()) {
            return route.fulfill({ status: 200, contentType: TYPES[path.extname(file)] || 'application/octet-stream', body: readFileSync(file) });
        }

        return route.fulfill({ status: 404, body: '' });
    });
});

for (const scheme of ['light', 'dark']) {
    test(`the header fits every locale and both roles at every width it lays out itself in ${scheme}`, async ({ page }) => {
        const offenders = [];

        // app.js rewrites the theme from this record on boot, so a .dark class set on the
        // document would be removed again before the first measurement.
        await page.addInitScript((value) => {
            try {
                window.localStorage.setItem('edugames:theme', value);
            } catch {
                // a storage-less context measures the light scheme, which the other case covers
            }
        }, scheme);

        for (const role of ROLES) {
            for (const locale of LOCALES) {
                for (const width of WIDTHS) {
                    await page.setViewportSize({ width, height: 800 });
                    await page.goto(`${ORIGIN}/${role}/${locale}`, { waitUntil: 'load' });

                    const measured = await page.evaluate(() => {
                        const overflow = (selector) => {
                            const element = document.querySelector(selector);

                            return element ? element.scrollWidth - element.clientWidth : null;
                        };

                        return {
                            inner: overflow('.app-header__inner'),
                            main: overflow('.app-header__main'),
                            actions: overflow('.app-header__utility-actions'),
                            page: window.document.documentElement.scrollWidth - window.document.documentElement.clientWidth,
                        };
                    });

                    for (const [part, value] of Object.entries(measured)) {
                        if (value === null || value > 1) {
                            offenders.push(`${scheme} ${role} ${locale} @ ${width}px: ${part} overflows by ${value}px`);
                        }
                    }
                }
            }
        }

        expect(offenders).toEqual([]);
    });
}

// The border lived on the inner row this layout removed, so below xl the sticky band stood
// against the page at 1.08:1 in light and 1.07:1 in dark, with no edge of its own.
for (const [scheme, expected] of [['light', 'rgb(228, 231, 236)'], ['dark', 'rgb(29, 41, 57)']]) {
    test(`the header keeps an edge against the page below xl in ${scheme}`, async ({ page }) => {
        await page.addInitScript((value) => {
            try {
                window.localStorage.setItem('edugames:theme', value);
            } catch {
                // see above
            }
        }, scheme);

        const readings = [];

        for (const width of [320, 390, 768, 1024, 1279]) {
            await page.setViewportSize({ width, height: 800 });
            await page.goto(`${ORIGIN}/signedIn/uz`, { waitUntil: 'load' });

            readings.push(await page.evaluate(() => {
                const style = window.getComputedStyle(document.querySelector('.app-header'));

                return `${style.borderBottomWidth} ${style.borderBottomColor}`;
            }));
        }

        expect(readings).toEqual(Array(5).fill(`1px ${expected}`));
    });
}

// The field used to render full-bleed inside the removed sheet, so a CSS band pinned the panel
// to the viewport below xl. With the field inline the band left the panel 300px left of it.
test('the search panel hangs from its own field below xl', async ({ page }) => {
    const readings = [];

    for (const width of [768, 1024, 1279, 1366]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(`${ORIGIN}/signedIn/uz`, { waitUntil: 'load' });

        const input = page.locator('.header-global-search__input').first();
        await input.click();
        await input.fill('mat');
        await expect(page.locator('.header-global-search__panel')).toBeVisible();

        readings.push(await page.evaluate(() => {
            const field = document.querySelector('.header-global-search__input').getBoundingClientRect();
            const panel = document.querySelector('.header-global-search__panel').getBoundingClientRect();

            return `${Math.round(panel.left - field.left)}/${Math.round(panel.right - field.right)}`;
        }));
    }

    expect(readings).toEqual(['0/0', '0/0', '0/0', '0/0']);
});

test('every utility control is in the header itself, not behind a toggle', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto(`${ORIGIN}/headers/uz`, { waitUntil: 'load' });

    // The three-dot application menu is what hid these controls; a page that still renders it
    // would pass a visibility check while the controls sit one tap away again.
    await expect(page.locator('[aria-controls="app-header-utility-menu"]')).toHaveCount(0);

    const actions = page.locator('.app-header__utility-actions');
    await expect(actions).toBeVisible();
    await expect(actions.locator('a, button')).not.toHaveCount(0);

    await expect(page.locator('.app-header__search-link')).toBeVisible();
    await expect(page.locator('.app-header__logo img:visible')).toHaveCount(1);
});

test.describe('the search field opens inside the header on a phone', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 800 } });

    const LINK = '.app-header__search-link';
    const INPUT = '.header-global-search__input';
    const PANEL = '.header-global-search__panel';
    const CLOSE = '.app-header__search-close';

    const open = async (page, { role = 'headers', locale = 'uz', width = 390, height = 800 } = {}) => {
        await page.setViewportSize({ width, height });
        await page.goto(`${ORIGIN}/${role}/${locale}`, { waitUntil: 'load' });
        await page.evaluate(() => {
            window.addEventListener('click', () => {
                window.focusedDuringTap = document.activeElement?.id;
            });
        });
        await page.locator(LINK).tap();
    };

    const respond = (page, status, payload = {}) => page.route('**/api/search?**', (route) => route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify(payload),
    }));

    const RESULTS = {
        total: 24,
        results: Array.from({ length: 8 }, (_, index) => ({
            title: `Matematika ${index}`,
            url: `/uz/games/matematika-${index}`,
            type: 'games',
            type_label: 'O\'yinlar',
            description: 'Kasrlarni qo\'shish va ayirish uchun mashqlar',
        })),
    };

    for (const width of [320, 390]) {
        test(`a tap opens it in place, focused, with the panel under its row at ${width}`, async ({ page }) => {
            await respond(page, 200, RESULTS);
            await page.setViewportSize({ width, height: 800 });
            await page.goto(`${ORIGIN}/headers/uz`, { waitUntil: 'load' });
            await expect(page.locator(LINK)).toHaveAttribute('href', '/uz/search');
            const headerHeight = await page.locator('.app-header').evaluate((header) => header.offsetHeight);

            await open(page, { width });

            await expect(page).toHaveURL(`${ORIGIN}/headers/uz`);
            await expect(page.locator(INPUT)).toBeFocused();
            expect(await page.evaluate(() => window.focusedDuringTap)).toBe('global-search-desktop-input');
            await expect(page.locator(LINK)).toHaveAttribute('aria-expanded', 'true');
            await expect(page.locator(PANEL)).toBeVisible();

            await page.locator(INPUT).fill('mat');
            await expect(page.locator(`${PANEL} [role="option"]`)).toHaveCount(8);

            const box = await page.evaluate(([input, panel, close]) => {
                const rect = (selector) => document.querySelector(selector).getBoundingClientRect();
                const row = document.querySelector('.app-header__inner');
                const padding = Number.parseFloat(window.getComputedStyle(row).paddingLeft);

                return {
                    left: rect(panel).left - rect(input).left,
                    right: rect(panel).right - rect(close).right,
                    gap: rect(panel).top - rect(input).bottom,
                    width: rect(panel).width - (row.clientWidth - 2 * padding),
                    headerHeight: document.querySelector('.app-header').offsetHeight,
                };
            }, [INPUT, PANEL, CLOSE]);

            expect(box).toEqual({ left: 0, right: 0, gap: 8, width: 0, headerHeight });
        });
    }

    test('the close button and Escape clear the query and give focus back', async ({ page }) => {
        for (const close of [() => page.locator(CLOSE).tap(), () => page.keyboard.press('Escape')]) {
            for (const query of ['', 'm', 'mat']) {
                await open(page);
                await page.locator(INPUT).fill(query);
                await close();

                await expect(page.locator(INPUT)).toBeHidden();
                await expect(page.locator(PANEL)).toHaveCount(0);
                await expect(page.locator(INPUT)).toHaveValue('');
                await expect(page.locator(LINK)).toBeFocused();
                await expect(page.locator(LINK)).toHaveAttribute('aria-expanded', 'false');
            }
        }
    });

    test('a tap outside closes it and leaves focus alone', async ({ page }) => {
        await open(page);
        await page.locator(INPUT).fill('mat');
        await page.touchscreen.tap(200, 780);

        await expect(page.locator(INPUT)).toBeHidden();
        await expect(page.locator(PANEL)).toHaveCount(0);
        await expect(page.locator(LINK)).not.toBeFocused();
    });

    test('it closes on a page restored from the back cache, on a followed result and when focus leaves', async ({ page }) => {
        await open(page);
        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
        await expect(page.locator(INPUT)).toBeHidden();

        await page.evaluate(() => document.body.insertAdjacentHTML('afterbegin', '<a id="before-header" href="#">x</a>'));

        for (const [key, presses, next] of [['Shift+Tab', 1, '#before-header'], ['Tab', 3, LINK]]) {
            await page.locator(LINK).tap();
            await page.locator(INPUT).fill('m');

            for (let press = 0; press < presses; press += 1) {
                await expect(page.locator(INPUT)).toBeVisible();
                await page.keyboard.press(key);
            }

            await expect(page.locator(INPUT)).toBeHidden();
            await expect(page.locator(next)).toBeFocused();
        }

        await respond(page, 200, RESULTS);
        await page.locator(LINK).tap();
        await page.locator(INPUT).fill('mat');
        await page.locator(`${PANEL} [role="option"]`).first().tap();
        await page.waitForURL('**/uz/games/matematika-0');
    });

    test('the Search key goes to the results page', async ({ page }) => {
        await open(page);
        await page.locator(INPUT).fill('mat');
        await page.keyboard.press('Enter');
        await page.waitForURL('**/uz/search?q=mat');
    });

    test('a modified click keeps the link', async ({ page }) => {
        await page.goto(`${ORIGIN}/headers/uz`, { waitUntil: 'load' });

        const prevented = await page.evaluate((selector) => ['ctrlKey', 'metaKey', 'shiftKey'].map((modifier) => {
            const event = new MouseEvent('click', { bubbles: true, cancelable: true, [modifier]: true });
            let answer = null;
            window.addEventListener('click', (seen) => {
                answer = seen.defaultPrevented;
                seen.preventDefault();
            }, { once: true });
            document.querySelector(selector).dispatchEvent(event);

            return answer;
        }), LINK);

        expect(prevented).toEqual([false, false, false]);
        await expect(page.locator(INPUT)).toBeHidden();
    });

    test('on the search page it goes to the field of the page', async ({ page }) => {
        await page.goto(`${ORIGIN}/headers/uz`, { waitUntil: 'load' });
        await page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<div style="height:1500px"></div><input id="search-page-q"><div style="height:1500px"></div>'));
        await page.locator(LINK).tap();

        await expect(page.locator('#search-page-q')).toBeFocused();
        await expect(page.locator('#search-page-q')).toBeInViewport();
        await expect(page.locator(INPUT)).toBeHidden();
    });

    test('at 768 the header keeps its field and nothing of the phone layer', async ({ page }) => {
        await open(page, { width: 767 });
        await page.locator(INPUT).fill('mat');
        await page.setViewportSize({ width: 768, height: 800 });

        await expect(page.locator('#app-header-search')).not.toHaveAttribute('data-open');
        await expect(page.locator(LINK)).toBeHidden();
        await expect(page.locator(CLOSE)).toBeHidden();
        await expect(page.locator(INPUT)).toBeVisible();
        await expect(page.locator(INPUT)).toHaveValue('mat');

        const field = await page.locator(INPUT).evaluate((input) => [window.getComputedStyle(input).fontSize, input.offsetHeight]);
        expect(field).toEqual(['14px', 44]);
    });

    const turn = async (page, width, height) => {
        await page.setViewportSize({ width, height });
        await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    };

    test('an open search survives turning the phone twice', async ({ page }) => {
        await respond(page, 200, RESULTS);
        await open(page);
        await page.locator(INPUT).fill('mat');
        await turn(page, 844, 390);
        await expect(page.locator('#app-header-search')).not.toHaveAttribute('data-open');
        await turn(page, 390, 844);

        await expect(page.locator('#app-header-search')).toHaveAttribute('data-open');
        await expect(page.locator(INPUT)).toBeVisible();
        await expect(page.locator(INPUT)).toHaveValue('mat');
        await expect(page.locator(INPUT)).toBeFocused();
        await expect(page.locator(CLOSE)).toBeVisible();
    });

    test('a search closed before or after turning the phone stays closed', async ({ page }) => {
        await open(page);
        await page.locator(CLOSE).click();
        await turn(page, 844, 390);
        await turn(page, 390, 844);

        await expect(page.locator(INPUT)).toBeHidden();

        await page.locator(LINK).tap();
        await page.locator(INPUT).fill('mat');
        await turn(page, 844, 390);
        await expect(page.locator('#app-header-search')).not.toHaveAttribute('data-open');
        await page.keyboard.press('Escape');
        await turn(page, 390, 844);

        await expect(page.locator(INPUT)).toBeHidden();
        await expect(page.locator(LINK)).toBeVisible();
    });

    test('every state fits every phone width, is readable and can be touched', async ({ page }) => {
        const offenders = [];
        const states = { results: ['mat', 200, RESULTS], empty: ['mat', 200, { total: 0, results: [] }], error: ['mat', 500, {}], busy: ['mat', 429, {}], hint: ['m', 200, {}], suggestions: ['', 200, {}] };

        for (const locale of ['uz', 'de', 'es']) {
            for (const width of [320, 360, 390, 430, 767]) {
                await open(page, { locale, width, role: 'signedIn' });

                for (const [state, [query, status, payload]] of Object.entries(states)) {
                    await page.unrouteAll();
                    await respond(page, status, payload);
                    await page.locator(INPUT).fill('');
                    await page.locator(INPUT).fill(query);
                    await expect(page.locator(state === 'hint' ? '#global-search-desktop-hint' : PANEL)).toBeVisible();

                    if (query === 'mat') {
                        await expect(page.locator(`${PANEL} .animate-pulse`)).toHaveCount(0);
                    }

                    const faults = await page.evaluate((input) => {
                        const root = document.documentElement;
                        const small = [...document.querySelectorAll('#app-header-search a, #app-header-search button')]
                            .filter((node) => node.offsetWidth > 0 && (node.offsetHeight < 44 || node.offsetWidth < 44))
                            .map((node) => `${node.getAttribute('aria-label') || node.textContent.trim()} ${node.offsetWidth}x${node.offsetHeight}`);

                        return [
                            ...small,
                            ...(root.scrollWidth > root.clientWidth ? ['sideways scroll'] : []),
                            ...(Number.parseFloat(window.getComputedStyle(document.querySelector(input)).fontSize) < 16 ? ['input under 16px'] : []),
                        ];
                    }, INPUT);
                    offenders.push(...faults.map((fault) => `${locale} ${width} ${state}: ${fault}`));
                }
            }
        }

        expect(offenders).toEqual([]);
    });

    test('the panel stays above the keyboard, the bottom bar and the cookie notice', async ({ page }) => {
        await respond(page, 200, RESULTS);
        await page.setViewportSize({ width: 390, height: 800 });
        await page.goto(`${ORIGIN}/signedIn/uz`, { waitUntil: 'load' });
        await page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<div style="position:fixed;inset:200px 0 0;z-index:100110;background:#fff"></div>'));
        await page.locator(LINK).tap();
        await page.locator(INPUT).fill('mat');
        await expect(page.locator(`${PANEL} [role="option"]`)).toHaveCount(8);

        expect(await page.evaluate((panel) => {
            const rect = document.querySelector(panel).getBoundingClientRect();

            return document.elementFromPoint(rect.left + rect.width / 2, rect.bottom - 40).closest(panel) !== null;
        }, PANEL)).toBe(true);

        await page.evaluate(() => {
            Object.defineProperty(window.visualViewport, 'height', { configurable: true, value: 420 });
            window.visualViewport.dispatchEvent(new Event('resize'));
        });

        await expect.poll(() => page.locator(PANEL).evaluate((panel) => panel.getBoundingClientRect().bottom)).toBeLessThanOrEqual(420);
    });

    const scrolled = async (page, role = 'headers') => {
        await respond(page, 200, RESULTS);
        await page.setViewportSize({ width: 360, height: 640 });
        await page.goto(`${ORIGIN}/${role}/uz/scrolled`, { waitUntil: 'load' });
        await page.locator('.app-shell-main').evaluate((main) => { main.scrollTop = 1500; });
        await page.locator(LINK).tap();
    };

    const place = (page) => page.evaluate((input) => {
        const field = document.querySelector(input).getBoundingClientRect();

        return {
            scroll: document.querySelector('.app-shell-main').scrollTop,
            whole: field.height >= 44 && field.top >= 0 && field.bottom <= window.innerHeight,
        };
    }, INPUT);

    test('the open field stays in view and the page in its place when the keyboard cuts the screen', async ({ page }) => {
        await scrolled(page);
        await page.setViewportSize({ width: 360, height: 300 });
        expect(await place(page)).toEqual({ scroll: 1500, whole: true });

        await page.keyboard.type('mat');
        await expect(page.locator(`${PANEL} [role="option"]`)).toHaveCount(8);
        expect(await place(page)).toEqual({ scroll: 1500, whole: true });
        expect(await page.locator(PANEL).evaluate((panel) => panel.getBoundingClientRect().bottom)).toBeLessThanOrEqual(300);

        await page.locator(CLOSE).tap();
        await expect(page.locator(INPUT)).toBeHidden();
        expect(await page.locator('.app-shell-main').evaluate((main) => main.scrollTop)).toBe(1500);
        expect(await page.locator('.app-header').evaluate((header) => window.getComputedStyle(header).position)).toBe('static');
    });

    for (const [width, height, leave] of [[640, 360, (page) => page.locator(CLOSE).tap()], [844, 390, (page) => page.touchscreen.tap(8, 382)]]) {
        test(`the open field stays in view when the phone turns to ${width}x${height}`, async ({ page }) => {
            await scrolled(page);
            await page.setViewportSize({ width, height });
            await page.keyboard.type('mat');
            await expect(page.locator(`${PANEL} [role="option"]`)).toHaveCount(8);
            expect(await place(page)).toEqual({ scroll: 1500, whole: true });

            await leave(page);
            await expect(page.locator(PANEL)).toHaveCount(0);
            await expect.poll(() => page.locator('.app-header').evaluate((header) => window.getComputedStyle(header).position)).toBe('static');
        });
    }

    test('the arrow of a suggestion fills the field and keeps focus and the panel', async ({ page }) => {
        await respond(page, 200, RESULTS);
        await open(page);
        await page.locator(`${PANEL} button`).first().tap();

        await expect(page.locator(`${PANEL} a[href*="matematika-"]`)).toHaveCount(8);
        await expect(page.locator(INPUT)).toBeFocused();
        await expect(page.locator(INPUT)).toHaveValue('O\'yinlar');
    });

    test('the cross of a recent search keeps focus and the panel', async ({ page }) => {
        const left = ['kasrlar', 'olmalar'];
        await page.route('**/search-history*', (route) => {
            if (route.request().method() === 'DELETE') {
                left.shift();
            }

            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: left }) });
        });
        await open(page, { role: 'signedIn' });
        await expect(page.getByRole('option', { name: 'kasrlar' })).toBeVisible();
        await page.locator(`${PANEL} button[aria-label="Qidiruvni tozalash"]`).first().tap();

        await expect(page.getByRole('option', { name: 'kasrlar' })).toHaveCount(0);
        await expect(page.getByRole('option', { name: 'olmalar' })).toBeVisible();
        await expect(page.locator(INPUT)).toBeFocused();
    });

    for (const width of [390, 1280]) {
        test(`the retry button keeps focus and brings the results at ${width}`, async ({ page }) => {
            await respond(page, 500);
            await page.setViewportSize({ width, height: 800 });
            await page.goto(`${ORIGIN}/headers/uz`, { waitUntil: 'load' });

            if (width === 390) {
                await page.locator(LINK).tap();
            }

            await page.locator(INPUT).tap();
            await page.locator(INPUT).fill('mat');
            await expect(page.locator(`${PANEL} button`)).toBeVisible();
            await respond(page, 200, RESULTS);
            await page.locator(`${PANEL} button`).tap();

            await expect(page.locator(`${PANEL} [role="option"]`)).toHaveCount(8);
            await expect(page.locator(INPUT)).toBeFocused();
        });
    }

    test('without a connection the panel speaks the language of the page', async ({ page }) => {
        await page.route('**/api/search?**', (route) => route.abort('internetdisconnected'));
        await open(page);
        await page.locator(INPUT).fill('mat');

        const message = /errorMessage: '([^']+)'/.exec(fixture.headers.uz)[1];
        await expect(page.locator(`${PANEL} p`)).toHaveText(JSON.parse(`"${message}"`));
    });

    test('a double tap on the close button presses nothing under it', async ({ page }) => {
        for (const role of ROLES) {
            await open(page, { role });
            await page.evaluate(() => {
                window.pressed = [];
                document.querySelector('.app-header__utility-actions').addEventListener('click', (event) => window.pressed.push(event.target.tagName));
            });
            const close = await page.locator(CLOSE).boundingBox();
            const spot = [close.x + close.width / 2, close.y + close.height / 2];
            await page.touchscreen.tap(...spot);
            await page.touchscreen.tap(...spot);

            await expect(page.locator(INPUT)).toBeHidden();
            expect(await page.evaluate(([x, y]) => document.elementFromPoint(x, y).closest('.app-header__utility-actions') !== null, spot)).toBe(true);
            expect(await page.evaluate(() => window.pressed)).toEqual([]);
            await expect(page).toHaveURL(`${ORIGIN}/${role}/uz`);

            await page.waitForTimeout(300);
            await page.evaluate(() => document.querySelector('.app-header__utility-actions').addEventListener('click', (event) => event.preventDefault(), true));
            await page.touchscreen.tap(...spot);
            expect(await page.evaluate(() => window.pressed.length)).toBe(1);
        }
    });

    test('the results stay when the keyboard is put away or the panel itself is pressed', async ({ page }) => {
        await respond(page, 200, RESULTS);
        await open(page);
        await page.locator(`${PANEL} p`).first().tap();
        await expect(page.locator(INPUT)).not.toBeFocused();
        await page.waitForTimeout(50);
        await expect(page.locator(PANEL)).toBeVisible();

        await page.locator(INPUT).fill('mat');
        await expect(page.locator(`${PANEL} [role="option"]`)).toHaveCount(8);
        await page.evaluate(() => document.activeElement.blur());
        await page.waitForTimeout(50);
        await expect(page.locator(PANEL)).toBeVisible();
        await expect(page.locator(INPUT)).toBeVisible();

        const field = await page.locator(INPUT).boundingBox();
        await page.mouse.click(field.x - 6, field.y + 20);
        await page.waitForTimeout(50);
        await expect(page.locator(PANEL)).toBeVisible();

        await page.touchscreen.tap(200, 780);
        await expect(page.locator(PANEL)).toHaveCount(0);
        await expect(page.locator(INPUT)).toBeHidden();
    });

    test('the covered controls are out of reach only while the field is open', async ({ page }) => {
        const covered = ['[data-mobile-sidebar-toggle]', '.app-header__logo', '.app-header__utility-actions'];
        const inert = () => page.evaluate((selectors) => selectors.map((selector) => document.querySelector(selector).inert), covered);
        await open(page);
        expect(await inert()).toEqual([true, true, true]);
        await page.locator(CLOSE).tap();
        expect(await inert()).toEqual([false, false, false]);

        await page.locator(LINK).tap();
        await page.setViewportSize({ width: 768, height: 800 });
        await expect.poll(inert).toEqual([false, false, false]);
    });

    test('the search button takes focus from an open sidebar', async ({ page }) => {
        await page.goto(`${ORIGIN}/headers/uz/scrolled`, { waitUntil: 'load' });
        await page.locator('[data-mobile-sidebar-toggle]').tap();
        await expect.poll(() => page.locator('.app-shell-main').evaluate((main) => main.inert)).toBe(true);
        await page.locator(LINK).evaluate((link) => link.click());

        await expect(page.locator(INPUT)).toBeFocused();
        await page.waitForTimeout(100);
        await expect(page.locator(INPUT)).toBeFocused();
        expect(await page.evaluate(() => window.Alpine.store('sidebar').isMobileOpen)).toBe(false);
    });

    test('a selection that ends outside does not close the search', async ({ page }) => {
        await open(page);
        await page.locator(INPUT).fill('m');
        const field = await page.locator(INPUT).boundingBox();
        await page.mouse.move(field.x + 60, field.y + 20);
        await page.mouse.down();
        await page.mouse.move(field.x + 20, 700, { steps: 4 });
        await page.mouse.up();
        await expect(page.locator(INPUT)).toBeVisible();
        await expect(page.locator('#global-search-desktop-hint')).toBeVisible();

        await page.mouse.click(200, 780);
        await expect(page.locator(INPUT)).toBeHidden();
    });

    test('scrolling past the last result leaves the page in its place', async ({ page }) => {
        await scrolled(page);
        await page.locator(INPUT).fill('mat');
        await expect(page.locator(`${PANEL} [role="option"]`)).toHaveCount(8);
        await page.locator(PANEL).hover();

        for (let turn = 0; turn < 3; turn += 1) {
            await page.mouse.wheel(0, 1000);
            await page.waitForTimeout(400);
        }

        const list = await page.locator(`${PANEL} > div`).evaluate((node) => node.scrollHeight - node.clientHeight - node.scrollTop);
        expect(Math.round(list)).toBe(0);
        expect((await place(page)).scroll).toBe(1500);
    });
});
