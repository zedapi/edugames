import { expect, test } from '@playwright/test';
import { read } from './support/play-page.mjs';
import { QUIZ, openPage, openRound } from './support/tug-round.mjs';

const LOCALES = ['uz', 'ru', 'en', 'de', 'es'];
const TITLES = { uz: 'Sozlamalar', ru: 'Настройки', en: 'Settings', de: 'Einstellungen', es: 'Ajustes' };
const SWATCHES = ['plain', 'classroom', 'meadow', 'ocean', 'space', 'forest', 'tulips', 'samarkand', 'courtyard', 'khiva', 'peacock', 'steppe', 'canyon', 'tea'];
const MOTION = '[data-game-bg-motion-switch]';
const PANEL = '#viewControlsPanel';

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

    if (width > 320 && height >= 340 && card.scrolls) {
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
            await expect(page.locator(`${PANEL} button:visible`)).toHaveCount(9 + SWATCHES.length);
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
            expect(boxes).toHaveLength(SWATCHES.length);
            expect(boxes.filter((box) => box.top === boxes[0].top)).toHaveLength(columns);
            const second = boxes.slice(7);
            expect(second.filter((box) => box.top === second[0].top)).toHaveLength(columns);
            expect(boxes[1].left - boxes[0].right).toBeGreaterThanOrEqual(width >= 390 && width < 402 ? 3.9 : 5.9);
            const head = await page.locator('.game-settings__tile--ground, #backgroundRowLabel')
                .evaluateAll((nodes) => Math.max(...nodes.map((node) => node.getBoundingClientRect().bottom)));
            const heading = await page.locator('#gameBgGroup-general').boundingBox();
            expect(heading.y - head).toBeCloseTo(10, 0);
            expect(boxes[0].top - heading.y - heading.height).toBeCloseTo(6, 0);
        });
    }

    test('starts every name on one line', async ({ page }) => {
        await start(page);
        await openPanel(page);

        const lefts = await page.locator(`${PANEL} .game-settings__label, ${PANEL} .tug-audio-trigger__text strong`)
            .evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().left)));
        expect(lefts).toHaveLength(6);
        expect(new Set(lefts).size).toBe(1);
        expect(await page.locator('#audioControlsGroup').evaluate((row) => row.firstElementChild.id)).toBe('audioToggleBtn');
    });

    for (const [width, height, lines] of [[320, 568, 1], [660, 360, 2]]) {
        test(`stands the mute button before its stepper where the tiles go, at ${width}x${height}`, async ({ page }) => {
            await page.setViewportSize({ width, height });
            await start(page);
            await openPanel(page);

            const lefts = await page.locator(`${PANEL} .game-settings__label, ${PANEL} .tug-audio-trigger__text strong`)
                .evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().left)));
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
        await openPanel(page);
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
        await openPanel(page);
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

        for (const id of ['plain', 'classroom']) {
            await page.locator(`[data-game-bg-value="${id}"]`).tap();
            await expect(motion).toBeHidden();
        }

        await page.locator('[data-game-bg-value="tea"]').tap();
        await expect(motion).toBeVisible();
        await expect(page.locator('[data-game-bg-motion-note]')).toBeHidden();
    });

    test('follows the system setting for reduced motion', async ({ page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await start(page);
        await openPanel(page);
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
        await openPanel(page);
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
