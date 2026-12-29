import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const SIZES = [
    [320, 454], [320, 568], [360, 640], [390, 844], [480, 320], [568, 320], [667, 375], [740, 300], [844, 390],
    [768, 1024], [1024, 768], [1366, 641], [1366, 768], [1920, 1080],
];

const picture = (width, height) => 'data:image/svg+xml;utf8,'
    + encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="${width}" height="${height}" fill="#8bc34a"/></svg>`);

const WORDS = "Bu rasmdagi jonivor qo'yning bolasi bo'lib, uni qo'zichoq deb ataymiz va u o't yeydi. ";
const text = (content) => ({ type: 'text', content, caption: null });
const image = (width, height, caption, content = picture(width, height)) => ({
    type: 'image', content, content_srcset: '', content_width: width, content_height: height, image_unavailable: false, caption,
});

const KINDS = {
    'a short statement': text('Quyosh — yulduz'),
    'a statement of 1000 characters': text(WORDS.repeat(12).slice(0, 1000)),
    'a landscape picture with words': image(1200, 900, "Bu jonivor qo'zichoq"),
    'a tall picture with words': image(560, 1000, WORDS),
    'a picture without words': image(800, 800, null),
    'a picture that fails': image(1200, 900, WORDS, '/missing-picture.webp'),
};

const statements = (question, count = 2) => Array.from({ length: count }, (_, index) => ({ ...question, id: index + 1 }));
const withStatements = (list) => (html) => html.replace(/^(\s*questions: )(\[.*\])(,?)$/m, (line, before, old, after) => before + JSON.stringify(list) + after);

async function open(page, list, { verdicts = [], ...options } = {}) {
    const queue = [...verdicts];
    const opened = await openGame(page, {
        game: 'true-false',
        edit: withStatements(list),
        answer: {
            '/check': () => ({ data: { correct: queue.length ? queue.shift() : true } }),
            '/restart': { data: { restarted: true } },
            '/plays': { ok: true },
        },
        ...options,
    });
    await expect(page.locator('#questionCard')).toBeVisible();

    return opened;
}

const settle = async (page) => {
    await page.waitForTimeout(160);
    await page.evaluate(async () => {
        await document.fonts.ready;
        await new Promise((resolve) => window.requestAnimationFrame(() => window.requestAnimationFrame(resolve)));
    });
};

const faults = (page) => page.evaluate(() => {
    const found = [];
    const shown = (node) => node !== null && node.getClientRects().length > 0 && getComputedStyle(node).visibility !== 'hidden';
    const rect = (node) => node.getBoundingClientRect();
    const one = (selector) => document.querySelector(selector);
    const stage = rect(one('.game-container'));
    const board = ['#timeDisc', '#roundDisc', '#scoreDisc', '#questionCard', '#noBtn', '#yesBtn'];
    const solid = [...board, '#homeBtn', '#viewSettingsBtn', '#cookieConsentBanner'].filter((selector) => shown(one(selector)));
    const size = (node) => `${Math.round(rect(node).width)}x${Math.round(rect(node).height)}`;

    for (const [index, first] of solid.entries()) {
        for (const second of solid.slice(index + 1)) {
            if (first === '#cookieConsentBanner' || second === '#cookieConsentBanner') {
                if (!board.includes(first) && !board.includes(second)) continue;
            }

            const a = rect(one(first));
            const b = rect(one(second));
            const across = Math.min(a.right, b.right) - Math.max(a.left, b.left);
            const down = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);

            if (across > 0.5 && down > 0.5) found.push(`${first} overlaps ${second} by ${Math.round(across)}x${Math.round(down)}`);
        }
    }

    for (const selector of board) {
        const node = one(selector);

        if (!shown(node)) {
            found.push(`${selector} is not shown`);
            continue;
        }

        const box = rect(node);

        if (box.left < stage.left - 0.5 || box.right > stage.right + 0.5 || box.top < stage.top - 0.5 || box.bottom > stage.bottom + 0.5) {
            found.push(`${selector} leaves the stage`);
        }
    }

    const least = window.innerHeight > 330 ? 44 : 40;

    for (const disc of document.querySelectorAll('.answer-btn__disc')) {
        if (rect(disc).width < least - 0.5 || rect(disc).height < least - 0.5) found.push(`answer disc ${size(disc)} under ${least}`);
    }

    for (const [selector, floor] of [['#questionCard .question-content:not(.question-content--image)', 16], ['.question-caption', 16], ['.question-image-unavailable', 16], ['.answer-btn__word', 16], ['.tf-disc strong', 14]]) {
        for (const node of document.querySelectorAll(selector)) {
            const font = parseFloat(getComputedStyle(node).fontSize);

            if (shown(node) && font < floor) found.push(`${selector} at ${font}px`);
        }
    }

    for (const disc of document.querySelectorAll('.tf-disc')) {
        const value = disc.querySelector('strong');

        if (rect(value).left < rect(disc).left - 0.5 || rect(value).right > rect(disc).right + 0.5) found.push(`#${disc.id} is narrower than its number`);
    }

    const card = one('#questionCard');
    const content = card.querySelector('.question-content');

    if (rect(card).height < 89.5) found.push(`card ${size(card)}`);
    if (!content.classList.contains('is-scrollable') && (content.scrollHeight - content.clientHeight > 1 || content.scrollWidth - content.clientWidth > 1)) {
        found.push('words are cut');
    }
    if (content.scrollWidth - content.clientWidth > 1) found.push('the statement scrolls sideways');
    if (document.documentElement.scrollWidth > document.documentElement.clientWidth) found.push('the page scrolls sideways');

    const img = card.querySelector('img');

    if (img) {
        const zoom = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--tf-zoom')) || 1;
        const box = rect(img);
        const natural = [Number(card.dataset.width), Number(card.dataset.height)];
        const inside = rect(content);

        if (Math.abs(box.width / box.height - natural[0] / natural[1]) > 0.02) found.push(`picture ratio ${size(img)}`);
        if (box.width / zoom > natural[0] * 1.5 + 1) found.push(`picture enlarged ${size(img)}`);
        if (box.height < 39.5 * zoom) found.push(`picture ${size(img)}`);
        if (box.left < inside.left - 1 || box.right > inside.right + 1 || box.top < inside.top - 1 || box.bottom > inside.bottom + 1) {
            found.push(`picture ${size(img)} is not in sight`);
        }
    }

    return found;
});

async function walk(page, sizes, label) {
    const report = [];

    for (const [width, height] of sizes) {
        await page.setViewportSize({ width, height });
        await settle(page);

        for (const fault of await faults(page)) {
            report.push(`${label} ${width}x${height}: ${fault}`);
        }
    }

    expect(report).toEqual([]);
}

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test.describe('true or false: the board keeps its hard rules', () => {
    for (const [name, question] of Object.entries(KINDS)) {
        for (const consent of ['accepted', 'none']) {
            test(`${name}, cookie notice ${consent === 'none' ? 'open' : 'closed'}`, async ({ page }) => {
                test.setTimeout(90_000);
                await page.emulateMedia({ reducedMotion: 'reduce' });
                await open(page, statements(question), { consent, size: SIZES[0] });
                await walk(page, SIZES, name);
            });
        }
    }

    for (const zoom of [60, 150]) {
        for (const [name, question] of Object.entries(KINDS)) {
            test(`${name} with the board at ${zoom} %`, async ({ page }) => {
                await page.addInitScript((value) => window.localStorage.setItem('edugames:true-false:zoom', value), String(zoom));
                await page.emulateMedia({ reducedMotion: 'reduce' });
                await open(page, statements(question), { size: [844, 390] });
                await walk(page, [[844, 390], [1366, 768]], `${name} at ${zoom}`);
            });
        }
    }
});

const answer = async (page, choice = 'yesBtn') => {
    await expect(page.locator(`#${choice}`)).toBeEnabled();
    await page.locator(`#${choice}`).click();
};

const painted = (page) => page.evaluate(() => {
    const canvas = document.querySelector('canvas.tf-stars');

    return canvas ? canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data.some((value, index) => index % 4 === 3 && value > 0) : false;
});

const finish = async (page, count) => {
    for (let index = 0; index < count; index += 1) {
        await answer(page);
    }

    await expect(page.locator('#resultWindow')).toBeVisible();
};

const round = statements(KINDS['a short statement'], 3);

test.describe('true or false: counting and cheering', () => {
    test('a round of three scores 33, 67 and 100 and the window shows the same', async ({ page }) => {
        await open(page, round);

        for (const [gain, score] of [['+33', '33'], ['+34', '67'], ['+33', '100']]) {
            await answer(page);
            await expect(page.locator('#scoreGain')).toHaveText(gain);
            await expect(page.locator('#scoreValueMini')).toHaveText(score);
        }

        await expect(page.locator('#resultWindow [data-result-score]')).toHaveText('100');
    });

    test('the streak chip comes with the third right answer in a row and goes after a wrong one', async ({ page }) => {
        await open(page, statements(KINDS['a short statement'], 6), { verdicts: [true, true, true, false] });
        const chip = page.locator('#streakChip');

        for (const counter of ['2', '3']) {
            await answer(page);
            await expect(page.locator('#currentRound')).toHaveText(counter);
            await expect(chip).toBeHidden();
        }

        await answer(page);
        await expect(chip).toBeVisible();
        await expect(chip).toHaveText('3 ta ketma-ket!');
        await answer(page);
        await expect(chip).toBeHidden();
    });

    for (const { score, verdicts, confetti } of [
        { score: '50', verdicts: [true, false], confetti: 0 },
        { score: '60', verdicts: [true, true, true, false, false], confetti: 36 },
        { score: '100', verdicts: [true, true], confetti: 36 },
    ]) {
        test(`confetti at ${score} points: ${confetti}`, async ({ page }) => {
            await open(page, statements(KINDS['a short statement'], verdicts.length), { verdicts });
            await finish(page, verdicts.length);

            await expect(page.locator('#resultWindow [data-result-score]')).toHaveText(score);
            expect(await page.locator('.game-result__confetti span').count()).toBe(confetti);
        });
    }

    test('stars fly from a right answer only', async ({ page }) => {
        await open(page, round, { verdicts: [false, true] });
        await answer(page);
        await expect(page.locator('#currentRound')).toHaveText('2');
        await expect(page.locator('canvas.tf-stars')).toHaveCount(0);
        await answer(page);
        await expect.poll(() => painted(page)).toBe(true);
        await expect.poll(() => painted(page)).toBe(false);
    });

    test('no stars and no confetti with the movement switched off', async ({ page }) => {
        await page.addInitScript(() => window.localStorage.setItem('edugames:game:background-motion', 'off'));
        await open(page, round);
        await expect(page.locator('html')).toHaveAttribute('data-game-bg-motion', 'off');
        await finish(page, 3);

        await expect(page.locator('#resultWindow [data-result-score]')).toHaveText('100');
        await expect(page.locator('canvas.tf-stars')).toHaveCount(0);
        expect(await page.locator('.game-result__confetti').count()).toBe(0);
    });

    test('a key with Ctrl, Alt or Meta held is no answer', async ({ page }) => {
        const { requests } = await open(page, round);

        for (const combination of ['Control+a', 'Control+d', 'Alt+ArrowRight', 'Meta+ArrowLeft', 'Control+ArrowRight']) {
            await page.keyboard.press(combination);
        }

        await page.waitForTimeout(200);
        expect(requests.filter(({ path }) => path.endsWith('/check'))).toHaveLength(0);
        await page.keyboard.press('d');
        await expect.poll(() => requests.filter(({ path }) => path.endsWith('/check')).length).toBe(1);
    });

    test('keys inside the open settings card are no answer', async ({ page }) => {
        const { requests } = await open(page, round, { size: [1366, 768] });
        const checks = () => requests.filter(({ path }) => path.endsWith('/check')).length;
        await page.locator('#viewSettingsBtn').click();
        await expect(page.locator('#viewCluster')).toHaveClass(/is-open/);
        await page.keyboard.press('ArrowRight');
        await page.locator('#zoomInBtn').focus();
        await page.keyboard.press('ArrowRight');
        await page.keyboard.press('a');
        await page.waitForTimeout(200);
        expect(checks()).toBe(0);

        await page.keyboard.press('Escape');
        await expect(page.locator('#viewControls')).toBeHidden();
        await page.keyboard.press('ArrowRight');
        await expect.poll(checks).toBe(1);
    });

    for (const [verdict, word] of [[true, "Javobingiz to'g'ri"], [false, 'Javobingiz xato']]) {
        test(`the verdict ${verdict ? 'right' : 'wrong'} has a sign on the card and is said in words`, async ({ page }) => {
            await open(page, round, { size: [1366, 768], verdicts: [verdict] });
            await page.addStyleTag({ content: ':root, body { --tf-flash-duration: 3s !important; }' });
            const status = page.locator('#answerVerdict');
            await expect(status).toHaveText('');
            await page.keyboard.press('ArrowRight');

            await expect(status).toHaveText(word);
            const sign = page.locator('#questionCard .tf-verdict');
            await expect(sign).toBeVisible();
            const drawn = await sign.locator('svg').innerHTML();
            expect(drawn).toBe(await page.locator(verdict ? '#yesBtn svg' : '#noBtn svg').innerHTML());
            await expect(page.locator('.tf-verdict')).toHaveCount(0, { timeout: 8000 });
            await expect(status).toHaveText('');
        });
    }

    test('the button pressed from the keyboard keeps the focus for the next statement', async ({ page }) => {
        await open(page, round, { size: [1366, 768] });
        await page.locator('body').press('Tab');
        for (let step = 0; step < 12 && !await page.locator('#yesBtn').evaluate((node) => node === document.activeElement); step += 1) {
            await page.keyboard.press('Tab');
        }
        await expect(page.locator('#yesBtn')).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page.locator('#currentRound')).toHaveText('2');
        await expect(page.locator('#yesBtn')).toBeFocused();
    });

    test('a check that fails leaves the focus on the pressed button, without a verdict', async ({ page }) => {
        await open(page, round, { size: [1366, 768] });
        await page.route('**/check', (route) => route.fulfill({ status: 500, body: '' }));
        for (let step = 0; step < 14 && !await page.locator('#yesBtn').evaluate((node) => node === document.activeElement); step += 1) {
            await page.keyboard.press('Tab');
        }
        await page.keyboard.press('Enter');
        await expect(page.locator('#checkStatus')).toBeVisible();
        await expect(page.locator('#yesBtn')).toBeFocused();
        await expect(page.locator('.tf-verdict')).toHaveCount(0);
        await expect(page.locator('#answerVerdict')).toHaveText('');
    });

    test('a held Enter answers one statement', async ({ page }) => {
        const { requests } = await open(page, statements(KINDS['a short statement'], 6), { size: [1366, 768] });
        const checks = () => requests.filter(({ path }) => path.endsWith('/check')).length;
        for (let step = 0; step < 14 && !await page.locator('#yesBtn').evaluate((node) => node === document.activeElement); step += 1) {
            await page.keyboard.press('Tab');
        }
        for (let step = 0; step < 24; step += 1) {
            await page.keyboard.down('Enter');
            await page.waitForTimeout(80);
        }
        await page.keyboard.up('Enter');
        expect(checks()).toBe(1);
        await expect(page.locator('#yesBtn')).toBeFocused();
        await page.keyboard.press('Enter');
        await expect.poll(checks).toBe(2);
    });

    for (const [kind, size] of [['a landscape picture with words', [667, 375]], ['a landscape picture with words', [390, 844]], ['a landscape picture with words', [320, 568]], ['a statement of 1000 characters', [844, 390]], ['a tall picture with words', [844, 390]]]) {
        test(`the sign of the verdict covers no words: ${kind}, ${size.join('x')}`, async ({ page }) => {
            await open(page, statements(KINDS[kind]), { size });
            await settle(page);
            await page.addStyleTag({ content: ':root, body { --tf-flash-duration: 3s !important; }' });
            await page.keyboard.press('ArrowRight');
            const sign = page.locator('.tf-verdict');
            await expect(sign).toBeVisible();
            await page.waitForTimeout(400);
            const covered = await sign.evaluate((node) => {
                const box = node.getBoundingClientRect();
                const content = document.querySelector('.question-content');
                const frame = content.getBoundingClientRect();
                const range = document.createRange();
                range.selectNodeContents(content.querySelector('.question-caption') ?? content);

                return [...range.getClientRects()].some((line) => Math.min(line.right, box.right) - Math.max(line.left, box.left) > 3
                    && Math.min(line.bottom, box.bottom, frame.bottom) - Math.max(line.top, box.top, frame.top) > 3);
            });
            expect(covered).toBe(false);
        });
    }

    test('a short statement stands on one line on a phone', async ({ page }) => {
        const lines = () => page.locator('.question-content').evaluate((node) => {
            const range = document.createRange();
            range.selectNodeContents(node);

            return new Set([...range.getClientRects()].map((rect) => Math.round(rect.top))).size;
        });
        await open(page, statements(KINDS['a short statement']), { size: [390, 844] });
        await settle(page);
        expect(await lines()).toBe(1);
        expect(await page.locator('.question-content').evaluate((node) => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(1);
    });

    test('the score keeps its star on a low screen', async ({ page }) => {
        await open(page, round, { size: [844, 390] });
        await expect(page.locator('#scoreDisc .tf-disc__icon')).toBeVisible();
        await expect(page.locator('#timeDisc .tf-disc__icon')).toBeHidden();
    });

    test('a drag that goes more down than sideways is no answer, one sideways is', async ({ page }) => {
        const { requests } = await open(page, round, { size: [1366, 768] });
        const checks = () => requests.filter(({ path }) => path.endsWith('/check')).length;
        const box = await page.locator('#questionCard').boundingBox();
        const [x, y] = [box.x + box.width / 2, box.y + box.height / 2];
        const drag = async (right, down) => {
            await page.mouse.move(x, y);
            await page.mouse.down();
            await page.mouse.move(x + right, y + down, { steps: 6 });
            await page.mouse.up();
        };

        await page.locator('#questionCard').evaluate((card) => card.addEventListener('mouseleave', (event) => event.stopImmediatePropagation(), { capture: true }));
        await drag(170, 190);
        await expect(page.locator('#yesBtn')).not.toHaveClass(/is-aimed/);
        await page.waitForTimeout(300);
        expect(checks()).toBe(0);

        await drag(200, 40);
        await expect.poll(checks).toBe(1);
    });

    test('one statement stands on the board and the next picture is asked for ahead', async ({ page }) => {
        const asked = [];
        page.on('request', (request) => asked.push(new URL(request.url()).pathname));
        const list = [KINDS['a short statement'], image(1200, 900, null, '/next-picture.webp')].map((question, index) => ({ ...question, id: index + 1 }));
        await page.addInitScript(() => { Math.random = () => 0.999; });
        await open(page, list);

        await expect(page.locator('.question-card')).toHaveCount(1);
        await expect(page.locator('#cardStack')).toHaveAttribute('aria-live', 'polite');
        await expect.poll(() => asked).toContain('/next-picture.webp');
    });
});
