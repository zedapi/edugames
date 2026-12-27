import { expect, test } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const SIZES = [[568, 320], [640, 360], [667, 375], [734, 343], [740, 360], [800, 360], [812, 375], [844, 390], [877, 411], [878, 412], [932, 430]];
const TONES = ['#14d0d6', '#ad80ff', '#ffc21f', '#ff74a4', '#35d56e', '#66b5ff', '#ff8440', '#b4c3df'];
const INK = [11, 21, 80];
const COLUMNS = { '877x411': [184, 669], '667x375': [140, 503], '568x320': [136, 408] };
const NAMES = ['Geografiya', 'Matematika', 'Ona tili', 'Tabiiy fanlar', 'Jahon tarixi'];
const LONG_NAME = "Markaziy Osiyo xalqlarining qadimgi hunarmandchilik va savdo-sotiq an'analari hamda buyuk ipak yo'li shaharlari tarixi va".slice(0, 120);
const SIX = [1200, -300, 12500, 99999, -99999, 0].map((score, index) => ({ name: `Jamoa ${index + 1}`, score }));
const TWO = [{ name: 'Jamoa 1', score: 0 }, { name: 'Jamoa 2', score: -99999 }];
const WORDS = "Quyidagi matnni diqqat bilan o'qing va savolga javob bering. ";
const text = (length) => WORDS.repeat(Math.ceil(length / WORDS.length)).slice(0, length);
const PICTURE = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="960" height="600"><rect width="960" height="600" fill="#9cb9ff"/></svg>')}`;
const picture = (caption) => ({ type: 'image', imageUrl: PICTURE, caption: text(caption) });

const board = ({ columns = 5, rows = 6, names = NAMES, question = {} } = {}) => ({
    maxRows: rows,
    maxCategories: columns,
    questionCount: columns * rows,
    questions: Array.from({ length: columns * rows }, (_, index) => ({
        id: index + 1,
        category: names[index % columns],
        points: (Math.floor(index / columns) + 1) * 100,
        type: 'text',
        content: "O'zbekistonning eng baland cho'qqisi qaysi?",
        caption: '',
        answer: "Hazrati Sulton cho'qqisi",
        ...question,
    })),
});

const open = async (page, { set, teams = TWO, active = 0, used = [], ...options }) => {
    const { errors } = await openGame(page, {
        game: 'jeopardy',
        answer: { '/plays': { ok: true } },
        edit: (html) => html.replace('</head>', () => `<script>Object.assign(window.ZAKOVAT_GAME, ${JSON.stringify(board(set)).replaceAll('<', '\\u003c')})</script></head>`),
        ...options,
    });

    await page.evaluate((state) => localStorage.setItem(`edugames:jeopardy:state:guest:${window.ZAKOVAT_GAME.subjectSlug}`, JSON.stringify(state)), { teams, activeTeamIndex: active, usedIds: used });
    await page.reload();
    await page.evaluate(() => document.fonts.ready);

    return errors;
};

const resize = async (page, [width, height]) => {
    await page.setViewportSize({ width, height });
    await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
};

const topmost = (locator) => locator.evaluateAll((nodes) => nodes.filter((node) => {
    const { left, right, top, bottom } = node.getBoundingClientRect();

    return left < 0 || top < 0 || right > window.innerWidth || bottom > window.innerHeight
        || [top + 2, (top + bottom) / 2, bottom - 2].some((y) => ! node.contains(document.elementFromPoint((left + right) / 2, y)));
}).map((node) => node.id || node.textContent.trim()));

const pixels = async (page, clip, points) => {
    const image = (await page.screenshot({ clip })).toString('base64');

    return page.evaluate(async ({ source, at, ink }) => {
        const bitmap = await createImageBitmap(await (await fetch(`data:image/png;base64,${source}`)).blob());
        const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
        const context = canvas.getContext('2d');
        context.drawImage(bitmap, 0, 0);
        const data = context.getImageData(0, 0, canvas.width, canvas.height).data;
        const read = (x, y) => [...data.slice((y * canvas.width + x) * 4, (y * canvas.width + x) * 4 + 3)];
        const light = ([red, green, blue]) => [[red, 0.2126], [green, 0.7152], [blue, 0.0722]].reduce((sum, [value, weight]) => {
            const part = value / 255;

            return sum + weight * (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4);
        }, 0);

        return at.map(([x, y]) => {
            const color = read(Math.round(x), Math.round(y));

            return { hex: `#${color.map((value) => value.toString(16).padStart(2, '0')).join('')}`, contrast: (light(color) + 0.05) / (light(ink) + 0.05) };
        });
    }, { source: image, at: points, ink: INK });
};

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('tones: every row has its own bright colour and dark digits on it, under the pointer too', async ({ page }) => {
    await open(page, { size: [1024, 900], set: { columns: 2, rows: 8 }, used: [2] });
    await page.emulateMedia({ reducedMotion: 'reduce' });

    expect(await page.locator('button.zk-value-cell').evaluateAll((cells) => cells.map((cell) => cell.dataset.level))).toEqual(TONES.flatMap((_, index) => [`${index + 1}`, `${index + 1}`]));

    for (const [index, tone] of TONES.entries()) {
        const cell = page.locator(`button.zk-value-cell[data-level="${index + 1}"]`).first();

        for (const hover of [false, true]) {
            await (hover ? cell.hover() : page.mouse.move(2, 2));
            await page.waitForTimeout(220);
            const clip = await cell.boundingBox();
            const [ground, low, edge] = await pixels(page, clip, [[20, clip.height * 0.3], [20, clip.height - 7], [clip.width / 2, clip.height - 3]]);
            const at = `level ${index + 1}, hover ${hover}`;

            await expect(cell).toHaveCSS('color', `rgb(${INK.join(', ')})`);
            expect(Math.max(...[1, 3, 5].map((from) => Math.abs(parseInt(ground.hex.slice(from, from + 2), 16) - parseInt(tone.slice(from, from + 2), 16)))), `${at}, ${ground.hex}`).toBeLessThanOrEqual(3);
            expect(ground.contrast, at).toBeGreaterThanOrEqual(5.5);
            expect(low.contrast, at).toBeGreaterThanOrEqual(4.5);
            expect(edge.contrast, at).toBeLessThan(low.contrast);
        }
    }

    const plain = page.locator('button.zk-value-cell').first();
    await plain.evaluate((cell) => cell.removeAttribute('data-level'));
    const clip = await plain.boundingBox();
    const [ground] = await pixels(page, clip, [[20, clip.height / 2]]);
    expect(ground.contrast).toBeGreaterThanOrEqual(4.5);
});

test('ring: the keyboard sees a whole white ring with a dark one inside it on the four corner cards', async ({ page }) => {
    await open(page, { size: [568, 320], consent: 'none' });

    for (const size of [[568, 320], [390, 844], [1440, 900]]) {
        await resize(page, size);

        for (const index of [0, 4, 25, 29]) {
            await page.keyboard.press('Tab');
            const cell = page.locator('button.zk-value-cell').nth(index);
            await cell.focus();
            await page.waitForTimeout(220);
            const clip = await cell.boundingBox();
            const { width, height } = clip;
            const ring = await pixels(page, clip, [[width / 2, 1.5], [width / 2, height - 2], [1.5, height / 2], [width - 2, height / 2]]);
            const inside = [];

            for (const side of [[3, 4, 5], [width - 6, width - 5, width - 4]]) {
                inside.push(Math.min(...(await pixels(page, clip, side.map((x) => [x, height / 2]))).map(({ contrast }) => contrast)));
            }

            expect(ring.map(({ hex }) => hex).filter((hex) => ! /^#(f.){3}$/.test(hex)), `card ${index} at ${size.join('x')}`).toEqual([]);
            expect(Math.max(...inside), `card ${index} at ${size.join('x')}`).toBeLessThan(2);
        }
    }
});

for (const consent of ['accepted', 'none']) {
    for (const [teams, names] of [[TWO, [LONG_NAME, ...NAMES.slice(1)]], [SIX, NAMES]]) {
        test(`board: 5 by 6 is whole with ${teams.length} teams, notice ${consent === 'none' ? 'open' : 'closed'}`, async ({ page }) => {
            await open(page, { size: SIZES[0], consent, teams, set: { names } });
            await expect(page.locator('#cookieConsentBanner')).toBeVisible({ visible: consent === 'none' });

            for (const size of SIZES) {
                await resize(page, size);
                const at = size.join('x');

                expect(await topmost(page.locator('button.zk-value-cell')), at).toEqual([]);
                expect(await topmost(page.locator('#homeBtn, #viewSettingsBtn')), at).toEqual([]);

                const seen = await page.evaluate(() => {
                    const box = (node) => node.getBoundingClientRect();
                    const px = (node, name) => parseFloat(getComputedStyle(node)[name]);
                    const list = document.querySelector('#teamList');

                    return {
                        bar: box(document.querySelector('.game-play-topbar')).height,
                        columns: [box(document.querySelector('.zk-team-stage')).width, box(document.querySelector('.zk-board')).width],
                        gap: box(document.querySelector('#homeBtn')).top - box(document.querySelector('.zk-team-stage')).bottom,
                        cells: [...document.querySelectorAll('button.zk-value-cell')].map((cell) => ({ height: box(cell).height, font: px(cell, 'fontSize'), cut: cell.scrollWidth > cell.clientWidth })),
                        headings: [...document.querySelectorAll('.zk-category-cell')].map((cell) => {
                            const [name] = cell.children;
                            const outer = box(cell);
                            const inner = box(name);

                            return {
                                title: cell.title,
                                font: px(name, 'fontSize'),
                                lines: Math.round(inner.height / px(name, 'lineHeight')),
                                outside: inner.top < outer.top || inner.bottom > outer.bottom || inner.left < outer.left || inner.right > outer.right || cell.scrollHeight > cell.clientHeight,
                            };
                        }),
                        teams: [...list.children].map((card) => {
                            const name = card.querySelector('.zk-team-name');
                            const score = card.querySelector('.zk-team-score');
                            const shared = box(score).top < box(name).bottom;
                            const range = document.createRange();
                            range.selectNodeContents(score);
                            const room = box(card.querySelector('.zk-team-tools')).width - box(range).width - 12 - 6;
                            range.selectNodeContents(name);
                            const needed = box(range).width + 6;

                            return {
                                cut: [name, score].some((node) => node.scrollWidth > node.clientWidth) || box(card).right > box(list).right,
                                badge: Boolean(card.querySelector('.zk-team-active-flag')?.offsetParent),
                                buttons: [...card.querySelectorAll('.zk-team-op')].map((button) => box(button).height),
                                misplaced: shared ? needed > box(name).width + 1 : needed < room - 1,
                            };
                        }),
                    };
                });

                expect(seen.bar, at).toBe(44);
                expect(seen.gap, at).toBeGreaterThanOrEqual(0);
                expect(seen.headings.map(({ title }) => title)).toEqual(names);
                expect(seen.headings.filter(({ outside }) => outside), at).toEqual([]);
                expect(Math.max(...seen.headings.map(({ lines }) => lines)), at).toBeLessThanOrEqual(size[1] <= 340 ? 2 : 3);
                expect(seen.headings.every(({ font }) => font >= 11 && font <= 15), at).toBe(true);
                expect(seen.cells.filter(({ cut }) => cut), at).toEqual([]);
                expect(seen.cells.every(({ font }) => font >= 16 && font <= 28), at).toBe(true);
                expect(Math.min(...seen.cells.map(({ height }) => height)), at).toBeGreaterThanOrEqual(consent === 'none' ? 20 : 28);
                expect(seen.teams.filter(({ cut, badge, misplaced }) => cut || badge || misplaced), at).toEqual([]);
                expect(seen.teams.every(({ buttons }) => buttons.length === 2 && buttons.every((height) => height === 40)), at).toBe(true);

                for (const [index, width] of (COLUMNS[at] ?? []).entries()) {
                    expect(Math.abs(seen.columns[index] - width), at).toBeLessThanOrEqual(1);
                }
            }
        });
    }
}

test('board: the names the game gives its teams in Russian are whole beside every score', async ({ page }) => {
    await open(page, { size: SIZES[0], locale: 'ru', teams: SIX.map(({ score }, index) => ({ name: `Команда ${index + 1}`, score })) });

    for (const size of SIZES) {
        await resize(page, size);
        expect(await page.locator('.zk-team-name').evaluateAll((names) => names.filter((name) => name.scrollWidth > name.clientWidth).map((name) => name.textContent)), size.join('x')).toEqual([]);
    }
});

test('board: names a teacher gives the teams are whole beside every score', async ({ page }) => {
    const names = ['Bilimdonlar', "O'g'il bolalar", 'Qizlar jamoasi', 'Zukkolar', 'Yulduzlar', 'Kitobxonlar'];
    await open(page, { size: SIZES[0], teams: SIX.map(({ score }, index) => ({ name: names[index], score })) });

    for (const size of SIZES) {
        await resize(page, size);
        expect(await page.locator('.zk-team-name').evaluateAll((nodes) => nodes.filter((name) => name.scrollWidth > name.clientWidth).map((name) => name.textContent)), size.join('x')).toEqual([]);
    }
});

const whole = (page, index) => page.locator('#teamList').evaluate((list, at) => {
    const frame = list.getBoundingClientRect();
    const card = list.children[at].getBoundingClientRect();

    return card.top >= frame.top - 1 && card.bottom <= frame.bottom + 1 && card.left >= frame.left - 1 && card.right <= frame.right + 1;
}, index);

const pageStill = async (page) => expect(await page.evaluate(() => [window.scrollX, window.scrollY, document.querySelector('.zk-app').scrollTop, document.querySelector('.zk-main').scrollTop])).toEqual([0, 0, 0, 0]);

for (const size of [[390, 844], [568, 320], [877, 411]]) {
    test(`turn: the next team comes into the list at ${size.join('x')}`, async ({ page }) => {
        await open(page, { size, teams: SIX, active: 2 });
        expect(await whole(page, 2)).toBe(true);
        expect(await whole(page, 3)).toBe(false);

        await page.locator('button.zk-value-cell').first().click();
        await page.locator('#revealAnswerBtn').click();
        await page.locator('#markCorrectBtn').click();
        await expect(page.locator('.zk-team-card.active')).toHaveAttribute('data-index', '3');
        expect(await whole(page, 3)).toBe(true);
        await pageStill(page);

        expect(await whole(page, 4)).toBe(false);
        await page.locator('.zk-team-card').nth(4).evaluate((card) => card.click());
        expect(await whole(page, 4)).toBe(true);
        await pageStill(page);
    });
}

test('turn: the active team is whole in the list after a late font', async ({ page }) => {
    await open(page, { size: [568, 320], teams: SIX, active: 2 });
    await page.route(/\.woff2/, async (route) => {
        await new Promise((done) => setTimeout(done, 500));
        await route.fallback();
    });

    for (const size of [[568, 320], [667, 375], [877, 411]]) {
        await page.setViewportSize({ width: size[0], height: size[1] });
        await page.reload();
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(100);
        expect(await page.locator('#teamList').evaluate((list) => {
            const card = list.querySelector('.active').getBoundingClientRect();
            const frame = list.getBoundingClientRect();

            return Math.max(frame.top - card.top, card.bottom - frame.bottom);
        }), size.join('x')).toBeLessThanOrEqual(1);
    }
});

test('turn: the active team stays in the list when the phone is turned', async ({ page }) => {
    await open(page, { size: [390, 844], teams: SIX, active: 4 });
    expect(await whole(page, 4)).toBe(true);

    for (const size of [[877, 411], [390, 844], [568, 320], [390, 844]]) {
        await resize(page, size);
        await page.waitForTimeout(300);
        expect(await whole(page, 4), size.join('x')).toBe(true);
        await pageStill(page);
    }
});

const QUESTIONS = {
    'a text of 2000 characters': { content: text(2000), answer: text(600) },
    'a formula': { content: '`(x^2 + 2x + 1)/(x + 1) = sqrt(16)`', answer: '`x = 3/1`' },
    'a picture and a caption of 90 characters': picture(90),
    'a picture and a caption of 255 characters': { ...picture(255), answer: text(300) },
    'a category of 120 characters': {},
};

const measureQuestion = (page) => page.evaluate(() => {
    const box = (node) => node.getBoundingClientRect();
    const card = document.querySelector('#questionModal [role="dialog"]');
    const meta = card.querySelector('.zk-modal-meta');
    const image = card.querySelector('img');
    const frame = box(card.querySelector('#modalQuestionContent'));
    const answer = document.querySelector('#modalAnswerText');
    const range = document.createRange();
    range.selectNodeContents(answer);
    const [line] = answer.closest('[hidden]') ? [] : range.getClientRects();

    return {
        top: card.scrollTop,
        slack: card.scrollHeight - card.clientHeight,
        meta: box(meta).height,
        title: box(card.querySelector('#modalQuestionTitle')).height,
        line: line ? answer.parentElement.contains(document.elementFromPoint(line.left + 4, line.top + 2)) && answer.parentElement.contains(document.elementFromPoint(line.left + 4, line.bottom - 2)) : null,
        image: image && {
            height: box(image).height,
            ratio: box(image).width / box(image).height,
            shape: (box(image).width - 2 * parseFloat(getComputedStyle(image).borderTopWidth)) / (box(image).height - 2 * parseFloat(getComputedStyle(image).borderTopWidth)),
            inside: box(image).top >= frame.top && box(image).bottom <= frame.bottom && box(image).left >= frame.left && box(image).right <= frame.right,
            room: frame.height - box(image).height,
        },
    };
});

for (const [name, question] of Object.entries(QUESTIONS)) {
    test(`question: the next button and the answer are on the screen for ${name}`, async ({ page }) => {
        const names = name.startsWith('a category') ? [LONG_NAME] : [NAMES[0]];

        for (const size of [[568, 320], [667, 375], [740, 360], [877, 411], [932, 430]]) {
            await resize(page, size);
            await open(page, { size, set: { columns: 1, rows: 2, names, question } });
            const at = size.join('x');

            await page.locator('button.zk-value-cell').first().click();
            await expect(page.locator('#questionModal')).toBeVisible();
            await page.waitForTimeout(260);

            if (name === 'a formula') {
                await expect(page.locator('#modalQuestionContent .mjx-chtml')).toBeVisible();
            }

            expect(await topmost(page.locator('#revealAnswerBtn')), at).toEqual([]);
            const before = await measureQuestion(page);
            expect(before.meta, at).toBeLessThanOrEqual(40);
            expect(before.title, at).toBeLessThanOrEqual(1);
            await expect(page.getByRole('dialog', { name: 'Savol' })).toBeVisible();

            await page.locator('#revealAnswerBtn').click();
            expect(await topmost(page.locator('#markCorrectBtn, #markWrongBtn')), at).toEqual([]);
            const after = await measureQuestion(page);
            expect(after.line, at).toBe(true);
            await pageStill(page);

            if (question.type === 'image') {
                expect(before.slack, at).toBe(0);

                for (const { image } of [before, after]) {
                    expect(image.inside, at).toBe(true);
                    expect(image.height, at).toBeGreaterThanOrEqual(80);
                    expect(image.ratio, at).toBeGreaterThan(1.55);
                    expect(image.ratio, at).toBeLessThan(1.65);
                    expect(image.room, at).toBeLessThanOrEqual(12);
                }
            }

            await page.locator('#markCorrectBtn').click();
            await page.locator('button.zk-value-cell:not(.used)').click();
            expect((await measureQuestion(page)).top, at).toBe(0);
        }
    });
}

for (const [name, width, height] of [['very wide', 2400, 240], ['very small', 120, 80], ['very tall', 300, 2400]]) {
    test(`question: a ${name} picture leaves the next button on the screen`, async ({ page }) => {
        for (const caption of [0, 90]) {
            const imageUrl = `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="${width}" height="${height}" fill="#9cb9ff"/></svg>`)}`;

            for (const size of [[568, 320], [667, 375], [740, 360], [844, 390], [877, 411]]) {
                await resize(page, size);
                await open(page, { size, set: { columns: 1, rows: 2, names: [NAMES[0]], question: { ...picture(caption), imageUrl } } });
                const at = `${size.join('x')}, caption ${caption}`;

                await page.locator('button.zk-value-cell').first().click();
                await expect(page.locator('#questionModal')).toBeVisible();
                await page.waitForTimeout(260);

                expect(await topmost(page.locator('#revealAnswerBtn')), at).toEqual([]);
                const { image, slack } = await measureQuestion(page);
                expect(slack, at).toBe(0);
                expect(image.inside, at).toBe(true);
                expect(Math.abs(image.shape / (width / height) - 1), at).toBeLessThan(0.02);

                await page.locator('#revealAnswerBtn').click();
                expect(await topmost(page.locator('#markCorrectBtn, #markWrongBtn')), at).toEqual([]);
                expect((await measureQuestion(page)).line, at).toBe(true);
            }
        }
    });
}

for (const size of [[900, 482], [1366, 500]]) {
    test(`question: a short one does not scroll at ${size.join('x')}`, async ({ page }) => {
        await open(page, { size, set: { columns: 1, rows: 2, names: [NAMES[0]] } });
        await page.locator('button.zk-value-cell').first().click();
        await page.waitForTimeout(260);
        expect((await measureQuestion(page)).slack).toBe(0);
        await page.locator('#revealAnswerBtn').click();
        expect((await measureQuestion(page)).slack).toBe(0);
    });
}

test('question: the answer does not scroll the window on an upright phone', async ({ page }) => {
    await open(page, { size: [390, 844], set: { columns: 1, rows: 2, names: [NAMES[0]], question: { content: text(2000), answer: text(600) } } });
    await page.locator('button.zk-value-cell').first().click();
    await page.waitForTimeout(260);
    await page.locator('#revealAnswerBtn').click();
    await page.waitForTimeout(100);
    const { top, slack } = await measureQuestion(page);
    expect(slack).toBeGreaterThan(200);
    expect(top).toBe(0);
});

for (const width of [568, 740, 877]) {
    test(`settings: the name being typed is whole above the keyboard at ${width}px`, async ({ page }) => {
        await open(page, { size: [width, 360], teams: SIX });
        await page.locator('#viewSettingsBtn').click();
        await page.locator('#settingsBtn').click();
        const names = page.locator('.zk-settings-team-name');

        for (const height of [112, 150, 190, 240]) {
            await resize(page, [width, 360]);
            await names.last().click();
            await resize(page, [width, height]);
            await page.keyboard.type('a');
            await page.waitForTimeout(120);
            expect(await topmost(names.last()), `last at ${height}`).toEqual([]);

            for (const index of [0, 3, 5]) {
                await names.nth(index).focus();
                await page.keyboard.type('b');
                await page.waitForTimeout(120);
                expect(await topmost(names.nth(index)), `${index} at ${height}`).toEqual([]);
            }
        }
    });
}
