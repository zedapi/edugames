import { expect, test } from '@playwright/test';
import { read } from './support/play-page.mjs';
import { openPage, openRound } from './support/tug-round.mjs';

const LOCALES = ['uz', 'ru', 'en', 'de', 'es'];
const TITLES = { uz: 'Sozlamalar', ru: 'Настройки', en: 'Settings', de: 'Einstellungen', es: 'Ajustes' };
const SWATCHES = ['plain', 'classroom', 'sky', 'mint', 'sunrise', 'lavender', 'slate'];
const PANEL = '#viewControlsPanel';

const PARTIAL_STYLE = read('resources/views/partials/game-background.blade.php')
    .match(/<style nonce[^>]*>([\s\S]*?)<\/style>/)[1]
    .replace(/@foreach[\s\S]*?@endforeach/, '');

const backgroundName = (locale, id) => read(`lang/${locale}/game_background.php`).match(new RegExp(`'${id}'\\s*=>\\s*'([^']*)'`))[1];

const offerMusic = (page) => page.addInitScript(() => Object.defineProperty(window, '__TUG_AUDIO_PANEL__', {
    get: () => ({ audios: [{ id: 'calm', src: '/true.mp3', label: 'A very long name of a calm background track' }] }),
    set: () => {},
}));

const addBackgrounds = (page) => page.evaluate(({ css, swatches }) => {
    const style = document.createElement('style');
    style.textContent = css;
    document.head.append(style);

    document.querySelector('.view-group--background').insertAdjacentHTML('beforeend', `
        <div class="game-bg-picker game-bg-picker--up game-bg-picker--inline" data-game-bg-picker>
            <div data-game-bg-panel><div class="game-bg-swatches" role="group">${swatches.map(({ id, name }, index) => `
                <button type="button" class="game-bg-swatch${index ? '' : ' is-selected'}" data-game-bg-value="${id}" title="${name}">
                    <span class="game-bg-swatch__preview"></span>
                    <span class="game-bg-swatch__label">${name}</span>
                    <span class="game-bg-swatch__check"><svg viewBox="0 0 24 24"></svg></span>
                </button>`).join('')}
            </div></div>
        </div>`);
}, { css: PARTIAL_STYLE, swatches: SWATCHES.map((id) => ({ id, name: backgroundName('uz', id) })) });

async function start(page, options = {}, open = openRound) {
    await offerMusic(page);
    await open(page, options);
    await addBackgrounds(page);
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

    if (height >= 340 && card.scrolls) {
        found.push({ scrolls: true });
    }

    return found.concat(await page.locator(PANEL).evaluate((panel) => {
        const out = [];

        for (const label of panel.querySelectorAll('.game-settings__title, .game-settings__label, .tug-audio-trigger__text strong')) {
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
            if (! control.getClientRects().length) {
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

        return out;
    }));
}

for (const [width, height] of [[320, 568], [360, 740], [390, 844], [568, 320], [640, 360], [667, 375], [680, 360], [740, 360], [844, 390], [1366, 768], [1920, 1080]]) {
    test.describe(`${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: width < 1000 });

        test('every setting is named on one line and can be pressed in five languages', async ({ page }) => {
            await start(page);
            await openPanel(page);
            await expect(page.locator(`${PANEL} button:visible`)).toHaveCount(8 + SWATCHES.length);
            await expect(page.locator('.tug-audio-trigger__text small')).toBeVisible();

            for (const locale of LOCALES) {
                await page.evaluate((name) => window.i18n.selectLanguage(name), locale);
                await expect(page.locator('#settingsPanelTitle')).toHaveText(TITLES[locale]);

                if (! await page.locator('#viewControls').evaluate((node) => node.classList.contains('is-open'))) {
                    await openPanel(page);
                }

                expect(await faults(page, width, height), locale).toEqual([]);
            }
        });

        test('stands whole beside the setup window', async ({ page }) => {
            await start(page, {}, openPage);
            await openPanel(page);
            expect(await faults(page, width, height)).toEqual([]);
        });
    });
}

test.describe('the settings card on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    for (const [width, columns] of [[320, 4], [360, 4], [384, 4], [390, 7], [402, 7]]) {
        test(`lays the backgrounds ${columns} a row at ${width}, none under 44px, under their name`, async ({ page }) => {
            await page.setViewportSize({ width, height: 844 });
            await start(page);
            await openPanel(page);

            const boxes = await page.locator('.game-bg-swatch').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().toJSON()));
            expect(boxes.filter((box) => box.width < 44 || box.height < 44)).toEqual([]);
            expect(boxes.filter((box) => box.top === boxes[0].top)).toHaveLength(columns);
            expect(boxes[1].left - boxes[0].right).toBeGreaterThanOrEqual(width >= 390 && width < 402 ? 3.9 : 5.9);
            const head = await page.locator('.game-settings__tile--ground, #backgroundRowLabel')
                .evaluateAll((nodes) => Math.max(...nodes.map((node) => node.getBoundingClientRect().bottom)));
            expect(boxes[0].top - head).toBeCloseTo(8, 0);
        });
    }

    test('starts every name on one line', async ({ page }) => {
        await start(page);
        await openPanel(page);

        const lefts = await page.locator(`${PANEL} .game-settings__label, ${PANEL} .tug-audio-trigger__text strong`)
            .evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().left)));
        expect(lefts).toHaveLength(5);
        expect(new Set(lefts).size).toBe(1);
        expect(await page.locator('#audioControlsGroup').evaluate((row) => row.firstElementChild.id)).toBe('audioToggleBtn');
    });

    for (const [name, options, selector] of [
        ['a quiz option', {}, '#leftQuizKeypad .quiz-btn'],
        ['a key of the maths keypad', { mode: 'math', operation: '+' }, '#leftMathKeypad .key-btn'],
    ]) {
        test(`starts one movement for one tap on ${name}`, async ({ page }) => {
            await openRound(page, options);
            const button = page.locator(selector).first();
            await button.evaluate((node) => {
                const animate = node.animate.bind(node);
                window.__animated = 0;
                node.animate = (...args) => {
                    window.__animated += 1;

                    return animate(...args);
                };
            });

            await button.tap();
            await page.waitForTimeout(300);
            expect(await page.evaluate(() => window.__animated)).toBe(1);
        });
    }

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

    test('keeps the card under the music drawer and returns the focus to its row', async ({ page }) => {
        await start(page);
        await openPanel(page);

        for (const close of [
            () => page.locator('.tug-audio-drawer__close').tap(),
            () => page.keyboard.press('Escape'),
        ]) {
            await page.locator('.tug-audio-trigger').tap();
            await expect(page.locator('.tug-audio-drawer')).toBeVisible();
            await page.locator('[data-audio-select]').tap();
            await close();
            await expect(page.locator('.tug-audio-drawer')).toBeHidden();
            await expect(page.locator(PANEL)).toBeVisible();
            await expect(page.locator('.tug-audio-trigger')).toBeFocused();
        }
    });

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
            test(`answers a press on ${name} with ${motion === 'reduce' ? 'no movement for less motion' : 'a movement'}`, async ({ page }) => {
                await page.emulateMedia({ reducedMotion: motion });
                await openRound(page, options);
                const button = page.locator(selector).first();

                const pressed = await button.evaluate((node) => {
                    node.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true }));

                    return node.getAnimations().filter((animation) => animation.constructor.name === 'Animation').length;
                });
                expect(pressed).toBe(motion === 'reduce' ? 0 : 1);

                await page.evaluate(() => {
                    const animate = Element.prototype.animate;
                    window.__animated = 0;
                    Element.prototype.animate = function (...args) {
                        window.__animated += 1;

                        return animate.apply(this, args);
                    };
                });
                await button.focus();
                await page.keyboard.press('Enter');
                expect(await page.evaluate(() => window.__animated)).toBe(motion === 'reduce' ? 0 : 1);
            });
        }
    }
});
