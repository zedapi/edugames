import { copyText } from "../../js/lib/copy-link.js";
import { trapDialogFocus } from "../../js/lib/modal-focus.js";

const COPIED_MS = 2000;
const WIDE = "(min-width: 1024px)";
const SECONDS_FROM_MS = 120000;
const INVITE_MARGIN_MS = 1000;
const INVITE_RETRY_MS = 60000;

export const groupedCode = (code) => `${String(code).slice(0, 3)} ${String(code).slice(3)}`;

export const seated = (player) => !!player && (player.connected || player.away);

export function clockText(ms) {
    const seconds = Math.ceil(Math.max(0, ms) / 1000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, "0")}`;
}

export function untilNextWrite(ms) {
    if (ms <= SECONDS_FROM_MS) {
        return ((ms - 1) % 1000) + 1;
    }
    return Math.min(60000, ms - SECONDS_FROM_MS);
}

export function matchLine({ mode, subjectName, operations, difficulty, timeLimitSec }, t) {
    const names = { "+": "add", "-": "sub", "*": "mul", "/": "div", compare: "compare" };
    const questions =
        mode === "math" && operations?.length
            ? `${operations.map((value) => t(`screens.setup.op_${names[value]}`)).join(", ")} · ${t(`screens.setup.digit_${difficulty || 1}`)}`
            : subjectName;
    return [questions, t(`screens.setup.time_${timeLimitSec}`)].filter(Boolean).join(" · ");
}

export function withMode(url, mode) {
    return mode ? `${url}${url.includes("?") ? "&" : "?"}m=${encodeURIComponent(mode)}` : url;
}

export function telegramHref(url, text) {
    return `https://t.me/share/url?url=${encodeURIComponent(url)}&text=${encodeURIComponent(text)}`;
}

export function createLobbyView({ root, t, actions, clock, config, routing, openOverlay }) {
    const find = (selector) => root.querySelector(selector);
    const main = find("[data-lobby-main]");
    const menu = find("[data-share-menu]");
    const share = find("[data-lobby-share]");
    const telegram = find("[data-share-telegram]");
    const copy = find("[data-share-copy]");
    const kick = find("[data-lobby-kick]");
    const inline = find("[data-qr-inline]");
    const dialog = find("[data-qr-dialog]");
    const time = find("[data-lobby-time]");
    const wide = window.matchMedia(WIDE);

    let state = null;
    let busy = false;
    let timeTimer = null;
    let copiedTimer = null;
    let inviteTimer = null;
    let invite = null;
    let asking = false;
    let drawn = new Map();
    let release = null;

    const isHost = () => state.mySide === "host";
    const link = () => new URL(withMode(routing.roomUrl(state.code), state.mode), window.location.href).toString();
    const invitable = () => !!state && state.screen === "lobby" && isHost() && !seated(state.players.guest);

    async function draw(canvas, url) {
        if (drawn.get(canvas) === url) {
            return;
        }
        drawn.set(canvas, url);
        const { toCanvas } = await import("qrcode");
        await toCanvas(canvas, url, { width: 280, margin: 1 });
        canvas.removeAttribute("style");
    }

    async function qr() {
        clearTimeout(inviteTimer);
        const shown = [inline, dialog].filter((node) => !node.hidden).map((node) => node.querySelector("canvas"));
        if (!invitable() || !shown.length || state.connection !== "online") {
            return;
        }
        if (!invite || invite.expiresAt - clock.now() <= INVITE_MARGIN_MS) {
            if (asking) {
                return;
            }
            asking = true;
            const answer = await actions.invite();
            asking = false;
            if (!invitable()) {
                return;
            }
            invite = answer.ok
                ? { token: answer.token, expiresAt: Number(answer.expiresAt || 0) }
                : { token: "", expiresAt: clock.now() + INVITE_RETRY_MS };
        }
        const url = invite.token
            ? new URL(withMode(config.inviteUrlTemplate.replace("__TOKEN__", invite.token), state.mode), window.location.href).toString()
            : link();
        shown.forEach((canvas) => draw(canvas, url));
        inviteTimer = setTimeout(qr, Math.max(INVITE_MARGIN_MS, invite.expiresAt - clock.now()));
    }

    function closeQr() {
        if (dialog.hidden) {
            return;
        }
        dialog.hidden = true;
        release?.();
        release = null;
    }

    function openQr() {
        menu.hidden = true;
        dialog.hidden = false;
        const untrap = trapDialogFocus(find("[data-qr-panel]"), { onEscape: closeQr });
        const unguard = openOverlay(closeQr);
        release = () => {
            untrap();
            unguard();
        };
        qr();
    }

    function writeTime() {
        clearTimeout(timeTimer);
        const left = state?.screen === "lobby" && isHost() && state.opponentType !== "bot" ? clock.remaining(state.waitDeadlineAt) : 0;
        time.hidden = !(left > 0);
        if (left > 0) {
            time.textContent = t("screens.lobby.time_left", { time: clockText(left) });
            timeTimer = setTimeout(writeTime, untilNextWrite(left));
        }
    }

    function copyLabel(done) {
        find("[data-copy-label]").textContent = t(`screens.lobby.${done ? "copied" : "copy"}`);
        copy.dataset.copied = done ? "1" : "0";
    }

    function seat(side, player, present) {
        const element = find(`[data-seat="${side}"]`);
        const bot = !!player?.isBot;
        element.classList.toggle("og-seat--empty", !present);
        element.querySelector("[data-seat-name]").textContent = present ? player.name : t("screens.lobby.waiting_opponent");
        const roles = [side === state.mySide ? t("screens.lobby.you") : "", side === "host" ? t("screens.lobby.host") : present && !bot ? t("screens.lobby.opponent") : ""];
        element.querySelector("[data-seat-role]").textContent = roles.filter(Boolean).join(" · ");
        const away = element.querySelector("[data-seat-away]");
        away.hidden = !(present && player.away);
        away.textContent = t("screens.lobby.away");
    }

    function fill() {
        const { players } = state;
        const host = isHost();
        const bot = state.opponentType === "bot";
        const present = seated(players.guest);
        const hostAway = !host && !!players.host?.away;
        const invitePart = host && !bot;

        const opponentAway = host && present && !!players.guest.away;
        let title = "guest_waiting";
        if (hostAway) {
            title = "host_away";
        } else if (opponentAway) {
            title = "opponent_away";
        } else if (host) {
            title = present ? (bot ? "bot_ready" : "ready") : "invite_title";
        }
        find("[data-lobby-title]").textContent = t(`screens.lobby.${title}`);
        find("[data-lobby-match]").textContent = matchLine(
            { mode: state.mode, subjectName: state.subjectName, operations: state.math?.operations, difficulty: state.math?.difficulty, timeLimitSec: state.timeLimitSec },
            t,
        );
        find("[data-lobby-codes]").hidden = !invitePart;
        find("[data-lobby-code]").textContent = groupedCode(state.code);
        find("[data-lobby-code-spoken]").textContent = [...state.code].join(" ");

        find("[data-lobby-main-box]").hidden = !host;
        main.dataset.kind = present ? "start" : "send";
        find("[data-lobby-main-label]").textContent = t(`screens.lobby.${present ? "start" : "send"}`);
        main.disabled = busy || (present && (!state.canStart || state.connection !== "online"));

        share.hidden = !invitePart;
        share.classList.toggle("og-share--used", present);
        const hint = find("[data-lobby-hint]");
        hint.hidden = !invitePart;
        hint.classList.toggle("og-lobby__hint--used", present);
        find("[data-lobby-rule]").hidden = host;

        const url = link();
        telegram.href = telegramHref(url, t("screens.lobby.share_text", { code: groupedCode(state.code) }));
        copyLabel(copy.dataset.copied === "1");

        seat("host", players.host, true);
        seat("guest", players.guest, present);
        kick.hidden = !(host && present && !bot);
        if (present) {
            kick.setAttribute("aria-label", t("screens.lobby.kick_name", { name: players.guest.name }));
        }

        inline.hidden = !(invitable() && wide.matches);
        if (present || !invitePart) {
            invite = null;
            drawn = new Map();
            menu.hidden = true;
            closeQr();
        }
    }

    async function send() {
        const url = link();
        if (navigator.share) {
            try {
                await navigator.share({ title: t("screens.entry.title"), text: t("screens.lobby.share_text", { code: groupedCode(state.code) }), url });
            } catch (_) {
                return;
            }
            return;
        }
        if (menu.hidden) {
            menu.replaceChildren(
                ...[telegram, share.querySelector("[data-share-qr]"), copy].map((source) => {
                    const item = source.cloneNode(true);
                    item.removeAttribute("data-share-telegram");
                    item.removeAttribute("data-share-qr");
                    item.removeAttribute("data-share-copy");
                    item.addEventListener("click", (event) => {
                        menu.hidden = true;
                        if (source !== telegram) {
                            event.preventDefault();
                            source.click();
                        }
                    });
                    return item;
                }),
            );
        }
        menu.hidden = !menu.hidden;
    }

    main.addEventListener("click", async () => {
        if (main.dataset.kind === "send") {
            send();
            return;
        }
        busy = true;
        main.disabled = true;
        await actions.start();
        busy = false;
        if (state.screen === "lobby") {
            fill();
        }
    });
    copy.addEventListener("click", async () => {
        if (!(await copyText(link()))) {
            return;
        }
        copyLabel(true);
        clearTimeout(copiedTimer);
        copiedTimer = setTimeout(() => copyLabel(false), COPIED_MS);
    });
    share.querySelector("[data-share-qr]").addEventListener("click", openQr);
    root.querySelectorAll("[data-qr-close]").forEach((node) => node.addEventListener("click", closeQr));
    kick.addEventListener("click", async () => {
        kick.disabled = true;
        await actions.kick();
        kick.disabled = false;
    });
    find("[data-lobby-leave]").addEventListener("click", () => actions.leave());
    const widthChanged = () => {
        if (state?.screen === "lobby") {
            fill();
            closeQr();
            qr();
        }
    };
    wide.addEventListener("change", widthChanged);

    return {
        screens: ["lobby"],
        render(next, previous) {
            state = next;
            if (state.screen !== "lobby") {
                clearTimeout(timeTimer);
                clearTimeout(inviteTimer);
                invite = null;
                drawn = new Map();
                closeQr();
                return;
            }
            if (previous?.screen === "lobby" && isHost() && !seated(previous.players.guest) && seated(state.players.guest) && state.opponentType !== "bot") {
                new Audio(`${config.soundBaseUrl}/join.mp3`).play().catch(() => {});
            }
            fill();
            writeTime();
            qr();
        },
        destroy() {
            clearTimeout(timeTimer);
            clearTimeout(copiedTimer);
            clearTimeout(inviteTimer);
            wide.removeEventListener("change", widthChanged);
            closeQr();
        },
    };
}
