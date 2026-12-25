import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { openGame } from './game-pages.mjs';
import { ROOT } from './play-page.mjs';

const { loadQuizServer, startedRoom } = createRequire(import.meta.url)(path.join(ROOT, 'realtime/tests/support/quiz-server-harness.cjs'));
const PUPIL_MAIN = JSON.parse(readFileSync(path.join(ROOT, 'tests/browser/support/online-quiz-pages.fixture.json'), 'utf8')).room.replaceAll('http://localhost/', '/');

const installSocket = () => {
    const sockets = [];

    class RoomSocket {
        constructor() {
            this.readyState = 0;
            this.closed = null;
            sockets.push(this);
            setTimeout(() => {
                this.readyState = 1;
                this.onopen?.();
                this.deliver('0{"sid":"room","upgrades":[],"pingInterval":600000,"pingTimeout":600000,"maxPayload":1000000}');
            });
        }

        deliver(data) {
            this.onmessage?.({ data });
        }

        async send(frame) {
            if (frame.startsWith('40')) {
                setTimeout(() => this.deliver('40{"sid":"room"}'));

                return;
            }

            const [, id, body] = frame.match(/^42(\d*)(\[.*)$/s) ?? [];

            if (! body) {
                return;
            }

            const [event, payload] = JSON.parse(body);
            const { answer, packets } = await window.__roomCall(event, payload);

            packets.forEach((packet) => this.deliver(`42${JSON.stringify(['quiz:state', packet])}`));

            if (id) {
                this.deliver(`43${id}${JSON.stringify([answer])}`);
            }
        }

        close() {
            this.readyState = 3;
            this.onclose?.({ code: 1000, reason: '' });
        }
    }

    window.WebSocket = RoomSocket;
    window.__roomDrop = () => sockets.at(-1).close();
    window.__roomPush = (packet) => sockets.at(-1).deliver(`42${JSON.stringify(['quiz:state', packet])}`);
};

const asPage = (role, pin) => (html) => html
    .replace(/<main class="oq-[\s\S]*<\/main>/, (main) => (role === 'host' ? main : PUPIL_MAIN))
    .replace(/isAuthenticated: \w+/, `isAuthenticated: ${role === 'host'}`)
    .replace(/joinPin: "\d*"/, `joinPin: "${pin}"`)
    .replace(/showHostPanel: \w+/, `showHostPanel: ${role === 'host'}`)
    .replace(/showJoinPanel: \w+/, `showJoinPanel: ${role !== 'host'}`);

export const openRoom = async (page, { role = 'player', enter = true, classmates = 0, theme = null, ...options } = {}) => {
    const server = loadQuizServer({ now: Date.now() });
    const room = await startedRoom(server);
    const pupils = [room.player];

    for (let index = 0; index < classmates; index += 1) {
        const pupil = server.connect({});
        await pupil.call('quiz:player:join', { pin: room.pin, nickname: `Pupil ${index + 2}` });
        pupils.push(pupil);
    }

    if (theme) {
        await room.host.call('quiz:host:settings', { showQuestionsOnDevices: false, theme });
    }

    const seat = role === 'host' ? room.host : server.connect({});
    const refused = { ok: false, error: 'refused' };
    let mark = server.mark();
    const packets = () => {
        const list = seat.statesSince(mark);
        mark = server.mark();

        return list;
    };

    await page.exposeFunction('__roomCall', async (event, payload) => {
        const answer = enter && seat.events().includes(event) ? await seat.call(event, payload) : refused;

        return { answer, packets: packets() };
    });
    await page.route('https://edugames.test/**/quiz-subjects**', (route) => route.fulfill({ json: { data: [] } }));

    const edit = asPage(role, enter ? room.pin : '');
    const opened = await openGame(page, {
        game: 'online-quiz',
        ...options,
        edit: (html) => edit(html).replace('<head>', () => `<head><script>(${installSocket})()</script>`),
    });

    if (role === 'host' && enter) {
        await page.locator('#oqRoom').waitFor();
    }

    const push = async (list = packets()) => {
        for (const packet of list) {
            await page.evaluate((state) => window.__roomPush(state), packet);
        }
    };
    const next = async () => {
        const state = room.host.lastState();
        await room.host.call('quiz:host:next', {
            pin: room.pin,
            questionIndex: state.question.index,
            expectedAction: state.hostNextAction,
        });
    };
    const answerAll = () => Promise.all(pupils.map((pupil, index) => pupil.call('quiz:player:answer', {
        optionIndex: index === 1 ? 0 : index % 2,
        questionIndex: room.host.lastState().question.index,
    })));

    return {
        ...opened, server, room, seat, pupils, push, next, answerAll,
        close: () => server.dispose(),
        async join(name = 'Dilnoza') {
            await page.locator('#oqPlayerName').fill(name);
            await page.locator('#oqJoinRoomBtn').focus();
            await page.keyboard.press('Enter');
            await page.locator('#oqRoom').waitFor();
        },
        async start() {
            await room.host.call('quiz:host:start', { pin: room.pin });
            await push();
        },
        async end() {
            for (let step = 0; room.host.lastState().status !== 'finished' && step < 40; step += 1) {
                if (room.host.lastState().status === 'question') {
                    await answerAll();

                    if (role === 'player' && seat.lastState().canAnswer) {
                        await seat.call('quiz:player:answer', { optionIndex: 0, questionIndex: seat.lastState().question.index });
                    }
                } else {
                    await next();
                }
            }

            packets();
            await push([seat.lastState()]);
        },
    };
};
