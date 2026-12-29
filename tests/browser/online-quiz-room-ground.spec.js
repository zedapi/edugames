import { expect, test } from '@playwright/test';
import { openRoom } from './support/online-quiz-live.mjs';

const ROW = '.view-group--background';
const STATES = ['waiting', 'question', 'result', 'final'];
const GROUNDS = ['meadow', 'space', 'khiva', 'courtyard', 'tea', 'forest'];
const PRESETS = ['yellow', 'ocean', 'berry', 'midnight', 'spring'];
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

const enter = async (page, role, ground, options = {}) => {
    await page.addInitScript((id) => {
        localStorage.setItem('edugames:game:background', id);
        localStorage.setItem('edugames:game:background-motion', 'off');
    }, ground);
    const live = await openRoom(page, { role, classmates: 3, size: [1366, 768], ...options });

    if (role === 'player') {
        await live.join();
    }

    await expect(page.locator('.z-999999')).toBeHidden({ timeout: 15_000 });

    return live;
};

const advance = async (page, live, role, state) => {
    if (state === 'question') {
        await live.start();
        await expect(page.locator('#oqAppShell')).toHaveAttribute('data-room-status', 'question');
    } else if (state === 'result') {
        await live.answerAll();

        if (role === 'player' && live.seat.lastState().canAnswer) {
            await live.seat.call('quiz:player:answer', { optionIndex: 0, questionIndex: live.seat.lastState().question.index });
        }

        if (live.room.host.lastState().status === 'question') {
            await live.next();
        }

        await live.push([live.seat.lastState()]);
        await expect(page.locator('#oqAppShell')).toHaveAttribute('data-room-status', 'question_result');
    } else if (state === 'final') {
        await live.end();
        await expect(page.locator('#oqFinal')).toHaveClass(/is-reveal-done/, { timeout: 20_000 });
    }
};

const paint = (page) => page.evaluate(() => {
    const shell = document.getElementById('oqAppShell');
    const scene = document.querySelector('.game-scene');

    return {
        cover: shell.getAttribute('data-room-cover'),
        scene: shell.hasAttribute('data-room-scene'),
        hold: document.documentElement.hasAttribute('data-game-bg-hold'),
        before: getComputedStyle(shell, '::before').display,
        after: getComputedStyle(shell, '::after').display,
        image: getComputedStyle(shell, '::before').backgroundImage,
        shown: Boolean(scene) && getComputedStyle(scene).display !== 'none',
        boxes: ['html', 'body', '.oq-host-page-main, .oq-join-page-main', '.oq-host-page-wrap, .oq-join-page-wrap', '.oq-live-page', '#oqRoom']
            .flatMap((selector) => {
                const style = getComputedStyle(document.querySelector(selector));

                return style.backgroundColor === 'rgba(0, 0, 0, 0)' && style.backgroundImage === 'none' ? [] : [selector];
            }),
    };
});

const unreadable = async (page) => {
    await page.evaluate(() => Promise.all(document.getAnimations()
        .filter((animation) => animation.effect.getComputedTiming().endTime !== Infinity)
        .map((animation) => animation.finished.catch(() => {}))));
    const found = await page.evaluate(() => [...document.querySelectorAll('#oqRoom *')].flatMap((node) => {
        const words = [...node.childNodes].filter((child) => child.nodeType === 3 && child.textContent.trim());

        if (words.length === 0 || node.closest('.oq-room-top, .oq-option, .oq-result-streak-count, button:disabled, .hidden') || ! node.checkVisibility({ opacityProperty: true, visibilityProperty: true })) {
            return [];
        }

        const style = getComputedStyle(node);
        const size = parseFloat(style.fontSize);

        return words.flatMap((word) => {
            const range = document.createRange();
            range.selectNodeContents(word);

            return [...range.getClientRects()].flatMap((line) => {
                const x = line.left + line.width / 2;
                const y = line.top + line.height / 2;
                const top = document.elementFromPoint(x, y);

                if (line.width < 2 || ! top || ! (node.contains(top) || top.contains(node))) {
                    return [];
                }

                const own = node.getBoundingClientRect();
                const [left, upper] = [Math.max(line.left, own.left), Math.max(line.top, own.top)];

                return [{
                    name: `${node.id || node.className} "${word.textContent.trim().slice(0, 24)}"`,
                    ink: style.color,
                    least: size >= 24 ? 3 : 4.5,
                    area: [left, upper, Math.min(line.right, own.right) - left, Math.min(line.bottom, own.bottom) - upper],
                }];
            });
        });
    }));
    const veil = await page.addStyleTag({ content: '#oqRoom#oqRoom, #oqRoom#oqRoom * { color: transparent !important; -webkit-text-fill-color: transparent !important; text-shadow: none !important; }' });
    const shot = (await page.screenshot()).toString('base64');
    await veil.evaluate((node) => node.remove());

    const failures = await page.evaluate(async ({ source, items }) => {
        const image = new Image();
        image.src = `data:image/png;base64,${source}`;
        await image.decode();
        const canvas = document.createElement('canvas');
        canvas.width = image.width;
        canvas.height = image.height;
        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.drawImage(image, 0, 0);
        const probe = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        const rgb = (colour) => {
            probe.clearRect(0, 0, 1, 1);
            probe.fillStyle = colour;
            probe.fillRect(0, 0, 1, 1);

            return [...probe.getImageData(0, 0, 1, 1).data];
        };
        const light = (values) => values.slice(0, 3).map((value) => value / 255)
            .map((value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4))
            .reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);

        return items.flatMap(({ name, ink, least, area: [left, top, width, height] }) => {
            const [r, g, b, a] = rgb(ink);
            const { data } = context.getImageData(Math.max(0, left), Math.max(0, top), Math.max(1, width), Math.max(1, height));
            let ratio = 21;

            for (let index = 0; index < data.length; index += 28) {
                const ground = [data[index], data[index + 1], data[index + 2]];
                const own = light([r, g, b].map((value, channel) => value * (a / 255) + ground[channel] * (1 - a / 255)));
                const under = light(ground);
                ratio = Math.min(ratio, (Math.max(own, under) + 0.05) / (Math.min(own, under) + 0.05));
            }

            return ratio < least ? [`${name}: ${ratio.toFixed(2)}`] : [];
        });
    }, { source: shot, items: found });

    return { checked: found.length, failures };
};

for (const role of ['host', 'player']) {
    test(`${role}: the chosen ground stands behind the room in every state`, async ({ page }) => {
        const live = await enter(page, role, 'meadow');

        for (const state of STATES) {
            await advance(page, live, role, state);
            await expect(page.locator('.game-scene'), state).toBeVisible();
            expect(await paint(page), state).toMatchObject({ cover: 'on', scene: true, hold: false, before: 'none', after: 'none', shown: true, boxes: [] });
        }

        expect(live.errors).toEqual([]);
        live.close();
    });

    test(`${role}: a plain ground leaves the room as it was`, async ({ page }) => {
        const live = await enter(page, role, 'plain');

        for (const state of STATES) {
            await advance(page, live, role, state);
            const seen = await paint(page);

            expect(seen, state).toMatchObject({ cover: 'off', scene: false, hold: false, before: 'block', after: 'block', shown: false });
            expect(seen.image, state).toContain('linear-gradient');
        }

        live.close();
    });
}

const withCover = async (page, live, name) => {
    const state = live.seat.lastState();
    await live.push([{ ...state, roomTheme: { ...state.roomTheme, useCoverImage: true, coverImageUrl: `https://edugames.test/${name}.png` } }]);
};

test('the host\'s own cover holds the scene back, and gives it up with the room', async ({ page }) => {
    const live = await enter(page, 'player', 'meadow');
    await page.route('https://edugames.test/own-cover.png', (route) => route.fulfill({ contentType: 'image/png', body: PIXEL }));
    await expect(page.locator('.game-scene')).toBeVisible();

    await withCover(page, live, 'own-cover');

    await expect(page.locator('.game-scene')).toBeHidden();
    const seen = await paint(page);
    expect(seen).toMatchObject({ cover: 'on', scene: false, hold: true, before: 'block' });
    expect(seen.image).toContain('own-cover.png');

    await page.locator('#oqLeaveBtn').click();

    await expect(page.locator('#oqRoom')).toBeHidden();
    await expect(page.locator('html')).not.toHaveAttribute('data-game-bg-hold', '');
    await expect(page.locator('.game-scene')).toBeVisible();
    live.close();
});

test('a cover that cannot be loaded gives the scene back', async ({ page }) => {
    const live = await enter(page, 'player', 'meadow');
    let asked = 0;
    await page.route('https://edugames.test/refused-cover.png', (route) => {
        asked += 1;

        return route.fulfill({ status: 404, body: '' });
    });

    await withCover(page, live, 'refused-cover');

    await expect.poll(() => asked).toBeGreaterThan(0);
    await expect.poll(async () => (await paint(page)).scene).toBe(true);
    await expect(page.locator('.game-scene')).toBeVisible();
    expect(await paint(page)).toMatchObject({ cover: 'on', hold: false, before: 'none' });

    const before = asked;
    await page.evaluate(() => {
        window.__flips = 0;
        new MutationObserver((records) => { window.__flips += records.length; })
            .observe(document.documentElement, { attributes: true, attributeFilter: ['data-game-bg-hold'] });
    });
    await withCover(page, live, 'refused-cover');
    await withCover(page, live, 'refused-cover');
    await page.waitForTimeout(300);
    expect(asked).toBe(before);
    expect(await page.evaluate(() => window.__flips)).toBe(0);
    live.close();
});

for (const role of ['host', 'player']) {
    test(`${role}: the picker is behind the gear while the question stands, and sends no answer`, async ({ page }) => {
        const live = await enter(page, role, 'meadow', { size: [390, 844] });
        await advance(page, live, role, 'question');
        await page.evaluate(() => {
            const call = window.__roomCall;
            window.__sent = [];
            window.__roomCall = (event, payload) => {
                window.__sent.push(event);

                return call(event, payload);
            };
        });

        await expect(page.locator(ROW)).toHaveCount(1);
        await page.locator('[data-oq-settings]:visible').click();
        const row = page.locator(`#oqSettingsModal ${ROW}`);
        await expect(row).toBeVisible();
        await expect(page.locator('#oqSettingsModal .oq-settings-grid > :last-child')).toHaveClass(/oq-room-ground/);
        await expect(page.locator('[data-oq-view-controls]')).toBeHidden();

        await expect(row.locator('#gameBgPage')).toBeVisible();
        await expect(row.locator('[data-settings-page], [data-settings-back], [data-settings-close]')).toHaveCount(3);
        await expect(row.locator('[data-settings-page], [data-settings-back], [data-settings-close]').filter({ visible: true })).toHaveCount(0);
        const boxes = await row.locator('.game-bg-swatch:visible').evaluateAll((nodes) => nodes.map((node) => [node.offsetWidth, node.offsetHeight]));
        expect(boxes).toHaveLength(8);
        expect(boxes.filter(([width, height]) => width < 44 || height < 44)).toEqual([]);

        for (const icon of ['check', 'shuffle']) {
            const inks = await row.locator(`.game-bg-swatch__${icon}:visible`).evaluate((node) => [node, ...node.querySelectorAll('svg, svg *')]
                .map((part) => getComputedStyle(part).color));

            expect(inks.length).toBeGreaterThan(2);
            expect(new Set(inks).size, `${icon} ${inks}`).toBe(1);
        }

        await row.locator('[data-game-bg-group="national"]').click();
        await row.locator('[data-game-bg-value="khiva"]').click();
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'khiva');
        await row.locator('[data-game-bg-value="tea"]').focus();
        await page.keyboard.press('1');
        await page.keyboard.press('Enter');
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'tea');
        await row.locator('[data-game-bg-group="general"]').click();
        await row.locator('[data-game-bg-value="plain"]').click();
        await expect(page.locator('#oqAppShell')).toHaveAttribute('data-room-cover', 'off');
        await expect(page.locator('#oqAppShell')).not.toHaveAttribute('data-room-scene', '');
        await row.locator('[data-game-bg-value="meadow"]').click();
        await expect(page.locator('#oqAppShell')).toHaveAttribute('data-room-scene', '');

        expect(await page.evaluate(() => window.__sent)).toEqual([]);
        await expect(page.locator('#oqSettingsModal')).toBeVisible();
        await page.locator('#oqSettingsCloseBtn').click();

        await advance(page, live, role, 'final');
        await page.locator('#oqFinalCloseBtn').click();

        await expect(page.locator(`[data-oq-view-panel] > ${ROW}`)).toHaveCount(1);
        await expect(page.locator(ROW)).toHaveCount(1);
        await expect(page.locator('.oq-room-ground')).toHaveCount(0);
        await expect(page.locator('#gameBgPage')).toBeHidden();

        await page.locator('[data-oq-view-settings]').click();
        await expect(page.locator('[data-oq-view-panel] [data-settings-page]')).toBeVisible();
        await expect(page.locator('#gameBgPage')).toBeHidden();
        await page.locator('[data-oq-view-panel] [data-settings-page]').click();
        await expect(page.locator('#gameBgPage [data-settings-back]')).toBeFocused();
        await page.locator('#gameBgPage [data-game-bg-value="ocean"]').click();
        await expect(page.locator('html')).toHaveAttribute('data-game-bg', 'ocean');
        await page.locator('#gameBgPage [data-settings-back]').click();
        await expect(page.locator('[data-oq-view-panel] [data-settings-page]')).toBeFocused();
        live.close();
    });

    test(`${role}: what stands on the open ground can be read over every ground and room theme`, async ({ page }) => {
        test.setTimeout(600_000);
        const live = await enter(page, role, 'meadow');
        const themes = {};

        for (const preset of PRESETS) {
            await live.room.host.call('quiz:host:settings', { showQuestionsOnDevices: false, theme: { preset } });
            themes[preset] = live.room.host.lastState().roomTheme;
        }

        await live.push([live.seat.lastState()]);
        await page.addStyleTag({ content: '#oqAppShell *, #oqAppShell *::before { transition: none !important; } #oqConfettiCanvas, .app-toast-stack, #oqRoomAlert { display: none !important; }' });
        const problems = [];

        for (const state of STATES) {
            await advance(page, live, role, state);

            for (const preset of PRESETS) {
                const packet = live.seat.lastState();
                await live.push([{ ...packet, roomTheme: themes[preset] }]);
                await expect(page.locator('#oqAppShell')).toHaveAttribute('data-room-theme', preset);

                for (const ground of GROUNDS) {
                    for (const dark of [false, true]) {
                        await page.evaluate(async ({ id, dark: isDark }) => {
                            const root = document.documentElement;
                            root.classList.toggle('dark', isDark);
                            root.dataset.gameBg = id;
                            window.dispatchEvent(new Event('game-bg:change'));
                            const picture = new Image();
                            picture.src = getComputedStyle(root).getPropertyValue('--game-bg-image').trim().replace(/^url\(['"]?|['"]?\)$/g, '');
                            await picture.decode();
                            await new Promise((resolve) => setTimeout(resolve, 60));
                        }, { id: ground, dark });

                        const { checked, failures } = await unreadable(page);
                        expect(checked, `${state} has words to read`).toBeGreaterThan(0);
                        problems.push(...failures.map((failure) => `${state}, ${preset}, ${ground}, ${dark ? 'dark' : 'light'}: ${failure}`));
                    }
                }
            }
        }

        expect([...new Set(problems)].slice(0, 40)).toEqual([]);
        live.close();
    });
}

for (const role of ['host', 'player']) {
    for (const size of [[390, 844], [667, 375], [740, 360], [844, 390], [932, 430]]) {
        test(`${role} ${size.join('x')}: every ground and the motion switch can be pressed`, async ({ page }) => {
            const live = await enter(page, role, 'meadow', { size });
            await page.locator('[data-oq-settings]:visible').click();
            await expect(page.locator(`#oqSettingsModal ${ROW}`)).toBeVisible();
            const row = page.locator(`#oqSettingsModal ${ROW}`);
            const covered = [];

            for (const group of ['general', 'national']) {
                await row.locator(`[data-game-bg-group="${group}"]`).click();
                covered.push(...await row.evaluate((node) => [...node.querySelectorAll('.game-bg-tab, .game-bg-swatch, [data-game-bg-motion-switch]')]
                    .filter((control) => control.checkVisibility({ visibilityProperty: true }))
                    .filter((control) => {
                        control.scrollIntoView({ block: 'center' });
                        const box = control.getBoundingClientRect();

                        return box.width < 43.5 || box.height < 43.5 || !control.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
                    })
                    .map((control) => control.dataset.gameBgValue ?? control.dataset.gameBgGroup ?? 'motion')));
                await expect(row.locator('.game-bg-swatch:visible')).toHaveCount(group === 'general' ? 8 : 7);
            }

            expect(covered).toEqual([]);
            live.close();
        });
    }
}

test('host 390x844: a held Enter on the mixed tile changes the ground once', async ({ page }) => {
    const live = await enter(page, 'host', 'meadow', { size: [390, 844] });
    await page.locator('[data-oq-settings]:visible').click();
    const mix = page.locator(`#oqSettingsModal ${ROW} [data-game-bg-value="mix"]`);
    await expect(mix).toBeVisible();
    await page.evaluate(() => {
        window.__grounds = 0;
        new MutationObserver((records) => { window.__grounds += records.length; })
            .observe(document.documentElement, { attributeFilter: ['data-game-bg'] });
    });
    await mix.focus();

    for (let repeat = 0; repeat < 4; repeat += 1) {
        await page.keyboard.down('Enter');
    }

    await page.keyboard.up('Enter');

    expect(await page.evaluate(() => window.__grounds)).toBe(1);
    live.close();
});

test('host 320x568: no German ground is cut', async ({ page }) => {
    const live = await enter(page, 'host', 'meadow', { size: [320, 568], locale: 'de' });
    await page.locator('[data-oq-settings]:visible').click();
    const row = page.locator(`#oqSettingsModal ${ROW}`);
    await expect(row).toBeVisible();

    for (const group of ['general', 'national']) {
        await row.locator(`[data-game-bg-group="${group}"]`).click();
        const names = row.locator('.game-bg-swatch__label:visible');
        await expect(names).toHaveCount(group === 'general' ? 8 : 7);
        expect(await names.evaluateAll((nodes) => nodes.filter((node) => node.scrollWidth > node.clientWidth + 1 || node.scrollHeight > node.clientHeight + 2).map((node) => node.textContent))).toEqual([]);
    }

    await expect(row.locator('[data-game-bg-value="ocean"]')).toHaveAttribute('title', 'Unterwasser\u00adwelt');
    live.close();
});

for (const size of [[1366, 768], [390, 844]]) {
    test(`host ${size.join('x')}: the plate of the question is as high as the question`, async ({ page }) => {
        const live = await enter(page, 'host', 'meadow', { size });
        await advance(page, live, 'host', 'question');
        const seen = await page.locator('#oqQuestionText').evaluate((node) => {
            const range = document.createRange();
            range.selectNodeContents(node);

            return { spare: node.getBoundingClientRect().height - range.getBoundingClientRect().height, plate: getComputedStyle(node).backgroundColor, font: parseFloat(getComputedStyle(node).fontSize) };
        });
        expect(seen.spare).toBeLessThan(seen.font * 1.6);
        expect(seen.plate).toBe('rgb(255, 255, 255)');
        live.close();
    });
}

for (const [size, length] of [[[390, 844], 90], [[390, 844], 200], [[844, 390], 90], [[844, 390], 200], [[844, 390], 400], [[932, 430], 200], [[1366, 768], 400]]) {
    test(`host ${size.join('x')}: a question of ${length} letters can be read above the answers`, async ({ page }) => {
        const live = await enter(page, 'host', 'meadow', { size });
        await advance(page, live, 'host', 'question');
        const state = live.seat.lastState();
        const text = "Bu jonivor qo'yning bolasi bo'lib, uni qo'zichoq deb ataymiz va u o't yeydi. ".repeat(6).slice(0, length).trim();
        await live.push([{ ...state, question: { ...state.question, text, options: ['Buzoqcha', 'Uloqcha', 'Toychoq', "Qo'zichoq"] } }]);
        await expect(page.locator('#oqQuestionText')).toHaveText(text);
        await page.waitForTimeout(300);
        const last = await page.locator('#oqQuestionText').evaluate((node) => {
            node.scrollTop = node.scrollHeight;
            const range = document.createRange();
            range.selectNodeContents(node);
            const answers = [...document.querySelectorAll('.oq-option')].map((option) => option.getBoundingClientRect()).filter((box) => box.height);

            return { end: [...range.getClientRects()].at(-1).bottom, plate: node.getBoundingClientRect().bottom, answers: Math.min(...answers.map((box) => box.top)) };
        });
        expect(last.end).toBeLessThanOrEqual(last.plate + 1);
        expect(last.end).toBeLessThanOrEqual(last.answers + 1);
        live.close();
    });
}
