import { existsSync, statSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

/**
 * The deck workspace, measured on the page the controller renders rather than on a
 * hand-built copy of it: fullscreen (OD-P6, acceptance 20), the deck language (O-310,
 * acceptance 21), the one template registry (acceptance 12), print (acceptance 22) and
 * the non-Latin faces (acceptance 23). Fixtures come from
 * tests/Feature/PresentationDeckBrowserFixturesTest.php through this config's globalSetup.
 */

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PUBLIC = path.resolve(HERE, '../../../public');
const FIXTURES = path.resolve(HERE, '.artifacts/fixtures');
const FONTS = path.join(PUBLIC, 'presentation-edu/deck-viewer/fonts');
const ORIGIN = 'http://localhost';

/** Every family the application itself ships; anything else is a machine substitute. */
const SHIPPED = readdirSync(FONTS)
    .filter((name) => name.endsWith('.woff2'))
    .map((name) => name.replace(/-(latin|latin-ext|cyrillic|greek|arabic|hebrew|armenian|georgian|devanagari|bengali|gurmukhi|gujarati|oriya|tamil|telugu|kannada|malayalam|sinhala|thaana|thai|lao|tibetan|myanmar|khmer|ethiopic|yi|canadian-aboriginal|chinese-simplified|japanese|korean)-\d+-normal\.woff2$/, ''));

const serve = async (page) => {
    await page.context().route(`${ORIGIN}/**`, (route) => {
        const url = new URL(route.request().url());
        const fixture = path.join(FIXTURES, path.basename(url.pathname) + '.html');

        if (url.pathname.startsWith('/deck/') && existsSync(fixture)) {
            return route.fulfill({ contentType: 'text/html', path: fixture });
        }

        const file = path.join(PUBLIC, decodeURIComponent(url.pathname));

        if (file.startsWith(PUBLIC) && existsSync(file) && statSync(file).isFile()) {
            return route.fulfill({ path: file });
        }

        return route.fulfill({ status: 404, body: '' });
    });
};

const openDeck = async (page, fixture = 'deck-long', width = 1280) => {
    await page.setViewportSize({ width, height: 800 });
    await page.goto(`${ORIGIN}/deck/${fixture}`, { waitUntil: 'load' });
    await page.waitForFunction(() => document.querySelectorAll('.slide').length > 0);
    await page.evaluate(() => document.fonts.ready);
};

test('the bottom control row stays on screen in fullscreen while the top bar hides', async ({ page }) => {
    await serve(page);
    await openDeck(page);

    const before = await page.evaluate(() => document.querySelector('.bar').getBoundingClientRect().height);

    await page.evaluate(() => document.getElementById('app').classList.add('is-fs'));

    const after = await page.evaluate(() => {
        const bar = document.querySelector('.bar');
        const top = document.querySelector('.topbar');
        const slide = document.querySelector('.slide.is-on') || document.querySelector('.slide');

        return {
            barVisible: getComputedStyle(bar).display !== 'none',
            barHeight: bar.getBoundingClientRect().height,
            topHidden: getComputedStyle(top).display === 'none',
            slideBottom: slide.getBoundingClientRect().bottom,
            barTop: bar.getBoundingClientRect().top,
        };
    });

    expect(after.barVisible).toBe(true);
    expect(after.topHidden).toBe(true);
    expect(after.barHeight).toBeGreaterThan(0);
    expect(before).toBeGreaterThan(0);
    expect(after.slideBottom).toBeLessThanOrEqual(after.barTop + 1);
});

for (const width of [320, 360, 390, 430]) {
    test(`every bottom-bar control is reachable at ${width}px`, async ({ page }) => {
        await serve(page);
        await openDeck(page, 'deck-long', width);

        const geometry = await page.evaluate(() => {
            const bar = document.querySelector('.bar');
            const controls = [...bar.querySelectorAll('button, select')];

            return {
                overflow: bar.scrollWidth - bar.clientWidth,
                viewport: window.innerWidth,
                outside: controls
                    .filter((el) => el.getBoundingClientRect().right > window.innerWidth + 0.5)
                    .map((el) => el.id || el.className),
                small: controls
                    .filter((el) => {
                        const box = el.getBoundingClientRect();

                        return box.width < 40 || box.height < 40;
                    })
                    .map((el) => `${el.id || el.className} ${Math.round(el.getBoundingClientRect().width)}x${Math.round(el.getBoundingClientRect().height)}`),
            };
        });

        expect(geometry.overflow).toBeLessThanOrEqual(1);
        expect(geometry.outside).toEqual([]);
        expect(geometry.small).toEqual([]);

        // The reachability the geometry implies, driven through the control itself.
        await page.locator('#fs').click({ trial: true, timeout: 3000 });
        await page.locator('#print').click({ trial: true, timeout: 3000 });
    });
}

test('the stage carries the deck language while <html lang> stays the interface locale', async ({ page }) => {
    await serve(page);
    await openDeck(page, 'deck-ru');

    const marks = await page.evaluate(() => ({
        stage: document.getElementById('stage').getAttribute('lang'),
        html: document.documentElement.lang,
    }));

    expect(marks.stage).toBe('ru');
    expect(marks.html).toBe('uz');
});

test('the gallery and the viewer read one template registry', async ({ page }) => {
    await serve(page);
    await openDeck(page);

    const registry = await page.evaluate(() => {
        // Read whatever shape the page emitted, so a shape the viewer cannot parse
        // fails on the comparison below rather than on a TypeError here.
        const raw = JSON.parse(document.getElementById('deck-templates').textContent);

        return {
            page: Array.isArray(raw) ? raw.map((item) => item.id) : Object.keys(raw),
            viewer: Object.keys(window.DeckViewer.templates),
            options: [...document.getElementById('theme').options].map((option) => option.value),
        };
    });

    expect(registry.page.length).toBeGreaterThan(1);

    expect(registry.viewer).toEqual(registry.page);
    expect(registry.options).toEqual(registry.page);
});

test('printing a 15-slide deck of the longest accepted content gives 15 pages at a readable size', async ({ page }) => {
    await serve(page);
    await openDeck(page);

    expect(await page.locator('.slide').count()).toBe(15);

    const fits = await page.evaluate(() => [...document.querySelectorAll('.slide')]
        .map((slide) => Number(getComputedStyle(slide).getPropertyValue('--k'))));
    expect(fits.every((k) => k >= 0.48 && k <= 1)).toBe(true);

    await page.emulateMedia({ media: 'print' });

    const printed = await page.evaluate(() => {
        const px = (value) => Number.parseFloat(value);
        const visibleFoot = [...document.querySelectorAll('.s-foot')]
            .find((node) => getComputedStyle(node).display !== 'none');

        return {
            chromeHidden: ['.topbar', '.bar', '.filmstrip', '.edit-row']
                .every((selector) => getComputedStyle(document.querySelector(selector)).display === 'none'),
            stageTransform: getComputedStyle(document.getElementById('stage')).transform,
            slideVisibility: getComputedStyle(document.querySelector('.slide')).visibility,
            breakAfter: getComputedStyle(document.querySelector('.slide')).breakAfter,
            keptFit: Number(getComputedStyle(document.querySelector('.slide')).getPropertyValue('--k')),
            answersRevealed: [...document.querySelectorAll('.q-ans')]
                .some((node) => getComputedStyle(node).display !== 'none'),
            revealButtonPrints: [...document.querySelectorAll('.q-btn')]
                .some((node) => getComputedStyle(node).display !== 'none'),
            footPx: visibleFoot ? px(getComputedStyle(visibleFoot).fontSize) : 0,
            markPx: px(getComputedStyle(document.querySelector('.item-mark, .q-n')).fontSize),
        };
    });

    expect(printed.chromeHidden).toBe(true);
    expect(printed.stageTransform === 'none' || printed.stageTransform === 'matrix(1, 0, 0, 1, 0, 0)').toBe(true);
    expect(printed.slideVisibility).toBe('visible');
    expect(printed.breakAfter).toBe('page');
    expect(printed.keptFit).toBeGreaterThanOrEqual(0.48);
    expect(printed.answersRevealed).toBe(false);
    expect(printed.revealButtonPrints).toBe(false);

    // docs/ai/ui-rules.md floors are read on paper, not in the CSS page box: the sheet a
    // teacher owns is A4 or Letter, and Chromium fits the 1600px box onto it, so every
    // CSS pixel here is worth 0.75pt times that scale.
    const scale = { a4: 841.89 / (1600 * 0.75), letter: 792 / (1600 * 0.75) };
    const pt = (cssPx, factor) => cssPx * 0.75 * factor;

    expect(pt(printed.footPx, scale.letter)).toBeGreaterThanOrEqual(9.5);
    expect(pt(printed.markPx, scale.letter)).toBeGreaterThanOrEqual(9);
    expect(pt(printed.footPx, scale.a4)).toBeGreaterThanOrEqual(9.5);

    await page.emulateMedia({ media: null });

    const count = (pdf) => (pdf.toString('latin1').match(/\/Type\s*\/Page[^s]/g) || []).length;

    expect(count(await page.pdf({ preferCSSPageSize: true, printBackground: true }))).toBe(15);
    expect(count(await page.pdf({ format: 'A4', landscape: true, printBackground: true }))).toBe(15);
    expect(count(await page.pdf({ format: 'Letter', landscape: true, printBackground: true }))).toBe(15);
});

for (const [fixture, script] of [['deck-ru', 'Cyrillic'], ['deck-zh', 'Han'], ['deck-ar', 'Arabic'], ['deck-hi', 'Devanagari']]) {
    test(`a ${script} deck paints in a face the application ships`, async ({ page }) => {
        await serve(page);
        await openDeck(page, fixture);
        await page.waitForTimeout(250);

        const cdp = await page.context().newCDPSession(page);
        await cdp.send('DOM.enable');
        await cdp.send('CSS.enable');

        const { root } = await cdp.send('DOM.getDocument');
        const painted = [];

        for (const selector of ['.t-title', '.item-text', '.c-title']) {
            const { nodeId } = await cdp.send('DOM.querySelector', { nodeId: root.nodeId, selector });

            if (!nodeId) {
                continue;
            }

            const { fonts } = await cdp.send('CSS.getPlatformFontsForNode', { nodeId });
            painted.push(...fonts.map((font) => font.familyName));
        }

        expect(painted.length).toBeGreaterThan(0);

        // A family the repository does not ship is whatever this machine happened to have.
        for (const family of painted) {
            const slug = family.toLowerCase().replace(/\s+/g, '-').replace(/-(thin|light|regular|medium|semibold|bold|black)$/, '');
            expect(SHIPPED, `${family} is not a shipped face`).toContain(slug);
        }

        await cdp.detach();
    });
}

test('a non-Latin deck keeps its heading lines apart', async ({ page }) => {
    await serve(page);

    for (const fixture of ['deck-ar', 'deck-hi']) {
        await openDeck(page, fixture);
        await page.waitForTimeout(250);

        const lines = await page.evaluate(() => {
            const title = document.querySelector('.t-title');
            const style = getComputedStyle(title);

            return {
                lineHeight: Number.parseFloat(style.lineHeight),
                fontSize: Number.parseFloat(style.fontSize),
            };
        });

        // A 0.95-1.05 ratio is written for Latin; these scripts collide inside it.
        expect(lines.lineHeight / lines.fontSize).toBeGreaterThanOrEqual(1.2);
    }
});
