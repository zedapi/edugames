import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { openRoom, storedView } from './support/online-tug-room.mjs';

const WINDOW = '#winnerModal';
const PANEL = '#viewControlsPanel';
const REMATCH = '#winnerRematchBtn';
const CLOSE = '#winnerCloseBtn';
const REPORT = '#winnerReportBtn';
const PIECES = '.game-result__confetti span';
const DONE = { status: 'finished', scores: [5, 2], winner: 'host', finishReason: 'rope' };

const whole = (locator) => locator.evaluate((element) => {
    const { left, right, top, bottom } = element.getBoundingClientRect();

    return left >= 0 && top >= 0 && right <= window.innerWidth && bottom <= window.innerHeight
        && [top + 4, (top + bottom) / 2, bottom - 4].every((y) => element.contains(document.elementFromPoint((left + right) / 2, y)));
});

const card = async (page) => {
    await page.locator('#viewCollapseBtn').click();
    await expect(page.locator('#viewControls')).toHaveClass(/is-open/);
    await page.locator(PANEL).evaluate((panel) => Promise.all(panel.getAnimations().map((animation) => animation.finished)));
};

const place = (page) => page.locator('#viewControls').evaluate((node) => {
    const { left, top } = node.getBoundingClientRect();

    return [Math.round(left), Math.round(top)];
});

const gap = (page) => page.locator('#viewControls').evaluate((cluster) => {
    const bar = cluster.getBoundingClientRect();
    const panel = document.getElementById('viewControlsPanel').getBoundingClientRect();

    return Math.max(bar.left - panel.right, panel.left - bar.right, bar.top - panel.bottom, panel.top - bar.bottom);
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

test('ends a round with its own numbers, ignores the press meant for an answer and starts a clean rematch', async ({ page }) => {
    const { errors } = await openRoom(page);
    await page.locator('#startBtn').click();

    for (const [index, answer] of [1, 0].entries()) {
        await page.locator('.answer-btn').nth(answer).click();
        await expect(page.locator('#questionText')).toHaveText(`${index + 2} + 1 = ?`);
    }

    await page.evaluate(async () => {
        document.querySelectorAll('.answer-btn')[1].click();
        await new Promise((resolve) => setTimeout(resolve, 300));
        document.getElementById('winnerRematchBtn').click();
        document.getElementById('winnerCloseBtn').click();
    });

    await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'won');
    await expect(page.locator('#winnerModalTitle')).toHaveText('Anvar');
    await expect(page.locator(`${WINDOW} .game-result__score`)).toHaveText(['2', '1']);
    await expect(page.locator(`${WINDOW} .game-result__team-name`)).toHaveText(['Anvar', 'Malika']);
    await expect(page.locator(REMATCH)).toBeFocused();
    expect(await page.evaluate(() => document.fullscreenElement.contains(document.getElementById('winnerModal')))).toBe(true);
    expect(await page.evaluate(() => window.relay.sent.filter((event) => /rematch|leave/.test(event)))).toEqual([]);

    await page.waitForTimeout(400);
    await page.locator(REMATCH).click();
    await expect(page.locator(WINDOW)).toBeHidden();
    await expect(page.locator('#hostScore')).toHaveText('0');
    await expect(page.locator('#questionText')).toHaveText('1 + 1 = ?');
    await expect(page.locator('.answer-btn').first()).toBeEnabled();
    expect(errors).toEqual([]);
});

test('keeps the window, its focus and the place of the film through ticks, packets and a reconnect', async ({ page }) => {
    await openRoom(page, { status: 'active' });
    await page.evaluate(() => {
        window.turns = [];
        new MutationObserver((records) => window.turns.push(...records.map(({ target }) => target.id)))
            .observe(document.getElementById('roomShell'), { subtree: true, attributeFilter: ['hidden', 'class'] });
        window.relay.finish('host');
    });
    await expect(page.locator(REMATCH)).toBeFocused();
    await expect(page.locator(PIECES)).toHaveCount(36);
    await page.locator(PIECES).evaluateAll((pieces) => pieces.forEach((piece) => { piece.dataset.first = ''; }));
    await page.locator(CLOSE).focus();
    const turns = await page.evaluate(async () => {
        await new Promise((resolve) => setTimeout(resolve, 300));
        window.relay.tick(0);
        window.relay.send({ spectatorCount: 3 });
        window.relay.reconnect();
        await new Promise((resolve) => setTimeout(resolve, 100));

        return window.turns.filter((id) => id === 'winnerModal').length;
    });

    expect(turns).toBe(1);
    await expect(page.locator(`${PIECES}[data-first]`)).toHaveCount(36);
    await expect(page.locator(PIECES)).toHaveCount(36);
    await expect(page.locator('#spectatorCountValue')).toHaveText('3');
    await expect(page.locator(CLOSE)).toBeFocused();
});

test('disables the rematch while the guest is away and leaves the focus where it is on the way back', async ({ page }) => {
    await openRoom(page, DONE);
    await expect(page.locator(REMATCH)).toBeFocused();
    await page.evaluate(() => window.relay.send({ guest: { connected: false } }));
    await expect(page.locator(REMATCH)).toBeDisabled();
    await expect(page.locator(CLOSE)).toBeFocused();
    await page.evaluate(() => window.relay.send({ guest: { connected: true } }));
    await expect(page.locator(REMATCH)).toBeEnabled();
    await expect(page.locator(CLOSE)).toBeFocused();
});

test('gives a guest the window without a rematch, and close leaves the room', async ({ page }) => {
    await openRoom(page, { ...DONE, side: 'guest' });
    await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'lost');
    await expect(page.locator('.game-result__confetti')).toHaveCount(0);
    await expect(page.locator(`${WINDOW} .game-result__action:visible`)).toHaveCount(1);
    await expect(page.locator(CLOSE)).toBeFocused();
    await page.waitForTimeout(650);
    await page.evaluate(() => {
        const { sent } = window.relay;
        window.addEventListener('pagehide', () => sessionStorage.setItem('sent', sent.join()));
    });
    expect(await page.locator(CLOSE).evaluate((close) => {
        const stage = document.getElementById('roomStage');
        const sealed = stage.inert;
        close.click();

        return [sealed, stage.inert];
    })).toEqual([true, false]);
    await expect.poll(() => page.evaluate(() => sessionStorage.getItem('sent')).catch(() => null)).toContain('room:leave');
});

for (const [winner, finishReason, title] of [['', 'unfinished', "O'yin yarim qoldi, g'olib yo'q"], ['draw', 'time', 'Durang']]) {
    test(`tells a spectator that nobody won, without confetti: ${finishReason}`, async ({ page }) => {
        await openRoom(page, { ...DONE, side: 'spectator', winner, finishReason });
        await expect(page.locator('#winnerModalTitle')).toHaveText(title);
        expect(await page.locator(PIECES).count()).toBe(0);
        await expect(page.locator(WINDOW)).toHaveAttribute('data-tone', 'finished');
        await expect(page.locator(`${WINDOW} .game-result__action:visible`)).toHaveCount(1);
        await expect(page.locator(CLOSE)).toBeFocused();
    });
}

for (const [locale, names] of [['ru', ['Александра Константинова', 'Максимилиан Воскресенский']], ['de', ['Maximiliane Schwarzenberg', 'Konstantin Oberhauser']]]) {
    test(`shows every action whole at each size in ${locale}`, async ({ page }) => {
        await openRoom(page, { ...DONE, isPublic: true, locale, names, size: [320, 568] });
        await expect(page.locator(REPORT)).toBeVisible();

        for (const [width, height] of [[320, 568], [390, 844], [740, 360], [1366, 768]]) {
            await page.setViewportSize({ width, height });

            for (const action of [REMATCH, CLOSE, REPORT, '#viewCollapseBtn']) {
                await expect.poll(() => whole(page.locator(action)), `${action} at ${width}x${height}`).toBe(true);
            }

            expect(await page.locator(WINDOW).evaluate((root) => [root.scrollWidth - root.clientWidth, root.scrollHeight - root.clientHeight])).toEqual([0, 0]);
        }
    });
}

test('keeps the report of a player in reach and gives the focus back to it', async ({ page }) => {
    await openRoom(page, { ...DONE, isPublic: true, locale: 'de' });
    const report = page.locator(REPORT);
    const first = page.locator('#reportModal button').first();
    await expect(page.locator(REMATCH)).toBeFocused();
    await page.waitForTimeout(650);

    await report.click();
    await expect(first).toBeFocused();

    for (const [width, height] of [[740, 360], [1366, 768]]) {
        await page.setViewportSize({ width, height });
        await page.waitForTimeout(300);
        expect(await page.locator('#reportModal .modal-box').evaluate((box) => {
            const frame = box.getBoundingClientRect();
            const list = box.querySelector('.gm-body').getBoundingClientRect();
            const inside = (node, edge) => {
                const { left, top, right, bottom } = node.getBoundingClientRect();

                return left >= edge.left && right <= edge.right && top >= edge.top && bottom <= edge.bottom + 1;
            };

            return [...box.querySelectorAll('.gm-footer button')].filter((node) => ! inside(node, frame))
                .concat([...box.querySelectorAll('.report-reason-option')].filter((node) => ! inside(node, list)))
                .map((node) => node.textContent.trim());
        }), `${width}x${height}`).toEqual([]);
    }

    expect(await whole(page.locator('#confirmReportBtn'))).toBe(true);
    await page.evaluate(() => window.relay.send({ spectatorCount: 2 }));
    await expect(first).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.locator('#reportModal')).toHaveClass(/hidden/);
    await expect(report).toBeFocused();
    expect(await page.locator(WINDOW).isVisible()).toBe(true);

    await page.keyboard.press('Enter');
    await expect(first).toBeFocused();
    await page.locator('#confirmReportBtn').click();
    await expect(report).toBeFocused();
    expect(await page.evaluate(() => window.relay.sent)).toContain('room:report:inappropriate_name');

    await page.evaluate(() => window.relay.send({ spectatorCount: 4 }));
    await expect(page.locator('#spectatorCountValue')).toHaveText('4');
    await expect(report).toBeFocused();
    await page.evaluate(() => window.relay.send({ guest: { connected: false } }));
    await expect(page.locator(CLOSE)).toBeFocused();
    expect(await report.isHidden()).toBe(true);
    await expect(page.locator('#reportBtn')).toHaveClass(/hidden/);
});

test('keeps Tab out of the room under the open card and language menu, and frees the room for a rematch', async ({ page }) => {
    await openRoom(page, { ...DONE, size: [1366, 768] });
    await page.waitForTimeout(650);

    for (const layer of ['#viewCollapseBtn', '#languageMenuBtn']) {
        await page.locator(layer).click();
        await expect(page.locator(layer)).toHaveAttribute('aria-expanded', 'true');
        await expect(page.locator(PANEL)).toBeVisible();
        const visited = [];

        for (let press = 0; press < 20; press += 1) {
            await page.keyboard.press('Tab');
            visited.push(await page.evaluate(() => (document.activeElement.closest('#roomStage') ? 'ROOM' : document.activeElement.id)));
        }

        expect(visited).toContain('winnerRematchBtn');
        expect(visited).not.toContain('ROOM');
    }

    await page.keyboard.press('Escape');
    await page.locator(REMATCH).click();
    await page.locator('.answer-btn').nth(1).click();
    await expect(page.locator('#questionText')).toHaveText('2 + 1 = ?');
    await page.locator('#leaveBtn').focus();
    await expect(page.locator('#leaveBtn')).toBeFocused();
});

test('does the work of each row of the card and remembers that it is open', async ({ page }) => {
    await openRoom(page, { size: [1366, 768], view: { volumePercent: 50, zoomPercent: 90 } });
    expect(await page.locator(PANEL).isHidden()).toBe(true);
    await card(page);

    await page.locator('#volumeUpBtn').click();
    await expect(page.locator('#volumeLabel')).not.toHaveText('50%');
    await page.locator('#audioToggleBtn').click();
    await expect(page.locator('#volumeLabel')).toHaveText('0%');
    const size = await page.locator('#zoomLabel').textContent();
    await page.locator('#zoomOutBtn').click();
    await expect(page.locator('#zoomLabel')).not.toHaveText(size);

    await page.locator('#fullscreenBtn').click();
    await expect(page.locator('#fullscreenBtn')).toHaveAttribute('aria-checked', 'true');
    expect(await page.evaluate(() => document.fullscreenElement.id)).toBe('roomShell');
    await page.locator('#fullscreenBtn').click();
    await expect(page.locator('#fullscreenBtn')).toHaveAttribute('aria-checked', 'false');

    await page.locator('#musicMenuBtn').click();
    await page.keyboard.press('Escape');
    await expect(page.locator('#musicMenuBtn')).toBeFocused();
    expect(await page.locator('#musicMenu').isHidden()).toBe(true);
    await page.locator('#musicMenuBtn').click();
    await page.locator('[data-music-track="dynamic"]').click();
    expect(await page.locator('#backgroundMusic').getAttribute('src')).toContain('audio-1');
    expect(await storedView(page)).toMatchObject({ selectedMusicTrackId: 'dynamic', viewControlsCollapsed: false, isMuted: true });

    await page.keyboard.press('Escape');
    await expect(page.locator('#viewCollapseBtn')).toHaveAttribute('aria-expanded', 'false');
    expect(await storedView(page)).toMatchObject({ viewControlsCollapsed: true });
});

test('opens the remembered card whole wherever the cluster stands, and puts the buttons back', async ({ page }) => {
    await openRoom(page, { size: [1366, 768], view: { viewControlsCollapsed: false, viewControlsPosition: { x: 1200, y: 20 } } });
    const handle = page.locator('#viewDragHandle');

    for (const [x, y] of [null, [700, 380], [60, 90], [1300, 700]].map((target) => target ?? [])) {
        if (x !== undefined) {
            await handle.hover();
            await page.mouse.down();
            await page.mouse.move(x, y, { steps: 3 });
            await page.mouse.up();
            const [left, top] = await place(page);
            expect((await storedView(page)).viewControlsPosition).toEqual({ x: left, y: top });
        }

        await expect.poll(() => whole(page.locator(`${PANEL} .game-settings__title`))).toBe(true);
        expect(await whole(page.locator('#viewResetPositionBtn'))).toBe(true);
        expect(await whole(handle)).toBe(true);
        await expect.poll(() => gap(page)).toBeCloseTo(8, 0);
    }

    await page.locator('#viewResetPositionBtn').click();
    expect(await place(page)).toEqual([12, 704]);
    expect((await storedView(page)).viewControlsPosition).toBeNull();
    await expect.poll(() => whole(page.locator('#viewResetPositionBtn'))).toBe(true);
});

test('changes the language of the open window and card in place', async ({ page }) => {
    const messages = {
        js: { "G'olib": 'Победитель', Musiqa: 'Музыка' },
        winner: { rematch: 'Сыграть снова', close: 'Закрыть' },
        shell: { settings_title: 'Настройки', result_over: 'Игра окончена' },
        public_rooms: { report: 'Жалоба', report_submit: 'Отправить жалобу', report_reasons: { other: 'Другое' } },
    };
    await openRoom(page, { ...DONE, isPublic: true, locale: 'de', answer: { '/translations/ru': { ok: true, messages } } });
    await page.waitForTimeout(650);
    await page.locator('#languageMenuBtn').click();
    await page.locator('[data-lang-code="ru"]').click();

    await expect(page.locator(`${WINDOW} .game-result__eyebrow`)).toHaveText('Игра окончена');
    await expect(page.locator('#winnerModalMessage')).toHaveText('Победитель');
    await expect(page.locator(REMATCH)).toHaveText('Сыграть снова');
    await expect(page.locator('#viewControlsPanelTitle')).toHaveText('Настройки');
    await expect(page.locator('#musicRowLabel')).toHaveText('Музыка');
    await expect(page.locator(REPORT)).toHaveText('Жалоба');
    await expect(page.locator('#reportBtn')).toHaveAttribute('aria-label', 'Жалоба');
    await expect(page.locator('#confirmReportBtn')).toHaveText('Отправить жалобу');
    await expect(page.locator('.report-reason-option').last()).toHaveText('Другое');
});

test('leaves an open question its focus when the match ends under it, then hands it to the window', async ({ page }) => {
    await openRoom(page, { status: 'active' });
    await page.locator('#leaveBtn').click();
    await expect(page.locator('#leaveConfirmModal button').first()).toBeFocused();
    await page.evaluate(() => window.relay.finish('guest'));
    await expect(page.locator(WINDOW)).toBeVisible();
    await expect(page.locator('#leaveConfirmModal button').first()).toBeFocused();
    await page.locator('#cancelLeaveBtn').click();
    await expect(page.locator(REMATCH)).toBeFocused();
    await expect(page.locator('#winnerModalTitle')).toHaveText('Malika');
});
