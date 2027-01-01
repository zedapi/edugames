import { expect, test } from '@playwright/test';
import { inSafari, LONG_NAMES, openMatch, settled } from './support/online-tug-match.mjs';
import { startStand } from './support/online-stand/stand.mjs';
import { answer, openRoom, pair, sitDown, view, winByRope } from './support/online-tug-players.mjs';

const SIZES = ['320x568', '360x640', '390x844', '768x1024', '740x360', '844x390', '1024x650', '1366x641', '1440x900', '1908x898'];
const MISTAKES = Array.from({ length: 10 }, (_, index) => ({
    question: index % 3 ? `${index} + 7 = ?` : 'Welche dieser Aussagen beschreibt am genauesten, warum Laubbäume im Herbst ihre Farbe verlieren?',
    imageUrl: index === 1 ? '/pictures/scale.webp' : '',
    chosen: index % 3 ? String(index + 8) : 'Die Blätter nehmen mehr Wasser auf',
    right: index % 3 ? String(index + 7) : 'Das Chlorophyll wird abgebaut, andere Farbstoffe werden sichtbar',
}));

const ENDINGS = [
    { name: 'rope', score: [7, 1], given: { winner: 'host' }, host: ['Siz yutdingiz!', "Arqonni 6 qadam o'zingizga tortdingiz"], guest: ['Bu safar Aziza kuchliroq chiqdi', "Arqon 6 qadam ko'k tomonga o'tdi"], viewer: ['Aziza yutdi', "Arqon 6 qadam ko'k tomonga o'tdi"], byAnswers: true },
    { name: 'red rope', score: [1, 7], given: { winner: 'guest' }, host: ['Bu safar Bekzod kuchliroq chiqdi', "Arqon 6 qadam qizil tomonga o'tdi"], guest: ['Siz yutdingiz!', "Arqonni 6 qadam o'zingizga tortdingiz"], viewer: ['Bekzod yutdi', "Arqon 6 qadam qizil tomonga o'tdi"], byAnswers: true },
    { name: 'time', score: [4, 2], given: { winner: 'host', reason: 'time' }, host: ['Siz yutdingiz!'], guest: ['Bu safar Aziza kuchliroq chiqdi'], viewer: ['Aziza yutdi'], byAnswers: true },
    { name: 'time, draw', score: [2, 2], given: { winner: 'draw', reason: 'time' }, host: ['Durang'], guest: ['Durang'], viewer: ['Durang'] },
    { name: 'questions', score: [9, 7], given: { winner: 'host', reason: 'questions' }, host: ['Siz yutdingiz!'], guest: ['Bu safar Aziza kuchliroq chiqdi'], viewer: ['Aziza yutdi'], byAnswers: true },
    { name: 'decided', score: [8, 3], given: { winner: 'host', reason: 'decided' }, host: ['Siz yutdingiz!'], guest: ['Bu safar Aziza kuchliroq chiqdi'], viewer: ['Aziza yutdi'], byAnswers: true },
    { name: 'tiebreak', score: [3, 4], given: { winner: 'guest', reason: 'tiebreak' }, host: ['Bu safar Bekzod kuchliroq chiqdi'], guest: ['Siz yutdingiz!'], viewer: ['Bekzod yutdi'], byAnswers: true },
    { name: 'tiebreak, draw', score: [3, 3], given: { winner: 'draw', reason: 'tiebreak' }, host: ['Durang'], guest: ['Durang'], viewer: ['Durang'] },
    { name: 'idle', score: [0, 0], given: { winner: 'draw', reason: 'idle' }, host: ['Durang'], guest: ['Durang'], viewer: ['Durang'] },
    { name: 'forfeit', score: [0, 2], given: { winner: 'host', reason: 'forfeit', forfeitSide: 'guest' }, host: ['Siz yutdingiz!', /Bekzod/], guest: ['Bu safar Aziza kuchliroq chiqdi', "Siz o'yindan chiqdingiz"], viewer: ['Aziza yutdi', /Bekzod/] },
    { name: 'disconnect', score: [2, 0], given: { winner: 'guest', reason: 'disconnect', forfeitSide: 'host' }, host: ['Bu safar Bekzod kuchliroq chiqdi', 'Ulanishingiz uzildi va vaqtida tiklanmadi'], guest: ['Siz yutdingiz!', /Aziza/], viewer: ['Bekzod yutdi', /Aziza/] },
    { name: 'unfinished', score: [2, 1], given: { winner: '', reason: 'unfinished' }, host: ["O'yin tugamay qoldi", "Ikkala o'yinchining ham ulanishi uzildi"], guest: ["O'yin tugamay qoldi"], viewer: ["O'yin tugamay qoldi"] },
];

const result = (page) => page.locator('#ogResult');
const action = (page, name) => page.locator(`#ogResult [data-${name}]`);
const sized = (page, size) => page.setViewportSize({ width: Number(size.split('x')[0]), height: Number(size.split('x')[1]) });
const opened = async (page) => {
    await expect(result(page)).toBeVisible();
    await page.waitForTimeout(650);
};
const pressed = (page) => page.evaluate(() => window.game.pressed.map(([name]) => name));
const end = (page, given, score = [7, 1]) => page.evaluate(([value, points]) => {
    window.stage.play();
    window.stage.score(...points);
    window.stage.end(value);
}, [given, score]);

const layout = (page, scrolling = true) => page.evaluate((scrolling) => {
    const root = document.querySelector('#ogResult');
    const box = root.querySelector('.game-result__window');
    const seen = (node) => node.checkVisibility({ visibilityProperty: true }) && node.getClientRects().length > 0;
    const rect = (node) => node.getBoundingClientRect();
    const frame = rect(box);
    const faults = [];
    const say = (node) => (node.textContent.trim() || node.className).slice(0, 40);
    const buttons = [...root.querySelectorAll('button')].filter(seen);
    const parts = ['title', 'message', 'teams', 'facts', 'detail', 'choices'].map((name) => root.querySelector(`.game-result__${name}`)).filter(seen);
    const art = root.querySelector('.game-result__art');
    const pictured = seen(art);
    const side = pictured && rect(art).height > rect(box).height - 4;
    const scrolls = box.scrollHeight > box.clientHeight + 1;

    box.scrollTop = 0;

    if (frame.left < 0 || frame.top < 0 || frame.right > innerWidth || frame.bottom > innerHeight) {
        faults.push(`window outside: ${JSON.stringify(frame)}`);
    }

    if (box.scrollWidth > box.clientWidth + 1) {
        faults.push(`window is wider than its frame: ${box.scrollWidth} in ${box.clientWidth}`);
    }

    if (scrolls && ! scrolling) {
        faults.push(`window scrolls: ${box.scrollHeight} in ${box.clientHeight}`);
    }

    for (const button of buttons) {
        const place = rect(button);
        const over = document.elementFromPoint(place.left + place.width / 2, place.top + place.height / 2);

        if (place.height < 43.9 || place.width < 43.9) {
            faults.push(`small target ${say(button)} ${place.width}x${place.height}`);
        }

        if (place.bottom > frame.bottom || place.top < frame.top || ! button.contains(over)) {
            faults.push(`out of reach ${say(button)}`);
        }

        if (! button.hasAttribute('data-result-main') && button.textContent.trim().length < 16 && button.querySelector('span').getClientRects().length > 1) {
            faults.push(`two lines ${say(button)}`);
        }

        if (button.scrollWidth > button.clientWidth + 1) {
            faults.push(`cut ${say(button)}`);
        }
    }

    parts.forEach((part, index) => {
        const next = parts[index + 1];

        if (scrolls && next === parts.at(-1)) {
            box.scrollTop = box.scrollHeight;
        }

        if (next && rect(part).bottom > rect(next).top + 1) {
            faults.push(`${part.className} over ${next.className}`);
        }

        box.scrollTop = 0;

        if (pictured && (side ? rect(part).left < rect(art).right : ! (scrolls && ! next) && rect(part).top < rect(art).bottom - 1)) {
            faults.push(`${part.className} over the picture`);
        }
    });

    for (const node of root.querySelectorAll('*')) {
        if (seen(node) && ! node.closest('.og-arena') && [...node.childNodes].some((child) => child.nodeType === 3 && child.textContent.trim())) {
            if (parseFloat(getComputedStyle(node).fontSize) < 16) {
                faults.push(`small text ${say(node)}`);
            }

            const shortened = node.matches('.game-result__team-name') && node.closest('.game-result__team').title === node.textContent.trim();

            if (node.scrollWidth > node.clientWidth + 1 && ! shortened && getComputedStyle(node).display !== 'inline') {
                faults.push(`cut text ${say(node)}`);
            }
        }
    }

    const sign = root.querySelector('[data-watchers]');

    if (seen(sign)) {
        const [own, picture] = [rect(sign), rect(art)];

        if (! pictured || own.left < picture.left || own.right > picture.right || own.top < picture.top || own.bottom > picture.bottom) {
            faults.push(`the sign of the viewers is off the picture: ${JSON.stringify(own)}`);
        }
    }

    if (pictured && (rect(art).height < 80 || rect(art).width < 120)) {
        faults.push(`picture ${rect(art).width}x${rect(art).height}`);
    }

    return faults;
}, scrolling);

test('U-40: names every ending from the view of its reader', async ({ page }) => {
    test.setTimeout(120_000);

    for (const [who, side] of [['host', 'host'], ['guest', 'guest'], ['viewer', '']]) {
        for (const ending of ENDINGS) {
            const errors = await openMatch(page, { side: side || 'host' });

            if (! side) {
                await page.evaluate(() => window.game.sit(''));
            }

            await end(page, ending.given, ending.score);
            await expect(result(page), `${ending.name}, ${who}`).toBeVisible();

            await expect(result(page).locator('.og-arena')).toHaveAttribute('data-moment', { host: 'blue-win', guest: 'red-win' }[ending.given.winner] ?? 'scene');

            const seen = await page.evaluate(() => ({
                title: document.querySelector('[data-result-title]').textContent,
                message: document.querySelector('[data-result-message]').textContent,
                tone: document.querySelector('#ogResult').dataset.tone,
                confetti: document.querySelectorAll('.game-result__confetti').length,
                heard: window.game.heard.filter((name) => ['winner.mp3', 'game_over.mp3'].includes(name)),
                scores: [1, 2].map((team) => document.querySelector(`[data-result-team-${team}-score]`).textContent),
                facts: ['right', 'wrong', 'time'].map((name) => document.querySelector(`[data-result-fact="${name}"]`).textContent),
            }));
            const [title, message] = ending[who];
            const winner = ending.given.winner;
            const won = (['host', 'guest'].includes(winner) && [winner, ''].includes(side));
            const lost = ['host', 'guest'].includes(winner) && ! won;
            const celebrated = won && !! side && ending.byAnswers;

            expect.soft(seen.title, `${ending.name}, ${who}`).toBe(title);
            expect.soft(seen.message, `${ending.name}, ${who}`).not.toBe('');

            if (message) {
                expect.soft(seen.message, `${ending.name}, ${who}`).toMatch(message instanceof RegExp ? message : new RegExp(`^${message}$`));
            }

            expect.soft(seen.tone, `${ending.name}, ${who}`).toBe(won ? 'won' : lost ? 'lost' : 'finished');
            expect.soft(seen.confetti, `${ending.name}, ${who}: confetti`).toBe(celebrated ? 1 : 0);
            expect.soft(seen.heard, `${ending.name}, ${who}: sound`).toEqual(won ? ['winner.mp3'] : lost ? ['game_over.mp3'] : []);
            expect.soft(seen.scores).toEqual(ending.score.map(String));
            expect.soft(seen.facts).toEqual([ending.score.join(' : '), '1 : 3', '1:25']);
            expect(errors).toEqual([]);
        }
    }
});

for (const [locale, theme] of [['de', 'light'], ['ru', 'dark'], ['uz', 'light'], ['es', 'dark'], ['en', 'light']]) {
    test(`fits with long names, long texts and ten mistakes at every size: ${locale}${inSafari(['de', 'uz'].includes(locale))}`, async ({ browserName, page }) => {
        test.setTimeout(120_000);
        const errors = await openMatch(page, { locale, theme, names: LONG_NAMES, side: 'guest' });

        await end(page, { winner: 'host', reason: 'rope', mistakes: MISTAKES, over: { visibility: 'public' } }, [12, 6]);
        await expect(result(page)).toBeVisible();

        for (const open of [false, true]) {
            await page.locator('[data-mistakes]').evaluate((node, value) => {
                node.open = value;
            }, open);

            for (const state of browserName === 'webkit' ? ['accept'] : ['again', 'accept', 'waiting', 'left']) {
                await page.evaluate((value) => ({
                    again: () => window.stage.after(),
                    accept: () => window.stage.offer('host'),
                    waiting: () => window.stage.offer('guest'),
                    left: () => window.stage.close('left', 'host', 'host'),
                })[value](), state);

                for (const size of SIZES) {
                    await sized(page, size);
                    await settled(page);
                    expect.soft(await layout(page, false), `${size} ${state}${open ? ', mistakes open' : ''}`).toEqual([]);
                }
            }
        }

        expect(errors).toEqual([]);
    });
}

test(`SEC-15: the result tells how many watch, on the picture, and moves nothing${inSafari(true)}`, async ({ page }) => {
    test.setTimeout(120_000);
    const sign = page.locator('#ogResult [data-watchers]');
    const places = () => page.evaluate(() => [...document.querySelectorAll('#ogResult :is(.game-result__window, .game-result__art, .game-result__title, .game-result__message, .game-result__score, .game-result__team-name, .game-result__fact, button)')].map((node) => {
        const { left, top, width, height } = node.getBoundingClientRect();

        return [left, top, width, height].map(Math.round).join();
    }));
    const beside = () => page.evaluate(() => {
        const [own, picture] = ['[data-watchers]', '.game-result__art'].map((name) => document.querySelector(`#ogResult ${name}`).getBoundingClientRect());
        const off = Math.round(own.left - picture.left - (picture.right - own.right));

        return Math.abs(off) < 2 ? 'middle' : off > 0 ? 'right' : 'left';
    });
    const watched = (spectatorCount) => page.evaluate((count) => window.stage.after({ spectatorCount: count }), spectatorCount);

    for (const [side, winner, theme] of [['host', 'host', 'light'], ['guest', 'host', 'dark'], ['host', 'guest', 'light'], ['guest', 'draw', 'light']]) {
        const errors = await openMatch(page, { side, theme });

        await end(page, { winner, reason: winner === 'draw' ? 'time' : 'rope' }, winner === 'draw' ? [3, 3] : [4, 2]);
        await opened(page);

        for (const size of [...SIZES, '1920x1064']) {
            await sized(page, size);
            await watched(0);
            await settled(page);
            await expect(sign).toBeHidden();
            const alone = await places();

            for (const count of [1, 120]) {
                await watched(count);
                await expect(sign, `${size} ${winner}`).toBeVisible();
                await expect(sign).toHaveText(count > 99 ? '99+' : String(count));
                await expect(sign).toHaveAttribute('aria-label', `${count} kishi tomosha qilmoqda`);
                expect.soft(await layout(page, false), `${size} ${winner} ${count}`).toEqual([]);
                expect.soft(await places(), `${size} ${winner} ${count}: nothing moves`).toEqual(alone);
                expect.soft(await beside(), `${size} ${winner} ${count}: away from the children who jump`).toBe({ host: 'right', guest: 'left', draw: 'middle' }[winner]);
            }
        }

        await expect(result(page).getByRole('img', { name: '120 kishi tomosha qilmoqda' })).toBeVisible();
        expect(errors).toEqual([]);
    }

    await openMatch(page, { side: 'spectator' });
    await end(page, { winner: 'host', over: { spectatorCount: 3 } });
    await opened(page);
    await expect(sign).toBeHidden();
});

test('SEC-15: the sign goes with the picture and never lies on the words', async ({ page }) => {
    const sign = page.locator('#ogResult [data-watchers]');

    for (const scale of [1, 2]) {
        await openMatch(page, { scale, locale: 'de', names: LONG_NAMES, side: 'guest' });
        await end(page, { winner: 'host', reason: 'rope', mistakes: MISTAKES, over: { visibility: 'public', spectatorCount: 12 } }, [12, 6]);
        await opened(page);

        for (const open of [false, true]) {
            await page.locator('[data-mistakes]').evaluate((node, value) => {
                node.open = value;
            }, open);

            for (const size of SIZES) {
                await sized(page, size);
                await settled(page);
                const place = `${size}, ${scale}${open ? ', mistakes open' : ''}`;

                expect.soft(await sign.isVisible(), place).toBe(await page.locator('#ogResult .game-result__art').isVisible());
                expect.soft((await layout(page)).filter((fault) => fault.includes('viewers')), place).toEqual([]);
            }
        }
    }
});

test('U-40: usual names stand in the window without a scroll', async ({ page }) => {
    await openMatch(page, { side: 'guest' });
    await end(page, { winner: 'host', reason: 'time', mistakes: MISTAKES.slice(0, 2) });
    await expect(result(page)).toBeVisible();

    for (const state of ['again', 'waiting', 'accept']) {
        await page.evaluate((value) => ({ again: () => window.stage.after(), waiting: () => window.stage.offer('guest'), accept: () => window.stage.offer('host') })[value](), state);

        for (const size of SIZES) {
            await sized(page, size);
            await settled(page);
            expect.soft(await layout(page, false), `${size} ${state}`).toEqual([]);
        }
    }
});

test('opens 900 ms after the end, once, and never for the match before', async ({ page }) => {
    await openMatch(page);
    await page.evaluate(() => {
        window.stage.ask({ question: '4 + 4 = ?', options: ['8', '7'] });
        window.stage.choose(0);
        window.stage.answer(0, 0);
    });
    const waited = page.evaluate(() => new Promise((resolve) => {
        const asked = performance.now();

        new MutationObserver(() => resolve(performance.now() - asked)).observe(document.querySelector('#ogResult'), { attributeFilter: ['hidden'] });
    }));
    await end(page, { winner: 'host' });
    expect(await waited).toBeGreaterThan(850);
    await expect(view(page, 'match')).toBeVisible();
    await expect(result(page)).toBeVisible();
    await page.evaluate(() => {
        window.game.send('game:ended', { matchId: 'm1', winner: 'host', reason: 'rope', scores: { host: 7, guest: 1 } });
        window.stage.offer('guest');
        window.stage.close('expired', 'guest');
    });
    expect(await page.evaluate(() => window.game.heard.filter((name) => name === 'winner.mp3').length)).toBe(1);
    await expect(page.locator('.game-result__confetti')).toHaveCount(1);
    await expect(page.locator('.game-result__confetti')).toHaveCount(0, { timeout: 6000 });

    await page.evaluate(() => {
        window.stage.play({ matchId: 'm2' });
        window.game.send('game:ended', { matchId: 'm1', winner: 'host', reason: 'rope', scores: { host: 7, guest: 1 } });
    });
    await page.waitForTimeout(1300);
    await expect(result(page)).toBeHidden();
    await expect(view(page, 'match')).toBeVisible();
});

test('a page opened after the end shows the result without sound and confetti', async ({ page }) => {
    await openMatch(page);
    await page.evaluate(() => {
        window.stage.score(7, 1);
        window.stage.end({ winner: 'host', matchId: 'm9', over: { matchId: 'm9' } });
    });
    await expect(result(page)).toBeVisible();
    await expect(page.locator('.game-result__confetti')).toHaveCount(0);
    expect(await page.evaluate(() => window.game.heard)).toEqual([]);
});

test('a finger that was answering starts nothing in the window', async ({ page }) => {
    await openMatch(page);
    const presses = page.evaluate(() => new Promise((resolve) => {
        const window_ = document.querySelector('#ogResult');
        const press = () => {
            window_.querySelector('[data-result-main]').click();

            return window.game.pressed.length;
        };

        new MutationObserver((_, observer) => {
            observer.disconnect();
            const first = press();

            setTimeout(() => resolve([first, press()]), 650);
        }).observe(window_, { attributeFilter: ['hidden'] });
    }));

    await end(page, { winner: 'host' });
    expect(await presses).toEqual([0, 1]);
    expect(await page.evaluate(() => window.game.pressed)).toEqual([['offerRematch']]);
});

test('the mistakes are folded, keep their state and name the right answer', async ({ page }) => {
    await openMatch(page, { side: 'guest' });
    await end(page, { winner: 'host', mistakes: MISTAKES.slice(0, 3) });
    await opened(page);
    await expect(page.locator('[data-mistakes-title]')).toHaveText('Xatolaringiz: 3');
    await expect(page.locator('.og-mistake').first()).toBeHidden();
    await page.locator('.og-mistakes__title').click();
    await expect(page.locator('[data-mistakes]')).toHaveAttribute('open', '');
    await expect(page.locator('.og-mistake')).toHaveCount(3);
    await expect(page.locator('.og-mistake').nth(1).locator('[data-mistake-chosen]')).toHaveText('Siz: 9');
    await expect(page.locator('.og-mistake').nth(1).locator('[data-mistake-right]')).toHaveText("To'g'ri javob: 8");
    await page.locator('.og-mistake').nth(1).scrollIntoViewIfNeeded();
    await expect(page.locator('.og-mistake').nth(1).locator('img')).toHaveJSProperty('complete', true);
    await expect(page.locator('.og-mistake').nth(1).locator('img')).toBeVisible();
    await page.evaluate(() => window.stage.offer('host'));
    await expect(page.locator('.og-mistake').first()).toBeVisible();

    await openMatch(page);
    await end(page, { winner: 'host' });
    await expect(result(page)).toBeVisible();
    await expect(page.locator('[data-result-detail]')).toBeHidden();
});

test('the open list of mistakes gets the room of a low window, closing brings the rest back', async ({ page }) => {
    const whole = { '320x568': 2, '360x640': 2, '844x390': 1, '740x360': 1, '1366x641': 2 };
    const mistakes = [['8 + 9 = ?', '18', '17'], ['Qaysi daraxt qishda ham yashil turadi?', 'Tol', 'Archa'], ['6 + 7 = ?', '14', '13']].map(([asked, chosen, right]) => ({ question: asked, imageUrl: '', chosen, right }));
    const rest = page.locator('.og-result :is(.game-result__message, .game-result__teams, .game-result__facts)');

    await openMatch(page, { side: 'guest' });
    await end(page, { winner: 'host', mistakes, over: { visibility: 'public' } });
    await opened(page);

    for (const [size, least] of Object.entries(whole)) {
        await sized(page, size);

        for (const state of ['again', 'accept']) {
            await page.evaluate((value) => ({ again: () => window.stage.after(), accept: () => window.stage.offer('host') })[value](), state);
            await settled(page);
            const shown = await rest.filter({ visible: true }).evaluateAll((nodes) => nodes.map((node) => node.className));

            expect.soft(shown.length, `${size} ${state}: parts beside the closed list`).toBeGreaterThanOrEqual(size === '740x360' ? 2 : 3);
            expect.soft(await layout(page, false), `${size} ${state}, closed`).toEqual([]);
            await page.locator('.og-mistakes__title').click();
            await expect(rest.filter({ visible: true })).toHaveCount(0);
            expect.soft(await layout(page, false), `${size} ${state}, open`).toEqual([]);
            await expect(page.locator('[data-result-title]')).toBeVisible();

            const seen = await page.evaluate(() => {
                const frame = document.querySelector('.og-result .game-result__detail').getBoundingClientRect();
                const top = document.querySelector('.og-mistakes__title').getBoundingClientRect().bottom;

                return [...document.querySelectorAll('.og-mistake')].filter((node) => {
                    const { top: start } = node.getBoundingClientRect();
                    const { bottom: finish } = node.lastElementChild.getBoundingClientRect();

                    return start >= top - 1 && finish <= frame.bottom;
                }).length;
            });

            expect.soft(seen, `${size} ${state}: whole mistakes in sight`).toBeGreaterThanOrEqual(least);
            await page.locator('.og-mistakes__title').click();
            await settled(page);
            expect.soft(await rest.filter({ visible: true }).evaluateAll((nodes) => nodes.map((node) => node.className)), `${size} ${state}, closed again`).toEqual(shown);
        }
    }
});

test('each name stands beside its own number, the numbers around the middle, or under each other for long names', async ({ page }) => {
    const names = [
        { host: 'Aziza', guest: 'Bekzod' },
        { host: 'Abdurahmonovagulchehrabo', guest: 'Al' },
        { host: 'Abdurahmonovagulchehrabo', guest: 'Konstantinwolkensteintro' },
    ];

    for (const [locale, side, mark] of [['uz', 'host', 'Siz'], ['de', 'guest', 'Sie'], ['ru', 'host', 'Вы']]) {
        for (const given of names) {
            await openMatch(page, { locale, names: given, side });
            await end(page, { winner: 'host' }, [12, 6]);
            await expect(result(page)).toBeVisible();

            for (const size of ['320x568', '390x844', '844x390', '1366x641']) {
                await sized(page, size);
                await settled(page);
                const seen = await page.evaluate(() => {
                    const box = (selector) => document.querySelector(`#ogResult ${selector}`).getBoundingClientRect();
                    const teams = box('.game-result__teams');
                    const [blue, red] = [1, 2].map((team) => box(`[data-result-team-${team}-score]`));
                    const [left, right] = [1, 2].map((team) => box(`[data-result-team-${team}-name]`));
                    const you = box('.og-result__you');
                    const lines = [1, 2].map((team) => {
                        const node = document.querySelector(`#ogResult [data-result-team-${team}-name]`);

                        return Math.round(node.clientHeight / parseFloat(getComputedStyle(node).lineHeight));
                    });
                    const middle = teams.left + teams.width / 2;
                    const heart = ({ top, height }) => top + height / 2;

                    if (document.querySelector('#ogResult').dataset.names === 'rows') {
                        return {
                            order: left.right <= blue.left && right.right <= red.left && left.bottom <= right.top + 1,
                            halves: Math.abs(blue.right - red.right),
                            level: [[left, blue], [right, red]].some(([name, score]) => heart(score) < name.top || heart(score) > Math.max(name.bottom, you.top > name.top ? you.bottom : 0)) ? 1 : 0,
                            inside: left.left >= teams.left - 1 && blue.right <= teams.right + 1,
                            lines: Math.max(...lines),
                            mine: you.bottom <= right.top + 1 ? 'host' : you.top >= left.bottom - 1 ? 'guest' : '',
                            you: document.querySelector('.og-result__you').textContent,
                            rows: true,
                        };
                    }

                    return {
                        order: left.right <= blue.left && blue.right < middle && middle < red.left && red.right <= right.left,
                        halves: Math.abs(middle - blue.right - (red.left - middle)),
                        level: Math.abs(blue.top - red.top),
                        inside: left.left >= teams.left - 1 && right.right <= teams.right + 1,
                        lines: Math.max(...lines),
                        mine: you.left >= teams.left - 1 && you.right <= blue.left ? 'host' : you.left >= red.right ? 'guest' : '',
                        you: document.querySelector('.og-result__you').textContent,
                        rows: false,
                    };
                });

                const where = `${size} ${locale} ${given.host} ${given.guest}`;
                expect.soft(seen, where).toMatchObject({ order: true, level: 0, inside: true, mine: side, you: mark });
                expect.soft(seen.halves, where).toBeLessThanOrEqual(1);
                expect.soft(seen.lines, where).toBeLessThanOrEqual(2);
                expect.soft(seen.rows && given.host === 'Aziza', `${where}: short names stay beside the score`).toBe(false);
            }
        }
    }
});

test('S-10: the rematch button turns by itself when the time of the room is over', async ({ page }) => {
    await openMatch(page);
    await end(page, { winner: 'host', over: { rematchUntil: Date.now() + 2500 }, rematchUntil: Date.now() + 2500 });
    await expect(action(page, 'result-main')).toHaveText(/Qayta o'ynash/);
    await expect(action(page, 'result-main')).toHaveText(/Yangi o'yin/);
    await expect(page.locator('[data-line-text]')).toHaveText("Endi yangi o'yin oching");
    await expect(action(page, 'new-game')).toBeHidden();
    await expect(page.locator('[data-result-title]')).toHaveText('Siz yutdingiz!');
    expect(await page.evaluate(() => window.game.pressed)).toEqual([]);
});

test('an ended session leaves the result readable and offers a new game', async ({ page }) => {
    await openMatch(page);
    await end(page, { winner: 'host' });
    await opened(page);
    await page.evaluate(() => window.stage.connection('session_ended'));
    await expect(action(page, 'result-main')).toHaveText(/Yangi o'yin/);
    await expect(page.locator('[data-result-title]')).toHaveText('Siz yutdingiz!');
});

test('the open window keeps its node, its focus and its peace through every message, and the match behind it is out of reach', async ({ page }) => {
    await openMatch(page, { side: 'guest' });
    await end(page, { winner: 'host', mistakes: MISTAKES.slice(0, 2) });
    await opened(page);
    await action(page, 'result-main').focus();
    await page.evaluate(() => {
        window.moves = [];
        const root = document.querySelector('#ogResult');
        new MutationObserver((records) => window.moves.push(...records.map(({ attributeName }) => attributeName))).observe(root, { attributeFilter: ['hidden'] });
        root.querySelectorAll('.game-result__window, [data-mistakes], [data-part="arena"]').forEach((node) => {
            node.kept = true;
        });
    });
    const before = await page.locator('[data-result-title], [data-result-message]').allTextContents();

    for (const message of [
        () => window.stage.after(),
        () => window.stage.connection('reconnecting'),
        () => window.stage.connection('online'),
        () => window.stage.after({}, 'host'),
        () => window.stage.after(),
        () => window.stage.offer('guest'),
        () => window.stage.close('expired', 'guest'),
        () => window.stage.end({ winner: 'host', mistakes: [{ question: '6 + 7 = ?', imageUrl: '', chosen: '14', right: '13' }], replay: true }),
    ]) {
        await page.evaluate(message);
        await expect(action(page, 'result-main'), String(message)).toBeFocused();
    }

    expect(await page.evaluate(() => window.moves)).toEqual([]);
    expect(await page.locator('#ogResult :is(.game-result__window, [data-mistakes], [data-part="arena"])').evaluateAll((nodes) => nodes.map((node) => node.kept))).toEqual([true, true, true]);
    expect(await page.locator('[data-result-title], [data-result-message]').allTextContents()).toEqual(before);
    expect(await page.evaluate(() => window.game.heard)).toEqual(['game_over.mp3']);
    expect(await page.locator('[data-view="match"]').evaluate((node) => [...node.querySelectorAll('button')].filter((button) => ! button.closest('[inert]')).length)).toBe(0);
    await page.evaluate(() => window.stage.play());
    await expect(result(page)).toBeHidden();
    expect(await page.locator('[data-leave]').evaluate((node) => !! node.closest('[inert]'))).toBe(false);
});

test('S-10: a player who sits in another room keeps the window and its button', async ({ page }) => {
    await openMatch(page);
    await end(page, { winner: 'host' });
    await opened(page);
    await page.evaluate(() => {
        window.game.replies.offerRematch = { ok: false, error_code: 'already_in_room' };
        window.game.replies.acceptRematch = { ok: false, error_code: 'already_in_room' };
    });
    await action(page, 'result-main').click();
    await expect(action(page, 'result-main')).toHaveText(/Qayta o'ynash/);
    await page.evaluate(() => window.stage.offer('guest'));
    await action(page, 'result-main').click();
    await expect(action(page, 'result-main')).toHaveText(/Ha, o'ynaymiz/);
    await expect(result(page)).toBeVisible();
    expect(await page.evaluate(() => window.game.pressed.map(([name]) => name))).toEqual(['offerRematch', 'acceptRematch']);
});

test('S-10: an offer that comes too late leads to a new game', async ({ page }) => {
    await openMatch(page);
    await end(page, { winner: 'host' });
    await opened(page);
    await page.evaluate(() => {
        window.game.replies.offerRematch = { ok: false, error_code: 'not_in_room' };
    });
    await action(page, 'result-main').click();
    await expect(action(page, 'result-main')).toHaveText(/Yangi o'yin/);
    await expect(action(page, 'new-game')).toBeHidden();
    await expect(page.locator('[data-line-text]')).toHaveText("Endi yangi o'yin oching");
    await action(page, 'result-main').click();
    expect(await page.evaluate(() => window.game.pressed.map(([name]) => name))).toEqual(['offerRematch', 'newGame']);
});

test('UI-09: a visitor is led to the entry page, by the main button too, a signed-in player to the setup', async ({ page }) => {
    for (const [isAuthenticated, wanted] of [[false, 'leave'], [true, 'newGame']]) {
        await openMatch(page, { config: { isAuthenticated } });
        await end(page, { winner: 'host' });
        await opened(page);
        await action(page, 'new-game').click();
        await page.evaluate(() => window.stage.after({}, 'guest', true));
        await expect(action(page, 'result-main')).toHaveText(/Yangi o'yin/);
        await action(page, 'result-main').click();
        expect(await pressed(page)).toEqual([wanted, wanted]);
    }
});

test('UI-13: a press on a button that has just changed its meaning does nothing @turn', async ({ page }) => {
    const names = ['result-main', 'decline', 'result-leave'];
    const early = (offered) => page.evaluate(([wanted, given]) => {
        const before = window.game.pressed.length;

        if (given) {
            window.stage.offer('guest');
        } else {
            window.stage.close('declined', 'host');
        }

        const buttons = wanted.map((name) => document.querySelector(`#ogResult [data-${name}]`));

        buttons.forEach((button) => button.click());

        return [window.game.pressed.length - before, buttons.map((button) => button.getAttribute('aria-disabled')), getComputedStyle(buttons[0]).backgroundColor];
    }, [names, offered]);

    await openMatch(page);
    await end(page, { winner: 'host' });
    await opened(page);
    await page.addStyleTag({ content: '#ogResult * { transition: none !important; }' });
    const look = await action(page, 'result-main').evaluate((node) => getComputedStyle(node).backgroundColor);

    expect(await early(true)).toEqual([0, ['true', 'true', 'true'], look]);
    await action(page, 'decline').click();
    expect(await pressed(page)).toEqual(['declineRematch']);
    expect(await early(false)).toEqual([0, ['true', 'true', 'true'], look]);
    await action(page, 'new-game').click();
    expect(await pressed(page)).toEqual(['declineRematch', 'newGame']);
    expect(await page.locator('#ogResult button[aria-disabled]').count()).toBe(0);
});

test('UI-15: the deciding question is named in the list and is no part of the number', async ({ page }) => {
    const plain = { question: '8 + 9 = ?', imageUrl: '', chosen: '18', right: '17' };
    const deciding = { question: '5 + 6 = ?', imageUrl: '', chosen: '12', right: '11', deciding: true };
    const title = page.locator('[data-mistakes-title]');
    const names = page.locator('[data-mistake-deciding]');

    await openMatch(page);
    await end(page, { winner: 'draw', reason: 'tiebreak', mistakes: [plain, deciding] }, [1, 1]);
    await opened(page);
    await expect(title).toHaveText('Xatolaringiz: 1');
    await page.locator('.og-mistakes__title').click();
    await expect(names.nth(0)).toBeHidden();
    await expect(names.nth(1)).toBeVisible();
    await expect(names.nth(1)).toHaveText('Hal qiluvchi savol');

    await openMatch(page);
    await end(page, { winner: 'draw', reason: 'tiebreak', mistakes: [deciding] }, [1, 1]);
    await opened(page);
    await expect(title).toHaveText('Hal qiluvchi savol');
    await expect(page.locator('[data-result-detail]')).toHaveAttribute('aria-label', 'Hal qiluvchi savol');
    await page.locator('.og-mistakes__title').click();
    await expect(page.locator('.og-mistake')).toHaveCount(1);
    await expect(names).toBeHidden();
});

const NAMES_32 = [
    { host: 'Muhammadyusufjonov Abdurahmonjon', guest: 'Konstantinopolskaya Alexandrovna' },
    { host: 'Wwwwwwwwwwwwwwwwwwwwwwwwwwwwwwww', guest: 'Muhammadyusufjonovabdurahmonjoni' },
    { host: 'Muhammadyusuf Abdurahmonov-Karim', guest: 'Ali' },
];

for (const [index, names] of NAMES_32.entries()) {
    test(`UI-18: the result shows whole names of 32 letters at every size, ${index + 1}${inSafari(index === 0)}`, async ({ page }) => {
        const readable = () => page.locator('.game-result__team-name').evaluateAll((nodes) => nodes.map((node) => {
            const [text] = node.childNodes;
            const words = [...text.data.matchAll(/[^\s-]+/g)].map(({ 0: word, index: start }) => {
                const range = document.createRange();

                range.setStart(text, start);
                range.setEnd(text, start + word.length);

                return new Set([...range.getClientRects()].map(({ top }) => Math.round(top))).size;
            });

            return { whole: node.scrollHeight <= node.clientHeight + 1 && node.scrollWidth <= node.clientWidth + 1, words: Math.max(...words), size: parseFloat(getComputedStyle(node).fontSize) };
        }));

        await openMatch(page, { names, side: 'guest' });

        for (const [score, given] of [[[7, 1], { winner: 'host' }], [[18, 12], { winner: 'host', over: { visibility: 'public' } }]]) {
            await end(page, given, score);
            await expect(result(page)).toBeVisible();

            for (const size of SIZES) {
                await sized(page, size);
                await settled(page);

                for (const seen of await readable()) {
                    expect.soft(seen.whole, `${size} ${score}: ${JSON.stringify(seen)}`).toBe(true);
                    expect.soft(seen.size, `${size} ${score}`).toBeGreaterThanOrEqual(16);
                    expect.soft(index === 1 ? 1 : seen.words, `${size} ${score}: words stay whole`).toBe(1);
                }

                expect.soft(await layout(page, false), `${size} ${score}`).toEqual([]);
            }
        }
    });
}

test('a report asks for the reason, waits for the answer and tells only a success', async ({ page }) => {
    await openMatch(page);
    await end(page, { winner: 'host', over: { visibility: 'public' } });
    await expect(result(page)).toBeVisible();
    await page.waitForTimeout(650);
    await action(page, 'report-open').click();
    const dialog = page.locator('[data-report-dialog]');
    const send = page.locator('[data-report-send]');

    await expect(dialog).toBeVisible();
    await expect(dialog.locator('input:checked')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(result(page)).toBeVisible();
    await expect(action(page, 'report-open')).toBeFocused();

    await page.evaluate(() => {
        window.game.replies.report = new Promise((resolve) => {
            window.refuse = () => resolve({ ok: false, error_code: 'timeout' });
        });
    });
    await action(page, 'report-open').click();
    await dialog.locator('input[value="griefing"]').check();
    await send.click();
    await expect(send).toBeDisabled();
    await page.evaluate(() => window.refuse());
    await expect(send).toBeEnabled();
    await expect(dialog).toBeVisible();
    expect(await page.evaluate(() => window.game.said)).not.toContain('Shikoyat yuborildi');

    await page.evaluate(() => {
        window.game.replies.report = { ok: true };
    });
    await send.click();
    await expect(dialog).toBeHidden();
    expect(await page.evaluate(() => [window.game.pressed, window.game.said.length > 0])).toEqual([[['report', 'griefing'], ['report', 'griefing']], true]);

    await openMatch(page);
    await end(page, { winner: 'host' });
    await expect(result(page)).toBeVisible();
    await expect(action(page, 'report-open')).toBeHidden();
});

test.describe('two players', () => {
    let stand;

    test.describe.configure({ timeout: 90_000 });
    test.beforeAll(async () => {
        test.setTimeout(150_000);
        stand = await startStand({ env: { GAME_ONLINE_MATCH_GRACE_SECONDS: '3' } });
    });
    test.beforeEach(() => stand.restartRoomServer());
    test.afterAll(() => stand?.stop());

    test('S-10: offer, refusal, second offer, a new match with a countdown', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await answer(guest, false);
            await winByRope(host);
            await Promise.all([host, guest].map(opened));
            await expect(host.locator('[data-result-title]')).toHaveText('Siz yutdingiz!');
            await expect(guest.locator('[data-result-title]')).toHaveText('Bu safar Anvar kuchliroq chiqdi');
            await expect(guest.locator('[data-mistakes-title]')).toHaveText('Xatolaringiz: 1');

            await action(host, 'result-main').click();
            await expect(action(host, 'result-main')).toHaveText(/Malika javobini kutyapmiz, 0:(20|1\d)/);
            await expect(action(host, 'result-main')).toHaveAttribute('aria-disabled', 'true');
            await expect(guest.locator('[data-rematch-line]')).toHaveText(/Anvar yana o'ynamoqchi, 0:(20|1\d)/);
            await expect(action(guest, 'new-game')).toBeHidden();
            await action(guest, 'decline').click();
            await expect(host.locator('[data-line-text]')).toHaveText("Malika hozir o'ynay olmaydi");
            await expect(action(guest, 'result-main')).toHaveText(/Qayta o'ynash/);

            await action(guest, 'result-main').click();
            await expect(action(host, 'result-main')).toHaveText(/Ha, o'ynaymiz/);
            await action(host, 'result-main').click();
            await Promise.all([host, guest].map(async (page) => {
                await expect(result(page)).toBeHidden();
                await expect(page.locator('.og-count')).toBeVisible();
                await expect(page.locator('[data-score]')).toHaveText(['0', '0']);
            }));
            await answer(guest, true);
            await expect(host.locator('[data-score]')).toHaveText(['0', '1']);
        });
    });

    test('S-10: who leaves after the end leaves no dead button behind', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await winByRope(host);
            await Promise.all([host, guest].map(opened));
            await action(guest, 'result-leave').click();
            await guest.waitForURL(/\/uz\/games\/online$/);
            await expect(action(host, 'result-main')).toHaveText(/Yangi o'yin/);
            await expect(host.locator('[data-line-text]')).toHaveText("Malika o'yindan chiqdi");
            await expect(action(host, 'new-game')).toBeHidden();
            await action(host, 'result-main').click();
            await host.waitForURL(/\/uz\/games\/online\/new$/);
        });
    });

    test('UI-09: a new game leads a visitor to the code field, not to the sign-in wall', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await winByRope(host);
            await Promise.all([host, guest].map(opened));
            await action(guest, 'new-game').click();
            await guest.waitForURL(/\/uz\/games\/online$/);
            await expect(guest.locator('#onlineTypedCode')).toBeVisible();
            await expect(host.locator('[data-line-text]')).toHaveText("Malika o'yindan chiqdi");
        }, { guest: { as: 'visitor' } });
    });

    test('S-10: a lost connection after the end is named, and who comes back can play again', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            const address = guest.url();

            await winByRope(host);
            await Promise.all([host, guest].map(opened));
            await guest.goto(new URL('/uz/games/online', address).href);
            await expect(host.locator('[data-line-text]')).toHaveText('Malika bilan aloqa uzildi');
            await expect(action(host, 'result-main')).toHaveText(/Yangi o'yin/);
            await guest.goto(address);
            await expect(result(guest)).toBeVisible();
            await expect(action(host, 'result-main')).toHaveText(/Qayta o'ynash/);
            await expect(host.locator('[data-rematch-line]')).toBeHidden();
            await expect(host.locator('[data-result-message]')).toHaveText("Arqonni 6 qadam o'zingizga tortdingiz");
        });
    });

    test('QA-21: a stop of the room server under an open offer leaves both with their result and a new game', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await winByRope(host);
            await Promise.all([host, guest].map(opened));
            await action(host, 'result-main').click();
            await expect(action(guest, 'result-main')).toHaveText(/Ha, o'ynaymiz/);
            await expect(action(host, 'result-main')).toHaveText(/Malika javobini kutyapmiz/);
            await stand.restartRoomServer();

            await Promise.all([[host, 'Siz yutdingiz!'], [guest, 'Bu safar Anvar kuchliroq chiqdi']].map(async ([page, title]) => {
                await expect(action(page, 'result-main')).toHaveText(/Yangi o'yin/, { timeout: 20_000 });
                await expect(action(page, 'result-main')).not.toHaveAttribute('aria-disabled');
                await expect(page.locator('[data-line-text]')).toHaveText("Endi yangi o'yin oching");
                await expect(action(page, 'decline')).toBeHidden();
                await expect(page.locator('[data-result-title]')).toHaveText(title);
                await action(page, 'result-main').click();
                await page.waitForURL(/\/uz\/games\/online\/new$/);
            }));
        }, { cuts: true });
    });

    test('an open question about leaving goes when the match ends under it, and the window takes the focus', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await guest.locator('[data-leave]').click();
            await expect(guest.locator('[data-dialog-cancel]')).toBeFocused();
            await winByRope(host);
            await expect(guest.locator('[data-dialog]')).toBeHidden();
            await opened(guest);
            expect(await guest.evaluate(() => !! document.activeElement.closest('#ogResult'))).toBe(true);
            await action(guest, 'result-main').click();
            await expect(host.locator('[data-rematch-line]')).toHaveText(/Malika yana o'ynamoqchi/);
        });
    });

    test('G-12: leaving a running match is asked for and named to the other side', async ({ browser }) => {
        await pair(browser, stand, async ({ host, guest }) => {
            await answer(host, true);
            await guest.locator('[data-leave]').click();
            await guest.locator('[data-dialog] [data-dialog-confirm]').click();
            await guest.waitForURL(/\/uz\/games\/online$/);
            await expect(host.locator('[data-result-title]')).toHaveText('Siz yutdingiz!');
            await expect(host.locator('[data-result-message]')).toHaveText("Malika o'yindan chiqdi");
            await expect(host.locator('.game-result__confetti')).toHaveCount(0);
            await expect(action(host, 'result-main')).toHaveText(/Yangi o'yin/);
        });
    });

    test('a player who does not come back loses by the connection', async ({ browser }) => {
        const host = await openRoom(stand, browser);
        const guest = await sitDown(stand, browser, host.code);

        await host.page.locator('[data-lobby-main]').click();
        await answer(host.page, true);
        await guest.context.close();
        await expect(host.page.locator('[data-notice-title]')).toHaveText('Malika qaytishini kutyapmiz');
        await expect(result(host.page)).toBeVisible({ timeout: 15_000 });
        await expect(host.page.locator('[data-result-message]')).toHaveText('Malika bilan aloqa uzildi');
        await expect(action(host.page, 'result-main')).toHaveText(/Yangi o'yin/);
        await host.context.close();
        expect(host.errors).toEqual([]);
    });
});
