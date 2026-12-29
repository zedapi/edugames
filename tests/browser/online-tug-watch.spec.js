import { expect, test } from '@playwright/test';
import { script } from './support/online-script.mjs';
import { startStand } from './support/online-stand/stand.mjs';
import { audit, weak } from './support/online-tug-fit.mjs';
import { inSafari, LONG_NAMES, openMatch, QUESTIONS, SPECTATOR, turn } from './support/online-tug-match.mjs';
import { answer, asked, pair, question, view, winByRope } from './support/online-tug-players.mjs';

const SIZES = ['320x568', '360x640', '390x844', '768x1024', '568x320', '844x390', '1024x650', '1366x641', '1920x1080'];
const field = (page) => page.locator('[data-answer]:visible');
const line = (page) => page.locator('[data-turn-text]');
const title = (page) => page.locator('[data-notice-title]');
const follow = (page, name) => page.locator('.og-follow__choice', { hasText: name }).click();
const card = (page) => page.locator('[data-join-card] :is(button, a):visible');
const dimensions = (size) => size.split('x').map(Number);
const watch = (page, side, given) => page.evaluate(([key, value]) => window.stage.watch(key, value), [side, given]);
const open = async (page, options = {}) => {
    const errors = await openMatch(page, { side: SPECTATOR, ...options });

    await page.evaluate(() => {
        window.stage.score(3, 1);
        window.stage.play();
    });

    return errors;
};

for (const [locale, theme, names] of [['uz', 'light', {}], ['ru', 'dark', { names: LONG_NAMES }], ['de', 'light', { names: LONG_NAMES }]]) {
    test(`U-50: the viewer page holds at every size: ${locale}${inSafari(locale === 'ru')}`, async ({ browserName, page }) => {
        test.setTimeout(180_000);
        await page.emulateMedia({ reducedMotion: 'reduce' });
        const errors = await open(page, { locale, theme, ...names });
        const states = {
            thinking: () => watch(page, 'host', QUESTIONS.plain),
            wrong: () => page.evaluate(() => window.stage.outcome('host', false)),
            picture: () => watch(page, 'guest', QUESTIONS.picture),
            right: () => page.evaluate(() => window.stage.outcome('guest', true)),
            long: () => watch(page, 'host', QUESTIONS.long),
            longPicture: () => watch(page, 'guest', QUESTIONS.longPicture),
            paused: () => page.evaluate(() => window.stage.pause()),
            offline: () => page.evaluate(() => window.stage.connection('reconnecting')),
        };

        for (const [name, prepare] of Object.entries(states)) {
            await prepare();

            for (const size of browserName === 'webkit' ? ['390x844', '844x390'] : SIZES) {
                const [width, height] = dimensions(size);

                await turn(page, width, height);
                const { faults } = await audit(page, { narrow: width < 360, short: height < 500 });

                expect.soft(faults, `${name} ${size}`).toEqual([]);
            }

            expect.soft(await weak(page), `${name} ${theme}`).toEqual([]);
        }

        expect(errors).toEqual([]);
    });
}

test('U-50: answers are fields to read, right or wrong is told, and never which one until the end', async ({ page }) => {
    const errors = await open(page);

    await watch(page, 'host', QUESTIONS.plain);
    await expect(line(page)).toHaveText("Aziza o'ylayapti");
    await expect(field(page)).toHaveCount(4);
    expect(await field(page).evaluateAll((nodes) => nodes.map((node) => [node.tagName, node.tabIndex, node.getAttribute('aria-disabled'), getComputedStyle(node).cursor, getComputedStyle(node).opacity]))).toEqual(Array(4).fill(['DIV', -1, null, 'auto', '1']));

    await field(page).first().click();
    await page.keyboard.press('Digit1');
    expect(await page.evaluate(() => window.game.pressed)).toEqual([]);

    await page.evaluate(() => window.stage.outcome('host', true));
    await expect(line(page)).toHaveText("Aziza to'g'ri javob berdi");
    await expect(page.locator('[data-score]')).toHaveText(['4', '1']);
    await watch(page, 'guest', QUESTIONS.sum);
    await page.evaluate(() => window.stage.outcome('guest', false));
    await expect(line(page)).toHaveText('Bekzod xato javob berdi');
    await expect(page.locator('[data-miss]')).toHaveCount(2);
    await expect(page.locator('[data-answer]:visible[data-mark]:not([data-mark=""])')).toHaveCount(0);
    expect(await page.evaluate(() => window.game.said.filter((text) => /javob berdi/.test(text)))).toEqual(["Aziza to'g'ri javob berdi", 'Bekzod xato javob berdi']);

    await page.evaluate(() => window.stage.end({ winner: 'host' }));
    await expect(page.locator('[data-answer][data-mark="wrong"] [data-answer-text]')).toHaveText('14000');
    await expect(page.locator('[data-answer][data-mark="right"] [data-answer-text]')).toHaveText('1400');
    await expect(view(page, 'result')).toBeHidden();
    await expect(page.locator('#ogResult')).toBeVisible();
    await expect(page.locator('[data-result-title]')).toHaveText('Aziza yutdi');
    await expect(page.locator('.game-result__confetti')).toHaveCount(0);
    expect(await page.evaluate(() => window.game.heard.includes('winner.mp3'))).toBe(true);
    expect(errors).toEqual([]);
});

test('U-50: the viewer chooses whom to follow with a finger and with the arrows', async ({ page }) => {
    await open(page);
    await watch(page, 'host', QUESTIONS.plain);
    await watch(page, 'guest', QUESTIONS.sum);
    await expect(question(page)).toHaveText(QUESTIONS.sum.question);
    await expect(page.getByRole('radiogroup', { name: 'Kuzatish' }).getByRole('radio')).toHaveCount(3);

    await follow(page, "Ko'k");
    await expect(question(page)).toHaveText(QUESTIONS.plain.question);
    await expect(line(page)).toHaveText("Aziza o'ylayapti");
    await watch(page, 'guest', QUESTIONS.words);
    await expect(question(page)).toHaveText(QUESTIONS.plain.question);

    await page.keyboard.press('ArrowRight');
    await expect(page.locator('[data-follow][value="guest"]')).toBeChecked();
    await expect(question(page)).toHaveText(QUESTIONS.words.question);
    await page.keyboard.press('ArrowRight');
    await expect(page.locator('[data-follow][value="auto"]')).toBeChecked();
    await watch(page, 'host', QUESTIONS.chain);
    await expect(question(page)).toHaveText(QUESTIONS.chain.question);
});

test('U-50: an answer moves nothing under the eyes of a viewer, and the choice stays within reach after a turn @turn', async ({ page }) => {
    await open(page);

    for (const [width, height] of [[360, 640], [375, 667]]) {
        await turn(page, width, height);
        await turn(page, height, width);
        await follow(page, 'Qizil');
        await expect(page.locator('[data-follow][value="guest"]')).toBeChecked();
        await follow(page, 'Avto');
        await turn(page, width, height);
        await follow(page, "Ko'k");
        await expect(page.locator('[data-follow][value="host"]')).toBeChecked();
        await follow(page, 'Avto');
    }

    for (const [width, height] of [[320, 568], [667, 375]]) {
        await turn(page, width, height);
        await watch(page, 'host', QUESTIONS.longPicture);
        await page.evaluate(() => document.querySelectorAll('[data-body], [data-side-box], [data-question-text], [data-answers]').forEach((node) => {
            node.scrollTop = 60;
        }));
        const places = () => page.evaluate(() => ['[data-question-text]', '[data-answer="0"]', '[data-answer="3"]'].map((name) => Math.round(document.querySelector(name).getBoundingClientRect().top)));
        const before = await places();

        await page.evaluate(() => window.stage.outcome('host', false));
        await expect(line(page)).toHaveText('Aziza xato javob berdi');
        expect(await places()).toEqual(before);
    }
});

test('U-50: a state without a question is named', async ({ page }) => {
    await open(page);
    await expect(title(page)).toHaveText('Keyingi savol hozir chiqadi');
    await page.evaluate(() => window.stage.pause());
    await expect(title(page)).toHaveText('Bekzod qaytishini kutyapmiz');
    await expect(page.locator('[data-notice-time]')).toHaveText(/^0:3\d$/);
    await page.evaluate(() => window.stage.countdown('resume'));
    await expect(title(page)).toHaveText('Davom etamiz');
    await expect(page.locator('.og-count')).toHaveText('3');
    await page.evaluate(() => {
        window.stage.play();
        window.stage.tiebreak();
    });
    await expect(title(page)).toHaveText('Hal qiluvchi savol');
    await expect(page.locator('[data-notice-text]')).toHaveText("Birinchi bo'lib to'g'ri javob bergan o'yinchi yutadi");
    await page.evaluate(() => window.stage.wait());
    await expect(title(page)).toHaveText("Ikkinchi o'yinchini kutyapmiz");
    await page.evaluate(() => window.stage.wait('ready'));
    await expect(title(page)).toHaveText("Ikkala o'yinchi ham tayyor");
});

test.describe('beside two players', () => {
    let stand;

    test.describe.configure({ timeout: 120_000 });
    test.beforeAll(async () => {
        test.setTimeout(150_000);
        stand = await startStand();
    });
    test.beforeEach(() => stand.restartRoomServer());
    test.afterAll(() => stand?.stop());

    const link = async (page) => {
        await page.locator('[data-menu]').click();
        const reply = page.waitForFunction(() => window.copied);

        await page.evaluate(() => {
            navigator.clipboard.writeText = async (text) => {
                window.copied = text;
            };
        });
        await page.locator('[data-row="watch"]').click();
        const url = await (await reply).jsonValue();

        await page.locator('[data-settings-close]').click();

        return url.replace(/^https?:\/\/[^/]+/, '');
    };
    const visit = (browser, path, options = {}) => stand.open(browser, { as: 'visitor', path, size: [390, 844], ...options });

    test('U-50: a viewer sees the match, comes back after a lost connection and leaves without a question', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await asked(host);
            const path = await link(host);
            const viewer = await visit(browser, path);
            const { page } = viewer;

            await expect(question(page)).toBeVisible();
            await follow(page, "Ko'k");
            await expect(question(page)).toHaveText(await question(host).textContent());
            await expect(page.locator('[data-name]')).toHaveText(['Anvar', 'Malika']);
            await expect(page.locator('.og-bar :is(button, a):visible')).toHaveCount(3);

            await answer(host, true);
            await expect(line(page)).toHaveText("Anvar to'g'ri javob berdi");
            await expect(page.locator('[data-answer]:is([data-mark="right"], [data-mark="wrong"])')).toHaveCount(0);
            await expect(page.locator('[data-score]')).toHaveText(['1', '0']);

            await page.locator('[data-menu]').click();
            await expect(page.locator('[data-row]:visible')).not.toHaveCount(0);
            expect(await page.locator('[data-row]:visible').evaluateAll((rows) => rows.map((row) => row.dataset.row))).toEqual(expect.not.arrayContaining(['voice', 'watch', 'report']));
            await page.locator('[data-settings-close]').click();

            viewer.connection('off');
            await expect(title(page)).toHaveText('Ulanish uzildi, qayta ulanmoqda');
            await answer(guest, true);
            viewer.connection('on');
            await expect(question(page)).toBeVisible({ timeout: 20_000 });
            await expect(page.locator('[data-score]')).toHaveText(['1', '1']);
            await answer(host, true);
            await expect(page.locator('[data-score]')).toHaveText(['2', '1']);

            await page.locator('[data-leave]').click();
            await page.waitForURL(/\/uz\/games\/online$/);
            expect(viewer.errors.filter((text) => ! /WebSocket connection to|Failed to load resource: net::/.test(text))).toEqual([]);
        });
    });

    test('U-50: a viewer who comes into a pause sees it, and the end with a new game and the way out', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest, sides }) => {
            await answer(host, true);
            const path = await link(host);

            sides.guest.connection('off');
            await expect(title(host)).toHaveText('Malika qaytishini kutyapmiz');
            const { page, errors } = await visit(browser, path, { size: [1366, 641] });

            await expect(title(page)).toHaveText('Malika qaytishini kutyapmiz');
            await expect(page.locator('[data-notice-time]')).toHaveText(/^0:[0-5]\d$/);
            sides.guest.connection('on');
            await expect(question(page)).toBeVisible({ timeout: 20_000 });

            await expect(question(guest)).toBeVisible();
            await host.locator('[data-leave]').click();
            await host.locator('[data-dialog-confirm]').click();
            await expect(page.locator('#ogResult')).toBeVisible();
            await expect(page.locator('[data-result-title]')).toHaveText('Malika yutdi');
            await expect(page.locator('.game-result__confetti')).toHaveCount(0);
            await expect(page.locator('#ogResult :is(button, a):visible')).toHaveText([/Yangi o'yin/, /Chiqish/]);
            await page.waitForTimeout(700);
            await page.locator('#ogResult :is(button, a):visible', { hasText: 'Chiqish' }).click();
            await page.waitForURL(/\/uz\/games\/online$/);
            expect(errors).toEqual([]);
        }, { cuts: true });
    });

    test('CR-03: a viewer on the result who lost the line keeps his place through the rematch', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await asked(host);
            const viewer = await visit(browser, await link(host));
            const { page } = viewer;
            const cut = async () => {
                viewer.connection('off');
                await page.waitForTimeout(1500);
                viewer.connection('on');
            };

            await expect(question(page)).toBeVisible();
            await winByRope(host);
            await expect(page.locator('#ogResult')).toBeVisible();

            const again = page.waitForEvent('websocket', { timeout: 20_000 }).catch(() => null);

            await cut();
            await again;
            await page.waitForTimeout(3000);
            await expect(page.locator('#ogResult')).toBeVisible();

            viewer.connection('off');
            await host.locator('#ogResult [data-result-main]').click();
            await guest.locator('#ogResult [data-result-main][data-run="accept"]').click();
            await asked(host);
            viewer.connection('on');
            await expect(question(page)).toBeVisible({ timeout: 25_000 });
            await expect(page.locator('#ogResult')).toBeHidden();
            await expect(page.locator('[data-score]')).toHaveText(['0', '0']);
        }, { cuts: true });
    });

    test('CR-09: the address for watching is in the chosen language', async ({ browser }) => {
        await pair(browser, stand, async ({ host }) => {
            await asked(host);
            expect(await link(host)).toMatch(/^\/uz\/games\/online\/watch\?token=/);
            await host.locator('[data-menu]').click();
            await host.locator('[data-row="language"]').click();
            await host.locator('[data-choices="language"] button[lang="ru"]').click();
            await host.waitForURL(/\/ru\/games\/online\/\d{6}$/);
            await host.locator('[data-settings-close]').click();
            await host.evaluate(() => {
                window.copied = '';
            });
            expect(await link(host)).toMatch(/^\/ru\/games\/online\/watch\?token=/);
        });
    });

    test('U-50: an old link says so and leads to the entry page', async ({ browser }) => {
        for (const path of ['/games/online/watch?token=stale-token_1234', '/games/online/watch']) {
            const { page, errors } = await visit(browser, path);

            await expect(page.getByRole('heading', { name: 'Tomosha havolasi eskirgan' })).toBeVisible();
            await expect(view(page, 'join').locator('input:visible')).toHaveCount(0);
            await expect(card(page)).toHaveCount(1);
            await card(page).click();
            await page.waitForURL(/\/uz\/games\/online$/);
            expect(errors).toEqual([]);
        }
    });

    test('U-50: who was taken out of the room reads that, at the door and in the match', async ({ browser }) => {
        await pair(browser, stand, async ({ host }) => {
            await asked(host);
            const path = await link(host);
            const context = await browser.newContext({ serviceWorkers: 'block' });
            const blank = await stand.open(context, { path: '/games/online' });
            const page = await context.newPage();
            const channel = await script(page);

            await page.goto(stand.url + path);
            await expect(question(page)).toBeVisible();
            channel.emit('room:closed', { code: 'kicked' });
            await expect(view(page, 'join').getByRole('heading')).toHaveText(/chiqar/);
            await expect(card(page)).toHaveCount(1);

            channel.answers['room:watch:join'] = { ok: false, error_code: 'kicked' };
            await page.reload();
            await expect(view(page, 'join').getByRole('heading')).toHaveText(/chiqar/);
            await card(page).click();
            await page.waitForURL(/\/uz\/games\/online$/);
            await context.close();
            expect(blank.errors).toEqual([]);
        });
    });
});
