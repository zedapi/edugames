import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

/**
 * The refusal note is the one thing this surface exists to say, it is 15px at normal weight, so the
 * 4.5:1 bar applies, and the room's ground is whatever preset the host picked with whatever photo
 * behind it. Ink parity with the heading is not enough: the heading is bold and large-scale, so it
 * clears a 3:1 bar the note cannot use.
 */

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOM_CSS = readFileSync(path.resolve(HERE, '../../resources/online-quiz/style.css'), 'utf8');
const LIVE_VIEW = readFileSync(path.resolve(HERE, '../../resources/views/pages/games/online-quiz-live.blade.php'), 'utf8');
const { loadQuizServer, startedRoom } = createRequire(import.meta.url)('../../realtime/tests/support/quiz-server-harness.cjs');
const THEMES = [
    { preset: 'yellow' },
    { preset: 'spring' },
    { preset: 'ocean' },
    { preset: 'berry' },
    { preset: 'midnight' },
    { preset: 'custom', background_color: '#7A7A7A', surface_color: '#2B2B2B', accent_color: '#FFFFFF' },
];

// A dark photo is the hard case: the scrim does not lighten it and a dark ink would vanish on it.
// It is fed through `--oq-room-theme-image`, the variable the room's own cover layer reads, so the
// `::before` path is exercised rather than a background the shell happens to paint.
const COVER = 'linear-gradient(135deg, #0b1220 0%, #1f2937 60%, #111827 100%)';

// The room's rules are keyed on the role body class and on `.dark`, so a fixture carrying neither
// cannot see a rule written for one of them.
const ROLES = [
    { name: 'host', body: 'oq-live-host-room' },
    { name: 'player', body: 'oq-live-player-room' },
];

function noteMarkup() {
    const line = LIVE_VIEW.split('\n').find((candidate) => candidate.includes('id="oqQuestionMediaUnavailable"'));

    if (!line) {
        throw new Error('the unavailable note was not found in online-quiz-live.blade.php');
    }

    return line
        .replace(' hidden', '')
        .replace(/\{\{[^}]*\}\}/g, 'Rasm mavjud emas');
}

async function roomThemeOf(theme) {
    const server = loadQuizServer();

    try {
        const room = await startedRoom(server);
        const answer = await room.host.call('quiz:host:settings', { showQuestionsOnDevices: false, theme });

        if (!answer.ok) {
            throw new Error('settings refused: ' + answer.error);
        }

        return room.host.lastState().roomTheme;
    } finally {
        server.dispose();
    }
}

const channel = (value) => {
    const c = value / 255;

    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
};
const luminance = ([r, g, b]) => 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
const contrast = (a, b) => {
    const [high, low] = [luminance(a), luminance(b)].sort((x, y) => y - x);

    return (high + 0.05) / (low + 0.05);
};

for (const theme of THEMES) {
    for (const cover of ['off', 'on']) {
        for (const role of ROLES) {
            for (const mode of ['light', 'dark']) {
        test(`the refusal note reads at 4.5:1 or more on the ${theme.preset} room theme with the cover ${cover}, as the ${role.name} in ${mode} mode (WCAG 1.4.3)`, async ({ page }) => {
            const roomTheme = await roomThemeOf(theme);
            const style = Object.entries({
                '--oq-room-theme-bg': roomTheme.backgroundColor,
                '--oq-room-theme-bg-alt': roomTheme.backgroundColorAlt,
                '--oq-room-theme-accent': roomTheme.accentColor,
                '--oq-room-theme-surface': roomTheme.surfaceColor,
                '--oq-room-theme-panel': roomTheme.panelColor,
                '--oq-room-theme-text': roomTheme.textColor,
                '--oq-room-theme-muted': roomTheme.mutedColor,
            }).map(([name, value]) => `${name}: ${value}`).join('; ');
            const ground = cover === 'on' ? `--oq-room-theme-image: ${COVER}` : '';

            await page.setViewportSize({ width: 390, height: 844 });
            await page.setContent(
                `<!doctype html><html class="${mode === 'dark' ? 'dark' : ''}">`
                + `<body class="oq-live-room-active ${role.body} ${mode === 'dark' ? 'dark' : ''}" style="margin:0">`
                + `<div class="online-quiz-app is-room-active" data-room-theme="${roomTheme.preset}" data-room-cover="${cover}" data-room-status="question" data-room-role="${role.name}" style="${style}; ${ground}">`
                + `<section style="padding:24px 16px">${noteMarkup()}</section></div></body></html>`,
            );
            await page.addStyleTag({ content: ROOM_CSS });

            const note = page.locator('#oqQuestionMediaUnavailable');
            await expect(note).toBeVisible();

            const measured = await note.evaluate((node) => {
                const box = node.getBoundingClientRect();
                const styles = getComputedStyle(node);
                const inset = Math.ceil(parseFloat(styles.borderTopLeftRadius) || 0) + 1;
                const color = styles.color.match(/[\d.]+/g).slice(0, 3).map(Number);
                node.style.setProperty('color', 'transparent', 'important');

                return { color, inset, box: { x: box.left, y: box.top, width: box.width, height: box.height } };
            });
            const horizontal = Math.min(measured.inset, Math.floor(measured.box.width / 4));
            const vertical = Math.min(measured.inset, Math.floor(measured.box.height / 4));
            const shot = await page.screenshot({
                clip: {
                    x: measured.box.x + horizontal,
                    y: measured.box.y + vertical,
                    width: Math.max(1, Math.floor(measured.box.width) - 2 * horizontal),
                    height: Math.max(1, Math.floor(measured.box.height) - 2 * vertical),
                },
            });
            const pixels = await page.evaluate(async (source) => {
                const image = new Image();
                image.src = source;
                await image.decode();
                const canvas = document.createElement('canvas');
                canvas.width = image.width;
                canvas.height = image.height;
                canvas.getContext('2d').drawImage(image, 0, 0);

                return Array.from(canvas.getContext('2d').getImageData(0, 0, image.width, image.height).data);
            }, `data:image/png;base64,${shot.toString('base64')}`);

            let worst = Infinity;
            for (let index = 0; index < pixels.length; index += 4) {
                worst = Math.min(worst, contrast(measured.color, [pixels[index], pixels[index + 1], pixels[index + 2]]));
            }

            expect(
                worst,
                `${theme.preset} note ${measured.color} on its backdrop with the cover ${cover}, ${role.name} in ${mode} mode`,
            ).toBeGreaterThanOrEqual(4.5);
        });
            }
        }
    }
}
