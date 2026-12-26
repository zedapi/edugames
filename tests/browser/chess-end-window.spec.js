import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const WINDOW = '#chessResult';
const FACT = (name) => `${WINDOW} [data-result-fact="${name}"]`;
const NOTE = (name) => `${WINDOW} [data-chess-note="${name}"]`;
const PART = (name) => `${WINDOW} [data-chess-${name}]`;
const SIZES = [[320, 568], [390, 844], [740, 360], [1366, 768]];
const GAME = '11111111-2222-4333-8444-555555555555';
const SCHOLAR = [['e2', 'e4'], ['d1', 'h5'], ['f1', 'c4'], ['h5', 'f7']];
const FOOL = [['f2', 'f3'], ['g2', 'g4']];
const BEFORE_MATE = ['e2e4', 'e7e5', 'd1h5', 'b8c6', 'f1c4', 'g8f6'];
const BEFORE_PROMOTION = ['a2a4', 'b7b5', 'a4b5', 'a7a6', 'b5a6', 'c8b7', 'a6b7', 'h7h6'];
const RATED = { id: GAME, white: { before: 1184, after: 1196 }, black: { before: 1201, after: 1189 }, note: null };

const click = async (page, square) => {
    const box = await page.locator(`svg.cm-chessboard rect.square[data-square="${square}"]`).boundingBox();
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
};

const ready = (page) => page.waitForFunction(() => [...document.querySelectorAll('.fixed.z-999999')].every((node) => getComputedStyle(node).display === 'none'));

const move = async (page, [from, to]) => {
    await ready(page);
    await click(page, from);
    await expect(page.locator('svg.cm-chessboard .marker-selected')).toHaveCount(1);
    await click(page, to);
};

const free = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && element.scrollWidth <= element.clientWidth + 1
        && [[left + 6, top + 6], [(left + right) / 2, (top + bottom) / 2], [left + 6, bottom - 6], [right - 6, bottom - 6]]
            .every(([x, y]) => element.contains(document.elementFromPoint(x, y)));
});

async function openBot(page, { replies, ...options }) {
    await page.emulateMedia({ reducedMotion: options.motion ? 'no-preference' : 'reduce' });
    await page.addInitScript((answers) => {
        window.history.replaceState(null, '', '?level=1&hint=0&warn=0&eval=0');
        Math.random = () => 0.99;
        window.moved = [];
        const animate = Element.prototype.animate;
        Element.prototype.animate = function record(...rest) {
            window.moved.push(this.textContent.trim());
            return animate.apply(this, rest);
        };
        let left = [...answers];
        window.Worker = class {
            postMessage(command) {
                const say = (data) => setTimeout(() => this.onmessage({ data }), 0);
                if (command === 'uci') {
                    say('uciok');
                } else if (command === 'isready') {
                    say('readyok');
                } else if (String(command).startsWith('go')) {
                    const reply = left.shift();
                    say(`info depth 2 multipv 1 score cp 10 pv ${reply}`);
                    say(`bestmove ${reply}`);
                }
            }

            terminate() {}
        };
    }, replies);

    const opened = await openGame(page, { game: 'chess-bot', answer: { '/plays': { ok: true } }, ...options });
    await page.route('**/games/chess-bot?*', (route) => route.fallback({ url: route.request().url().split('?')[0] }));

    return opened;
}

async function playBot(page, moves) {
    for (const [index, squares] of moves.entries()) {
        await expect(page.locator('.chess-play__moves .chess-moves__m')).toHaveCount(index * 2);
        await move(page, squares);
    }
    await expect(page.locator(WINDOW)).toBeVisible();
}

async function openOnline(page, { state = {}, game = 'chess-game', answer = {}, ...options } = {}) {
    const { moves = BEFORE_MATE, ...rest } = state;
    const side = (pid, handle, rating) => ({ pid, handle, ratings: { rapid: [rating, 14] } });

    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.addInitScript((initial) => {
        const server = { up: true, sent: [], state: initial, socket: null };
        const say = (text) => server.socket?.onmessage({ data: text });
        server.push = (event, data) => say(`42${JSON.stringify([event, data])}`);
        server.drop = () => {
            server.up = false;
            server.socket.readyState = 3;
            server.socket.onclose({ code: 1006, reason: '' });
        };

        class Socket {
            constructor(url) {
                this.readyState = 0;
                if (!String(url).includes('socket.io-chess')) {
                    return;
                }
                setTimeout(() => {
                    if (!server.up) {
                        this.readyState = 3;
                        this.onerror({});
                        this.onclose({ code: 1006, reason: '' });
                        return;
                    }
                    server.socket = this;
                    this.readyState = 1;
                    this.onopen({});
                    say('0{"sid":"a","upgrades":[],"pingInterval":600000,"pingTimeout":600000,"maxPayload":1000000}');
                }, 0);
            }

            send(text) {
                if (text.startsWith('40')) {
                    setTimeout(() => {
                        say('40{"sid":"b"}');
                        server.push('session:state', {});
                    }, 0);
                    return;
                }
                const [, id, body] = text.match(/^42(\d*)(\[.*)$/) ?? [];
                if (body) {
                    const [event, data] = JSON.parse(body);
                    server.sent.push([event, data]);
                    setTimeout(() => say(`43${id}${JSON.stringify([{ ok: true, data: event === 'game:sync' ? server.state : {} }])}`), 0);
                }
            }

            close() {
                this.readyState = 3;
            }
        }
        Object.defineProperty(window, 'WebSocket', { get: () => Socket, set() {} });
        window.chessServer = server;
    }, {
        id: GAME, mode: 'quick', rated: true, control: '10+0', ratingClass: 'rapid',
        white: side('100011', 'malika.sh', 1184), black: side('100012', 'temur_a', 1201),
        moves: moves.map((uci) => ({ uci })), status: 'active', result: null, reason: null,
        clock: { white: 540000, black: 520000, running: true }, you: 'white', drawOfferBy: null,
        presence: { white: true, black: true }, firstMoveMs: null, ...rest,
    });

    const opened = await openGame(page, {
        game,
        answer: { '/api/chess/token': { ok: true, token: 'token', expires_in: 300 }, '/report': { ok: true }, '/api/chess/blocks/100012': { ok: true }, ...answer },
        ...options,
    });
    const push = (event, data = {}) => page.evaluate(([name, payload]) => window.chessServer.push(name, payload), [event, { id: GAME, ...data }]);

    return { ...opened, push, sent: () => page.evaluate(() => window.chessServer.sent) };
}

async function openOver(page, state = {}, options = {}) {
    const online = await openOnline(page, { state: { status: 'over', result: 'white', reason: 'checkmate', moves: [...BEFORE_MATE, 'h5f7'], ...state }, ...options });
    await expect(page.locator(WINDOW)).toBeVisible();
    await page.waitForTimeout(260);

    return online;
}

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('chess against the computer: the end', () => {
    test('a won round names the mate, keeps the board on close, and starts clean', async ({ page }) => {
        const { errors } = await openBot(page, { replies: ['e7e5', 'e7e5', 'b8c6', 'g8f6'], motion: true });
        await move(page, SCHOLAR[0]);
        await page.getByRole('button', { name: 'Qaytarish' }).click();
        expect(await page.evaluate(() => window.moved)).toEqual(['Qaytarish']);
        await playBot(page, SCHOLAR);

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        await expect(page.locator(`${WINDOW}Title`)).toHaveText('Siz yutdingiz');
        await expect(page.locator(`${WINDOW}Message`)).toHaveText("Mat. Yaxshi o'ynadingiz!");
        await expect(page.locator(PART('new'))).toBeFocused();
        await expect(page.locator('dialog')).toHaveCount(0);
        await expect(page.locator('[data-chess-page]')).toHaveAttribute('inert', '');
        await expect(page.locator(PART('level'))).toHaveAttribute('href', '/uz/games/chess?setup=computer');

        await page.keyboard.press('Escape');
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        await expect(page.locator('.chess-moves__m')).toHaveCount(7);
        await expect(page.locator('.chess-play__actions .chess-btn').first()).toBeFocused();
        await click(page, 'a2');
        await expect(page.locator('svg.cm-chessboard .marker-selected')).toHaveCount(0);

        await Promise.all([page.waitForEvent('load'), page.locator('.chess-play__actions .chess-btn').nth(1).click()]);
        await expect(page.locator('.chess-moves__empty')).toBeVisible();
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        expect(errors).toEqual([]);
    });

    test('a lost round opens the review above nothing, and every action is whole on every screen', async ({ page }) => {
        await openBot(page, { replies: ['e7e5', 'd8h4'], locale: 'de' });
        await playBot(page, FOOL);
        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
        await expect(page.locator(`${WINDOW}Title`)).toHaveText('Du hast verloren');

        for (const [width, height] of SIZES) {
            await page.setViewportSize({ width, height });
            for (const control of [PART('new'), PART('review'), PART('level'), `${WINDOW} [data-result-copy]`, `${WINDOW} [data-result-close]`]) {
                expect(await free(page.locator(control)), `${control} at ${width}x${height}`).toBe(true);
            }
        }

        await page.evaluate(() => document.body.appendChild(document.createElement('dialog')).showModal());
        await page.keyboard.press('Escape');
        await expect(page.locator('dialog[open]')).toHaveCount(0);
        await expect(page.locator(WINDOW)).toBeVisible();

        await page.waitForTimeout(260);
        await Promise.all([page.waitForEvent('load'), page.locator(PART('new')).click()]);
        await expect(page.locator('.chess-moves__empty')).toBeVisible();
        await playBot(page, FOOL);
        await page.waitForTimeout(260);
        await page.locator(PART('review')).click();
        await expect(page.locator('dialog[open]')).toBeVisible();
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        await page.keyboard.press('Escape');
        await expect(page.locator('dialog')).toHaveCount(0);
        await expect(page.locator('.chess-play__actions .chess-btn').first()).toBeFocused();
    });
});

test.describe('chess online: the end', () => {
    test('a mate on the board brings the result, then the rating, and no packet moves the focus', async ({ page }) => {
        const { errors, push, sent } = await openOnline(page);
        await page.waitForSelector('.chess-play[data-status="active"]');
        await move(page, SCHOLAR[3]);
        await expect.poll(async () => (await sent()).filter(([event]) => event === 'game:move')).toEqual([['game:move', { id: GAME, ply: 6, uci: 'h5f7' }]]);
        await push('game:over', { result: 'white', reason: 'checkmate' });

        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
        await expect(page.locator(`${WINDOW}Title`)).toHaveText('Siz yutdingiz');
        await expect(page.locator(PART('next'))).toBeFocused();
        await expect(page.locator(PART('next'))).toHaveAttribute('href', '/uz/games/chess');
        await expect(page.locator(FACT('rating'))).toHaveText('1184');
        await expect(page.locator(NOTE('counting'))).toHaveText('Reytingingiz hisoblanmoqda...');
        await expect(page.locator(PART('report'))).toHaveAttribute('aria-disabled', 'true');

        await page.locator(PART('block')).focus();
        await push('game:rating', RATED);
        await expect(page.locator(FACT('rating'))).toHaveText('1184 → 1196');
        await expect(page.locator(FACT('change'))).toHaveText('+12');
        expect(await page.locator(NOTE('counting')).isHidden()).toBe(true);
        await push('game:rematch', { action: 'offer', by: 'black' });
        await expect(page.locator(PART('decline'))).toBeVisible();
        await push('game:presence', { color: 'black', online: false, awayMs: 30000 });
        await push('session:state');
        await page.evaluate(() => window.chessServer.drop());
        await expect(page.locator(NOTE('connection'))).toBeVisible();
        await expect(page.locator(PART('rematch'))).toHaveAttribute('aria-disabled', 'true');
        await expect(page.locator(FACT('change'))).toHaveText('+12');
        await expect(page.locator(PART('block'))).toBeFocused();
        await expect(page.locator(WINDOW)).toBeVisible();
        expect(errors).toEqual([]);
    });

    test('the report view keeps the reason and the focus through packets, and sends what was picked', async ({ page }) => {
        const { push, requests } = await openOver(page);
        await push('game:rating', RATED);
        await page.locator(PART('report')).click();
        await expect(page.locator(`${WINDOW}Title`)).toHaveText('temur_a haqida shikoyat');
        await expect(page.locator(`${WINDOW} [value="cheating"]`)).toBeFocused();
        await page.locator(`${WINDOW} [value="stalling"]`).evaluate((radio) => {
            radio.checked = true;
            radio.focus();
        });

        await push('game:rematch', { action: 'offer', by: 'black' });
        await push('game:presence', { color: 'black', online: false, awayMs: 30000 });
        await push('game:rating', { ...RATED, white: { before: 1184, after: 1190 } });
        await push('game:rematch', { action: 'expire', by: 'black' });
        await push('game:rematch', { action: 'offer', by: 'black' });
        await push('session:state');
        await page.waitForTimeout(100);

        await expect(page.locator(`${WINDOW}Title`)).toHaveText('temur_a haqida shikoyat');
        await expect(page.locator(`${WINDOW} [value="stalling"]`)).toBeChecked();
        await expect(page.locator(`${WINDOW} [value="stalling"]`)).toBeFocused();
        expect(await page.locator(PART('rematch')).isHidden()).toBe(true);
        expect(await page.locator(PART('next')).isHidden()).toBe(true);

        await page.locator(PART('send')).click();
        await expect(page.locator(NOTE('report'))).toHaveText("Rahmat. Biz ko'rib chiqamiz.");
        await expect(page.locator(PART('back'))).toBeFocused();
        expect(JSON.parse(requests.find(({ path }) => path.endsWith('/report')).body)).toEqual({ reason: 'stalling' });

        await page.locator(PART('back')).click();
        await expect(page.locator(`${WINDOW}Title`)).toHaveText('Siz yutdingiz');
        await expect(page.locator(PART('report'))).toBeFocused();
        await expect(page.locator(PART('rematch'))).toHaveText('Revanjni qabul qilish');
        await expect(page.locator(FACT('change'))).toHaveText('+6');
    });

    test('a rematch is offered, answered and refused without losing the focus', async ({ page }) => {
        const { push, sent } = await openOver(page);
        const answers = async () => (await sent()).filter(([event]) => event === 'game:rematch').map(([, { action }]) => action);
        const rematch = page.locator(PART('rematch'));

        await rematch.click();
        await push('game:rematch', { action: 'offer', by: 'white' });
        await expect(rematch).toHaveText('Javob kutilmoqda');
        await expect(rematch).toBeFocused();
        await rematch.evaluate((button) => button.click());
        await push('game:rematch', { action: 'decline', by: 'black' });
        await expect(page.locator(NOTE('rematch'))).toHaveText('Raqibingiz revanjni rad etdi.');
        await expect(rematch).toHaveText('Revanj');
        await expect(rematch).toBeFocused();

        const [left, top] = await rematch.evaluate((node) => [node.getBoundingClientRect().left, node.getBoundingClientRect().top]);
        await push('game:rematch', { action: 'offer', by: 'black' });
        await expect(rematch).toHaveText('Revanjni qabul qilish');
        await expect(page.locator(NOTE('rematch'))).toHaveText('temur_a revanj taklif qilmoqda.');
        expect(await rematch.evaluate((node) => [node.getBoundingClientRect().left, node.getBoundingClientRect().top])).toEqual([left, top]);
        await expect(rematch).toHaveClass(/game-result__action--main/);
        await expect(page.locator(PART('next'))).not.toHaveClass(/game-result__action--main/);
        await rematch.click();
        await page.locator(PART('decline')).focus();
        await push('game:rematch', { action: 'expire', by: 'black' });
        expect(await page.locator(PART('decline')).isHidden()).toBe(true);
        await expect(rematch).toBeFocused();
        await expect(page.locator(PART('next'))).toHaveClass(/game-result__action--main/);
        expect(await answers()).toEqual(['offer', 'accept']);

        await page.locator(PART('block')).click();
        await expect(page.locator(NOTE('block'))).toHaveText('temur_a bilan boshqa uchrashmaysiz.');
        await expect(page.locator(PART('block'))).toBeFocused();
        expect(await rematch.isHidden()).toBe(true);
    });

    test('a question still open on the board gives way to the end', async ({ page }) => {
        const { push } = await openOnline(page, { state: { moves: BEFORE_PROMOTION } });
        await page.waitForSelector('.chess-play[data-status="active"]');
        await move(page, ['b7', 'a8']);
        await expect(page.locator('.promotion-dialog-button-group')).toHaveCount(4);
        await page.locator('.chess-play__actions .chess-btn--danger').click();
        await expect(page.locator('dialog[open]')).toBeVisible();
        await push('game:over', { result: 'white', reason: 'resign' });

        await expect(page.locator(WINDOW)).toBeVisible();
        await expect(page.locator('dialog')).toHaveCount(0);
        await expect(page.locator('.promotion-dialog-button-group')).toHaveCount(0);
        await page.keyboard.press('Tab');
        await expect(page.locator(PART('rematch'))).toBeFocused();
        await page.keyboard.press('Escape');
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
        await expect(page.getByRole('button', { name: 'Natija' })).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page.locator(WINDOW)).toBeVisible();
        await expect(page.locator(PART('next'))).toBeFocused();
    });

    test('a result opened early and closed does not come back by itself', async ({ page }) => {
        const { push } = await openOnline(page);
        await page.waitForSelector('.chess-play[data-status="active"]');
        await page.evaluate(() => {
            const wait = window.setTimeout;
            window.setTimeout = (run, delay, ...rest) => wait(run, delay === 500 ? 900 : delay, ...rest);
        });
        await push('game:over', { result: 'black', reason: 'timeout' });
        await page.getByRole('button', { name: 'Natija' }).click();
        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
        await page.keyboard.press('Escape');
        await page.waitForTimeout(1000);
        expect(await page.locator(WINDOW).isHidden()).toBe(true);
    });

    test('keeps every action whole on every screen, in both views', async ({ page }) => {
        const { push } = await openOver(page, { result: 'black' }, { locale: 'de' });
        await push('game:rating', RATED);
        await push('game:rematch', { action: 'offer', by: 'black' });
        const views = [
            [['next', 'decline', 'rematch', 'review'], 'report'],
            [['send', 'back'], 'back'],
        ];

        for (const [names, leave] of views) {
            for (const [width, height] of SIZES) {
                await page.setViewportSize({ width, height });
                for (const control of [...names.map(PART), `${WINDOW} [data-result-close]`]) {
                    await expect.poll(() => free(page.locator(control)), `${control} at ${width}x${height}`).toBe(true);
                }
                const detail = await page.locator(`${WINDOW} [data-result-detail]`).evaluate((box) => [box.clientHeight, box.scrollWidth - box.clientWidth]);
                expect(detail[0], `detail at ${width}x${height}`).toBeGreaterThanOrEqual(86);
                expect(detail[1]).toBeLessThanOrEqual(0);
            }
            await page.locator(PART(leave)).click();
        }
    });

    test('an arena game leads back to the arena, and a draw has its own tone', async ({ page }) => {
        await openOver(page, { mode: 'arena', arenaId: 'arena-1', result: 'draw', reason: 'agreement' });
        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
        await expect(page.locator(PART('next'))).toHaveText('Arenaga qaytish');
        await expect(page.locator(PART('next'))).toHaveAttribute('href', '/uz/games/chess/arena/arena-1');
        expect(await page.locator(PART('rematch')).isHidden()).toBe(true);
    });
});
