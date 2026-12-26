import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOM_CSS = readFileSync(path.resolve(HERE, '../../resources/online-quiz/style.css'), 'utf8');
const LIVE_VIEW = readFileSync(path.resolve(HERE, '../../resources/views/pages/games/online-quiz-live.blade.php'), 'utf8');
const { loadQuizServer, startedRoom } = createRequire(import.meta.url)('../../realtime/tests/support/quiz-server-harness.cjs');
const REASON = 'The game ended automatically because the host was inactive. Results are saved.';
const THEMES = [
    { preset: 'yellow' },
    { preset: 'spring' },
    { preset: 'ocean' },
    { preset: 'berry' },
    { preset: 'midnight' },
    { preset: 'custom', background_color: '#7A7A7A', surface_color: '#2B2B2B', accent_color: '#FFFFFF' },
];

function finalIntroMarkup() {
    const start = LIVE_VIEW.indexOf('<div class="oq-final-intro">');
    const end = LIVE_VIEW.indexOf('<div class="oq-final-feedback', start);

    if (start < 0 || end < 0) {
        throw new Error('final intro markup not found in online-quiz-live.blade.php');
    }

    return LIVE_VIEW.slice(start, end)
        .replace(/<x-menu\.icon[^>]*\/>/g, '<span class="oq-icon"></span>')
        .replace(/\{\{[^}]*\}\}/g, 'Game finished')
        .replace('class="oq-final-reason hidden" id="oqFinalReason"></p>', `class="oq-final-reason" id="oqFinalReason"><span class="oq-icon"></span><span>${REASON}</span></p>`);
}

async function roomThemeOf(theme) {
    const server = loadQuizServer();
    try {
        const room = await startedRoom(server);
        const answer = await room.host.call('quiz:host:settings', { showQuestionsOnDevices: false, theme });
        if (!answer.ok) throw new Error('settings refused: ' + answer.error);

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
    for (const width of [320, 1280]) {
        test(`the final-screen end reason reads at 4.5:1 or more on the ${theme.preset} room theme at ${width} px (WCAG 1.4.3)`, async ({ page }) => {
            const roomTheme = await roomThemeOf(theme);
            const variables = {
                '--oq-room-theme-bg': roomTheme.backgroundColor,
                '--oq-room-theme-bg-alt': roomTheme.backgroundColorAlt,
                '--oq-room-theme-accent': roomTheme.accentColor,
                '--oq-room-theme-surface': roomTheme.surfaceColor,
                '--oq-room-theme-panel': roomTheme.panelColor,
                '--oq-room-theme-text': roomTheme.textColor,
                '--oq-room-theme-muted': roomTheme.mutedColor,
            };
            const style = Object.entries(variables).map(([name, value]) => `${name}: ${value}`).join('; ');

            await page.setViewportSize({ width, height: 800 });
            await page.setContent(
                `<!doctype html><html><body class="oq-live-room-active" style="margin:0">`
                + `<div class="online-quiz-app is-room-active" data-room-status="finished" data-room-theme="${roomTheme.preset}" data-room-cover="off" style="${style}">`
                + `<section class="oq-final"><div class="oq-final-main">${finalIntroMarkup()}</div></section></div></body></html>`,
            );
            await page.addStyleTag({ content: ROOM_CSS });

            const reason = page.locator('#oqFinalReason');
            await expect(reason).toBeVisible();
            const measured = await reason.evaluate((node) => {
                const box = node.getBoundingClientRect();
                const styles = getComputedStyle(node);
                const color = styles.color.match(/[\d.]+/g).slice(0, 3).map(Number);
                const inset = Math.ceil(parseFloat(styles.borderTopLeftRadius) || 0) + 1;
                node.style.setProperty('color', 'transparent', 'important');
                node.querySelectorAll('*').forEach((child) => child.style.setProperty('visibility', 'hidden', 'important'));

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
                const context = canvas.getContext('2d');
                context.drawImage(image, 0, 0);

                return Array.from(context.getImageData(0, 0, image.width, image.height).data);
            }, `data:image/png;base64,${shot.toString('base64')}`);
            let worst = Infinity;
            for (let index = 0; index < pixels.length; index += 4) {
                worst = Math.min(worst, contrast(measured.color, [pixels[index], pixels[index + 1], pixels[index + 2]]));
            }

            expect(worst, `${theme.preset} text ${measured.color} on its backdrop`).toBeGreaterThanOrEqual(4.5);
        });
    }
}
