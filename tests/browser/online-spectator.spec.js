import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const PICTURE = '/images/maths/scene-thinking-v1.webp';
const SUM = { question: '7 + 5 = ?', options: ['11', '12', '13', '14'], imageUrl: '', imageUnavailable: false };
const ANIMAL = { question: 'Bu rasmda qaysi hayvon tasvirlangan?', options: ['Tipratikan', 'Quyon', 'Olmaxon', "Bo'rsiq"], imageUrl: PICTURE, imageUnavailable: false };

const entry = (side, seq, question, more = {}) => ({ side, seq, ...question, answered: false, selectedIndex: -1, correctIndex: -1, isCorrect: false, playerName: 'Anvar', ...more });
const room = (host) => ({
    code: '483920', mode: 'subject', status: 'active', winner: '', finishReason: '', visibility: 'private', remainingSec: 60, timeLimitSec: 60, ropePosition: 0, ropeLimit: 300, spectatorCount: 1,
    subject: { id: 1, name: 'Tabiat' }, spectatorQuestion: host, spectatorQuestions: { activeSide: host ? 'host' : '', host, guest: null },
    players: { host: { name: 'Anvar', score: 1, connected: true, ready: true }, guest: { name: 'Malika', score: 0, connected: true, ready: true } },
});

const watch = async (page, host) => {
    await page.addInitScript((first) => {
        const listeners = {};
        const socket = {
            connected: true,
            on: (event, listener) => (listeners[event] ??= []).push(listener),
            removeAllListeners() {},
            disconnect() {},
            connect: () => queueMicrotask(() => window.say('connect')),
            emit: (event, payload, ack) => queueMicrotask(() => {
                if (event !== 'room:watch:join') return;
                ack({ ok: true, code: first.code, state: first });
                window.say('room:state', first);
            }),
            timeout: () => socket,
        };
        let boot;
        window.say = (event, payload) => (listeners[event] ?? []).forEach((listener) => listener(payload));
        Object.defineProperty(window, 'io', { get: () => () => socket, set() {} });
        Object.defineProperty(window, '__GAME_ONLINE__', {
            get: () => boot,
            set(value) {
                boot = { ...value, socketUrl: 'https://relay.test', bootError: '', spectatorMode: true, watchToken: 'watch' };
            },
        });
    }, room(host));
    const { errors } = await openGame(page, { game: 'online', size: [1280, 900] });
    await expect(page.locator('#roomShell')).toBeVisible();

    return errors;
};
const say = (page, event, payload) => page.evaluate(([name, value]) => window.say(name, value), [event, payload]);
const image = (page) => page.locator('#questionImage');
const note = (page) => page.locator('#questionImageUnavailable');

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('shows a viewer the picture of a question first, after an answer and after a late opening', async ({ page }) => {
    const errors = await watch(page, entry('host', 3, ANIMAL));
    await expect(image(page)).toHaveAttribute('src', PICTURE);
    await expect(image(page)).toBeVisible();

    await say(page, 'game:question:spectator', entry('guest', 1, SUM));
    await expect(page.locator('#questionText')).toHaveText(SUM.question);
    await expect(image(page)).toBeHidden();

    await say(page, 'game:question:spectator', entry('host', 4, ANIMAL));
    await expect(image(page)).toBeVisible();
    await expect.poll(() => image(page).evaluate((node) => node.naturalWidth)).toBeGreaterThan(0);

    await say(page, 'game:answer:spectator', entry('host', 4, ANIMAL, { answered: true, isCorrect: true }));
    await expect(page.locator('#hostAnswerPill')).toHaveClass(/is-correct/);
    await expect(image(page)).toBeVisible();
    expect(errors).toEqual([]);
});

test('tells a viewer that a picture is unavailable, and only for that question', async ({ page }) => {
    await watch(page, entry('host', 3, { ...SUM, imageUnavailable: true }));
    await expect(note(page)).toBeVisible();
    await say(page, 'game:answer:spectator', entry('host', 3, { ...SUM, imageUnavailable: true }, { answered: true }));
    await expect(note(page)).toBeVisible();
    await say(page, 'room:state', room(null));
    await expect(page.locator('#waitingText')).toBeVisible();
    await expect(note(page)).toBeHidden();
    await say(page, 'game:question:spectator', entry('guest', 1, SUM));
    await expect(note(page)).toBeHidden();
});
