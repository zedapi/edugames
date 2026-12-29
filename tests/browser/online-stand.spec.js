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

const connect = (token) => new Promise((resolve) => {
    const socket = io(`http://127.0.0.1:${stand.port}`, { auth: { token, proto: 2 }, extraHeaders: { origin: stand.url }, transports: ['websocket'], reconnection: false });
    const done = (result) => {
        socket.close();
        resolve(result);
    };

    socket.on('connect', () => done('connected'));
    socket.on('connect_error', (error) => done(error.message));
});

const events = (page) => {
    const seen = [];

    page.on('websocket', (socket) => socket.on('framereceived', ({ payload }) => {
        const packet = /^42(\[.*\])$/s.exec(String(payload));

        if (packet) {
            seen.push(JSON.parse(packet[1]));
        }
    }));

    return seen;
};

const questionsOf = (seen) => seen.filter(([event, payload]) => event === 'game:question' && ! payload.exhausted).map(([, payload]) => payload);

const state = (page) => page.locator('#online-game');

const createRoom = async (page, { set } = {}) => {
    await page.goto(new URL(page.url().replace(/\/games\/online.*$/, '/games/online/new')).toString());
    await page.locator('#onlineSetupName').waitFor({ state: 'attached' });

    const opponent = page.locator('[data-setup-item="opponent"] button');

    if (await page.locator('[data-setup-step="time"]').isVisible()) {
        await opponent.click();
    }

    await page.locator('#onlineSetupName').fill('Anvar');
    await page.locator('[data-setup-next]').click();

    if (set) {
        await page.locator('input[name="og-mode"][value="subject"]').check();
        await page.locator(`input[name="og-set"][value="${set.id}"]`).check();
    }

    await page.locator('[data-setup-next]').click();
    await page.locator('[data-create-room]').click();
    await expect(page.locator('[data-view="lobby"]')).toBeVisible();

    return new URL(page.url()).pathname.split('/').pop();
};

const joinRoom = async (page, code) => {
    await page.goto(page.url().replace(/\/games\/online.*$/, `/games/online/${code}`));
    await page.locator('#onlineJoinName').fill('Malika');
    await page.locator('#onlineJoinName').press('Enter');
    await expect(page.locator('[data-view="lobby"]')).toBeVisible();
};

const start = async (page) => {
    await page.waitForTimeout(300);
    await expect(page.locator('[data-lobby-main]')).toHaveText(/Boshlash|Starten/);
    await page.locator('[data-lobby-main]').click();
};

test('two browsers start a match on the real room server, leaving it stores it', async ({ browser }) => {
    const before = stand.storedMatches().length;
    const host = await stand.open(browser, { as: 'host' });
    const guest = await stand.open(browser, { as: 'guest', size: [1366, 641] });
    const [hostSeen, guestSeen] = [events(host.page), events(guest.page)];

    const code = await createRoom(host.page);
    await joinRoom(guest.page, code);
    await start(host.page);

    await expect.poll(() => questionsOf(hostSeen).length).toBeGreaterThan(0);
    await expect.poll(() => questionsOf(guestSeen).length).toBeGreaterThan(0);

    await guest.page.goBack();
    await guest.page.locator('[data-dialog-confirm]').click();

    await expect.poll(() => stand.storedMatches().length).toBe(before + 1);
    expect(stand.storedMatches().at(-1)).toMatchObject({
        room_code: code,
        host_user_id: 101,
        guest_user_id: 102,
        host_name: 'Anvar',
        guest_name: 'Malika',
        winner: 'host',
    });
    expect(host.errors).toEqual([]);
    expect(guest.errors).toEqual([]);
});

test('serves the test sets to the room server, pictures included, in German', async ({ browser }) => {
    const host = await stand.open(browser, { as: 'host', locale: 'de', theme: 'dark' });
    const guest = await stand.open(browser, { as: 'visitor', locale: 'de' });
    const [hostSeen, guestSeen] = [events(host.page), events(guest.page)];

    const code = await createRoom(host.page, { set: stand.sets.pictures });
    await joinRoom(guest.page, code);
    await start(host.page);

    for (const seen of [hostSeen, guestSeen]) {
        await expect.poll(() => questionsOf(seen).length).toBeGreaterThan(0);
        const [asked] = questionsOf(seen);
        expect(stand.sets.pictures.questions.map((question) => question.text)).toContain(asked.question);
        expect((await fetch(new URL(asked.imageUrl, stand.url))).status).toBe(200);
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
    const tokens = await Promise.all([first, second].map((opened) => opened.page.evaluate(async () => {
        const { tokenRefreshUrl, csrfToken } = window.__GAME_ONLINE__ ?? {};
        const url = tokenRefreshUrl ?? document.querySelector('[data-online-entry]').dataset.tokenUrl;

        return (await (await fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrfToken ?? '' } })).json()).token;
    })));
    const [one, two] = tokens.map((token) => {
        const { uid, sid } = JSON.parse(Buffer.from(token.split('.')[0], 'base64url').toString());

        return { uid, sid, token };
    });

    expect(one.uid).toBe(two.uid);
    expect(one.sid).not.toBe(two.sid);

    expect(await connect(one.token)).toBe('connected');
    stand.failDatabase(true);
    expect(await connect(one.token)).toBe('unauthorized');
    stand.failDatabase(false);
    expect(await connect(one.token)).toBe('connected');

    stand.delayDatabase(1_000);
    const startedAt = Date.now();
    expect(await connect(one.token)).toBe('connected');
    expect(Date.now() - startedAt).toBeGreaterThanOrEqual(1_000);
    stand.delayDatabase(0);

    const code = await createRoom(first.page);
    await stand.restartRoomServer();
    const late = await stand.open(browser, { as: 'guest', path: `/games/online/${code}` });
    await expect(late.page.locator('[data-join-title]')).toHaveText("Bu o'yin yopilgan yoki kod noto'g'ri.");
});

const probe = (page) => page.evaluate(() => new Promise((resolve) => {
    const socket = new WebSocket(`${window.__GAME_ONLINE__.socketUrl.replace(/^http/, 'ws')}/socket.io/?EIO=4&transport=websocket`);

    socket.onopen = () => {
        socket.close();
        resolve('connected');
    };
    socket.onerror = () => resolve('refused');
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
    const code = await createRoom(host.page);
    await joinRoom(guest.page, code);
    await expect(host.page.locator('[data-seat="guest"] [data-seat-name]')).toHaveText('Malika');

    return { host, guest, sockets, away: host.page.locator('[data-seat="guest"] [data-seat-away]') };
};

test('cuts a browser off at once, refuses it, and lets the page reconnect', async ({ browser }) => {
    const { host, guest, sockets, away } = await seated(browser);
    const live = sockets.at(-1);

    guest.connection('off');
    await expect(away).toBeVisible({ timeout: 2_000 });
    await expect.poll(() => live.isClosed()).toBe(true);
    expect(await probe(guest.page)).toBe('refused');
    expect(await refreshToken(guest.page)).toBe('TypeError');
    expect(await refreshToken(host.page)).toBe(200);
    await guest.page.waitForTimeout(2_000);
    await expect(away).toBeVisible();

    guest.connection('on');
    await expect(away).toBeHidden({ timeout: 15_000 });
    expect(await refreshToken(guest.page)).toBe(200);
    await start(host.page);
    await expect(state(guest.page)).not.toHaveAttribute('data-state', 'lobby');
});

test('keeps a silent browser connected while nothing passes in either direction', async ({ browser }) => {
    const { host, guest, sockets } = await seated(browser);

    guest.connection('silent');
    await host.page.locator('[data-lobby-leave]').click();
    await host.page.locator('[data-dialog-confirm]').click();
    await expect(host.page.locator('[data-online-entry]')).toBeVisible();
    await guest.page.waitForTimeout(1_000);
    await expect(state(guest.page)).toHaveAttribute('data-state', 'lobby');
    expect(await refreshToken(guest.page)).toBe('TimeoutError');
    expect(sockets.at(-1).isClosed()).toBe(false);

    guest.connection('on');
    await expect(state(guest.page)).not.toHaveAttribute('data-state', 'lobby');
    expect(await refreshToken(guest.page)).toBe(200);
});

const ask = (page, { sockets, turns }) => page.evaluate(async ({ sockets, turns }) => {
    const { socketUrl, authToken } = window.__GAME_ONLINE__;
    const replies = [];

    for (let index = 0; index < sockets; index += 1) {
        const socket = new WebSocket(`${socketUrl.replace(/^http/, 'ws')}/socket.io/?EIO=4&transport=websocket`);
        let receive = () => {};
        const read = () => new Promise((resolve, reject) => {
            receive = resolve;
            socket.onerror = () => reject(new Error('refused'));
        });

        socket.onmessage = ({ data }) => {
            if (data === '2') {
                socket.send('3');
            } else if (/^(0|40|43)/.test(data)) {
                receive(data);
            }
        };
        await read();
        socket.send(`40${JSON.stringify({ token: authToken, proto: 2 })}`);
        await read();

        for (let turn = 0; turn < turns; turn += 1) {
            socket.send(`42${turn}${JSON.stringify(['room:resolve', { code: '000000' }])}`);
            const answer = await read();
            replies.push(JSON.parse(answer.slice(answer.indexOf('[')))[0].error_code);
        }

        socket.close();
    }

    return replies;
}, { sockets, turns });

test('gives every browser its own address for the limits, unless a test shares one', async ({ browser }) => {
    const noisy = await stand.open(browser, { as: 'host', address: '10.9.9.9', path: '/games/online/new' });
    const sharing = await stand.open(browser, { as: 'guest', address: '10.9.9.9', path: '/games/online/new' });
    const apart = await stand.open(browser, { as: 'third', path: '/games/online/new' });

    expect(await ask(noisy.page, { sockets: 7, turns: 30 })).toContain('rate_limited');
    expect(await probe(sharing.page)).toBe('connected');
    expect(await probe(apart.page)).toBe('connected');
    expect(await ask(sharing.page, { sockets: 1, turns: 1 })).toEqual(['rate_limited']);
    expect(await ask(apart.page, { sockets: 1, turns: 1 })).toEqual(['room_not_found']);
});

test('runs beside a second stand and leaves no room server behind', async ({ browser }) => {
    const other = await startStand({ publicRooms: true });

    expect(other.url).not.toBe(stand.url);
    expect(other.port).not.toBe(stand.port);
    const health = `http://127.0.0.1:${other.port}/healthz`;
    expect((await fetch(health)).ok).toBe(true);

    const visitor = await other.open(browser);
    await expect(visitor.page.locator('[data-public-rooms]')).toBeAttached();
    await other.stop();

    await expect(fetch(health)).rejects.toThrow();
    await expect(fetch(other.url)).rejects.toThrow();
    expect(visitor.page.isClosed()).toBe(true);
});
