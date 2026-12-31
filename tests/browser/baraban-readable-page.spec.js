import { test, expect } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const PROMPTS = ['QA-PROMPT-01', 'QA-PROMPT-02', 'QA-PROMPT-03', 'QA-PROMPT-04', 'QA-PROMPT-05'];
const SIZES = [[360, 740], [390, 844], [768, 1024], [1280, 800], [844, 390]];
const BUNDLE = /\/build\/assets\/baraban-[^/]*\.js$/;

const answer = (extra = {}) => ({
    '/plays': { ok: true },
    '/questions': {
        success: true,
        answer_salt: 'harness',
        questions: [{ id: 'harness-1', type: 'single_choice', prompt: 'QA-PROMPT-01', options: [{ id: 'a', text: 'A' }, { id: 'b', text: 'B' }], grade_token: 'harness' }],
        total: 1,
        title: 'Harness',
    },
    ...extra,
});

const open = async (page, options = {}) => {
    const opened = await openGame(page, { game: 'baraban', answer: answer(options.extra), ...options });

    await expect(page.locator('#spinButton')).toBeEnabled();

    return opened;
};

const bodyOpacity = (page) => page.evaluate(() => getComputedStyle(document.body).opacity);
const about = (page) => page.locator('#barabanAbout');
const summary = (page) => page.locator('#barabanAbout > summary');
const prompts = (page) => page.locator('#barabanAbout li');

const PANELS = {
    card: { toggle: '#viewSettingsBtn', panel: '#viewControlsPanel' },
    language: { toggle: '#languageMenuBtn', panel: '#languageMenu' },
    about: { toggle: '#barabanAbout > summary', panel: '.baraban-about__panel' },
};

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('without scripts', () => {
    test.use({ javaScriptEnabled: false });

    test('the prompts are visible on an opaque page', async ({ page }) => {
        await openGame(page, { game: 'baraban' });

        expect(await bodyOpacity(page)).toBe('1');
        await expect(prompts(page)).toHaveText(PROMPTS);
        await expect(page.locator('#barabanAbout button')).toBeHidden();

        for (const prompt of await prompts(page).all()) {
            await expect(prompt).toBeVisible();
        }
    });
});

for (const [name, fail] of [['is refused', (route) => route.abort()], ['never arrives', () => {}]]) {
    test(`the page is opaque within five seconds when the bundle ${name}`, async ({ page }) => {
        await openGame(page, { game: 'baraban', answer: answer() });
        await page.route(BUNDLE, fail);

        const started = Date.now();
        await page.reload({ waitUntil: 'commit' });
        await expect(page.locator('#spinButton')).toBeAttached();
        await expect.poll(() => bodyOpacity(page), { timeout: 5000 - (Date.now() - started), intervals: [100] }).toBe('1');
    });
}

test('the panel is closed, opens on a press, and closes on Escape and on a press outside', async ({ page }) => {
    const { errors } = await open(page);

    await expect(about(page)).not.toHaveAttribute('open', /.*/);
    await expect(prompts(page).first()).toBeHidden();
    await expect(summary(page)).toHaveAccessibleName(/\S/);

    await summary(page).click();
    await expect(prompts(page)).toHaveText(PROMPTS);
    await expect(prompts(page).first()).toBeVisible();

    await page.locator('#barabanAbout a').focus();
    await page.keyboard.press('Escape');
    await expect(prompts(page).first()).toBeHidden();
    await expect(summary(page)).toBeFocused();

    await summary(page).press('Enter');
    await expect(prompts(page).first()).toBeVisible();
    await page.locator('.baraban-about__panel h2').click();
    await expect(prompts(page).first()).toBeVisible();
    await page.mouse.click(380, 200);
    await expect(prompts(page).first()).toBeHidden();
    expect(errors).toEqual([]);
});

test('a formula is typeset on the first open and not before', async ({ page }) => {
    const library = [];
    page.on('request', (request) => /\/mathjax\/MathJax\.js/.test(request.url()) && library.push(request.url()));
    await open(page, { edit: (source) => source
        .replace('<li>QA-PROMPT-01</li>', '<li>`x^2`</li>')
        .replace(/(<h2 class="game-settings__title" lang="uz">)[^<]*(<\/h2>)/, '$1Ko`paytirish va bo`lish$2') });

    await page.waitForLoadState('networkidle');
    await expect(prompts(page).first()).toHaveText('`x^2`');
    expect(library).toEqual([]);
    await summary(page).click();
    await expect(prompts(page).first().locator('.qmj-formula-block .MathJax_CHTML, .qmj-formula-block .mjx-chtml')).toHaveCount(1);
    expect(library).toHaveLength(1);
    await expect(page.locator('#barabanAbout h2')).toHaveText('Ko`paytirish va bo`lish');
    await expect(page.locator('#barabanAbout h2 *')).toHaveCount(0);
});

test('a dialog that opens over the panel closes it', async ({ page }) => {
    await open(page);

    await page.locator('#spinButton').click();
    await summary(page).click();
    await expect(about(page)).toHaveAttribute('open', '');
    await page.locator('#wheelCanvas').evaluate((canvas) => canvas.getAnimations().forEach((animation) => animation.finish()));
    await expect(page.locator('#winnerModal')).toBeVisible();
    await page.keyboard.press('Escape');

    await expect(page.locator('#winnerModal')).toBeHidden();
    await expect(page.locator('#viewControls')).toBeVisible();
    await expect(about(page)).not.toHaveAttribute('open', /.*/);
});

test('a refused token is renewed and the language is sent again before one reload', async ({ page }) => {
    const tokens = [];
    let loads = 0;
    const { requests } = await open(page, { extra: {
        '/session-token': { token: 'renewed-token' },
        '/api/v1/locale': (request) => {
            tokens.push(request.headers()['x-csrf-token']);

            return tokens.length === 1 ? { status: 419, body: { message: 'CSRF token mismatch.' } } : { status: 200, body: {} };
        },
    } });
    page.on('load', () => { loads += 1; });

    await page.locator('#languageMenuBtn').click();
    await Promise.all([page.waitForEvent('load'), page.locator('#languageMenu [data-locale="ru"]').click()]);
    await expect(page.locator('#spinButton')).toBeEnabled();

    expect(requests.filter((request) => request.method === 'PATCH')).toHaveLength(2);
    expect(tokens[0]).not.toBe('renewed-token');
    expect(tokens[1]).toBe('renewed-token');
    expect(loads).toBe(1);
});

const LONG = '`log_2 (x+3) + log_2 (x-3) = log_2 16 + log_2 1`';

for (const size of [[360, 740], [1280, 800]]) {
    test(`a long formula stays inside the panel at ${size.join('x')}`, async ({ page }) => {
        await open(page, { size, edit: (source) => source.replace('<li>QA-PROMPT-01</li>', `<li>${LONG}</li>`) });

        await summary(page).click();
        await expect(prompts(page).first().locator('.MathJax_CHTML, .mjx-chtml')).toHaveCount(1);

        const outside = await page.locator('.baraban-about__panel').evaluate((panel) => {
            const left = panel.getBoundingClientRect().left + panel.clientLeft;

            return [...panel.querySelectorAll('li')]
                .map((item) => item.getBoundingClientRect())
                .filter((box) => box.left < left || box.right > left + panel.clientWidth).length;
        });

        expect(outside).toBe(0);
    });
}

test('the close button stays in view while the panel scrolls, closes it and returns focus', async ({ page }) => {
    await open(page, { size: [844, 390], edit: (source) => source.replace('<li>QA-PROMPT-01</li>', `<li>${'long prompt '.repeat(150)}</li>`) });

    const close = page.locator('#barabanAbout .game-settings__close');

    await summary(page).click();
    await expect(close).toBeVisible();
    expect(await page.locator('.baraban-about__panel').evaluate((panel) => {
        panel.scrollTop = panel.scrollHeight;

        return panel.scrollTop;
    })).toBeGreaterThan(100);

    const panel = await page.locator('.baraban-about__panel').boundingBox();
    const button = await close.boundingBox();

    expect(button.y).toBeGreaterThanOrEqual(panel.y);
    expect(button.y + button.height).toBeLessThanOrEqual(panel.y + panel.height);
    expect(Math.min(button.width, button.height)).toBeGreaterThanOrEqual(44);

    await close.click();
    await expect(prompts(page).first()).toBeHidden();
    await expect(summary(page)).toBeFocused();
});

test('a slow language change holds the round until the reload', async ({ page }) => {
    const { requests } = await open(page, { extra: { '/api/v1/locale': () => new Promise(() => {}) } });

    await page.locator('#languageMenuBtn').click();
    await page.locator('#languageMenu [data-locale="ru"]').click();

    await expect.poll(() => requests.filter((request) => request.method === 'PATCH').length).toBe(1);
    await expect(page.locator('#barabanBoard')).toHaveAttribute('inert', '');
    await expect(page.locator('#viewControls')).toHaveAttribute('inert', '');
    await expect(page.locator('#languageMenuBtn')).toHaveAttribute('aria-busy', 'true');
    await expect(page.locator('#spinButton').click({ timeout: 1000 })).rejects.toThrow();
});

for (const [first, second] of Object.keys(PANELS).flatMap((a) => Object.keys(PANELS).filter((b) => b !== a).map((b) => [a, b]))) {
    test(`opening the ${second} closes the ${first}`, async ({ page }) => {
        await open(page);

        await page.locator(PANELS[first].toggle).click();
        await expect(page.locator(PANELS[first].panel)).toBeVisible();
        await page.locator(PANELS[second].toggle).click();
        await expect(page.locator(PANELS[second].panel)).toBeVisible();
        await expect(page.locator(PANELS[first].panel)).toBeHidden();
    });
}

for (const status of [200, 500]) {
    test(`a language press sends one PATCH and keeps the address when the answer is ${status}`, async ({ page }) => {
        const headers = [];
        const { requests } = await open(page, { extra: { '/api/v1/locale': (request) => {
            headers.push(request.headers());

            return { status, body: {} };
        } } });
        const address = page.url();

        await page.locator('#languageMenuBtn').click();
        await Promise.all([page.waitForEvent('load'), page.locator('#languageMenu [data-locale="ru"]').click()]);

        const sent = requests.filter((request) => request.method === 'PATCH');

        expect(sent.map((request) => [request.path, JSON.parse(request.body)])).toEqual([['/api/v1/locale', { locale: 'ru' }]]);
        expect(headers[0]).toMatchObject({ accept: 'application/json', 'content-type': 'application/json', 'x-requested-with': 'XMLHttpRequest' });
        expect(page.url()).toBe(address);
    });
}

test('the current language only closes the menu', async ({ page }) => {
    const { requests } = await open(page);

    await page.locator('#languageMenuBtn').click();
    await page.locator('#languageMenu [aria-current="true"]').press('Enter');

    await expect(page.locator('#languageMenu')).toBeHidden();
    await expect(page.locator('#languageMenuBtn')).toBeFocused();
    await page.waitForTimeout(300);
    expect(requests.filter((request) => request.method === 'PATCH')).toEqual([]);
});

for (const size of SIZES) {
    for (const theme of ['light', 'dark']) {
        test(`the closed panel leaves the spin button free and the open one fits, ${size.join('x')} ${theme}`, async ({ page }) => {
            await open(page, { size, theme });

            const free = () => page.locator('#spinButton').evaluate((button) => {
                const box = button.getBoundingClientRect();

                return button.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2));
            });
            const row = await page.locator('#homeBtn, #viewSettingsBtn, #languageMenuBtn, #barabanAbout > summary')
                .evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().toJSON()));

            expect(await free()).toBe(true);
            expect(row).toHaveLength(4);
            expect(new Set(row.map((box) => Math.round(box.y))).size).toBe(1);
            expect(row.every((box) => box.width >= 44 && box.height >= 44 && box.right <= size[0])).toBe(true);

            await summary(page).click();
            const panel = await page.locator('.baraban-about__panel').boundingBox();

            expect(panel.x).toBeGreaterThanOrEqual(0);
            expect(panel.y).toBeGreaterThanOrEqual(0);
            expect(panel.x + panel.width).toBeLessThanOrEqual(size[0]);
            expect(panel.y + panel.height).toBeLessThanOrEqual(row[3].y);
        });
    }
}
