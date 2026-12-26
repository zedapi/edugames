import { expect, test } from '@playwright/test';
import { STAGES } from '../../resources/free-games/mental-arithmetic/stages.js';
import { openFreeGame } from './support/free-game-round.mjs';
import { gamePages, openGame } from './support/game-pages.mjs';
import { STATE, gateMarkup } from './support/guest-gate-markup.mjs';

const GAME = 'mental-arithmetic';
const STORE = `edugames:free-games:${GAME}`;
const OWN = { stage: null, method: 'individual', operation: 'addsub', law: 'mix', fiveFormulas: 'any', tenFormulas: 'any', numbers: 5, digits: 1, examples: 10, pause_ms: 1500 };
const STAGE = { ...OWN, stage: 4, law: 'five', numbers: 3, pause_ms: 3000 };
const IMPOSSIBLE = { ...OWN, operation: 'sub', law: 'ten' };
const PHONES = [[320, 568], [390, 844], [740, 360]];

const step = (page) => page.locator('[data-setup-step]:not([hidden])');
const at = (page, name) => expect(step(page)).toHaveAttribute('data-setup-step', name);
const input = (page, name, value) => page.locator(`input[name="${name}"][value="${value}"]`);
const settled = (page) => step(page).evaluate((node) => Promise.all(node.getAnimations().map((animation) => animation.finished)));
const choose = async (page, name, value) => {
    await settled(page);
    await page.locator('.setup-option', { has: input(page, name, value) }).click();
};
const next = (page) => page.locator('[data-setup-next]').click();
const stored = (page) => page.evaluate((store) => JSON.parse(localStorage.getItem(`${store}:settings`)), STORE);
const path = (page) => page.locator('[data-setup-item]:not([hidden])').evaluateAll((items) => items.map((item) => item.dataset.setupItem).join(' '));

const seed = (page, { settings = null, passed = null } = {}) => page.addInitScript(({ store, values }) => {
    Object.entries(values).filter(([, value]) => value).forEach(([key, value]) => localStorage.setItem(`${store}:${key}`, JSON.stringify(value)));
}, { store: STORE, values: { settings, stages: passed } });

const open = async (page, { settings, passed, ...options } = {}) => {
    await seed(page, { settings, passed });
    const opened = await openFreeGame(page, { game: GAME, ...options });
    await page.waitForFunction(() => document.getElementById('ma-settings').contains(document.elementFromPoint(innerWidth / 2, innerHeight / 2)));

    return opened;
};

const troubles = (page) => page.evaluate(() => {
    const shown = (node) => node && node.getClientRects().length > 0;
    const setup = document.getElementById('ma-settings');
    const pinned = [...setup.querySelectorAll('.setup-steps__foot :is(button, p)'), ...document.querySelectorAll('.view-controls button')].filter(shown);
    const boxes = pinned.map((node) => ({ name: node.id || node.className, box: node.getBoundingClientRect() }));
    const found = boxes.filter(({ box }) => box.left < 0 || box.right > innerWidth || box.bottom > innerHeight || box.top < 0).map(({ name }) => `${name} is off the screen`);

    boxes.forEach((one, index) => boxes.slice(index + 1).forEach((other) => {
        if (one.box.left < other.box.right && other.box.left < one.box.right && one.box.top < other.box.bottom && other.box.top < one.box.bottom) {
            found.push(`${one.name} lies on ${other.name}`);
        }
    }));

    pinned.filter((node) => node.matches('button')).forEach((node) => {
        const { left, top, width, height } = node.getBoundingClientRect();

        if (! node.contains(document.elementFromPoint(left + width / 2, top + height / 2))) {
            found.push(`${node.id || node.className} is covered`);
        }

        if (width < 44 || height < 44) {
            found.push(`${node.id || node.className} is small`);
        }
    });

    [...setup.querySelectorAll('.setup-option, .setup-steps__foot button')].filter(shown)
        .filter((node) => node.scrollWidth > node.clientWidth + 1).forEach((node) => found.push(`"${node.textContent.trim()}" is cut`));

    if (scrollX || scrollY) {
        found.push('the page moved');
    }

    return found;
});

const scrolls = (page) => page.locator('[data-setup-scroll]').evaluate((node) => node.scrollHeight - node.clientHeight > 1);

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('mental arithmetic setup: where it opens', () => {
    test('a first visit starts at the mode and reaches a stage in two presses', async ({ page }) => {
        const { errors } = await open(page);

        await at(page, 'mode');
        expect(await path(page)).toBe('mode exercise stage');
        await expect(page.locator('[data-setup-back]')).toBeHidden();
        await expect(page.locator('#ma-start-btn')).toBeHidden();
        await next(page);
        await at(page, 'exercise');
        await next(page);
        await at(page, 'stage');
        await expect(page.locator('#ma-start-btn')).toBeVisible();
        await expect(page.locator('#ma-start-summary')).toBeVisible();
        expect(await page.evaluate(() => scrollY), 'the page moved with the steps').toBe(0);
        expect(errors).toEqual([]);
    });

    const visits = [
        ['a stored stage', STAGE, 'mode exercise stage', 'stage', ['ma-stage', '4']],
        ['a class session', { ...STAGE, method: 'group' }, 'mode exercise stage', 'stage', ['ma-method', 'group']],
        ['own settings', OWN, 'mode exercise operations numbers pace', 'pace', ['ma-pause', '1500']],
        ['own settings of the time before the stages', { method: 'individual', operation: 'multiply', numbers: 5, digits: 2, examples: 20, pause_ms: 2000 }, 'mode exercise operations numbers pace', 'pace', ['ma-op', 'multiply']],
        ['values that no option offers', { ...OWN, numbers: 13, pause_ms: 700 }, 'mode exercise operations numbers pace', 'pace', ['ma-examples', '10']],
    ];

    for (const [name, settings, keys, last, [group, value]] of visits) {
        test(`${name} opens on its last step and stays as it was stored`, async ({ page }) => {
            await open(page, { settings });

            await at(page, last);
            expect(await path(page)).toBe(keys);
            await expect(input(page, group, value)).toBeChecked();
            await expect(page.locator('#ma-start-btn')).toBeEnabled();
            expect(await stored(page)).toEqual(settings);
        });
    }

    test('an impossible stored combination opens on the step that can repair it', async ({ page }) => {
        await open(page, { settings: IMPOSSIBLE });

        await at(page, 'numbers');
        await expect(page.locator('#ma-start-hint')).toBeVisible();
        await expect(page.locator('[data-setup-next]')).toBeDisabled();
        await choose(page, 'ma-digits', 2);
        await expect(page.locator('#ma-start-hint')).toBeHidden();
        await next(page);
        await at(page, 'pace');
        await expect(page.locator('#ma-start-btn')).toBeEnabled();
    });
});

test.describe('mental arithmetic setup: the way through', () => {
    test('the keyboard alone goes from the mode to the countdown', async ({ page }) => {
        await open(page);
        await page.locator('.setup-steps__press').first().focus();
        await page.keyboard.press('Tab');
        await expect(input(page, 'ma-method', 'individual')).toBeFocused();
        await page.keyboard.press('ArrowRight');
        await page.keyboard.press('Enter');
        await expect(input(page, 'ma-exercise', 'simple')).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(input(page, 'ma-exercise', 'five')).toBeChecked();
        await page.keyboard.press('Enter');
        await expect(input(page, 'ma-stage', '4')).toBeFocused();
        await page.keyboard.press('ArrowRight');
        await page.keyboard.press('Enter');
        await page.locator('#ma-countdown').waitFor();
        expect(await stored(page)).toMatchObject({ method: 'group', stage: 5 });
    });

    test('a done step can be pressed, a later one cannot, and the mode never loses the exercise', async ({ page }) => {
        await open(page, { settings: STAGE });
        const press = page.locator('.setup-steps__press:visible');

        await expect(press.nth(2)).toHaveAttribute('aria-current', 'step');
        await press.nth(0).click();
        await at(page, 'mode');
        await expect(press.nth(0)).toHaveAttribute('aria-current', 'step');
        await expect(press.nth(1)).toBeDisabled();
        await choose(page, 'ma-method', 'abacus');
        expect(await path(page)).toBe('mode abacus');
        await choose(page, 'ma-method', 'group');
        expect(await path(page)).toBe('mode exercise stage');
        await next(page);
        await expect(input(page, 'ma-exercise', 'five')).toBeChecked();
        await next(page);
        await expect(input(page, 'ma-stage', '4')).toBeChecked();
        await page.locator('[data-setup-back]').click();
        await at(page, 'exercise');
        expect(await stored(page)).toMatchObject({ method: 'group', stage: 4 });
    });

    test('own settings show only the rows that apply and come back after a look at a stage', async ({ page }) => {
        await open(page, { settings: { ...OWN, tenFormulas: [2, 5] } });
        const press = page.locator('.setup-steps__press:visible');

        await press.nth(2).click();
        await expect(page.locator('#ma-five-field')).toBeVisible();
        await expect(input(page, 'ma-ten', 5)).toBeChecked();
        await choose(page, 'ma-law', 'ten');
        await expect(page.locator('#ma-five-field')).toBeHidden();
        await choose(page, 'ma-op', 'divide');
        await expect(page.locator('#ma-law-section')).toBeHidden();
        await next(page);
        await expect(page.locator('#ma-numbers-section')).toBeHidden();
        await expect(page.locator('.setup-option', { has: input(page, 'ma-digits', 3) })).toBeHidden();
        const before = await stored(page);

        await press.nth(1).click();
        await choose(page, 'ma-exercise', 'mix');
        expect(await path(page)).toBe('mode exercise stage');
        await choose(page, 'ma-exercise', 'custom');
        expect(await path(page)).toBe('mode exercise operations numbers pace');
        expect(await stored(page)).toEqual(before);
    });

    test('the stages come from the ladder, the passed ones are marked and the next one is offered', async ({ page }) => {
        const passed = [1, 2, 3, 7];
        await open(page, { settings: STAGE, passed, locale: 'en' });
        await page.locator('.setup-steps__press:visible').nth(1).click();
        await expect(page.locator('[data-ma-passed].is-complete')).toHaveCount(1);
        const seconds = (ms) => `${ms / 1000}\u00a0s`;
        await expect(page.locator('.setup-option', { has: input(page, 'ma-pause', 1500) })).toHaveText(seconds(1500));

        for (const law of ['five', 'ten', 'mix', 'simple']) {
            const stages = STAGES.filter((stage) => stage.law === law);
            await choose(page, 'ma-exercise', law);
            await next(page);
            const cards = await page.locator('.ma-stage-opt').evaluateAll((nodes) => nodes.map((node) => ({
                id: Number(node.querySelector('input').value),
                text: node.innerText,
                passed: node.querySelector('[data-ma-stage="done"]').getClientRects().length > 0,
            })));

            expect(cards.map(({ id }) => id)).toEqual(stages.map(({ id }) => id));
            stages.forEach((stage, index) => {
                expect(cards[index].text).toContain(`${stage.numbers} numbers`);
                expect(cards[index].text).toContain(seconds(stage.pause_ms));
                expect(cards[index].passed, `stage ${stage.id}`).toBe(passed.includes(stage.id));
            });
            await expect(input(page, 'ma-stage', { five: 4, ten: 8, mix: 10, simple: 1 }[law])).toBeChecked();
            await page.locator('[data-setup-back]').click();
        }
    });

    test('the abacus opens with its own button, and the cross leads back to it', async ({ page }) => {
        await open(page, { settings: STAGE });
        await page.locator('.setup-steps__press:visible').first().click();
        await choose(page, 'ma-method', 'abacus');
        await expect(page.locator('#ma-start-btn')).toBeHidden();
        await page.locator('#ma-abacus-open').click();
        await expect(page.locator('#ma-abacus-panel')).toBeVisible();
        expect(await stored(page)).toMatchObject(STAGE);
        await expect(page.locator('#ma-settings')).toBeHidden();
        await expect(page.locator('#ma-back-abort')).toHaveAccessibleName('Sozlamalarga qaytish');
        await page.locator('#ma-back-abort').click();
        await expect(page.locator('#ma-abacus-panel')).toBeHidden();
        await at(page, 'mode');
        await expect(input(page, 'ma-method', 'abacus')).toBeChecked();
        await expect(page.locator('#ma-abacus-open')).toBeFocused();
    });
});

test.describe('mental arithmetic setup: the start', () => {
    test('a player without a name is asked for it on the start button', async ({ page }) => {
        await seed(page, { settings: STAGE });
        await openGame(page, { game: GAME, answer: { '/rounds': { ok: true, round_token: 'round' }, '/bad-words': [], '/rankings': { ok: true, rankings: [] }, '/analytics': { ok: true } } });

        await page.locator('#ma-start-btn').click();
        await expect(page.locator('#name-modal')).toBeVisible();
        await expect(page.locator('#ma-settings')).toBeVisible();
        await page.locator('#player-name').fill('Harness Player');
        await page.locator('#name-modal-save-btn').click();
        await page.locator('#ma-countdown').waitFor();
    });

    test('a page scrolled to the text shows the next screen from its top', async ({ page }) => {
        await open(page, { settings: STAGE });
        const top = () => page.evaluate(() => scrollY);
        const press = (selector) => page.evaluate((target) => {
            scrollTo(0, 150);
            document.querySelector(target).click();
        }, selector);

        await press('#ma-start-btn');
        await expect(page.locator('#ma-countdown')).toBeVisible();
        await expect.poll(top).toBe(0);
        await press('#ma-back-abort');
        await at(page, 'stage');
        await expect.poll(top).toBe(0);
    });

    test('a used-up guest limit keeps the last step, holds the start and calls the sign-up window', async ({ page }) => {
        await page.addInitScript(() => {
            const native = Element.prototype.requestFullscreen;
            window.__arrived = 0;
            document.addEventListener('fullscreenchange', () => {
                window.__arrived += document.fullscreenElement ? 1 : 0;
            });
            Element.prototype.requestFullscreen = function () {
                const refused = () => ! document.querySelector('[data-guest-gate]').hidden;

                return new Promise((resolve, reject) => {
                    const wait = () => (refused() ? native.call(this).then(resolve, reject) : requestAnimationFrame(wait));
                    wait();
                });
            };
        });
        await open(page, {
            settings: STAGE,
            answer: { '/rounds': { status: 403, body: { ok: false, code: 'guest_round_quota', guest_gate: STATE } } },
            edit: (html) => html.replace('</body>', () => `${gateMarkup({ ...STATE, blocked: false, show_modal: false })}</body>`),
        });

        await page.locator('#ma-start-btn').click();
        await expect(page.locator('[data-guest-gate-dialog]')).toBeVisible();
        await expect.poll(() => page.evaluate(() => window.__arrived), 'full screen never came after the refusal').toBe(1);
        await expect.poll(() => page.evaluate(() => document.fullscreenElement), 'the board covers the window').toBe(null);
        await expect.poll(() => page.locator('[data-guest-gate-dialog]').evaluate((dialog) => {
            const box = dialog.getBoundingClientRect();

            return dialog.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2));
        })).toBe(true);
        await at(page, 'stage');
        await expect(page.locator('#ma-start-hint')).toBeHidden();
        await expect(page.locator('#ma-start-btn')).toHaveAttribute('aria-disabled', 'true');
    });

    test('a start that failed is said beside the button, which stays ready', async ({ page }) => {
        await open(page, { settings: STAGE, answer: { '/rounds': { status: 503, body: {} } } });

        await page.locator('#ma-start-btn').click();
        await expect(page.locator('#ma-start-hint')).toBeVisible();
        await at(page, 'stage');
        await expect(page.locator('#ma-start-btn')).toBeEnabled();
        await choose(page, 'ma-stage', 5);
        await expect(page.locator('#ma-start-hint')).toBeHidden();
    });
});

test.describe('mental arithmetic setup: its place on the screen', () => {
    for (const [name, options] of [['with the cookie notice in Russian', { consent: null, locale: 'ru', settings: STAGE }], ['with a refusal in German', { locale: 'de', settings: IMPOSSIBLE }]]) {
        test(`the pinned row never meets home and gear ${name}`, async ({ page }) => {
            await open(page, options);

            for (const [width, height] of [...PHONES, [360, 640], [480, 800], [600, 960], [640, 480], [844, 390], [820, 1180], [1024, 768], [1366, 641], [1918, 1078]]) {
                await page.setViewportSize({ width, height });
                await expect.poll(() => troubles(page), { message: `${width}x${height}` }).toEqual([]);
            }
        });
    }

    for (const locale of ['uz', 'es']) {
        for (const [name, settings] of [['a stage', STAGE], ['own settings', OWN]]) {
            test(`the last step of ${name} keeps its row clear of the gear on narrow phones in ${locale}`, async ({ page }) => {
                await open(page, { locale, settings, size: [360, 640] });

                for (const width of [360, 366, 370, 374, 375]) {
                    await page.setViewportSize({ width, height: 640 });
                    await expect.poll(() => troubles(page), { message: `${width}` }).toEqual([]);
                    await expect(page.getByRole('button', { name: { uz: 'Ortga', es: 'Atrás' }[locale], exact: true })).toBeVisible();
                }
            });
        }
    }

    for (const locale of ['uz', 'ru', 'en', 'de', 'es']) {
        for (const [name, settings] of [['a ready start', STAGE], ['own settings', OWN], ['a refusal', IMPOSSIBLE]]) {
            test(`a low phone keeps a whole row of options in sight with ${name} in ${locale}`, async ({ page }) => {
                await open(page, { locale, settings, size: [568, 320], consent: 'open' });
                const refused = settings === IMPOSSIBLE;
                const seen = () => page.evaluate(() => {
                    const lines = (node) => {
                        const range = document.createRange();
                        range.selectNodeContents(node);

                        return new Set([...range.getClientRects()].map(({ top }) => Math.round(top))).size;
                    };
                    const view = document.querySelector('[data-setup-scroll]').getBoundingClientRect();
                    const foot = document.querySelector('.setup-steps__foot').getBoundingClientRect();
                    const alert = document.querySelector('.setup-steps__alert').getBoundingClientRect();
                    const whole = [...document.querySelectorAll('[data-setup-step]:not([hidden]) .setup-option')]
                        .map((option) => option.getBoundingClientRect())
                        .filter(({ width, top, bottom }) => width > 0 && top >= view.top - 1 && bottom <= view.bottom + 1);

                    return {
                        whole: whole.length > 1,
                        alert: alert.width > 0 && { wide: alert.width >= foot.width - 32, short: lines(document.getElementById('ma-start-hint')) <= 2 },
                        foot: foot.height <= (alert.width > 0 ? 134 : 72),
                    };
                });
                const wanted = { whole: true, alert: refused && { wide: true, short: true }, foot: true };

                await expect.poll(seen, 'with the notice').toEqual(wanted);
                await page.locator('#cookieConsentBanner button').first().click();
                await expect.poll(seen).toEqual(wanted);
                await expect.poll(() => troubles(page)).toEqual([]);

                if (! refused) {
                    await expect(page.locator('#ma-start-summary')).toContainText(`${settings.pause_ms / 1000}`.replace('.', locale === 'en' ? '.' : ','));
                }
            });
        }
    }

    for (const [width, height] of [[1366, 641], [390, 844]]) {
        for (const locale of ['de', 'ru']) {
            test(`every step fits ${width}x${height} without scrolling in ${locale}`, async ({ page }) => {
                await open(page, { size: [width, height], locale, settings: { ...OWN, law: 'five', numbers: 3 } });
                const fits = async () => {
                    expect(await scrolls(page), await step(page).getAttribute('data-setup-step')).toBe(false);
                    await expect.poll(() => troubles(page)).toEqual([]);
                };

                await fits();

                for (let back = 0; back < 4; back += 1) {
                    await page.locator('[data-setup-back]').click();
                    await fits();
                }

                await at(page, 'mode');
                await next(page);
                await choose(page, 'ma-exercise', 'mix');
                await next(page);
                await at(page, 'stage');
                await fits();
            });
        }
    }
});
