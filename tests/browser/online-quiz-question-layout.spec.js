import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CSS = readFileSync(path.resolve(HERE, '../../resources/online-quiz/style.css'), 'utf8');
const PAGES = JSON.parse(
    readFileSync(path.resolve(HERE, 'support/online-quiz-pages.fixture.json'), 'utf8'),
);

const QUESTION = "Digital Footprint qanday ma'noni anglatadi va uni qanday boshqarish mumkin?";

function page(name) {
    return `<!doctype html><html lang="uz"><head><meta charset="utf-8"><style>${CSS}</style></head>
<body>${PAGES[name]}</body></html>`;
}

// The page's own wrapper chain decides how a `fit-content` or `100%` child resolves, so every
// measurement below runs against the rendered page, not a hand-built card.
async function enterRoom(target, { role, status, cover = 'off', theme = 'sunny' }) {
    await target.evaluate(([role, status, cover, theme, question]) => {
        document.body.classList.add('oq-live-room-active');
        document.body.classList.add(role === 'host' ? 'oq-live-host-room' : 'oq-live-player-room');

        const shell = document.getElementById('oqAppShell');
        shell.classList.add('is-room-active', role === 'host' ? 'is-host-room' : 'is-player-room');
        shell.setAttribute('data-room-role', role);
        shell.setAttribute('data-room-status', status);
        shell.setAttribute('data-room-theme', theme);
        shell.setAttribute('data-room-cover', cover);

        document.querySelectorAll('.oq-host-page-main, .oq-join-page-main, .oq-host-page-wrap, .oq-join-page-wrap')
            .forEach((node) => node.classList.add('is-room-shell-active'));
        document.getElementById('oqLobby')?.classList.add('hidden');
        document.getElementById('oqRoom')?.classList.remove('hidden');

        const text = document.getElementById('oqQuestionText');
        text.textContent = question;
        text.classList.add('oq-q-short');

        const options = document.getElementById('oqOptions');
        options.querySelectorAll('.oq-option').forEach((button, index) => {
            button.classList.remove('hidden');
            button.disabled = false;
            const label = button.querySelector('.oq-option-text');
            if (label) label.textContent = ['Raqamli iz', 'Parol', "Internetdagi izlar to'plami", 'Brauzer'][index];
        });
    }, [role, status, cover, theme, QUESTION]);
}

for (const viewport of [{ width: 320, height: 568 }, { width: 390, height: 844 }]) {
    for (const cover of ['off', 'on']) {
        for (const status of ['question', 'question_result']) {
            test(`player question text keeps the card's width at ${viewport.width}, cover ${cover}, ${status}`, async ({ page: tab }) => {
                await tab.setViewportSize(viewport);
                await tab.setContent(page('room'), { waitUntil: 'domcontentloaded' });
                await enterRoom(tab, { role: 'player', status, cover });

                const measured = await tab.evaluate(() => {
                    const text = document.getElementById('oqQuestionText');
                    const style = getComputedStyle(text);
                    const box = text.getBoundingClientRect();
                    const rects = [...text.getClientRects()];
                    return {
                        overflowWrap: style.overflowWrap,
                        wordBreak: style.wordBreak,
                        writingMode: style.writingMode,
                        width: box.width,
                        firstLine: rects[0] ? rects[0].width : 0,
                        lines: rects.length,
                        scrollWidth: document.documentElement.scrollWidth,
                    };
                });

                expect(measured.overflowWrap).toBe('break-word');
                expect(measured.wordBreak).not.toBe('break-all');
                expect(measured.writingMode).toBe('horizontal-tb');
                expect(measured.width).toBeGreaterThan(viewport.width * 0.6);
                expect(measured.firstLine).toBeGreaterThan(viewport.width * 0.6);
                expect(measured.lines).toBeLessThan(8);
                expect(measured.scrollWidth).toBeLessThanOrEqual(viewport.width + 1);
            });
        }
    }
}

for (const viewport of [{ width: 1280, height: 720 }, { width: 1920, height: 1080 }]) {
    test(`the host room keeps the full viewport at ${viewport.width}`, async ({ page: tab }) => {
        await tab.setViewportSize(viewport);
        await tab.setContent(page('live'), { waitUntil: 'domcontentloaded' });
        await enterRoom(tab, { role: 'host', status: 'waiting' });

        const measured = await tab.evaluate(() => {
            const wrap = document.querySelector('.oq-host-page-wrap');
            const room = document.getElementById('oqRoom');
            return {
                wrapWidth: wrap.getBoundingClientRect().width,
                paddingBottom: getComputedStyle(wrap).paddingBottom,
                wrapClientHeight: wrap.clientHeight,
                roomHeight: room.getBoundingClientRect().height,
            };
        });

        // The 640px cap this spec guards against is far below the scrollbar's own few pixels.
        expect(measured.wrapWidth).toBeGreaterThan(viewport.width - 20);
        expect(measured.paddingBottom).toBe('0px');
        expect(measured.roomHeight).toBeLessThanOrEqual(measured.wrapClientHeight + 1);
    });
}

test('the settings dialog is a sheet on a phone and a wide dialog on a desktop', async ({ page: tab }) => {
    await tab.setContent(page('live'), { waitUntil: 'domcontentloaded' });
    await tab.evaluate(() => {
        document.body.classList.add('oq-live-room-active');
        document.getElementById('oqAppShell').classList.add('is-room-active');
        const modal = document.getElementById('oqSettingsModal');
        modal.classList.remove('hidden');
        modal.classList.add('is-open');
    });

    await tab.setViewportSize({ width: 1920, height: 1080 });
    const desktop = await tab.locator('.oq-settings-card').evaluate((node) => node.getBoundingClientRect().width);
    expect(desktop).toBeGreaterThan(560);
    expect(desktop).toBeLessThanOrEqual(720);

    await tab.setViewportSize({ width: 768, height: 1024 });
    const tablet = await tab.locator('.oq-settings-card').evaluate((node) => node.getBoundingClientRect().width);
    expect(tablet).toBeGreaterThan(560);
    expect(tablet).toBeLessThanOrEqual(736);

    await tab.setViewportSize({ width: 390, height: 844 });
    const phone = await tab.locator('.oq-settings-card').evaluate((node) => node.getBoundingClientRect().width);
    expect(phone).toBeGreaterThan(300);
});

test('the volume row keeps a usable track and 44px controls at 320px', async ({ page: tab }) => {
    await tab.setViewportSize({ width: 320, height: 568 });
    await tab.setContent(page('live'), { waitUntil: 'domcontentloaded' });
    await tab.evaluate(() => {
        document.body.classList.add('oq-live-room-active');
        document.getElementById('oqAppShell').classList.add('is-room-active');
        const modal = document.getElementById('oqSettingsModal');
        modal.classList.remove('hidden');
        modal.classList.add('is-open');
    });

    const measured = await tab.evaluate(() => {
        const range = document.getElementById('oqVolumeRange');
        const wrap = range.closest('.oq-volume-wrap');
        const buttons = [...wrap.querySelectorAll('button')].map((node) => {
            const box = node.getBoundingClientRect();
            return { width: box.width, height: box.height };
        });
        return {
            trackWidth: range.getBoundingClientRect().width,
            wrapScroll: wrap.scrollWidth,
            wrapClient: wrap.clientWidth,
            buttons,
        };
    });

    expect(measured.trackWidth).toBeGreaterThan(40);
    expect(measured.wrapScroll).toBeLessThanOrEqual(measured.wrapClient + 1);
    for (const button of measured.buttons) {
        expect(button.width).toBeGreaterThanOrEqual(43);
        expect(button.height).toBeGreaterThanOrEqual(43);
    }
});

test('avatar cells stay inside the touch-friendly band instead of stretching', async ({ page: tab }) => {
    await tab.setViewportSize({ width: 1280, height: 720 });
    await tab.setContent(page('room'), { waitUntil: 'domcontentloaded' });

    // The picker's cells are rendered by the client, so the track definition is what is measured.
    const tracks = await tab.evaluate(() => {
        const grid = document.getElementById('oqAvatarGrid') || document.querySelector('.oq-avatar-grid');
        const modal = grid.closest('.oq-modal');
        if (modal) {
            modal.classList.remove('hidden');
            modal.classList.add('is-open');
        }
        grid.closest('.hidden')?.classList.remove('hidden');
        grid.innerHTML = '<button type="button"></button>'.repeat(9);
        return getComputedStyle(grid).gridTemplateColumns.split(' ').map((value) => parseFloat(value));
    });

    expect(tracks.length).toBeGreaterThanOrEqual(3);
    for (const track of tracks) {
        expect(track).toBeGreaterThanOrEqual(44);
        expect(track).toBeLessThanOrEqual(76);
    }
});
