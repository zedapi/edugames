import { expect, test } from '@playwright/test';
import { script } from './support/online-script.mjs';
import { startStand } from './support/online-stand/stand.mjs';

const PICTURE = '/images/maths/scene-thinking-v1.webp';
const SUM = { question: '7 + 5 = ?', options: ['11', '12', '13', '14'], imageUrl: '', imageUnavailable: false };
const ANIMAL = { question: 'Bu rasmda qaysi hayvon tasvirlangan?', options: ['Tipratikan', 'Quyon', 'Olmaxon', "Bo'rsiq"], imageUrl: PICTURE, imageUnavailable: false };

const entry = (side, seq, question, more = {}) => ({ side, seq, ...question, answered: false, selectedIndex: -1, correctIndex: -1, isCorrect: false, playerName: 'Anvar', ...more });
const room = (host) => ({
    code: '483920', mode: 'subject', status: 'active', phase: 'play', matchId: 'm1', winner: '', finishReason: '', visibility: 'private', remainingSec: 60, timeLimitSec: 60, endsAt: Date.now() + 60_000, lead: 1, stepsToWin: 6, spectatorCount: 1,
    subject: { id: 1, name: 'Tabiat' }, spectatorQuestion: host, spectatorQuestions: { activeSide: host ? 'host' : '', host, guest: null },
    players: { host: { name: 'Anvar', score: 1, connected: true, ready: true }, guest: { name: 'Malika', score: 0, connected: true, ready: true } },
});

let stand;

test.beforeAll(async () => {
    test.setTimeout(150_000);
    stand = await startStand();
});
test.afterAll(() => stand?.stop());

const watch = async (browser, host) => {
    const { context } = await stand.open(browser, { path: '/games/online' });
    const page = await context.newPage();
    const errors = [];

    page.on('pageerror', (error) => errors.push(String(error)));
    await page.setViewportSize({ width: 1280, height: 900 });
    const { emit } = await script(page, { 'room:watch:join': () => ({ ok: true, code: '483920', youSide: 'spectator', state: room(host) }) });

    await page.goto(`${stand.url}/uz/games/online/watch?token=watch-token_1234`);
    await expect(page.locator('[data-view="match"]')).toBeVisible();

    return { page, context, errors, emit };
};
const image = (page) => page.locator('[data-picture-image]');
const note = (page) => page.locator('[data-picture-missing]');

test('shows a viewer the picture of a question first, after an answer and after a late opening', async ({ browser }) => {
    const { page, context, errors, emit } = await watch(browser, entry('host', 3, ANIMAL));

    await expect(image(page)).toHaveAttribute('src', PICTURE);
    await expect(image(page)).toBeVisible();

    emit('game:question:spectator', entry('guest', 1, SUM));
    await expect(page.locator('[data-question-text]')).toHaveText(SUM.question);
    await expect(image(page)).toBeHidden();

    emit('game:question:spectator', entry('host', 4, ANIMAL));
    await expect(image(page)).toBeVisible();
    await expect.poll(() => image(page).evaluate((node) => node.naturalWidth)).toBeGreaterThan(0);

    emit('game:answer:spectator', entry('host', 4, ANIMAL, { answered: true, isCorrect: true }));
    await expect(page.locator('[data-turn]')).toHaveAttribute('data-outcome', 'right');
    await expect(page.locator('[data-turn-text]')).toHaveText("Anvar to'g'ri javob berdi");
    await expect(image(page)).toBeVisible();
    expect(errors).toEqual([]);
    await context.close();
});

test('tells a viewer that a picture is unavailable, and only for that question', async ({ browser }) => {
    const { page, context, errors, emit } = await watch(browser, entry('host', 3, { ...SUM, imageUnavailable: true }));

    await expect(note(page)).toBeVisible();
    emit('game:answer:spectator', entry('host', 3, { ...SUM, imageUnavailable: true }, { answered: true }));
    await expect(page.locator('[data-turn]')).toHaveAttribute('data-outcome', 'wrong');
    await expect(note(page)).toBeVisible();
    emit('room:state', room(null));
    await expect(page.locator('[data-notice-title]')).toHaveText('Keyingi savol hozir chiqadi');
    await expect(note(page)).toBeHidden();
    emit('game:question:spectator', entry('guest', 1, SUM));
    await expect(page.locator('[data-question-text]')).toHaveText(SUM.question);
    await expect(note(page)).toBeHidden();
    expect(errors).toEqual([]);
    await context.close();
});
