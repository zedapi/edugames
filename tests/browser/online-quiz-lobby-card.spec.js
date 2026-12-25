import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

import { functionSource, onlineQuizSource } from '../js/support/online-quiz-source.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CSS = readFileSync(path.resolve(HERE, '../../resources/online-quiz/style.css'), 'utf8');
const PAGES = JSON.parse(
    readFileSync(path.resolve(HERE, 'support/online-quiz-pages.fixture.json'), 'utf8'),
);

const SOURCE = onlineQuizSource();
const RENDERER = [
    'escapeHtml',
    'playerDomKey',
    'splitDisplayNameLines',
    'wrappedDisplayName',
    'waitingNameWidthUnits',
    'measureWaitingNameWidth',
    'fitWaitingCardToContent',
    'syncWaitingLobbyLayout',
    'findSelfPlayer',
    'renderWaitingParticipants',
].map((name) => functionSource(SOURCE, name)).join('\n');

const HOST = 'lara.edugames.uz';

const COPY = {
    uz: { label: 'Ulanish uchun', alt: 'yoki QR kodni skanerlang', pin: "O'yin PIN kodi:" },
    ru: { label: 'Вход по адресу', alt: 'или отсканируйте QR-код', pin: 'PIN игры:' },
};

const NAMES = {
    uz: ['Dilnoza', 'Jasurbek', "Shaxzod O'ktamov", 'Malika', 'Aziz'],
    ru: ['Дильноза', 'Жасурбек', 'Шахзод Уктамов', 'Малика', 'Азиз'],
};

function page(name, locale) {
    return `<!doctype html><html lang="${locale}"><head><meta charset="utf-8"><style>${CSS}</style></head>
<body>${PAGES[name]}</body></html>`;
}

async function enterHostLobby(target, { locale, theme = 'sunny', cover = 'off' }) {
    await target.evaluate(([locale, theme, cover, host, copy]) => {
        document.body.classList.add('oq-live-room-active', 'oq-live-host-room');

        const shell = document.getElementById('oqAppShell');
        shell.classList.add('is-room-active', 'is-host-room');
        shell.setAttribute('data-room-role', 'host');
        shell.setAttribute('data-room-status', 'waiting');
        shell.setAttribute('data-room-theme', theme);
        shell.setAttribute('data-room-cover', cover);

        document.querySelectorAll('.oq-host-page-main, .oq-host-page-wrap')
            .forEach((node) => node.classList.add('is-room-shell-active'));
        document.getElementById('oqLobby')?.classList.add('hidden');
        document.getElementById('oqRoom')?.classList.remove('hidden');
        document.getElementById('oqWaitingPanel')?.classList.remove('hidden');
        document.getElementById('oqWaitingPin').textContent = '482913';

        const spans = document.querySelectorAll('.oq-waiting-join-copy span');
        if (spans[0]) spans[0].textContent = copy.label;
        if (spans[1]) spans[1].textContent = copy.alt;
        document.querySelector('.oq-waiting-join-copy strong').textContent = host;
        document.querySelector('.oq-waiting-pin-card > span').textContent = copy.pin;
        document.documentElement.lang = locale;
    }, [locale, theme, cover, HOST, COPY[locale]]);
}

async function pushPlayers(target, players) {
    await target.evaluate(([bundle, players]) => {
        const el = { waitingParticipants: document.getElementById('oqWaitingParticipants') };
        const state = { role: 'host', currentStatus: 'waiting' };
        const tr = (key) => `[${key}]`;
        const icon = () => '';
        const getAvatarMarkup = (code, variant) => '<span class="oq-avatar-badge oq-avatar-badge--'
            + variant
            + '" aria-hidden="true"><svg viewBox="0 0 64 64" aria-hidden="true">'
            + '<circle cx="32" cy="32" r="28" fill="#465fff"></circle></svg></span>';
        const scheduleWaitingLobbyLayout = () => {};

        new Function(
            'el',
            'state',
            'tr',
            'icon',
            'getAvatarMarkup',
            'scheduleWaitingLobbyLayout',
            'players',
            `${bundle}\nrenderWaitingParticipants(players, true);\nsyncWaitingLobbyLayout();`,
        )(el, state, tr, icon, getAvatarMarkup, scheduleWaitingLobbyLayout, players);
    }, [RENDERER, players]);

    // A joined card enters at scale(0.5), so a rect read mid-entrance measures the animation.
    await target.evaluate(() => {
        document.getAnimations().forEach((animation) => {
            try {
                animation.finish();
            } catch {
                animation.cancel();
            }
        });
    });
}

function roster(count, locale) {
    const names = NAMES[locale];
    return Array.from({ length: count }, (_, index) => ({
        participantId: `p${index}`,
        nickname: names[index % names.length] + (index >= names.length ? ` ${index}` : ''),
        avatar: 'rocket',
        score: 0,
        connected: index % 7 !== 6,
        isMe: false,
    }));
}

async function measureCards(target) {
    return target.evaluate(() => {
        const toRgba = (value) => {
            const parts = String(value).match(/[\d.]+/g) || [];
            return {
                r: Number(parts[0] || 0),
                g: Number(parts[1] || 0),
                b: Number(parts[2] || 0),
                a: parts.length > 3 ? Number(parts[3]) : 1,
            };
        };

        return [...document.querySelectorAll('.oq-waiting-player')].map((card) => {
            const avatar = card.querySelector('.oq-waiting-player-avatar');
            const name = card.querySelector('.oq-waiting-player-name');
            const cardBox = card.getBoundingClientRect();
            const avatarBox = avatar.getBoundingClientRect();
            const nameBox = name.getBoundingClientRect();
            const avatarStyle = getComputedStyle(avatar);
            const cardStyle = getComputedStyle(card);

            return {
                avatarBg: toRgba(avatarStyle.backgroundColor),
                cardBg: toRgba(cardStyle.backgroundColor),
                radii: [
                    avatarStyle.borderTopLeftRadius,
                    avatarStyle.borderTopRightRadius,
                    avatarStyle.borderBottomRightRadius,
                    avatarStyle.borderBottomLeftRadius,
                ],
                insets: {
                    left: avatarBox.left - cardBox.left,
                    top: avatarBox.top - cardBox.top,
                    bottom: cardBox.bottom - avatarBox.bottom,
                    right: cardBox.right - nameBox.right,
                },
                nameInside: nameBox.top >= cardBox.top - 1 && nameBox.bottom <= cardBox.bottom + 1,
                nameText: name.textContent.trim(),
                overflow: card.scrollWidth - card.clientWidth,
            };
        });
    });
}

function assertOneSurface(cards, label) {
    expect(cards.length, label).toBeGreaterThan(0);

    for (const card of cards) {
        expect(card.avatarBg.a, `${label} avatar plate alpha`).toBe(0);
        expect(new Set(card.radii).size, `${label} avatar radius ${card.radii.join('/')}`).toBe(1);
        expect(card.insets.left, `${label} avatar left inset`).toBeGreaterThan(3);
        expect(card.insets.top, `${label} avatar top inset`).toBeGreaterThan(3);
        expect(card.insets.bottom, `${label} avatar bottom inset`).toBeGreaterThan(3);
        expect(card.insets.right, `${label} name right inset`).toBeGreaterThan(3);
        expect(card.nameInside, `${label} name inside the card`).toBe(true);
        expect(card.nameText.length, `${label} name rendered`).toBeGreaterThan(0);
        expect(card.overflow, `${label} card overflow`).toBeLessThanOrEqual(1);
    }
}

for (const locale of ['uz', 'ru']) {
    for (const theme of ['sunny', 'midnight']) {
        for (const viewport of [{ width: 1280, height: 720 }, { width: 1920, height: 1080 }]) {
            for (const count of [1, 5, 30]) {
                test(`the joined-player card is one surface with ${count} in ${locale}, ${theme}, at ${viewport.width}`, async ({ page: tab }) => {
                    await tab.setViewportSize(viewport);
                    await tab.setContent(page('live', locale), { waitUntil: 'domcontentloaded' });
                    await enterHostLobby(tab, { locale, theme });
                    await pushPlayers(tab, roster(count, locale));

                    assertOneSurface(await measureCards(tab), `${count}/${locale}/${theme}`);

                    // The lobby is rebuilt from one packet, so the next one must not break the surface.
                    await pushPlayers(tab, roster(count === 30 ? 3 : count + 2, locale));
                    assertOneSurface(await measureCards(tab), `${count}/${locale}/${theme} after the second packet`);
                });
            }
        }
    }

    for (const viewport of [
        { width: 1920, height: 1080 },
        { width: 1440, height: 900 },
        { width: 1280, height: 720 },
        { width: 1024, height: 768 },
        { width: 768, height: 1024 },
        { width: 390, height: 844 },
        { width: 320, height: 568 },
    ]) {
        test(`the host reads the whole join address in ${locale} at ${viewport.width}`, async ({ page: tab }) => {
            await tab.setViewportSize(viewport);
            await tab.setContent(page('live', locale), { waitUntil: 'domcontentloaded' });
            await enterHostLobby(tab, { locale });
            await pushPlayers(tab, roster(5, locale));

            const measure = () => tab.evaluate(() => {
                const copy = document.querySelector('.oq-waiting-join-copy');
                const host = copy.querySelector('strong');
                const copyBox = copy.getBoundingClientRect();
                const style = getComputedStyle(copy);
                const padding = {
                    left: parseFloat(style.paddingLeft) || 0,
                    right: parseFloat(style.paddingRight) || 0,
                };
                const rects = [...host.getClientRects()].map((rect) => ({
                    left: rect.left,
                    right: rect.right,
                    top: rect.top,
                    bottom: rect.bottom,
                }));

                return {
                    text: host.textContent.trim(),
                    clipPath: style.clipPath,
                    rects,
                    hostOverflow: host.scrollWidth - host.clientWidth,
                    content: {
                        left: copyBox.left + padding.left,
                        right: copyBox.right - padding.right,
                        top: copyBox.top,
                        bottom: copyBox.bottom,
                    },
                };
            });

            const assertWhole = async (label) => {
                const seen = await measure();
                expect(seen.text, `${label} address`).toBe(HOST);
                expect(seen.clipPath, `${label} clip-path`).toBe('none');
                expect(seen.hostOverflow, `${label} address overflow`).toBeLessThanOrEqual(1);
                expect(seen.rects.length, `${label} text rects`).toBeGreaterThan(0);
                for (const rect of seen.rects) {
                    expect(rect.left, `${label} text left`).toBeGreaterThanOrEqual(seen.content.left - 1);
                    expect(rect.right, `${label} text right`).toBeLessThanOrEqual(seen.content.right + 1);
                    expect(rect.top, `${label} text top`).toBeGreaterThanOrEqual(seen.content.top - 1);
                    expect(rect.bottom, `${label} text bottom`).toBeLessThanOrEqual(seen.content.bottom + 1);
                }
            };

            await assertWhole(`${locale}/${viewport.width}`);

            await pushPlayers(tab, roster(12, locale));
            await assertWhole(`${locale}/${viewport.width} after the second packet`);
        });
    }
}

const RETURN_FLOW = [
    'escapeHtml', 'hideAlert', 'alertMeta', 'showAlert', 'clearSeatRetry', 'isTemporaryRefusal', 'isSeatGone',
    'isMissingRoomError', 'isRoomShown', 'showSeatReturning', 'holdForSeatReturn', 'scheduleSeatRetry', 'tryReconnectStored',
    'handleJoinRoom', 'handlePinNext',
].map((name) => functionSource(SOURCE, name)).join('\n');

function noticeText(locale, key) {
    const lang = readFileSync(path.resolve(HERE, `../../lang/${locale}/online-quiz.php`), 'utf8');
    return lang.match(new RegExp(`'${key}' => (['"])(.+)\\1,`))[2];
}

test('a delayed return is readable on every screen and the join form takes no second seat meanwhile', async ({ page: tab }) => {
    for (const locale of ['en', 'uz', 'ru', 'de', 'es']) {
        for (const dark of [false, true]) {
            for (const width of [320, 390, 768, 1280, 1920]) {
                const label = `${locale}/${dark ? 'dark' : 'light'}/${width}`;
                const texts = {
                    seat_returning: noticeText(locale, 'seat_returning'),
                    seat_return_failed: noticeText(locale, 'seat_return_failed'),
                };
                await tab.setViewportSize({ width, height: 720 });
                await tab.setContent(page('room', locale), { waitUntil: 'domcontentloaded' });
                await tab.evaluate(async ([bundle, texts, dark]) => {
                    document.documentElement.classList.toggle('dark', dark);
                    const byId = (id) => document.getElementById(id);
                    const el = {
                        lobbyAlert: byId('oqLobbyAlert'),
                        roomAlert: byId('oqRoomAlert'),
                        room: byId('oqRoom'),
                        joinPin: byId('oqJoinPin'),
                        joinRoomBtn: byId('oqJoinRoomBtn'),
                    };
                    const state = { socket: { connected: true }, seatRetryTurn: 0, seatRetryCount: 0, pinVerified: '482913' };
                    const sent = [];
                    const scope = {
                        el,
                        state,
                        cfg: { joinPin: '482913' },
                        SEAT_RETRY_MAX: 6,
                        SEAT_RETRY_BASE_MS: 5000,
                        SEAT_RETRY_CAP_MS: 60000,
                        alertTimers: new WeakMap(),
                        tr: (key) => texts[key] || key,
                        localizeMessage: String,
                        icon: () => '<svg viewBox="0 0 24 24" width="20" height="20"></svg>',
                        loadSession: () => ({ pin: '482913', role: 'player' }),
                        sanitizePin: String,
                        canRestoreRoleOnCurrentPage: () => true,
                        retrySeatReturn: () => {},
                        syncJoinNameValidation: () => ({ ok: true, value: 'Pupil' }),
                        checkJoinPin: async () => sent.push('quiz:pin:check'),
                        setPinNextBusy: () => {},
                        setVerifiedPin: () => {},
                        clearVerifiedPin: () => {},
                        showJoinStep: () => {},
                        emitAck: async (event) => {
                            sent.push(event);
                            return { ok: false, error: "Juda ko'p urinish." };
                        },
                    };
                    const flow = new Function(
                        ...Object.keys(scope),
                        `${bundle}\nreturn { tryReconnectStored, handleJoinRoom, handlePinNext, showAlert };`,
                    )(...Object.values(scope));
                    el.joinPin.value = '482913';
                    byId('oqPinNextBtn').addEventListener('click', flow.handlePinNext);
                    el.joinRoomBtn.addEventListener('click', flow.handleJoinRoom);
                    window.returnPage = { sent, flow, el };
                    await flow.tryReconnectStored();
                }, [RETURN_FLOW, texts, dark]);

                const notice = tab.locator('#oqLobbyAlert');
                const assertReadable = async (text) => {
                    await expect(notice, label).toBeVisible();
                    await expect(notice.locator('.oq-toast-text'), label).toHaveText(text);
                    const seen = await notice.evaluate((node) => {
                        const box = node.getBoundingClientRect();
                        const words = node.querySelector('.oq-toast-text');
                        const rgb = (value) => value.match(/[\d.]+/g).map(Number);
                        const over = ([r, g, b, a = 1], under) => [r, g, b].map((part, at) => part * a + under[at] * (1 - a));
                        const light = (color) => color
                            .map((part) => part / 255)
                            .map((part) => (part <= 0.04045 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4))
                            .reduce((sum, part, at) => sum + part * [0.2126, 0.7152, 0.0722][at], 0);
                        const card = over(rgb(getComputedStyle(node.querySelector('.oq-toast-card')).backgroundColor), [255, 255, 255]);
                        const pair = [light(card), light(over(rgb(getComputedStyle(words).color), card))].sort((a, b) => b - a);
                        return {
                            left: box.left,
                            right: innerWidth - box.right,
                            top: box.top,
                            bottom: innerHeight - box.bottom,
                            overflow: words.scrollWidth - words.clientWidth,
                            contrast: (pair[0] + 0.05) / (pair[1] + 0.05),
                        };
                    });
                    for (const side of ['left', 'right', 'top', 'bottom']) {
                        expect(seen[side], `${label} ${side}`).toBeGreaterThanOrEqual(8);
                    }
                    expect(seen.overflow, `${label} text overflow`).toBeLessThanOrEqual(0);
                    expect(seen.contrast, `${label} contrast`).toBeGreaterThanOrEqual(4.5);
                };

                await assertReadable(texts.seat_returning);
                await tab.locator('#oqPinNextBtn').click();
                await tab.evaluate(() => {
                    document.getElementById('oqJoinStep1').classList.add('hidden');
                    document.getElementById('oqJoinStep2').classList.remove('hidden');
                });
                await notice.locator('[data-close-toast]').click();
                await expect(notice, label).toBeHidden();
                await tab.locator('#oqJoinRoomBtn').click();
                await assertReadable(texts.seat_returning);
                expect(await tab.evaluate(() => window.returnPage.sent), label).toEqual(['quiz:reconnect']);

                await tab.evaluate((text) => window.returnPage.flow.showAlert(window.returnPage.el.lobbyAlert, text, 'error', true), texts.seat_return_failed);
                await assertReadable(texts.seat_return_failed);
            }
        }
    }
});
