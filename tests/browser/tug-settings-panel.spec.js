import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';
import { read } from './support/play-page.mjs';
import { QUIZ, openPage, openRound } from './support/tug-round.mjs';

const LOCALES = ['uz', 'ru', 'en', 'de', 'es'];
const TITLES = { uz: 'Sozlamalar', ru: 'Настройки', en: 'Settings', de: 'Einstellungen', es: 'Ajustes' };
const SWATCHES = ['plain', 'classroom', 'meadow', 'ocean', 'space', 'forest', 'tulips', 'samarkand', 'courtyard', 'khiva', 'peacock', 'steppe', 'canyon', 'tea'];
const MOTION = '[data-game-bg-motion-switch]';
const PANEL = '#viewControlsPanel';
const ROW = '[data-settings-page]';
const BACK = '[data-settings-back]';
const GENERAL = SWATCHES.slice(0, 7).length + 1;
const NATIONAL = SWATCHES.slice(7).length;

const phrase = (file, locale, key) => {
    const found = read(`lang/${locale}/${file}.php`).match(new RegExp(`'${key}' => (['"])((?:\\\\.|(?!\\1).)*)\\1`));

    return found[2].replace(/\\u\{([0-9A-Fa-f]+)\}/g, (_, code) => String.fromCodePoint(parseInt(code, 16))).replace(/\\(['"])/g, '$1');
};

const WORDS = Object.fromEntries(LOCALES.map((locale) => {
    const say = (key) => phrase('game_background', locale, key);

    return [locale, {
        title: say('title'),
        back: say('back'),
        close: phrase('game_shell', locale, 'settings_close'),
        options: Object.fromEntries([...SWATCHES.map((id) => [id, say(id)]), ['mix', say('mix')]]),
        groups: { general: say('general'), national: say('national') },
        motion: say('motion'),
        motionSystem: say('motion_system'),
        motionNone: say('motion_none'),
    }];
}));

const PICKER = JSON.parse(read('tests/browser/support/tug-background-picker.fixture.json'));

const offerMusic = (page) => page.addInitScript(() => Object.defineProperty(window, '__TUG_AUDIO_PANEL__', {
    get: () => ({ audios: [{ id: 'calm', src: '/true.mp3', label: 'A very long name of a calm background track' }] }),
    set: () => {},
}));

const addBackgrounds = (page) => page.evaluate(({ head, picker }) => {
    const run = (parent) => {
        for (const stale of parent.querySelectorAll('script')) {
            const script = document.createElement('script');
            script.textContent = stale.textContent;
            stale.replaceWith(script);
        }
    };
    const top = document.createRange().createContextualFragment(head);
    const holder = document.createElement('template');
    holder.innerHTML = picker;
    document.head.append(top);
    const row = document.querySelector('.view-group--background');
    row.append(holder.content);
    run(row);
}, PICKER);

async function start(page, options = {}, open = openRound) {
    await offerMusic(page);
    await page.addInitScript((words) => { window.__TUG_GROUND_I18N__ = words; }, WORDS);
    await open(page, options);
    await addBackgrounds(page);
}

const SHIELD = '[data-settings-shield]';
const lifted = (page) => expect(page.locator(SHIELD)).toHaveCount(0);

async function openBackgrounds(page) {
    await page.locator(ROW).tap();
    await expect(page.locator('#gameBgPage')).toBeVisible();
    await lifted(page);
}

async function leaveBackgrounds(page) {
    await page.locator(BACK).tap();
    await lifted(page);
}

async function openBg(page) {
    await openPanel(page);
    await openBackgrounds(page);
}

const tab = (page, group) => page.locator(`[data-game-bg-group="${group}"]`);
const tile = (page, id) => page.locator(`[data-game-bg-value="${id}"]`);

async function choose(page, id) {
    if (! await tile(page, id).isVisible()) {
        await tab(page, SWATCHES.indexOf(id) < 7 ? 'general' : 'national').tap();
    }

    await tile(page, id).tap();
}

async function openPanel(page) {
    await page.locator('#viewSettingsBtn').tap();
    await expect(page.locator('#viewControls')).toHaveClass(/is-open/);
    await page.waitForTimeout(350);
}

async function faults(page, width, height) {
    const card = await page.locator(PANEL).evaluate((node) => ({
        ...node.getBoundingClientRect().toJSON(),
        scrolls: node.scrollHeight > node.clientHeight + 1,
        sideways: node.scrollWidth > node.clientWidth + 1,
    }));
    const found = [];

    if (card.top < 0 || card.left < 0 || card.right > width || card.bottom > height || card.sideways) {
        found.push({ card });
    }

    if (width > 320 && height >= 340 && card.scrolls) {
        found.push({ scrolls: true });
    }

    return found.concat(await page.locator(PANEL).evaluate((panel) => {
        const out = [];

        for (const label of panel.querySelectorAll('.game-settings__title, .game-settings__label, .tug-audio-trigger__text strong, .game-bg-tab')) {
            if (! label.getClientRects().length) {
                continue;
            }

            const range = document.createRange();
            range.selectNodeContents(label);
            const lines = new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size;
            const text = range.getBoundingClientRect();
            const next = label.nextElementSibling?.getBoundingClientRect();

            if (lines !== 1 || label.scrollWidth > label.clientWidth + 1 || (next && next.width && next.top < text.bottom && next.bottom > text.top && text.right > next.left - 2)) {
                out.push({ label: label.textContent, lines, over: label.scrollWidth - label.clientWidth });
            }
        }

        for (const control of panel.querySelectorAll('button')) {
            if (! control.getClientRects().length || ! control.checkVisibility({ visibilityProperty: true })) {
                continue;
            }

            control.scrollIntoView({ block: 'nearest' });
            const box = control.getBoundingClientRect();
            const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

            if (box.width < 43.5 || box.height < 43.5 || ! control.contains(hit) || box.left < 0 || box.right > window.innerWidth) {
                out.push({ control: control.id || control.className, width: box.width, height: box.height, reached: control.contains(hit) });
            }
        }

        panel.scrollTop = 0;
        const lists = panel.querySelector('.game-bg-lists');

        if (lists?.getClientRects().length) {
            if (lists.scrollWidth > lists.clientWidth + 1) {
                out.push({ lists: lists.scrollWidth - lists.clientWidth });
            }

            lists.scrollTop = 0;
        }

        return out;
    }));
}

for (const [width, height] of [[320, 568], [360, 740], [390, 844], [568, 320], [640, 360], [667, 375], [680, 360], [740, 360], [844, 390], [1366, 768], [1920, 1080]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: width < 1000 });

        test('every setting is named on one line and can be pressed in five languages', async ({ page }) => {
            await start(page);
            await openPanel(page);
            await expect(page.locator(`${PANEL} button:visible`)).toHaveCount(9);
            await expect(page.locator('.tug-audio-trigger__text small')).toBeVisible();
            await openBackgrounds(page);
            await expect(page.locator(`${PANEL} button:visible`)).toHaveCount(5 + GENERAL);
            await leaveBackgrounds(page);

            for (const locale of LOCALES) {
                await page.evaluate((name) => window.i18n.selectLanguage(name), locale);
                await expect(page.locator('#settingsPanelTitle')).toHaveText(TITLES[locale]);

                if (! await page.locator('#viewControls').evaluate((node) => node.classList.contains('is-open'))) {
                    await openPanel(page);
                }

                expect(await faults(page, width, height), locale).toEqual([]);
                await openBackgrounds(page);
                await expect(page.locator('#gameBgPageTitle')).toHaveText(WORDS[locale].title);

                for (const group of ['national', 'general']) {
                    await tab(page, group).tap();
                    await expect(tab(page, group)).toHaveText(WORDS[locale].groups[group]);
                    expect(await faults(page, width, height), `${locale} ${group}`).toEqual([]);
                }

                await leaveBackgrounds(page);
            }
        });

        test('stands whole beside the setup window', async ({ page }) => {
            await start(page, {}, openPage);
            await openPanel(page);
            expect(await faults(page, width, height)).toEqual([]);
            await openBackgrounds(page);
            expect(await faults(page, width, height)).toEqual([]);
        });
    });
}

test.describe('the settings card on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    for (const [width, locale, columns] of [[320, 'uz', 2], [359, 'uz', 2], [360, 'uz', 3], [390, 'uz', 3], [402, 'uz', 3], [390, 'de', 2], [479, 'de', 2], [480, 'de', 3], [600, 'uz', 4], [1440, 'uz', 4]]) {
        test(`lays the backgrounds ${columns} a row at ${width} in ${locale}, none under 44px, no ring cut`, async ({ page }) => {
            await page.setViewportSize({ width, height: 844 });
            await start(page);
            await page.evaluate((name) => window.i18n.selectLanguage(name), locale);
            await openBg(page);

            for (const [group, count] of [['general', GENERAL], ['national', NATIONAL]]) {
                await tab(page, group).tap();
                const boxes = await page.locator('.game-bg-swatch:visible').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().toJSON()));
                expect(boxes.filter((box) => box.width < 44 || box.height < 44)).toEqual([]);
                expect(boxes).toHaveLength(count);
                expect(boxes.filter((box) => box.top === boxes[0].top)).toHaveLength(columns);
                expect(boxes[1].left - boxes[0].right).toBeCloseTo(12, 0);
                const lists = await page.locator('.game-bg-lists').boundingBox();
                expect(boxes[0].left - lists.x).toBeGreaterThanOrEqual(5);
                expect(lists.x + lists.width - boxes[columns - 1].right).toBeGreaterThanOrEqual(5);
                expect(boxes[0].top - lists.y).toBeGreaterThanOrEqual(5);
            }
        });
    }

    test('starts every name on one line', async ({ page }) => {
        await start(page);
        await openPanel(page);

        const lefts = await page.locator(`${PANEL} .game-settings__label, ${PANEL} .tug-audio-trigger__text strong`)
            .evaluateAll((nodes) => nodes.filter((node) => node.getClientRects().length).map((node) => Math.round(node.getBoundingClientRect().left)));
        expect(lefts).toHaveLength(5);
        expect(new Set(lefts).size).toBe(1);
        expect(await page.locator('#audioControlsGroup').evaluate((row) => row.firstElementChild.id)).toBe('audioToggleBtn');
        await openBackgrounds(page);
        expect(Math.round((await page.locator('[data-game-bg-motion-switch] .game-settings__label').boundingBox()).x)).toBe(lefts[0]);
    });

    for (const [width, height, lines] of [[320, 568, 1], [660, 360, 2]]) {
        test(`stands the mute button before its stepper where the tiles go, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await start(page);
            await openPanel(page);

            const lefts = await page.locator(`${PANEL} .game-settings__label, ${PANEL} .tug-audio-trigger__text strong`)
                .evaluateAll((nodes) => nodes.filter((node) => node.getClientRects().length).map((node) => Math.round(node.getBoundingClientRect().left)));
            expect(new Set(lefts).size).toBe(lines);
            const mute = await page.locator('#audioToggleBtn').boundingBox();
            const stepper = await page.locator('#audioControlsGroup .game-settings__stepper').boundingBox();
            expect(stepper.x - mute.x - mute.width).toBeGreaterThanOrEqual(0);
            expect(stepper.x - mute.x - mute.width).toBeLessThanOrEqual(12);
        });
    }

    test('keeps the head in sight while the card scrolls, above the focused control', async ({ page }) => {
        await page.setViewportSize({ width: 568, height: 320 });
        await start(page);
        await openPanel(page);
        const panel = page.locator(PANEL);
        expect(await panel.evaluate((node) => node.scrollHeight - node.clientHeight)).toBeGreaterThan(40);

        await panel.evaluate((node) => { node.scrollTop = node.scrollHeight; });
        const card = await panel.boundingBox();
        const head = await page.locator('.game-settings__head').boundingBox();
        expect(head.y - card.y).toBeLessThanOrEqual(1.5);

        await page.locator('#zoomOutBtn').focus();
        await panel.evaluate((node) => { node.scrollTop = node.scrollHeight; });
        await page.locator('#audioToggleBtn').evaluate((node) => node.scrollIntoView({ block: 'nearest' }));
        const bar = await page.locator('.game-settings__head').boundingBox();
        const control = await page.locator('#audioToggleBtn').boundingBox();
        expect(control.y).toBeGreaterThanOrEqual(bar.y + bar.height);
    });

    test('lets a press on a swatch of the shipped picker set, mark and store the background', async ({ page }) => {
        await start(page);
        await openBg(page);
        const ocean = page.locator('[data-game-bg-value="ocean"]');

        await ocean.tap();

        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
        await expect(ocean).toHaveAttribute('aria-pressed', 'true');
        await expect(page.locator('[data-game-bg-value="plain"]')).toHaveAttribute('aria-pressed', 'false');
        expect(await page.evaluate(() => localStorage.getItem('edugames:game:background'))).toBe('ocean');
        await expect(page.locator(PANEL)).toBeVisible();
    });

    test('switches the movement off and on, and offers it only for a moving background', async ({ page }) => {
        await start(page);
        await page.evaluate(() => {
            window.__changes = 0;
            window.addEventListener('game-bg:change', () => { window.__changes += 1; });
        });
        await openBg(page);
        const motion = page.locator(MOTION);
        const html = page.locator('html');
        const stored = () => page.evaluate(() => localStorage.getItem('edugames:game:background-motion'));

        await expect(motion).toHaveAttribute('aria-checked', 'true');
        await motion.tap();
        await expect(motion).toHaveAttribute('aria-checked', 'false');
        await expect(html).toHaveAttribute('data-game-bg-motion', 'off');
        expect(await stored()).toBe('off');
        await motion.tap();
        await expect(motion).toHaveAttribute('aria-checked', 'true');
        await expect(html).not.toHaveAttribute('data-game-bg-motion');
        expect(await stored()).toBeNull();
        expect(await page.evaluate(() => window.__changes)).toBe(2);

        const still = page.locator('[data-game-bg-still-note]');

        for (const id of ['plain', 'classroom']) {
            await choose(page, id);
            await expect(motion).toBeVisible();
            await expect(motion).toHaveAttribute('aria-disabled', 'true');
            await expect(motion).toHaveAttribute('aria-checked', 'false');
            await expect(motion).toHaveAttribute('aria-describedby', 'gameBgStillNote');
            await expect(still).toBeVisible();
            await motion.dispatchEvent('click');
            await expect(html).not.toHaveAttribute('data-game-bg-motion');
            expect(await stored()).toBeNull();
        }

        await choose(page, 'tea');
        await expect(motion).toBeVisible();
        await expect(motion).not.toHaveAttribute('aria-disabled');
        await expect(motion).toHaveAttribute('aria-checked', 'true');
        await expect(still).toBeHidden();
        await expect(page.locator('[data-game-bg-motion-note]')).toBeHidden();
    });

    test('follows the system setting for reduced motion', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await start(page);
        await openBg(page);
        const motion = page.locator(MOTION);
        const note = page.locator('[data-game-bg-motion-note]');

        await expect(page.locator('html')).toHaveAttribute('data-game-bg-active', '');
        await expect(motion).toHaveAttribute('aria-checked', 'false');
        await expect(motion).toHaveAttribute('aria-disabled', 'true');
        await expect(note).toBeVisible();
        await motion.dispatchEvent('click');
        await expect(page.locator('html')).not.toHaveAttribute('data-game-bg-motion');
        expect(await page.evaluate(() => localStorage.getItem('edugames:game:background-motion'))).toBeNull();

        await page.emulateMedia({ reducedMotion: 'no-preference' });
        await expect(motion).toHaveAttribute('aria-checked', 'true');
        await expect(motion).not.toHaveAttribute('aria-disabled');
        await expect(note).toBeHidden();
    });

    test('keeps the keys of the picker away from the game and still presses by Enter and Space', async ({ page }) => {
        await start(page);
        await openBg(page);
        await page.evaluate(() => {
            window.__keys = [];
            document.addEventListener('keydown', (event) => window.__keys.push(event.key));
        });

        await page.locator('[data-game-bg-value="ocean"]').focus();

        for (const key of ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'a', 'd', '1', '9', 'Enter']) {
            await page.keyboard.press(key);
        }

        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
        await page.locator('[data-game-bg-value="space"]').focus();
        await page.keyboard.press('Space');
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'space');
        expect(await page.evaluate(() => window.__keys)).toEqual([]);

        await page.keyboard.press('Tab');
        await page.keyboard.press('Escape');
        expect(await page.evaluate(() => window.__keys)).toEqual(['Tab', 'Escape']);
    });

    test('names and draws the choice in its row and opens the tab that holds it', async ({ page }) => {
        await page.addInitScript(() => localStorage.setItem('edugames:game:background', 'khiva'));
        await start(page);
        await openPanel(page);
        const name = page.locator('[data-game-bg-name]');
        const mini = page.locator('[data-game-bg-mini]');

        await expect(name).toHaveText(WORDS.uz.options.khiva);
        await expect(mini).toHaveCSS('background-image', /khiva-tile/);

        await openBackgrounds(page);
        await expect(tab(page, 'national')).toHaveAttribute('aria-selected', 'true');
        await expect(tile(page, 'khiva')).toBeVisible();
        await expect(tile(page, 'ocean')).toBeHidden();
        await tab(page, 'general').tap();
        await page.locator(BACK).tap();
        await openBackgrounds(page);
        await expect(tab(page, 'national')).toHaveAttribute('aria-selected', 'true');

        await choose(page, 'ocean');
        await expect(name).toHaveText(WORDS.uz.options.ocean);
        await expect(mini).toHaveCSS('background-image', /ocean-tile/);
        await choose(page, 'plain');
        await expect(name).toHaveText(WORDS.uz.options.plain);
        await expect(mini).toHaveCSS('background-image', /^none(, none)*$/);
        await choose(page, 'mix');
        await expect(name).toHaveText(WORDS.uz.options.mix);
        const standing = await page.locator('html').getAttribute('data-game-bg');
        await expect(mini).toHaveCSS('background-image', new RegExp(`${standing}-tile`));
        await page.locator(BACK).tap();
        await openBackgrounds(page);
        await expect(tab(page, 'general')).toHaveAttribute('aria-selected', 'true');
    });

    test('changes the tab by a press and by the arrows, which never reach the game', async ({ page }) => {
        await start(page);
        await openBg(page);
        await page.evaluate(() => {
            window.__keys = [];
            document.addEventListener('keydown', (event) => window.__keys.push(event.key));
        });
        const selected = async (group) => {
            const other = group === 'general' ? 'national' : 'general';
            await expect(tab(page, group)).toHaveAttribute('aria-selected', 'true');
            await expect(tab(page, group)).toHaveAttribute('tabindex', '0');
            await expect(tab(page, other)).toHaveAttribute('aria-selected', 'false');
            await expect(tab(page, other)).toHaveAttribute('tabindex', '-1');
            await expect(page.locator(`[data-game-bg-list="${group}"]`)).toBeVisible();
            await expect(page.locator(`[data-game-bg-list="${other}"]`)).toBeHidden();
            await expect(page.locator(`[data-game-bg-list="${other}"]`)).toHaveAttribute('inert', '');
        };

        await selected('general');
        await tab(page, 'national').tap();
        await selected('national');
        await tab(page, 'general').tap();
        await selected('general');

        await tab(page, 'general').focus();

        for (const [key, group] of [['ArrowRight', 'national'], ['ArrowRight', 'general'], ['ArrowLeft', 'national'], ['Home', 'general'], ['End', 'national']]) {
            await page.keyboard.press(key);
            await selected(group);
            await expect(tab(page, group)).toBeFocused();
        }

        expect(await page.evaluate(() => window.__keys)).toEqual([]);
    });

    for (const [width, height] of [[320, 568], [390, 844], [844, 390], [1366, 768]]) {
        for (const reducedMotion of ['no-preference', 'reduce']) {
            test(`keeps the card where it is between the tabs and between grounds, at ${width}x${height} with ${reducedMotion}`, async ({ page }) => {
                await page.setViewportSize({ width, height });
                await page.emulateMedia({ reducedMotion });
                await start(page);

                for (const locale of LOCALES) {
                    await page.evaluate((name) => window.i18n.selectLanguage(name), locale);

                    if (! await page.locator('#viewControls').evaluate((node) => node.classList.contains('is-open'))) {
                        await openPanel(page);
                    }

                    await openBackgrounds(page);
                    const place = async () => ({
                        card: await page.locator(PANEL).boundingBox(),
                        row: Math.round((await page.locator(MOTION).boundingBox()).height),
                    });
                    await choose(page, 'meadow');
                    const moving = await place();
                    expect(moving.row, locale).toBe(height < 500 ? 48 : 52);

                    const firstTile = async () => (await page.locator('.game-bg-swatch:visible').first().boundingBox()).y;
                    const top = await firstTile();
                    await tab(page, 'national').tap();
                    expect(await place(), `${locale} tab`).toEqual(moving);
                    expect(await firstTile(), `${locale} tiles`).toBeCloseTo(top, 0);
                    await choose(page, 'plain');
                    expect(await place(), `${locale} still`).toEqual(moving);
                    await choose(page, 'tea');
                    expect(await place(), `${locale} moving`).toEqual(moving);
                    await page.locator(BACK).tap();
                }
            });
        }
    }

    const wholeInList = (page, id) => tile(page, id).evaluate((node) => {
        const box = node.getBoundingClientRect();
        const view = node.closest('.game-bg-lists').getBoundingClientRect();

        return box.top >= view.top - 0.5 && box.bottom <= view.bottom + 0.5;
    });
    const scrolled = (page) => page.locator('.game-bg-lists').evaluate((node) => Math.round(node.scrollTop));

    for (const [width, height] of [[320, 568], [390, 844]]) {
        test(`opens the page and each tab on the chosen tile, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await page.addInitScript(() => localStorage.setItem('edugames:game:background', 'plain'));
            await start(page);
            await page.evaluate(() => window.i18n.selectLanguage('de'));
            await openPanel(page);

            for (let visit = 0; visit < 2; visit += 1) {
                await openBackgrounds(page);
                await expect.poll(() => wholeInList(page, 'plain')).toBe(true);
                expect(await scrolled(page)).toBeGreaterThan(0);
                await page.locator(BACK).tap();
            }

            await openBackgrounds(page);
            await expect.poll(() => wholeInList(page, 'plain')).toBe(true);
            await tab(page, 'national').tap();
            expect(await scrolled(page)).toBe(0);
            await tab(page, 'general').tap();
            expect(await wholeInList(page, 'plain')).toBe(true);
            await tab(page, 'general').focus();
            await page.keyboard.press('ArrowRight');
            expect(await scrolled(page)).toBe(0);
            await page.keyboard.press('ArrowLeft');
            expect(await wholeInList(page, 'plain')).toBe(true);

            await page.locator('.game-bg-lists').evaluate((node) => { node.scrollTop = 40; });
            await tile(page, 'meadow').dispatchEvent('click');
            await expect(tile(page, 'meadow')).toHaveAttribute('aria-pressed', 'true');
            await page.evaluate(() => new Promise((resolve) => window.requestAnimationFrame(() => window.requestAnimationFrame(resolve))));
            expect(await scrolled(page)).toBe(40);
        });
    }

    for (const [width, height, locale] of [[844, 390, 'uz'], [844, 390, 'ru'], [844, 390, 'en']]) {
        test(`shows both rows of the general tiles whole in the sideways card at ${width}x${height}, in ${locale}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await start(page);
            await page.evaluate((name) => window.i18n.selectLanguage(name), locale);
            await openBg(page);

            expect(await scrolled(page)).toBe(0);
            expect(await page.locator('.game-bg-lists').evaluate((node) => node.scrollHeight - node.clientHeight)).toBe(0);

            for (const id of [...SWATCHES.slice(0, 7), 'mix']) {
                expect(await wholeInList(page, id), id).toBe(true);
            }
        });
    }

    const at = async (locator) => {
        const box = await locator.boundingBox();

        return [box.x + box.width / 2, box.y + box.height / 2];
    };
    const scores = async (page) => [await page.locator('#leftScore').textContent(), await page.locator('#rightScore').textContent()];

    test('takes a double tap on the row as one, leaving the motion choice alone', async ({ page }) => {
        await start(page);
        await openPanel(page);
        const [x, y] = await at(page.locator(ROW));

        await page.touchscreen.tap(x, y);
        await page.waitForTimeout(150);
        await page.touchscreen.tap(x, y);

        await expect(page.locator('#gameBgPage')).toBeVisible();
        await expect(page.locator(MOTION)).toHaveAttribute('aria-checked', 'true');
        expect(await page.evaluate(() => localStorage.getItem('edugames:game:background-motion'))).toBeNull();
        await expect(page.locator(SHIELD)).toHaveCount(0);
    });

    for (const [width, height] of [[1366, 768], [1920, 1080]]) {
        test(`answers for nobody on a double tap on Back, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await start(page);
            await openBg(page);
            const [x, y] = await at(page.locator(BACK));
            await page.evaluate(() => {
                window.__pressed = [];
                document.addEventListener('touchend', (event) => window.__pressed.push(event.target.closest?.('.quiz-btn') ? 'answer' : 'other'), true);
            });

            await page.touchscreen.tap(x, y);
            await page.waitForTimeout(150);
            await page.touchscreen.tap(x, y);
            await page.waitForTimeout(500);

            expect(await page.evaluate(() => window.__pressed)).not.toContain('answer');
            expect(await scores(page)).toEqual(['0', '0']);
            await expect(page.locator(PANEL)).toBeVisible();
            await expect(page.locator(ROW)).toBeVisible();
        });
    }

    test('lets the other team answer outside the card while the shield stands', async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await start(page);
        await openBg(page);
        const answer = page.locator('#rightQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] });
        const [x, y] = await at(answer);
        await page.evaluate(() => document.addEventListener('touchstart', () => {
            window.__shields = document.querySelectorAll('[data-settings-shield]').length;
        }, true));

        await page.locator(BACK).tap();
        await page.touchscreen.tap(x, y);

        expect(await page.evaluate(() => window.__shields)).toBe(1);
        await expect(page.locator('#rightScore')).toHaveText('1');
        await expect(page.locator(PANEL)).toBeVisible();
    });

    test('opens and leaves the page once for a held Enter or Space, and raises no shield for the keyboard', async ({ page }) => {
        await start(page);
        await openPanel(page);

        for (const key of ['Enter', 'Space']) {
            await page.locator(ROW).focus();
            await page.keyboard.down(key);
            await page.keyboard.down(key);
            await page.keyboard.up(key);
            expect(await page.locator(SHIELD).count()).toBe(0);
            await expect(page.locator(BACK)).toBeFocused();
            await expect(page.locator('#gameBgPage')).toBeVisible();

            await page.keyboard.down(key);
            await page.keyboard.down(key);
            await page.keyboard.up(key);
            await expect(page.locator(ROW)).toBeVisible();
            await expect(page.locator('#gameBgPage')).toBeHidden();
        }
    });

    const holdDown = async (page, key, locator) => {
        await locator.focus();
        await page.keyboard.down(key);
        await page.keyboard.down(key);
        await page.keyboard.up(key);
    };

    test('keeps the card closed for a held Enter on the close button of the page', async ({ page }) => {
        await start(page);
        await openBg(page);

        await holdDown(page, 'Enter', page.locator('#gameBgPage [data-settings-close]'));

        await expect(page.locator('#viewSettingsBtn')).toBeFocused();
        await expect(page.locator('#viewSettingsBtn')).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator(PANEL)).toBeHidden();
    });

    test('opens the card once for a held Enter on the gear', async ({ page }) => {
        await start(page);

        await holdDown(page, 'Enter', page.locator('#viewSettingsBtn'));

        await expect(page.locator('#viewSettingsBtn')).toHaveAttribute('aria-expanded', 'true');
        await expect(page.locator(PANEL)).toBeVisible();
    });

    test('changes the ground once for a held Enter on the mixed tile', async ({ page }) => {
        await start(page);
        await openBg(page);
        await page.evaluate(() => {
            window.__grounds = 0;
            new MutationObserver((records) => { window.__grounds += records.length; })
                .observe(document.documentElement, { attributeFilter: ['data-game-bg'] });
        });
        await tile(page, 'mix').focus();

        for (let repeat = 0; repeat < 4; repeat += 1) {
            await page.keyboard.down('Enter');
        }

        await page.keyboard.up('Enter');

        expect(await page.evaluate(() => window.__grounds)).toBe(1);
    });

    test('holds the shield for 400 ms and no longer', async ({ page }) => {
        await start(page);
        await openPanel(page);
        await page.evaluate(() => {
            window.__shield = {};
            new MutationObserver((records) => records.forEach((record) => {
                for (const [nodes, name] of [[record.addedNodes, 'up'], [record.removedNodes, 'down']]) {
                    if ([...nodes].some((node) => node.hasAttribute?.('data-settings-shield'))) {
                        window.__shield[name] = performance.now();
                    }
                }
            })).observe(document.documentElement, { childList: true, subtree: true });
        });

        await page.locator(ROW).tap();
        await page.waitForFunction(() => window.__shield.down);
        const stood = await page.evaluate(() => window.__shield.down - window.__shield.up);

        expect(stood).toBeGreaterThanOrEqual(390);
        expect(stood).toBeLessThanOrEqual(600);
    });

    test('says the ground that stands after a press on the mixed tile, and names the switch by its label', async ({ page }) => {
        await start(page);
        await openBg(page);
        const status = page.locator('#gameBgPage [role="status"]');
        const motion = page.locator(MOTION);

        await expect(status).toHaveText('');

        for (let press = 0; press < 2; press += 1) {
            await tile(page, 'mix').tap();
            const id = await page.locator('html').getAttribute('data-game-bg');
            await expect(status).toHaveText(WORDS.uz.options[id]);
        }

        await choose(page, 'plain');
        await expect(status).toHaveText('');
        await expect(motion).toHaveAccessibleName(WORDS.uz.motion);
        await expect(motion).toHaveAccessibleDescription(WORDS.uz.motionNone);
    });

    test('shows the movement off with the still note while more contrast is asked, and follows the setting', async ({ page }) => {
        await start(page);
        await openBg(page);
        const motion = page.locator(MOTION);

        await expect(motion).toHaveAttribute('aria-checked', 'true');

        await page.emulateMedia({ contrast: 'more' });
        await expect(motion).toHaveAttribute('aria-checked', 'false');
        await expect(motion).toHaveAttribute('aria-disabled', 'true');
        await expect(page.locator('[data-game-bg-still-note]')).toBeVisible();

        await page.emulateMedia({ contrast: 'no-preference' });
        await expect(motion).toHaveAttribute('aria-checked', 'true');
        await expect(motion).not.toHaveAttribute('aria-disabled', 'true');
        await expect(page.locator('[data-game-bg-still-note]')).toBeHidden();
    });

    const cutNames = (page) => page.locator(`${PANEL} .game-bg-swatches:not([inert]) .game-bg-swatch__label, ${PANEL} .game-bg-tab`)
        .evaluateAll((nodes) => nodes.filter((node) => node.scrollWidth > node.clientWidth + 1 || node.scrollHeight > node.clientHeight + 2).map((node) => node.textContent.trim()));

    for (const [width, height] of [[512, 384], [455, 256], [320, 256]]) {
        test(`scrolls the whole page in a low window, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await openGame(page, { game: 'true-false', locale: 'de', size: [width, height] });
            await page.locator('#viewSettingsBtn').click();
            await page.locator(ROW).click();
            await lifted(page);
            const panel = page.locator('.view-controls--card .view-controls-panel');

            expect(await panel.evaluate((node) => node.scrollHeight > node.clientHeight + 1)).toBe(true);
            expect(await page.locator('.game-bg-lists').evaluate((node) => node.scrollHeight - node.clientHeight)).toBeLessThanOrEqual(1);

            for (const group of ['general', 'national']) {
                await tab(page, group).click();
                expect(await cutNames(page)).toEqual([]);
                const missed = await panel.evaluate((node) => [...node.querySelectorAll('#gameBgPage button')]
                    .filter((button) => button.checkVisibility({ visibilityProperty: true }))
                    .filter((button) => {
                        button.scrollIntoView({ block: 'nearest' });
                        const box = button.getBoundingClientRect();

                        return ! button.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2))
                            || box.top < node.getBoundingClientRect().top - 1 || box.bottom > node.getBoundingClientRect().bottom + 1;
                    })
                    .map((button) => button.dataset.gameBgValue ?? button.dataset.gameBgGroup ?? button.className));
                expect(missed, group).toEqual([]);
            }
        });
    }

    for (const width of [320, 360, 390, 479, 480, 520, 599]) {
        test(`cuts no German name in the card at ${width}`, async ({ page }) => {
            await page.setViewportSize({ width, height: 844 });
            await start(page);
            await page.evaluate(() => window.i18n.selectLanguage('de'));
            await openBg(page);

            for (const group of ['general', 'national']) {
                await tab(page, group).tap();
                expect(await cutNames(page)).toEqual([]);
            }
        });
    }

    for (const [width, shown] of [[360, { uz: true, ru: true, en: false, de: false }], [390, { uz: true, ru: true, en: true, de: true }]]) {
        test(`keeps the small picture of the row where there is room, at ${width}`, async ({ page }) => {
            await page.setViewportSize({ width, height: 844 });
            await start(page);
            await openPanel(page);

            for (const [locale, seen] of Object.entries(shown)) {
                await page.evaluate((name) => window.i18n.selectLanguage(name), locale);

                if (! await page.locator('#viewControls').evaluate((node) => node.classList.contains('is-open'))) {
                    await openPanel(page);
                }

                await expect(page.locator('[data-game-bg-mini]'), locale).toBeVisible({ visible: seen });
            }
        });
    }

    for (const locale of ['uz', 'ru', 'en', 'es']) {
        test(`shows the eight general tiles whole on a 360x740 phone, in ${locale}`, async ({ page }) => {
            await page.setViewportSize({ width: 360, height: 740 });
            await start(page);
            await page.evaluate((name) => window.i18n.selectLanguage(name), locale);
            await openBg(page);

            for (const id of [...SWATCHES.slice(0, 7), 'mix']) {
                expect(await wholeInList(page, id), id).toBe(true);
            }
        });
    }

    test('keeps the white tile for the plain ground alone, and raises the chosen tab in the dark', async ({ page }) => {
        await start(page);
        await openBg(page);
        const behind = (id) => tile(page, id).locator('.game-bg-swatch__preview').evaluate((node) => getComputedStyle(node).backgroundColor);
        const fill = (locator) => locator.evaluate((node) => getComputedStyle(node).backgroundColor);

        expect([await behind('meadow'), await behind('plain')]).toEqual(['rgb(242, 244, 247)', 'rgb(255, 255, 255)']);
        await page.locator('html').evaluate((node) => node.classList.add('dark'));
        expect([await behind('meadow'), await behind('plain')]).toEqual(['rgb(52, 64, 84)', 'rgb(11, 18, 32)']);
        await expect.poll(async () => [await fill(page.locator('.game-bg-tabs')), await fill(tab(page, 'general'))])
            .toEqual(['rgb(16, 24, 40)', 'rgb(52, 64, 84)']);
    });

    for (const locale of ['ru', 'en', 'es']) {
        test(`needs no scrolling for the general tiles at 667x375 in true or false, in ${locale}`, async ({ page }) => {
            await page.setViewportSize({ width: 667, height: 375 });
            await openGame(page, { game: 'true-false', locale, size: [667, 375] });
            await page.locator('#viewSettingsBtn').tap();
            await page.locator(ROW).tap();
            await lifted(page);

            expect(await page.locator('.game-bg-lists').evaluate((node) => node.scrollHeight - node.clientHeight)).toBe(0);
        });
    }

    test('changes the tabs in a browser that does not know inert', async ({ page }) => {
        await page.addInitScript(() => { delete HTMLElement.prototype.inert; });
        await start(page);
        await openBg(page);

        for (const [shown, away] of [['national', 'general'], ['general', 'national']]) {
            await tab(page, shown).tap();
            await expect(page.locator(`[data-game-bg-list="${shown}"]`)).toBeVisible();
            await expect(page.locator(`[data-game-bg-list="${away}"]`)).toBeHidden();
        }
    });

    for (const [width, height] of [[390, 844], [1366, 768]]) {
        test(`names a long German ground whole in its row, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await start(page);
            await page.evaluate(() => window.i18n.selectLanguage('de'));
            await openPanel(page);
            const name = page.locator('[data-game-bg-name]');

            await expect(name).toHaveText('Grüne Wiese');
            expect(await name.evaluate((node) => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(0);
            const mini = await page.locator('[data-game-bg-mini]').boundingBox();
            const value = await name.boundingBox();
            expect([mini.width, mini.height]).toEqual([44, 30]);
            expect(mini.x - value.x - value.width).toBeCloseTo(8, 0);
        });
    }

    test('opens a stored removed background as meadow and ignores an unknown one in the address', async ({ page }) => {
        await page.addInitScript(() => localStorage.setItem('edugames:game:background', 'sky'));
        await start(page);
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'meadow');

        await page.addInitScript(() => localStorage.setItem('edugames:game:background', 'classroom'));
        await offerMusic(page);
        await openRound(page);
        await page.evaluate(() => history.replaceState(null, '', '?bg=nonsense'));
        await addBackgrounds(page);
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'classroom');
        expect(await page.evaluate(() => localStorage.getItem('edugames:game:background'))).toBe('classroom');
    });

    test('never stands open together with the language menu', async ({ page }) => {
        await start(page);
        await openPanel(page);
        const language = page.locator('#langToggle');

        await language.tap();
        await expect(language).toHaveAttribute('aria-expanded', 'true');
        await expect(page.locator(PANEL)).toBeHidden();

        await openPanel(page);
        await expect(language).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator(PANEL)).toBeVisible();
    });

    test('mutes on the first tap and keeps the steppers', async ({ page }) => {
        await start(page);
        await openPanel(page);

        await page.locator('#audioToggleBtn').tap();
        await expect(page.locator('#audioToggleBtn')).toHaveAttribute('data-audio-state', 'off');
        await expect(page.locator('#volumeLabel')).toHaveText('0%');
        await expect(page.locator('#audioToggleBtn')).toHaveCSS('background-color', 'rgb(254, 228, 226)');
        await expect(page.locator('#audioToggleBtn .audio-icon--off')).toBeVisible();

        await page.waitForTimeout(3_000);
        await page.locator('#volumeUpBtn').tap();
        await page.locator('#volumeUpBtn').tap();
        await expect(page.locator('#volumeLabel')).toHaveText('100%');

        const before = await page.locator('#zoomLabel').textContent();
        await page.locator('#zoomOutBtn').tap();
        await expect(page.locator('#zoomLabel')).not.toHaveText(before);
    });

    test('gives the focus back to the gear on Escape and on the close button, and closes on a tap outside', async ({ page }) => {
        await start(page);

        for (const close of [() => page.keyboard.press('Escape'), () => page.locator('#settingsCloseBtn').tap()]) {
            await openPanel(page);
            await page.locator('#zoomOutBtn').focus();
            await close();
            await expect(page.locator(PANEL)).toBeHidden();
            await expect(page.locator('#viewSettingsBtn')).toBeFocused();
        }

        await openPanel(page);
        await page.locator('.timer-display').tap();
        await expect(page.locator(PANEL)).toBeHidden();
    });

    for (const [width, height] of [[320, 568], [390, 844], [844, 390], [1440, 900]]) {
        test(`opens the music list on the card's own place and returns the focus to its row, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await start(page);
            await openPanel(page);
            const list = page.locator('.tug-audio-drawer__panel');

            for (const close of [
                () => page.locator('.tug-audio-drawer__close').tap(),
                () => page.keyboard.press('Escape'),
            ]) {
                await page.locator('.tug-audio-trigger').tap();
                await expect(page.locator('.tug-audio-drawer')).toBeVisible();

                const card = await page.locator(PANEL).boundingBox();
                const box = await list.boundingBox();
                expect(box.x).toBeCloseTo(card.x, 0);
                expect(box.width).toBeCloseTo(card.width, 0);
                expect(box.y + box.height).toBeCloseTo(card.y + card.height, 0);
                expect(box.y).toBeGreaterThanOrEqual(0);
                await expect(list).toHaveCSS('border-radius', '20px');
                await expect(page.locator('.tug-audio-card__title')).toHaveCSS('font-size', '16px');

                const small = await list.locator('button').evaluateAll((nodes) => nodes
                    .map((node) => node.getBoundingClientRect())
                    .filter((rect) => rect.width < 43.5 || rect.height < 43.5).length);
                expect(small).toBe(0);

                await page.locator('[data-audio-select]').tap();
                await close();
                await expect(page.locator('.tug-audio-drawer')).toBeHidden();
                await expect(page.locator(PANEL)).toBeVisible();
                await expect(page.locator('.tug-audio-trigger')).toBeFocused();
            }
        });
    }

    test('gives the music row the whole width where there is no fullscreen to offer', async ({ page }) => {
        await page.setViewportSize({ width: 844, height: 390 });
        await page.addInitScript(() => Object.defineProperty(document, 'fullscreenEnabled', { configurable: true, get: () => false }));
        await start(page);
        await openPanel(page);

        await expect(page.locator('#fullscreenBtn')).toBeHidden();
        const row = await page.locator('#musicControlsGroup').boundingBox();
        const full = await page.locator('.view-group--background').boundingBox();
        expect(row.x).toBeCloseTo(full.x, 0);
        expect(row.width).toBeCloseTo(full.width, 0);
    });

    for (const [width, height] of [[1440, 900], [844, 390]]) {
        test(`stays open while the other team answers, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await start(page);
            await openPanel(page);
            const lower = await page.locator('#volumeDownBtn').boundingBox();
            const press = () => page.touchscreen.tap(lower.x + lower.width / 2, lower.y + lower.height / 2);
            const volume = async () => parseInt(await page.locator('#volumeLabel').textContent(), 10);
            const loud = await volume();

            await press();
            const once = await volume();
            expect(once).toBeLessThan(loud);

            const spot = await page.locator('#rightQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] }).evaluate((node) => {
                const box = node.getBoundingClientRect();

                for (let x = box.right - 4; x > box.left; x -= 4) {
                    const y = box.top + box.height / 2;

                    if (node.contains(document.elementFromPoint(x, y))) {
                        return { x, y };
                    }
                }

                return null;
            });
            expect(spot, 'the other team reaches an answer beside the card').not.toBeNull();
            await page.touchscreen.tap(spot.x, spot.y);
            await expect(page.locator('#rightScore')).toHaveText('1');
            await expect(page.locator(PANEL)).toBeVisible();

            await press();
            expect(await volume()).toBeLessThan(once);
            await expect(page.locator(PANEL)).toBeVisible();
            await expect(page.locator('#rightScore')).toHaveText('1');
            await expect(page.locator('#leftScore')).toHaveText('0');
        });
    }

    test('reads the fullscreen row as a switch that follows the state', async ({ page }) => {
        await start(page);
        await openPanel(page);
        const row = page.locator('#fullscreenBtn');
        await expect(row).toHaveRole('switch');

        for (const [element, checked] of [[true, 'true'], [false, 'false']]) {
            await page.evaluate((on) => {
                Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => (on ? document.documentElement : null) });
                document.dispatchEvent(new Event('fullscreenchange'));
            }, element);
            await expect(row).toHaveAttribute('aria-checked', checked);
        }
    });

    for (const [name, options, selector] of [
        ['a quiz option', {}, '#leftQuizKeypad .quiz-btn'],
        ['a key of the maths keypad', { mode: 'math', operation: '+' }, '#leftMathKeypad .key-btn'],
    ]) {
        for (const motion of ['no-preference', 'reduce']) {
            test(`answers a tap, a click and Enter on ${name} with ${motion === 'reduce' ? 'no movement for less motion' : 'one movement each'}`, async ({ page }) => {
                await page.emulateMedia({ reducedMotion: motion });
                await openRound(page, options);
                const button = page.locator(selector).first();
                await page.evaluate(() => {
                    const animate = Element.prototype.animate;
                    window.__animated = 0;
                    Element.prototype.animate = function (...args) {
                        window.__animated += this.matches('.quiz-btn, .key-btn') ? 1 : 0;

                        return animate.apply(this, args);
                    };
                });
                let expected = 0;

                for (const press of [
                    () => button.tap(),
                    () => button.click(),
                    async () => {
                        await button.focus();
                        await page.keyboard.press('Enter');
                    },
                ]) {
                    await expect(button).toBeEnabled();
                    await press();
                    expected += motion === 'reduce' ? 0 : 1;
                    await page.waitForTimeout(1_500);
                    expect(await page.evaluate(() => window.__animated)).toBe(expected);
                }
            });
        }
    }

    test('counts a tap 2px inside the left edge of an answer', async ({ page }) => {
        await openRound(page);
        const box = await page.locator('#leftQuizKeypad .quiz-btn', { hasText: QUIZ.uz[1][0] }).boundingBox();

        const touch = await page.context().newCDPSession(page);
        const at = { x: box.x + 2, y: box.y + box.height / 2 };
        await touch.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [at] });
        await page.waitForTimeout(70);
        await touch.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });

        await expect(page.locator('#leftScore')).toHaveText('1');
    });
});

test.describe('the picker words after the language button', () => {
    test.beforeAll(() => {
        test.setTimeout(150_000);
        gamePages();
    });

    for (const [board, edit] of [['a set made by a user', (html) => html], ['the maths board', (html) => html.replace('mode: "quiz"', 'mode: "math"').replace('data-game-mode="quiz"', 'data-game-mode="math"')]]) {
        test(`are all in the new language on ${board}`, async ({ page }) => {
            const { errors } = await openGame(page, { game: 'tug-of-war', size: [1366, 768], edit });
            const words = WORDS.ru;
            const page_ = page.locator('#gameBgPage');

            await page.locator('#langToggle').click();
            await page.locator('.lang-btn[data-lang="ru"]').click();
            await page.locator('#viewSettingsBtn').dispatchEvent('click');
            await expect(page.locator('[data-game-bg-name]')).toHaveText(words.options.meadow);
            await expect(page.locator('.view-group--background')).toHaveAttribute('aria-label', words.title);
            await page.locator(ROW).dispatchEvent('click');

            await expect(page.locator('#gameBgPageTitle')).toHaveText(words.title);
            await expect(page.locator('.game-bg-tabs')).toHaveAttribute('aria-label', words.title);
            await expect(page.locator('.game-bg-tab')).toHaveText([words.groups.general, words.groups.national]);

            for (const [selector, word] of [[BACK, words.back], ['[data-settings-close]', words.close]]) {
                await expect(page_.locator(selector)).toHaveAttribute('aria-label', word);
                await expect(page_.locator(selector)).toHaveAttribute('title', word);
            }

            for (const [id, word] of Object.entries(words.options)) {
                await expect(tile(page, id)).toHaveAttribute('title', word);
                await expect(tile(page, id).locator('.game-bg-swatch__label')).toHaveText(word);
            }

            await expect(page.locator(`${MOTION} .game-settings__label`)).toHaveText(words.motion);
            await expect(page.locator('[data-game-bg-motion-note]')).toHaveText(words.motionSystem);
            await expect(page.locator('[data-game-bg-still-note]')).toHaveText(words.motionNone);
            await tile(page, 'mix').dispatchEvent('click');
            await expect(page.locator('[data-game-bg-name]')).toHaveText(words.options.mix);
            expect(errors).toEqual([]);
        });
    }
});
