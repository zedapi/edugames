import { expect, test } from '@playwright/test';
import { io } from 'socket.io-client';
import { startStand } from './support/online-stand/stand.mjs';

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});

test.afterAll(async () => {
    await stand?.stop();
});

const solve = (text) => {
    const [, a, sign, b] = /(\d+)\s*([+])\s*(\d+)/.exec(text);

    expect(sign).toBe('+');

    return String(Number(a) + Number(b));
};

const connect = (token) => new Promise((resolve) => {
    const socket = io(`http://127.0.0.1:${stand.port}`, { auth: { token }, extraHeaders: { origin: stand.url }, transports: ['websocket'], reconnection: false });
    const done = (result) => {
        socket.close();
        resolve(result);
    };

    socket.on('connect', () => done('connected'));
    socket.on('connect_error', (error) => done(error.message));
});

const answerRight = async (page) => {
    const text = await page.locator('#questionText').textContent();
    const right = solve(text);

    await page.locator('.answer-btn', { has: page.getByText(right, { exact: true }) }).first().click();

    return text;
};

const createRoom = async (page, { set } = {}) => {
    await page.locator('#openCreateModal').click();
    await page.locator('#hostTeamInput').fill('Anvar');

    if (set) {
        await page.locator('[data-mode="subject"]').click();
        await page.locator('#subjectSelect').selectOption(String(set.id));
    }

    await page.locator('#createRoomBtn').click();
};

const joinRoom = async (page, code) => {
    await page.locator('#openJoinModal').click();
    await page.locator('#joinCodeInput').fill(code);
    await page.locator('#guestTeamInput').fill('Malika');
    await page.locator('#joinRoomBtn').click();
};

const roomCode = async (page) => {
    await expect(page.locator('#roomCodeValue')).toHaveText(/^\d{6}$/);

    return page.locator('#roomCodeValue').textContent();
};

test('two browsers play a match on the real room server and it is stored', async ({ browser }) => {
    const before = stand.storedMatches().length;
    const host = await stand.open(browser, { as: 'host' });
    const guest = await stand.open(browser, { as: 'guest', size: [1366, 641] });

    await createRoom(host.page);
    const code = await roomCode(host.page);
    await joinRoom(guest.page, code);
    await host.page.locator('#startBtn').click();

    await expect(host.page.locator('#questionText')).toHaveText(/\d/);
    await expect(guest.page.locator('#questionText')).toHaveText(/\d/);

    let asked = await answerRight(host.page);

    for (const { page } of [host, guest]) {
        await expect(page.locator('#hostScore')).toHaveText('1');
        await expect(page.locator('#guestScore')).toHaveText('0');
    }

    const result = host.page.locator('#winnerModal');

    for (let turn = 0; turn < 20 && ! await result.isVisible(); turn += 1) {
        await expect.poll(async () => await result.isVisible() || await host.page.locator('#questionText').textContent() !== asked).toBe(true);

        if (await result.isVisible()) {
            break;
        }

        asked = await answerRight(host.page);
    }

    await expect(result).toBeVisible();
    await expect(guest.page.locator('#winnerModal')).toBeVisible();
    await expect.poll(() => stand.storedMatches().length).toBe(before + 1);
    expect(stand.storedMatches().at(-1)).toMatchObject({
        room_code: code,
        host_user_id: 101,
        guest_user_id: 102,
        host_name: 'Anvar',
        guest_name: 'Malika',
        guest_score: 0,
        winner: 'host',
        finish_reason: 'rope',
    });
    expect(host.errors).toEqual([]);
    expect(guest.errors).toEqual([]);
});

test('serves the test sets to the room server, pictures included, in German', async ({ browser }) => {
    const host = await stand.open(browser, { as: 'host', locale: 'de', theme: 'dark' });

    await createRoom(host.page, { set: stand.sets.small });
    await expect(host.page.locator('#alertBox')).toBeVisible();
    await host.page.locator('#subjectSelect').selectOption(String(stand.sets.pictures.id));
    await host.page.locator('#createRoomBtn').click();
    const code = await roomCode(host.page);
    const guest = await stand.open(browser, { as: 'visitor', locale: 'de' });

    await joinRoom(guest.page, code);
    await host.page.locator('#startBtn').click();

    for (const { page } of [host, guest]) {
        await expect.poll(() => page.locator('#questionImage').evaluate((image) => image.naturalWidth)).toBe(1200);
        expect(stand.sets.pictures.questions.map((question) => question.text)).toContain(await page.locator('#questionText').textContent());
    }

    await expect(guest.page.locator('html')).toHaveAttribute('lang', 'de');
    expect(await host.page.evaluate(async () => {
        const { badWordsUrl, translationsUrlTemplate, tokenRefreshUrl } = window.__GAME_ONLINE__;
        const read = async (url, options) => (await fetch(url, options)).json();

        return [
            (await read(badWordsUrl)).length > 0,
            (await read(translationsUrlTemplate.replace('__LOCALE__', 'ru'))).locale,
            (await read(tokenRefreshUrl, { method: 'POST' })).token.split('.').length,
        ];
    })).toEqual([true, 'ru', 2]);
    expect(host.errors).toEqual([]);
    expect(guest.errors).toEqual([]);
});

test('gives one account another browser identity in another context, over a database switch and a restart', async ({ browser }) => {
    const first = await stand.open(browser, { as: 'host' });
    const second = await stand.open(browser, { as: 'host' });
    const identity = (opened) => opened.page.evaluate(() => {
        const payload = window.__GAME_ONLINE__.authToken.split('.')[0].replace(/-/g, '+').replace(/_/g, '/');
        const { uid, sid } = JSON.parse(atob(payload));

        return { uid, sid };
    });
    const [one, two] = [await identity(first), await identity(second)];

    expect(one.uid).toBe(two.uid);
    expect(one.sid).not.toBe(two.sid);

    await createRoom(first.page);
    const code = await roomCode(first.page);

    const token = await first.page.evaluate(() => window.__GAME_ONLINE__.authToken);

    expect(await connect(token)).toBe('connected');
    stand.failDatabase(true);
    expect(await connect(token)).toBe('unauthorized');
    stand.failDatabase(false);
    expect(await connect(token)).toBe('connected');

    stand.delayDatabase(1_000);
    const startedAt = Date.now();
    expect(await connect(token)).toBe('connected');
    expect(Date.now() - startedAt).toBeGreaterThanOrEqual(1_000);
    stand.delayDatabase(0);

    await stand.restartRoomServer();
    const late = await stand.open(browser, { as: 'guest' });
    await late.page.locator('#openJoinModal').click();
    await late.page.locator('#joinCodeInput').fill(code);
    await late.page.locator('#guestTeamInput').fill('Malika');
    await expect(async () => {
        await late.page.locator('#joinRoomBtn').click();
        await expect(late.page.locator('#joinAlertBox')).toContainText('topilmadi', { timeout: 1_000 });
    }).toPass();

    await first.page.reload();
    await createRoom(first.page);
    await roomCode(first.page);
});

const probe = (page) => page.evaluate(() => new Promise((resolve) => {
    window.probe = window.io(window.__GAME_ONLINE__.socketUrl, { auth: { token: window.__GAME_ONLINE__.authToken }, reconnection: false, forceNew: true, transports: ['websocket'] });
    window.probe.on('connect', () => resolve('connected'));
    window.probe.on('connect_error', () => resolve('refused'));
}));

const resolveRoom = (page) => page.evaluate(() => new Promise((resolve) => {
    window.probe.timeout(1_000).emit('room:resolve', { code: '000000' }, (timedOut, reply) => resolve(timedOut ? 'no reply' : reply.error));
}));

const refreshToken = (page) => page.evaluate(async () => {
    try {
        return (await fetch(window.__GAME_ONLINE__.tokenRefreshUrl, { method: 'POST', signal: AbortSignal.timeout(1_000) })).status;
    } catch (error) {
        return error.name;
    }
});

const seated = async (browser) => {
    const host = await stand.open(browser, { as: 'host' });
    const guest = await stand.open(browser, { as: 'guest' });
    const sockets = [];

    guest.page.on('websocket', (socket) => sockets.push(socket));
    await guest.page.reload();
    await createRoom(host.page);
    await joinRoom(guest.page, await roomCode(host.page));
    await expect(host.page.locator('#guestConn')).toHaveClass(/is-online/);

    return { host, guest, sockets, badge: host.page.locator('#guestConn') };
};

test('cuts a browser off at once, refuses it, and lets the page reconnect', async ({ browser }) => {
    const { host, guest, sockets, badge } = await seated(browser);
    const live = sockets.at(-1);

    guest.connection('off');
    await expect(badge).not.toHaveClass(/is-online/, { timeout: 2_000 });
    await expect.poll(() => live.isClosed()).toBe(true);
    expect(await probe(guest.page)).toBe('refused');
    expect(await refreshToken(guest.page)).toBe('TypeError');
    expect(await refreshToken(host.page)).toBe(200);
    await guest.page.waitForTimeout(2_000);
    await expect(badge).not.toHaveClass(/is-online/);

    guest.connection('on');
    await expect(badge).toHaveClass(/is-online/, { timeout: 15_000 });
    expect(await refreshToken(guest.page)).toBe(200);
    await host.page.locator('#startBtn').click();
    await expect(guest.page.locator('#questionText')).toHaveText(/\d/);
});

test('keeps a silent browser connected while nothing passes in either direction', async ({ browser }) => {
    const { host, guest, sockets, badge } = await seated(browser);

    await host.page.locator('#startBtn').click();
    await expect(guest.page.locator('#questionText')).toHaveText(/\d/);
    await expect(host.page.locator('#questionText')).toHaveText(/\d/);

    guest.connection('silent');
    await answerRight(guest.page);
    await answerRight(host.page);
    await expect(host.page.locator('#hostScore')).toHaveText('1');
    await guest.page.waitForTimeout(1_000);
    await expect(host.page.locator('#guestScore')).toHaveText('0');
    await expect(guest.page.locator('#hostScore')).toHaveText('0');
    expect(await refreshToken(guest.page)).toBe('TimeoutError');
    expect(sockets.at(-1).isClosed()).toBe(false);
    await expect(badge).toHaveClass(/is-online/);

    guest.connection('on');
    await expect(host.page.locator('#guestScore')).toHaveText('1');
    await expect(guest.page.locator('#hostScore')).toHaveText('1');
    expect(await refreshToken(guest.page)).toBe(200);
});

test('gives every browser its own address for the limits, unless a test shares one', async ({ browser }) => {
    const flood = (page) => page.evaluate(async () => {
        const replies = [];

        for (let socket = 0; socket < 7; socket += 1) {
            const client = window.io(window.__GAME_ONLINE__.socketUrl, { auth: { token: window.__GAME_ONLINE__.authToken }, forceNew: true, transports: ['websocket'] });

            await new Promise((resolve) => client.on('connect', resolve));

            for (let turn = 0; turn < 30; turn += 1) {
                replies.push(await new Promise((resolve) => client.emit('room:resolve', { code: '000000' }, (reply) => resolve(reply.error))));
            }

            client.close();
        }

        return replies.filter((error) => error.includes('tezligi')).length;
    });
    const noisy = await stand.open(browser, { as: 'host', address: '10.9.9.9' });
    const sharing = await stand.open(browser, { as: 'guest', address: '10.9.9.9' });
    const apart = await stand.open(browser, { as: 'third' });

    expect(await flood(noisy.page)).toBeGreaterThan(0);
    expect(await probe(sharing.page)).toBe('connected');
    expect(await probe(apart.page)).toBe('connected');
    expect(await resolveRoom(sharing.page)).toContain('tezligi');
    expect(await resolveRoom(apart.page)).toContain('topilmadi');
});

test('runs beside a second stand and leaves no room server behind', async ({ browser }) => {
    const other = await startStand({ publicRooms: true });

    expect(other.url).not.toBe(stand.url);
    expect(other.port).not.toBe(stand.port);
    const health = `http://127.0.0.1:${other.port}/healthz`;
    expect((await fetch(health)).ok).toBe(true);

    const visitor = await other.open(browser);
    await expect(visitor.page.locator('#roomVisibilityField')).toBeAttached();
    await other.stop();

    await expect(fetch(health)).rejects.toThrow();
    await expect(fetch(other.url)).rejects.toThrow();
    expect(visitor.page.isClosed()).toBe(true);
});
