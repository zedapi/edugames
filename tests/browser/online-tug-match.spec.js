import { expect, test } from '@playwright/test';
import { ask, openMatch, QUESTIONS } from './support/online-tug-match.mjs';
import { startStand } from './support/online-stand/stand.mjs';
import { answer, openRoom, pair, question, sitDown, view, winByRope } from './support/online-tug-players.mjs';

const stands = (page) => page.evaluate(() => {
    const inside = (node) => {
        const { left, top, right, bottom, width } = node.getBoundingClientRect();

        return node.checkVisibility() && width > 0 && left >= 0 && top >= 0 && right <= innerWidth && bottom <= innerHeight;
    };
    const reach = (node) => {
        const { left, top, width, height } = node.getBoundingClientRect();

        return inside(node) && node.contains(document.elementFromPoint(left + width / 2, top + height / 2));
    };
    const free = [...document.querySelectorAll('[data-view="match"] [data-answer]')].filter((node) => node.checkVisibility());

    return {
        scores: [...document.querySelectorAll('[data-view="match"] [data-score]')].filter(inside).length,
        clock: inside(document.querySelector('[data-clock-value]')),
        leave: reach(document.querySelector('[data-leave]')),
        open: free.filter((node) => reach(node) && node.getAttribute('aria-disabled') !== 'true' && ! node.closest('[inert]')).length,
    };
});
const ALL = { scores: 2, clock: true, leave: true };

test.describe('two players', () => {
    let stand;

    test.describe.configure({ timeout: 120_000 });
    test.beforeAll(async () => {
        test.setTimeout(150_000);
        stand = await startStand();
    });
    test.beforeEach(() => stand.restartRoomServer());
    test.afterAll(() => stand?.stop());

    for (const full of [false, true]) {
        test(`U-20, U-22, U-23: a whole match on a phone and a laptop${full ? ', in full screen' : ''}`, async ({ browser }) => {
            const host = await openRoom(stand, browser, { size: [390, 844] });
            const guest = await sitDown(stand, browser, host.code, { size: [1366, 641] });
            const pages = [host.page, guest.page];
            const check = async (open, name) => {
                for (const page of pages) {
                    await expect.poll(() => stands(page), `${name} ${page.viewportSize().width}`).toEqual({ ...ALL, open });
                }
            };

            await host.page.locator('[data-lobby-main]').click();
            await Promise.all(pages.map((page) => expect(page.locator('.og-count')).toBeVisible()));
            await check(0, 'countdown');
            await expect(host.page.locator('[data-notice-title]')).toHaveText("Siz ko'k jamoadasiz");
            await expect(guest.page.locator('[data-notice-title]')).toHaveText('Siz qizil jamoadasiz');

            await Promise.all(pages.map((page) => expect(question(page)).toBeVisible()));

            if (full) {
                for (const page of pages) {
                    await page.locator('[data-menu]').click();
                    await page.locator('[data-row="full_screen"]').click();
                    await page.locator('[data-settings-close]').click();
                    await expect(page.locator('#ogMenu')).toBeHidden();
                    expect(await page.evaluate(() => document.fullscreenElement?.id)).toBe('online-game');
                }
            }

            await check(4, 'question');
            await answer(guest.page, false);
            expect((await stands(guest.page)).open).toBe(0);
            await winByRope(host.page);
            await expect(host.page.locator('#ogResult')).toBeVisible();
            await expect(guest.page.locator('#ogResult')).toBeVisible();

            for (const page of pages) {
                expect((await stands(page)).open).toBe(0);
                await expect(page.locator('[data-result-team-1-score]')).toHaveText('6');
            }

            await Promise.all([host, guest].map(({ context }) => context.close()));
            expect([...host.errors, ...guest.errors]).toEqual([]);
        });
    }

    test('S-10: with a room open in a second tab the rematch says why and the result stays', async ({ browser }) => {
        await pair(browser, stand, async ({ host, sides }) => {
            await winByRope(host);
            await expect(host.locator('#ogResult')).toBeVisible();
            const second = await stand.open(sides.host.context, { as: 'host', path: '/games/online/new' });

            await second.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
            await Promise.all([second.page.waitForURL(/games\/online\/\d{6}$/), second.page.locator('[data-create-room]').click()]);

            const note = host.locator('[data-announce="note"]');
            const main = host.locator('[data-result-main]');

            await main.click();
            await expect(note).toHaveText("Siz hozir boshqa o'yindasiz.");
            expect(await note.evaluate((node) => {
                const { left, top, width, height } = node.getBoundingClientRect();

                return node.contains(document.elementFromPoint(left + width / 2, top + height / 2));
            })).toBe(true);
            await expect(host.locator('#ogResult')).toBeVisible();
            await expect(main).toHaveText(/Qayta o'ynash/);
            expect(second.errors).toEqual([]);
        });
    });

    test('N-02: Back asks in a match, and staying keeps the match', async ({ browser }) => {
        await pair(browser, stand, async ({ host, code }) => {
            await answer(host, true);
            await host.goBack();
            const dialog = host.locator('[data-dialog]');

            await expect(dialog).toBeVisible();
            await host.locator('[data-dialog-cancel]').click();
            await expect(dialog).toBeHidden();
            await host.goBack();
            await expect(dialog).toBeVisible();
            await host.locator('[data-dialog-cancel]').click();
            await expect(dialog).toBeHidden();
            await answer(host, true);
            await expect(host.locator('[data-score]')).toHaveText(['2', '0']);
            await host.locator('[data-menu]').click();
            await expect(host.locator('#ogMenu')).toBeVisible();
            await host.goBack();
            await expect(host.locator('#ogMenu')).toBeHidden();
            await expect(dialog).toBeHidden();
            expect(host.url()).toContain(`/games/online/${code}`);
        });
    });

    test('E-07, W-04: the language changes in the middle and nothing Uzbek stays', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await answer(host, true);
            const uzbek = await host.evaluate(() => {
                const { match, result, settings } = window.__GAME_ONLINE__.messages.screens;

                return Object.values({ ...match, ...result, ...settings }).filter((line) => line.length > 4 && ! line.includes(':'));
            });

            await host.locator('[data-menu]').click();
            await host.locator('[data-row="language"]').click();
            await host.locator('[data-choices="language"] [lang="de"]').click();
            await expect(host.locator('.game-settings__title')).toHaveText('Einstellungen');
            await expect(host.locator('html')).toHaveAttribute('lang', 'de');
            await expect(host.locator('[data-choices="language"] [lang="de"]')).toBeFocused();
            await host.locator('[data-settings-close]').click();
            await answer(host, true);
            await winByRope(host, 4);
            await expect(host.locator('[data-result-title]')).toHaveText('Sie haben gewonnen!');

            const left = await host.evaluate((lines) => {
                const words = [];

                for (const node of document.querySelectorAll('[data-view="match"] *, [data-view="result"] *, [data-report-dialog] *')) {
                    words.push(...[...node.childNodes].filter((child) => child.nodeType === 3).map((child) => child.textContent.trim()), node.getAttribute('aria-label') ?? '', node.getAttribute('title') ?? '');
                }

                return [...new Set(words)].filter((word) => lines.includes(word));
            }, uzbek);

            expect(left).toEqual([]);
            await expect(guest.locator('[data-result-title]')).toHaveText('Bu safar Anvar kuchliroq chiqdi');
        });
    });

    test('U-23: the link for watching is copied and works, and ends with the match', async ({ browser }) => {
        const context = await browser.newContext({ serviceWorkers: 'block', permissions: ['clipboard-read', 'clipboard-write'] });
        const host = await stand.open(context, { as: 'host', path: '/games/online/new' });

        await host.page.locator('[data-sets-state="ready"]').waitFor({ state: 'attached' });
        await host.page.locator('[data-setup-next]').click();
        await host.page.locator('[data-setup-next]').click();
        await Promise.all([host.page.waitForURL(/games\/online\/\d{6}$/), host.page.locator('[data-create-room]').click()]);
        const guest = await sitDown(stand, browser, new URL(host.page.url()).pathname.split('/').pop());

        await host.page.locator('[data-lobby-main]').click();
        await expect(question(host.page)).toBeVisible();
        await host.page.locator('[data-menu]').click();
        await host.page.locator('[data-row="watch"]').click();
        await expect(host.page.locator('[data-row="watch"]')).toHaveText('Havola nusxalandi');
        expect(await host.page.evaluate(() => navigator.clipboard.readText())).toMatch(/\/uz\/games\/online\/watch\?token=[\w.-]{16,}$/);
        await expect(host.page.locator('[data-row="watch"]')).toHaveText('Tomosha havolasini nusxalash', { timeout: 4000 });
        await host.page.locator('[data-settings-close]').click();
        await winByRope(host.page);
        await expect(host.page.locator('#ogMenu')).toBeHidden();
        await Promise.all([context.close(), guest.context.close()]);
        expect([...host.errors, ...guest.errors]).toEqual([]);
    });

    test('U-27: full screen is offered once at the start on a touch screen and never forced', async ({ browser }) => {
        const context = await browser.newContext({ serviceWorkers: 'block', hasTouch: true, isMobile: true, viewport: { width: 390, height: 844 } });
        const start = async () => {
            const host = await openRoom(stand, browser);
            const guest = await stand.open(context, { as: 'guest', path: `/games/online/${host.code}` });

            await guest.page.locator('#onlineJoinName').fill('Malika');
            await guest.page.locator('#onlineJoinName').press('Enter');
            await expect(view(guest.page, 'lobby')).toBeVisible();
            await host.page.locator('[data-lobby-main]').click();
            await expect(guest.page.locator('.og-count')).toBeVisible();

            return { host, guest };
        };
        const first = await start();
        const offer = first.guest.page.locator('[data-notice-action]');

        await expect(offer).toHaveText("To'liq ekranda o'ynash");
        await expect(first.host.page.locator('[data-notice-action]')).toBeHidden();
        await expect(question(first.guest.page)).toBeVisible();
        await first.guest.page.waitForTimeout(300);
        await first.guest.page.locator('[data-answer="0"]').tap();
        await expect(first.guest.page.locator('[data-answer][data-mark]:not([data-mark=""])').first()).toBeAttached();
        expect(await first.guest.page.evaluate(() => document.fullscreenElement)).toBeNull();
        await first.host.context.close();
        await first.guest.page.close();
        await stand.restartRoomServer();

        const second = await start();

        expect(await second.guest.page.evaluate(() => [
            document.querySelector('#online-game').dataset.state,
            document.querySelector('.og-count').checkVisibility(),
            document.querySelector('[data-notice-action]').checkVisibility(),
        ])).toEqual(['countdown', true, false]);
        await Promise.all([context.close(), second.host.context.close()]);
        expect([...first.guest.errors, ...second.guest.errors]).toEqual([]);
    });

    test('music waits for a press and for a running match, and the bar silences everything', async ({ browser }) => {
        const host = await openRoom(stand, browser);
        const guest = await sitDown(stand, browser, host.code);
        const played = (page) => page.evaluate(() => window.played);

        for (const { page } of [host, guest]) {
            await page.evaluate(() => {
                window.played = [];
                const { play } = HTMLMediaElement.prototype;

                HTMLMediaElement.prototype.play = function() {
                    window.played.push(this.src.split('/').pop());
                    window.last = this;

                    return play.call(this).catch(() => {});
                };
            });
        }

        await host.page.locator('[data-lobby-main]').click();
        await expect(question(host.page)).toBeVisible();
        await expect.poll(async () => (await played(host.page)).sort()).toEqual([expect.stringMatching(/^audio/), 'intro.mp3']);
        await host.page.locator('[data-sound]').click();
        await expect(host.page.locator('[data-sound]')).toHaveAttribute('aria-pressed', 'false');
        await expect(host.page.locator('[data-mute]')).toHaveAttribute('aria-pressed', 'true');
        await answer(host.page, true);
        expect(await played(host.page)).toHaveLength(2);
        expect(await host.page.evaluate(() => window.last.paused)).toBe(true);
        await host.page.locator('[data-menu]').click();
        await expect(host.page.locator('[data-row="sound"] .view-label')).toHaveText('50%');
        await host.page.locator('[data-mute]').click();
        await host.page.locator('[data-by="-10"]').click();
        await expect(host.page.locator('[data-row="sound"] .view-label')).toHaveText('40%');
        await host.page.locator('[data-row="music"]').click();
        await expect(host.page.locator('[data-track]')).toHaveText(['Klassik', 'Dinamik']);
        await host.page.locator('[data-track="dynamic"]').click();
        await expect(host.page.locator('[data-track="dynamic"]')).toHaveAttribute('aria-checked', 'true');
        await host.page.locator('[data-settings-close]').click();
        await answer(host.page, true);
        expect((await played(host.page)).at(-1)).toBe('puntos.mp3');
        await Promise.all([host, guest].map(({ context }) => context.close()));
        expect([...host.errors, ...guest.errors]).toEqual([]);
    });
});

test('U-23: the card holds its rows in the order of the site and hides what does not apply', async ({ page }) => {
    await openMatch(page);
    const rows = () => page.locator('[data-menu-cluster] [data-row]').evaluateAll((nodes) => nodes.filter((node) => node.checkVisibility()).map((node) => node.dataset.row));

    await page.locator('[data-menu]').click();
    await expect(page.locator('#ogMenu')).toBeVisible();
    expect(await rows()).toEqual(['sound', 'full_screen', 'music', 'language', 'watch']);
    await page.evaluate(() => window.stage.play({ voiceAllowed: true, visibility: 'public' }));
    expect(await rows()).toEqual(['sound', 'full_screen', 'music', 'language', 'voice', 'watch', 'report']);
    await page.evaluate(() => window.game.sit(''));
    await page.evaluate(() => window.stage.play({ voiceAllowed: true, visibility: 'public', remainingSec: 100 }));
    expect(await rows()).toEqual(['sound', 'full_screen', 'music', 'language']);
});

test('U-23: the card stays in the window at every size and in every language', async ({ page }) => {
    for (const locale of ['de', 'ru', 'uz']) {
        await openMatch(page, { locale });
        await page.evaluate(() => window.stage.play({ voiceAllowed: true, visibility: 'public' }));

        for (const [width, height] of [[320, 568], [390, 844], [740, 360], [844, 390], [768, 1024], [1366, 641], [1908, 898]]) {
            await page.setViewportSize({ width, height });
            await page.locator('[data-menu]').click();
            await expect(page.locator('#ogMenu')).toBeVisible();
            await page.locator('[data-row="language"]').click();
            await page.waitForTimeout(350);
            const faults = await page.evaluate(() => {
                const panel = document.querySelector('#ogMenu');
                const box = panel.getBoundingClientRect();
                const bar = document.querySelector('[data-menu]').getBoundingClientRect();
                const list = [];

                if (box.left < 0 || box.right > innerWidth || box.bottom > innerHeight || box.top < bar.bottom) {
                    list.push(`card ${JSON.stringify(box)}`);
                }

                for (const node of panel.querySelectorAll('.game-settings__label, .og-choice, .view-label')) {
                    if (node.checkVisibility() && (node.scrollWidth > node.clientWidth + 1 || parseFloat(getComputedStyle(node).fontSize) < 16)) {
                        list.push(`cut or small: ${node.textContent}`);
                    }
                }

                return list;
            });

            expect.soft(faults, `${width}x${height} ${locale}`).toEqual([]);
            await page.locator('[data-row="language"]').click();
            await page.locator('[data-settings-close]').click();
            await expect(page.locator('#ogMenu')).toBeHidden();
        }
    }
});

test('the voice row tells its state and the reason of a failure', async ({ page }) => {
    await openMatch(page);
    await page.evaluate(() => window.stage.play({ voiceAllowed: false }));
    await page.locator('[data-menu]').click();
    await expect(page.locator('[data-row="voice"]')).toBeHidden();
    await page.evaluate(() => window.stage.play({ voiceAllowed: true }));
    await expect(page.locator('[data-row="voice"]')).toBeVisible();
    await expect(page.locator('[data-voice-note]')).toBeHidden();

    await page.evaluate(() => {
        window.game.replies['voice:toggle'] = { ok: true };
        navigator.mediaDevices.getUserMedia = async () => {
            throw new DOMException('', 'NotAllowedError');
        };
    });
    await page.locator('[data-row="voice"]').click();
    await expect(page.locator('[data-voice-note]')).toHaveText('Mikrofonga ruxsat berilmadi');
    await expect(page.locator('[data-row="voice"]')).toHaveAttribute('aria-checked', 'false');

    await page.evaluate(() => {
        navigator.mediaDevices.getUserMedia = async () => new AudioContext().createMediaStreamDestination().stream;
        window.game.replies['voice:toggle'] = { ok: false, error_code: 'rate_limited' };
    });
    await page.locator('[data-row="voice"]').click();
    await expect(page.locator('[data-voice-note]')).toHaveText(await page.evaluate(() => window.game.text('errors.rate_limited')));
    await page.evaluate(() => {
        window.game.replies['voice:toggle'] = { ok: true };
    });
    await page.locator('[data-row="voice"]').click();
    await expect(page.locator('[data-row="voice"]')).toHaveAttribute('aria-checked', 'true');
    await expect(page.locator('[data-voice-note]')).toHaveText('Raqibni kutyapmiz');
});

test('a picture that cannot be served says so, another question does not', async ({ page }) => {
    await openMatch(page);
    await ask(page, QUESTIONS.lost);
    await expect(page.locator('[data-picture-missing]')).toBeVisible();
    await expect(page.locator('[data-picture-missing]')).toHaveText('Rasm ochilmadi');
    await ask(page, QUESTIONS.plain);
    await expect(page.locator('[data-picture-missing]')).toBeHidden();
});
