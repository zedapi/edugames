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

const withVoice = async (page) => {
    await page.addInitScript(() => {
        window.tracks = [];
        window.grant = () => {};
        MediaDevices.prototype.getUserMedia = async () => {
            if (window.askFirst) {
                await new Promise((resolve) => {
                    window.asked = true;
                    window.grant = resolve;
                });
            }

            const stream = new MediaStream([new AudioContext().createMediaStreamDestination().stream.getAudioTracks()[0]]);

            window.tracks.push(...stream.getTracks());
            return stream;
        };
    });
    await openMatch(page);
    await page.evaluate(() => {
        window.game.replies['voice:toggle'] = { ok: true };
        window.stage.play({ voiceAllowed: true });
    });
    await page.locator('[data-menu]').click();
    return { row: page.locator('[data-row="voice"]'), note: page.locator('[data-voice-note]'), tracks: () => page.evaluate(() => window.tracks.map((track) => track.readyState)) };
};
const hold = async (page, pattern) => {
    let open;
    const opened = new Promise((resolve) => {
        open = resolve;
    });
    await page.route(pattern, async (route) => {
        await opened;
        await route.fallback();
    });
    return open;
};

test('CR-01: presses while the module is still on its way make one microphone at most, and off ends it', async ({ page }) => {
    const { row, note, tracks } = await withVoice(page);
    const open = await hold(page, '**/room/voice.js');

    await row.click();
    await expect(note).toHaveText('Yoqilmoqda...');
    await expect(row).toHaveAttribute('aria-checked', 'true');
    await row.click();
    await expect(note).toBeHidden();
    await expect(row).toHaveAttribute('aria-checked', 'false');
    await row.click();
    open();
    await expect(note).toHaveText('Raqibni kutyapmiz');
    expect(await tracks()).toEqual(['live']);
    await row.click();
    await expect(row).toHaveAttribute('aria-checked', 'false');
    expect(await tracks()).toEqual(['ended']);
});

test('CR-01: voice turned off while the module or the permission is awaited leaves no live microphone', async ({ page }) => {
    const { row, note, tracks } = await withVoice(page);
    const open = await hold(page, '**/room/voice.js');

    await row.click();
    await row.click();
    const loaded = page.waitForResponse('**/room/voice.js');
    open();
    await loaded;
    await expect(note).toBeHidden();
    await page.evaluate(() => {
        window.askFirst = true;
    });
    await row.click();
    await expect(note).toHaveText('Yoqilmoqda...');
    await row.click();
    await expect(note).toBeHidden();
    await page.evaluate(() => window.grant());
    await expect.poll(tracks).toEqual(['ended']);
    await expect(row).toHaveAttribute('aria-checked', 'false');
});

test('CR-01: a module that did not arrive is told, and the next press asks for it again', async ({ page }) => {
    const { row, note, tracks } = await withVoice(page);
    const away = (route) => route.abort();

    await page.route('**/*', away);
    await row.click();
    await expect(note).toHaveText('Yoqilmadi');
    await expect(row).toHaveAttribute('aria-checked', 'false');
    await page.unroute('**/*', away);
    await row.click();
    await expect(note).toHaveText('Raqibni kutyapmiz');
    expect(await tracks()).toEqual(['live']);
});

for (const [name, over, back] of [
    ['the end of the match', () => window.stage.end({ winner: 'host', over: { voiceAllowed: true } }), () => window.stage.countdown('rematch')],
    ['a seat taken in another window', () => window.game.send('seat:replaced'), () => window.stage.back()],
]) {
    test(`SEC-16: a module that arrives after ${name} opens no microphone, and the wish is forgotten`, async ({ page }) => {
        for (const again of [false, true]) {
            const { row, note, tracks } = await withVoice(page);
            const open = await hold(page, '**/room/voice.js');

            await row.click();
            await expect(note).toHaveText('Yoqilmoqda...');
            await page.evaluate(over);
            if (again) {
                await page.evaluate(back);
                await page.evaluate(() => window.stage.play({ voiceAllowed: true }));
            }
            const loaded = page.waitForResponse('**/room/voice.js');
            open();
            await loaded;
            await page.waitForTimeout(400);
            expect(await tracks(), `again: ${again}`).toEqual([]);
            await page.evaluate(back);
            await page.evaluate(() => window.stage.play({ voiceAllowed: true }));
            await page.waitForTimeout(200);
            expect(await tracks(), `in the next match, again: ${again}`).toEqual([]);
            await expect(row).toHaveAttribute('aria-checked', 'false');
        }
    });
}

test('SEC-16: a permission given after the end of the match leaves no live microphone, also in the rematch', async ({ page }) => {
    for (const again of [false, true]) {
        const { row, note, tracks } = await withVoice(page);

        await page.evaluate(() => {
            window.askFirst = true;
        });
        await row.click();
        await expect(note).toHaveText('Yoqilmoqda...');
        await page.waitForFunction(() => window.asked);
        await page.evaluate(() => window.stage.end({ winner: 'host', over: { voiceAllowed: true } }));
        if (again) {
            await page.evaluate(() => window.stage.countdown('rematch'));
            await page.evaluate(() => window.stage.play({ voiceAllowed: true }));
        }
        await page.evaluate(() => window.grant());
        await expect.poll(tracks, `again: ${again}`).toEqual(['ended']);
        await expect(row).toHaveAttribute('aria-checked', 'false');
    }
});

test('SEC-15: both players are told how many watch, a viewer and a lobby are not', async ({ page }) => {
    const sign = page.locator('[data-match] [data-watchers]');
    const count = (spectatorCount, status = 'play') => page.evaluate(([value, name]) => {
        const over = { spectatorCount: value };

        return name === 'end' ? window.stage.end({ winner: 'host', over }) : window.stage.play(over);
    }, [spectatorCount, status]);
    const told = () => page.evaluate(() => window.game.said.splice(0).filter((line) => /tomosha/.test(line)));

    for (const side of ['host', 'guest']) {
        await openMatch(page, { side });
        await count(0);
        await expect(sign).toBeHidden();
        expect(await told()).toEqual([]);
        await count(1);
        await expect(sign).toBeVisible();
        await expect(sign).toHaveText('1');
        await expect(page.getByRole('img', { name: '1 kishi tomosha qilmoqda', exact: true })).toBeVisible();
        await expect(sign).toHaveAttribute('title', '1 kishi tomosha qilmoqda');
        expect(await told()).toEqual(['1 kishi tomosha qilmoqda']);
        await count(3);
        await expect(sign).toHaveAttribute('aria-label', '3 kishi tomosha qilmoqda');
        await count(3, 'end');
        await page.evaluate(() => window.stage.countdown('rematch'));
        await count(1);
        expect(await told()).toEqual([]);
        await count(0);
        await expect(sign).toBeHidden();
        expect(await told()).toEqual([]);
        await count(2);
        expect(await told()).toEqual(['2 kishi tomosha qilmoqda']);
    }

    await openMatch(page, { side: 'spectator' });
    await count(4);
    await expect(sign).toBeHidden();
    expect(await told()).toEqual([]);
});

test('SEC-15: the number of viewers is told in the right form of each language', async ({ page }) => {
    const words = {
        uz: ['1 kishi tomosha qilmoqda', '2 kishi tomosha qilmoqda', '5 kishi tomosha qilmoqda', '21 kishi tomosha qilmoqda', '120 kishi tomosha qilmoqda'],
        ru: ['1 человек смотрит', '2 человека смотрят', '5 человек смотрят', '21 человек смотрит', '120 человек смотрят'],
        en: ['1 person is watching', '2 people are watching', '5 people are watching', '21 people are watching', '120 people are watching'],
        de: ['1 Person schaut zu', '2 Personen schauen zu', '5 Personen schauen zu', '21 Personen schauen zu', '120 Personen schauen zu'],
        es: ['1 persona está mirando', '2 personas están mirando', '5 personas están mirando', '21 personas están mirando', '120 personas están mirando'],
    };

    for (const [locale, lines] of Object.entries(words)) {
        await openMatch(page, { locale });
        expect(await page.evaluate(() => [1, 2, 5, 21, 120].map((spectatorCount) => {
            window.stage.play({ spectatorCount });
            return document.querySelector('[data-match] [data-watchers]').title;
        })), locale).toEqual(lines);
    }
});

test('CR-04: the clock stands at 0:00 when the time is up and in a pause of the deciding question', async ({ page }) => {
    await openMatch(page);
    const value = page.locator('[data-clock-value]');

    await page.evaluate(() => {
        window.stage.pause();
    });
    await expect(value).toHaveText('2:42');
    await page.evaluate(() => {
        window.stage.play({ endsAt: null, remainingSec: 0, status: 'paused', phase: null, pausedUntil: Date.now() + 30_000 });
    });
    await expect(value).toHaveText('0:00');
    await page.evaluate(() => {
        window.stage.end({ winner: 'host', reason: 'time', over: { remainingSec: 0 } });
    });
    await expect(value).toHaveText('0:00');
});

test('CR-05: the music stops over a seat taken in another window, a page that is being updated and a closed room, and returns with the seat', async ({ page }) => {
    await openMatch(page);
    const heard = await page.evaluate(() => {
        const calls = [];
        const last = () => calls.at(-1);

        window.game.sound.match = (active) => calls.push(active);
        window.stage.play();
        const steps = [last()];

        window.game.send('seat:replaced');
        steps.push(last());
        window.stage.back();
        steps.push(last());
        for (const status of ['session_ended', 'updating']) {
            window.stage.connection(status);
            steps.push(last());
            window.stage.back();
        }

        steps.push(last());
        window.game.send('room:closed', { code: 'server_restart' });
        steps.push(last());
        return steps;
    });

    expect(heard).toEqual([true, false, true, false, false, true, false]);
});

test('CR-06: a seat that could not be taken back during a match is told in words that are true for a page that stands', async ({ page }) => {
    await openMatch(page);
    const press = (answer, event) => page.evaluate(async ([given, type]) => {
        window.game.replies.takeSeatBack = given;
        window.game.send('seat:replaced');
        window.game.said.length = 0;
        document.querySelector('[data-notice-action]').click();

        if (type) {
            window.game.send(type, given);
        }

        await new Promise((resolve) => setTimeout(resolve));
        return [window.game.state().screen, ...window.game.said];
    }, [answer, event]);

    expect(await press({ ok: false, error_code: 'offline', params: {} })).toEqual(['replaced', "O'yin serveri javob bermayapti. Qayta urinib ko'ring."]);
    expect(await press({ ok: false, error_code: 'rate_limited', params: {} })).toEqual(['replaced', "Juda tez bosyapsiz. Biroz kutib, qayta urinib ko'ring."]);
    expect(await press({ ok: false, error_code: 'room_not_found', params: {} }, 'room:return')).toEqual(['refused']);
});

test('UI-11: the link for watching goes to the share sheet where there is one, and to the clipboard otherwise', async ({ page }) => {
    await page.addInitScript(() => {
        window.shared = [];
        window.copied = [];
        Object.defineProperty(navigator, 'share', {
            configurable: true,
            value: async (given) => {
                window.shared.push(given);

                if (window.refusal) {
                    throw new DOMException('', window.refusal);
                }
            },
        });
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async (text) => window.copied.push(text) } });
    });
    await openMatch(page);
    await page.evaluate(() => {
        window.game.replies['room:watch:create'] = { ok: true, token: 'a.b-c', expiresAt: Date.now() + 60_000 };
    });
    await page.locator('[data-menu]').click();
    const row = page.locator('[data-row="watch"]');
    const seen = () => page.evaluate(() => [window.shared.length, window.copied.length]);

    await expect(row).toHaveText('Tomosha havolasini yuborish');
    await row.click();
    expect(await page.evaluate(() => window.shared)).toEqual([{ title: 'Onlayn arqon tortish, tomoshabin sahifasi', url: expect.stringMatching(/\/uz\/games\/online\/watch\?token=a\.b-c$/) }]);
    await expect(row).toHaveText('Tomosha havolasini yuborish');
    await page.evaluate(() => {
        window.refusal = 'AbortError';
    });
    await row.click();
    expect(await seen()).toEqual([2, 0]);
    await page.evaluate(() => {
        window.refusal = 'NotAllowedError';
    });
    await row.click();
    await expect(row).toHaveText('Havola nusxalandi');
    expect(await seen()).toEqual([3, 1]);
    await expect(row).toHaveText('Tomosha havolasini yuborish', { timeout: 4000 });
});

test('UI-19: every language stands on one line in the narrowest window, and long words may be divided in the language of the set', async ({ page }) => {
    for (const width of [320, 340, 359, 360]) {
        await page.setViewportSize({ width, height: 640 });
        await openMatch(page, { locale: 'de' });
        await page.locator('[data-menu]').click();
        await page.locator('[data-row="language"]').click();
        const choices = await page.locator('[data-choices="language"] .og-choice').evaluateAll((nodes) => nodes.map((node) => {
            const range = document.createRange();

            range.selectNodeContents(node);

            return { left: Math.round(node.getBoundingClientRect().left), lines: new Set([...range.getClientRects()].map(({ top }) => Math.round(top))).size };
        }));

        expect.soft(choices.map(({ lines }) => lines), `${width}`).toEqual([1, 1, 1, 1, 1]);
        expect.soft(new Set(choices.map(({ left }) => left)).size, `${width}: columns`).toBe(2);
    }

    await page.locator('[data-settings-close]').click();
    await ask(page, QUESTIONS.long);
    expect(await page.locator('[data-question-text], [data-answer-text]').evaluateAll((nodes) => nodes.map((node) => [getComputedStyle(node).hyphens, node.closest('[lang]').lang]))).toEqual(Array(5).fill(['auto', 'uz']));
});

test('UI-05: a lost connection says what it costs, and after 45 seconds that the match may be over @turn', async ({ page }) => {
    const text = page.locator('[data-notice-text]');
    const said = () => page.evaluate(() => window.game.said);

    await page.clock.install();
    await openMatch(page);
    await ask(page, QUESTIONS.plain);
    await page.evaluate(() => window.stage.connection('reconnecting'));
    await expect(page.locator('[data-notice-title]')).toHaveText('Ulanish uzildi, qayta ulanmoqda');
    await expect(text).toHaveText('Tezroq qayting, aks holda raqib yutadi');
    await page.clock.runFor(44_000);
    await expect(text).toHaveText('Tezroq qayting, aks holda raqib yutadi');
    await page.clock.runFor(1500);
    await expect(text).toHaveText("O'yin tugagan bo'lishi mumkin");
    expect((await said()).slice(-2)).toEqual(['Tezroq qayting, aks holda raqib yutadi', "O'yin tugagan bo'lishi mumkin"]);
    await page.evaluate(() => {
        window.stage.connection('online');
        window.stage.pause();
    });
    await expect(text).toHaveText('Qaytmasa, siz yutasiz');
    await page.evaluate(() => window.stage.pause(38_000, true));
    await expect(text).toBeHidden();
});

test('UI-03: after a wrong answer to the deciding question its sentence stands over a readable question', async ({ page }) => {
    const line = page.locator('[data-spent]');

    for (const [width, height, kind] of [[390, 844, 'plain'], [320, 568, 'longPicture'], [844, 390, 'longPicture']]) {
        await page.setViewportSize({ width, height });
        await openMatch(page);
        await page.evaluate((question) => window.stage.deciding(question), QUESTIONS[kind]);
        await expect(line).toBeHidden();
        await page.locator('[data-answer="3"]').scrollIntoViewIfNeeded();
        await page.evaluate(() => {
            window.stage.choose(3);
            window.stage.answer(3, -1, 0);
        });
        await expect(line).toHaveText('Siz imkoniyatingizdan foydalandingiz, Bekzod javobini kutyapmiz');
        await expect(line).toBeInViewport({ ratio: 1 });
        await expect(question(page)).toBeInViewport();
        await expect(page.locator('[data-notice-box]')).toBeHidden();
        expect(await page.evaluate(() => window.game.said.at(-1))).toBe('Xato. Siz imkoniyatingizdan foydalandingiz, Bekzod javobini kutyapmiz');
        await page.evaluate(() => window.stage.end({ winner: 'guest', reason: 'tiebreak' }));
        await expect(line).toBeHidden();
    }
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

                panel.querySelectorAll('#ogLanguages .og-choice').forEach((node) => {
                    if (node.getBoundingClientRect().height < 44) {
                        list.push(`low: ${node.textContent} ${node.getBoundingClientRect().height}`);
                    }
                });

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

test('REG-04: Escape in the report window after the match ended leaves the focus on the main button of the result', async ({ page }) => {
    await openMatch(page);
    await page.evaluate(() => window.stage.play({ visibility: 'public' }));
    await page.locator('[data-menu]').click();
    await page.locator('[data-row="report"]').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-report-dialog]')).toBeVisible();
    await page.evaluate(() => window.stage.end({ winner: 'host', over: { visibility: 'public' } }));
    await expect(page.locator('#ogResult')).toBeVisible();
    await page.waitForTimeout(800);
    await page.keyboard.press('Escape');
    await expect(page.locator('[data-report-dialog]')).toBeHidden();
    await expect(page.locator('#ogResult [data-result-main]')).toBeFocused();
});
