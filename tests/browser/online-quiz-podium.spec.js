import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

import { functionSource, onlineQuizSource } from '../js/support/online-quiz-source.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../..');
const CSS = readFileSync(path.resolve(ROOT, 'resources/online-quiz/style.css'), 'utf8');
const GSAP = readFileSync(path.resolve(ROOT, 'node_modules/gsap/dist/gsap.min.js'), 'utf8');
const PAGES = JSON.parse(
    readFileSync(path.resolve(HERE, 'support/online-quiz-pages.fixture.json'), 'utf8'),
);

const SOURCE = onlineQuizSource();
const PODIUM = [
    'escapeHtml',
    'splitDisplayNameLines',
    'wrappedDisplayName',
    'formatBall',
    'formatWinnerLine',
    'top5RankMarkup',
    'hasCompetitiveWinner',
    'finalPodiumPlayers',
    'prefersReducedMotion',
    'renderPodium',
    'revealPodiumRunners',
    'applyStaticPodiumWinnerFocus',
    'clearFinalRevealTimers',
    'renderFinalResult',
    'startFinalReveal',
].map((name) => functionSource(SOURCE, name)).join('\n');

const NAMES = ['Dilnoza', 'Jasurbek', "Shaxzod O'ktamov", 'Malika', 'Aziz', 'Kamola', 'Bobur'];
const AVATARS = ['rocket', 'cat', 'owl', 'fox', 'bear'];

function packet(count, { winnerName } = {}) {
    const players = Array.from({ length: count }, (_, index) => ({
        participantId: `p${index}`,
        nickname: index === 0 && winnerName !== undefined ? winnerName : NAMES[index % NAMES.length],
        avatar: AVATARS[index % AVATARS.length],
        score: 1000 - index * 50,
        rank: index + 1,
        connected: true,
    }));

    return {
        status: 'finished',
        players,
        winnerName: players.length ? players[0].nickname : '',
        winnerScore: players.length ? players[0].score : 0,
        totalQuestions: 10,
    };
}

function page(locale) {
    return `<!doctype html><html lang="${locale}"><head><meta charset="utf-8"><style>${CSS}</style></head>
<body>${PAGES.live}</body></html>`;
}

async function openFinalScreen(tab, { locale = 'uz', theme = 'sunny', reducedMotion = 'no-preference' } = {}) {
    await tab.emulateMedia({ reducedMotion });
    await tab.setContent(page(locale), { waitUntil: 'domcontentloaded' });
    await tab.addScriptTag({ content: GSAP });
    await tab.evaluate(([bundle, theme]) => {
        document.body.classList.add('oq-live-room-active', 'oq-live-host-room');

        const shell = document.getElementById('oqAppShell');
        shell.classList.add('is-room-active', 'is-host-room');
        shell.setAttribute('data-room-role', 'host');
        shell.setAttribute('data-room-status', 'finished');
        shell.setAttribute('data-room-theme', theme);
        shell.setAttribute('data-room-cover', 'off');
        document.querySelectorAll('.oq-host-page-main, .oq-host-page-wrap')
            .forEach((node) => node.classList.add('is-room-shell-active'));
        document.getElementById('oqLobby')?.classList.add('hidden');
        document.getElementById('oqRoom')?.classList.remove('hidden');
        document.getElementById('oqFinal').classList.remove('hidden');
        document.querySelector('.oq-room-right [data-replay-room]').classList.remove('hidden');

        const el = {
            podium: document.getElementById('oqPodium'),
            final: document.getElementById('oqFinal'),
            finalSuspense: document.getElementById('oqFinalSuspense'),
            winnerText: document.getElementById('oqWinnerText'),
        };
        const state = { role: 'host', totalQuestions: 10, finalRevealTimerIds: [] };
        const tr = (key, replacements) => `[${key}${replacements && replacements.points !== undefined ? ` ${replacements.points}` : ''}]`;
        const icon = (name) => `<i data-icon="${name}"></i>`;
        const getAvatarMarkup = (code, variant) => '<span class="oq-avatar-badge oq-avatar-badge--'
            + variant
            + '" data-avatar="' + code + '" aria-hidden="true">'
            + '<svg viewBox="0 0 64 64" aria-hidden="true"><circle cx="32" cy="32" r="28" fill="#465fff"></circle></svg></span>';
        const noop = () => {};

        const api = new Function(
            'el',
            'state',
            'tr',
            'icon',
            'getAvatarMarkup',
            'gsapLib',
            'renderFinalFeedback',
            'stopAnswerTrack',
            'stopLobbyMusic',
            'stopTransientAudio',
            'playPodiumSfx',
            'launchConfetti',
            `${bundle}\nreturn { renderPodium, renderFinalResult, startFinalReveal };`,
        )(el, state, tr, icon, getAvatarMarkup, window.gsap, noop, noop, noop, noop, noop, noop);

        window.__oq = { ...api, el, state };
    }, [PODIUM, theme]);
}

async function reveal(tab, data, { finish = true } = {}) {
    await tab.evaluate(([data]) => {
        window.__oqOrder = [];
        const seen = new Set();
        const sample = () => {
            document.querySelectorAll('#oqPodium [data-rank]').forEach((node) => {
                const rank = node.getAttribute('data-rank');
                if (seen.has(rank)) return;
                if (Number(getComputedStyle(node).opacity) > 0.5) {
                    seen.add(rank);
                    window.__oqOrder.push(rank);
                }
            });
            window.__oqFrame = requestAnimationFrame(sample);
        };
        sample();
        window.__oq.startFinalReveal(data);
        if (window.__oq.state.finalRevealTimeline) {
            window.__oq.state.finalRevealTimeline.timeScale(20);
        }
    }, [data]);

    if (finish) {
        await expect.poll(
            () => tab.evaluate(() => document.getElementById('oqFinal').classList.contains('is-reveal-done')),
            { timeout: 10000 },
        ).toBe(true);
        await tab.waitForTimeout(500);
        await tab.evaluate(() => cancelAnimationFrame(window.__oqFrame));
    }
}

function board(tab) {
    return tab.evaluate(() => {
        const podium = document.getElementById('oqPodium');
        const slot = (node) => ({
            rank: node.getAttribute('data-rank'),
            empty: node.className.includes('is-empty'),
            avatars: [...node.querySelectorAll('.oq-podium-nameplate [data-avatar]')].map((a) => a.getAttribute('data-avatar')),
            nameplate: (node.querySelector('.oq-podium-nameplate')?.textContent || '').trim(),
            visible: Number(getComputedStyle(node).opacity) > 0.5,
        });

        return {
            slots: [...podium.querySelectorAll('.oq-podium-slot')].map(slot),
            runners: [...podium.querySelectorAll('.oq-runner-card')].map((node) => ({
                rank: node.getAttribute('data-rank'),
                place: (node.querySelector('.oq-runner-rank')?.textContent || '').trim(),
                name: (node.querySelector('.oq-runner-name')?.textContent || '').trim(),
                score: (node.querySelector('.oq-runner-score')?.textContent || '').trim(),
                avatar: node.querySelector('.oq-runner-avatar [data-avatar]')?.getAttribute('data-avatar') || '',
                visible: Number(getComputedStyle(node).opacity) > 0.5,
            })),
            placeholders: podium.querySelectorAll('.oq-podium-placeholder, .oq-podium-nameplate.is-empty').length,
            winnerLine: document.getElementById('oqWinnerText').textContent.trim(),
        };
    });
}

const EXPECTED = {
    0: { slots: [], runners: [] },
    1: { slots: ['1'], runners: [] },
    2: { slots: ['2', '1'], runners: [] },
    3: { slots: ['2', '1', '3'], runners: [] },
    4: { slots: ['2', '1', '3'], runners: ['4'] },
    5: { slots: ['2', '1', '3'], runners: ['4', '5'] },
    20: { slots: ['2', '1', '3'], runners: ['4', '5'] },
};

for (const count of [0, 1, 2, 3, 4, 5, 20]) {
    test(`the podium renders exactly the places ${count} players earn`, async ({ page: tab }) => {
        await openFinalScreen(tab);
        await reveal(tab, packet(count));

        const seen = await board(tab);
        expect(seen.slots.map((slot) => slot.rank)).toEqual(EXPECTED[count].slots);
        expect(seen.runners.map((row) => row.rank)).toEqual(EXPECTED[count].runners);
        expect(seen.placeholders).toBe(0);
        for (const slot of seen.slots) {
            expect(slot.empty, `rank ${slot.rank} placeholder`).toBe(false);
            expect(slot.visible, `rank ${slot.rank} visible`).toBe(true);
        }
        for (const row of seen.runners) {
            expect(row.visible, `row ${row.rank} visible`).toBe(true);
            expect(row.place).toBe(row.rank);
            expect(row.name.length).toBeGreaterThan(0);
            expect(row.score.length).toBeGreaterThan(0);
            expect(row.avatar.length).toBeGreaterThan(0);
        }

        // The screen is rebuilt from one packet: an unrelated refresh must not leave a half board.
        await tab.evaluate(([next]) => window.__oq.renderFinalResult(next), [packet(count === 0 ? 3 : 1)]);
        const after = await board(tab);
        expect(after.slots.map((slot) => slot.rank)).toEqual(count === 0 ? ['2', '1', '3'] : ['1']);
        expect(after.runners).toEqual([]);
        expect(after.placeholders).toBe(0);
    });
}

test('the winner chip carries the winner avatar and never comes up blank', async ({ page: tab }) => {
    await openFinalScreen(tab);
    await reveal(tab, packet(5));

    const first = await board(tab);
    expect(first.slots.find((slot) => slot.rank === '1').avatars).toEqual(['rocket']);
    expect(first.slots.find((slot) => slot.rank === '2').avatars).toEqual(['cat']);

    await tab.evaluate(([next]) => window.__oq.renderFinalResult(next), [packet(3, { winnerName: '   ' })]);

    const blank = await board(tab);
    const winner = blank.slots.find((slot) => slot.rank === '1');
    expect(winner.avatars).toEqual(['rocket']);
    expect(winner.nameplate.length).toBeGreaterThan(0);
    expect(winner.empty).toBe(false);
});

test('the reveal climbs third, second, first and only then adds the fourth and fifth rows', async ({ page: tab }) => {
    await openFinalScreen(tab);
    await reveal(tab, packet(5));

    const order = await tab.evaluate(() => window.__oqOrder);
    expect(order).toEqual(['3', '2', '1', '4', '5']);
});

test('the host can replay or leave while the reveal is still running', async ({ page: tab }) => {
    await openFinalScreen(tab);
    await tab.evaluate(() => {
        window.__oqClicks = [];
        document.querySelector('.oq-room-right [data-replay-room]').addEventListener('click', () => window.__oqClicks.push('replay'));
        document.getElementById('oqLeaveBtn').addEventListener('click', () => window.__oqClicks.push('leave'));
    });
    await reveal(tab, packet(5), { finish: false });

    expect(await tab.evaluate(() => document.getElementById('oqFinal').classList.contains('is-revealing'))).toBe(true);

    await tab.locator('.oq-room-right [data-replay-room]').click({ timeout: 2000 });
    await tab.locator('#oqLeaveBtn').click({ timeout: 2000 });

    expect(await tab.evaluate(() => window.__oqClicks)).toEqual(['replay', 'leave']);
});

test('reduced motion puts every place on screen at once', async ({ page: tab }) => {
    await openFinalScreen(tab, { reducedMotion: 'reduce' });
    await tab.evaluate(([data]) => window.__oq.startFinalReveal(data), [packet(5)]);

    const seen = await board(tab);
    expect(seen.slots.map((slot) => slot.rank)).toEqual(['2', '1', '3']);
    for (const slot of seen.slots) {
        expect(slot.visible, `rank ${slot.rank}`).toBe(true);
    }
    expect(seen.runners.map((row) => row.rank)).toEqual(['4', '5']);
    for (const row of seen.runners) {
        expect(row.visible, `row ${row.rank}`).toBe(true);
    }
    expect(await tab.evaluate(() => document.getElementById('oqFinal').classList.contains('is-reveal-done'))).toBe(true);
});

test('a refreshed final screen shows the same board without an entrance', async ({ page: tab }) => {
    await openFinalScreen(tab, { locale: 'ru', theme: 'midnight' });
    await tab.evaluate(([data]) => window.__oq.renderFinalResult(data), [packet(5)]);

    const seen = await board(tab);
    expect(seen.slots.map((slot) => slot.rank)).toEqual(['2', '1', '3']);
    expect(seen.runners.map((row) => row.rank)).toEqual(['4', '5']);
    for (const row of seen.runners) {
        expect(row.visible, `row ${row.rank}`).toBe(true);
    }
});
