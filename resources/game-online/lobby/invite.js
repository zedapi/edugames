import { copyText } from "../../js/lib/copy-link.js";
import { choosePlural } from "../../js/lib/plural-choice.js";
import { trapDialogFocus } from "../../js/lib/modal-focus.js";
import { loadModule } from "../net/load-module.js";
import { clockText } from "../shared.js";

const COPIED_MS = 2000;
const WIDE = "(min-width: 1024px)";
const SECONDS_FROM_MS = 120000;
const INVITE_MARGIN_MS = 1000;
const INVITE_RETRY_MS = 60000;
const PRESS_GUARD_MS = 250;

export const groupedCode = (code) => `${String(code).slice(0, 3)} ${String(code).slice(3)}`;

export const seated = (player) => !!player && (player.connected || player.away);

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

export function createLobbyView({ root, t, actions, clock, config, routing, sound, openOverlay, announce, i18n }) {
    const find = (selector) => root.querySelector(selector);
    const main = find("[data-lobby-main]");
    const head = find("[data-lobby-head]");
    const title = find("[data-lobby-title]");
    const codes = find("[data-lobby-codes]");
    const offline = find("[data-lobby-offline]");
    const goal = find("[data-lobby-goal]");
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
    let guardTimer = null;
    let linkCopied = false;
    let linkTimer = null;
    let unlisted = null;

    const isHost = () => state.mySide === "host";
    const link = () => new URL(withMode(routing.roomUrl(state.code), state.mode), window.location.href).toString();
    const invitable = () => !!state && state.screen === "lobby" && isHost() && !seated(state.players.guest);

    function markQr(box, failed) {
        const line = box.querySelector("[data-qr-line]");
        const key = `screens.lobby.${failed ? "qr_failed" : "qr_hint"}`;
        if (line.dataset.t === key) {
            return;
        }
        line.dataset.t = key;
        line.textContent = t(key);
        box.querySelector("canvas").hidden = failed;
        if (failed) {
            announce.polite(line.textContent);
        }
    }

    async function draw(box, url) {
        const canvas = box.querySelector("canvas");
        if (drawn.get(canvas) === url) {
            return;
        }
        drawn.set(canvas, url);
        try {
            const { toCanvas } = await loadModule(() => import("qrcode"));
            await toCanvas(canvas, url, { width: 280, margin: 1 });
            canvas.removeAttribute("style");
            markQr(box, false);
        } catch (_) {
            drawn.delete(canvas);
            markQr(box, true);
        }
    }

    async function qr() {
        clearTimeout(inviteTimer);
        const shown = [inline, dialog].filter((node) => !node.hidden);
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
            ? new URL(withMode(routing.inviteUrl(invite.token), state.mode), window.location.href).toString()
            : link();
        shown.forEach((box) => draw(box, url));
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
        const left = state?.screen === "lobby" && state.opponentType !== "bot" ? clock.remaining(state.waitDeadlineAt) : 0;
        const due = left > 0 && (isHost() || left <= SECONDS_FROM_MS);
        time.hidden = !due;
        if (due) {
            const key = isHost() && !seated(state.players.guest) ? "time_left" : "stands";
            time.textContent = t(`screens.lobby.${key}`, { time: clockText(Math.ceil(left / 1000)) });
            timeTimer = setTimeout(writeTime, untilNextWrite(left));
        } else if (left > 0) {
            timeTimer = setTimeout(writeTime, left - SECONDS_FROM_MS);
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

    function titleKey(current) {
        const host = current.mySide === "host";
        const guest = current.players.guest;
        if (!host && current.players.host?.away) {
            return "host_away";
        }
        if (!host) {
            return "guest_waiting";
        }
        if (!seated(guest)) {
            return "invite_title";
        }
        if (guest.away) {
            return "opponent_away";
        }
        return current.opponentType === "bot" ? "bot_ready" : "ready";
    }

    function tell(previous) {
        if (previous.screen === "join" && !isHost()) {
            announce.polite(`${t("screens.lobby.joined_self")} ${t(`screens.lobby.${titleKey(state)}`)}`);
            title.focus({ preventScroll: true });
            return;
        }
        if (previous.screen !== "lobby") {
            return;
        }
        const before = titleKey(previous);
        const now = titleKey(state);
        const was = seated(previous.players.guest);
        const is = seated(state.players.guest);
        const friend = isHost() && state.opponentType !== "bot";
        if (friend && !was && is) {
            announce.polite(`${t("screens.lobby.joined_said", { name: state.players.guest.name })} ${t(`screens.lobby.${now}`)}`);
        } else if (friend && was && !is) {
            announce.polite(`${t("screens.lobby.left_said", { name: previous.players.guest.name })} ${t(`screens.lobby.${now}`)}`);
        } else if (before !== now) {
            announce.polite(t(`screens.lobby.${before === "host_away" ? "host_back" : now}`));
        }
    }

    function holdHead(shown) {
        if (shown) {
            head.style.minHeight = "";
        } else if (!codes.hidden && head.getBoundingClientRect?.().height) {
            head.style.minHeight = `${head.getBoundingClientRect().height}px`;
        }
        codes.hidden = !shown;
    }

    function fill() {
        const { players } = state;
        const host = isHost();
        const bot = state.opponentType === "bot";
        const present = seated(players.guest);
        const invitePart = host && !bot;

        title.textContent = t(`screens.lobby.${titleKey(state)}`);
        find("[data-lobby-match]").textContent = matchLine(
            { mode: state.mode, subjectName: state.subjectName, operations: state.math?.operations, difficulty: state.math?.difficulty, timeLimitSec: state.timeLimitSec },
            t,
        );
        holdHead(invitePart && !present);
        head.classList.toggle("og-lobby__head--ready", invitePart && present);
        find("[data-lobby-code]").textContent = groupedCode(state.code);
        find("[data-lobby-code-spoken]").textContent = [...state.code].join(" ");

        find("[data-lobby-main-box]").hidden = !host;
        const kind = present ? "start" : "send";
        if (main.dataset.kind && main.dataset.kind !== kind) {
            main.setAttribute("aria-disabled", "true");
            clearTimeout(guardTimer);
            guardTimer = setTimeout(() => main.removeAttribute("aria-disabled"), PRESS_GUARD_MS);
        }
        main.dataset.kind = kind;
        find("[data-lobby-main-label]").textContent = t(`screens.lobby.${present ? "start" : linkCopied ? "copied_link" : "send"}`);
        const lost = state.connection === "reconnecting";
        main.disabled = busy || (present && (!state.canStart || state.connection !== "online"));
        offline.hidden = !lost;
        offline.textContent = lost ? t("screens.match.reconnecting") : "";
        main.setAttribute("aria-describedby", lost ? "ogLobbyOffline ogLobbyTitle" : "ogLobbyTitle");

        share.hidden = !invitePart;
        share.classList.toggle("og-share--used", present);
        const hint = find("[data-lobby-hint]");
        hint.hidden = !invitePart;
        hint.classList.toggle("og-lobby__hint--used", present);
        find("[data-lobby-rule]").hidden = host;
        unlisted ??= routing.takeNotice() === "listed_full";
        find("[data-lobby-unlisted]").hidden = !(host && unlisted);
        const steps = state.stepsToWin;
        goal.hidden = !steps;
        goal.textContent = steps ? choosePlural(t("screens.lobby.goal", { count: steps }), steps, i18n.locale()) : "";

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
        if (!(await copyText(url))) {
            announce.note(t("screens.lobby.copy_failed"));
            return;
        }
        linkCopied = true;
        fill();
        announce.polite(t("screens.lobby.copied_link"));
        clearTimeout(linkTimer);
        linkTimer = setTimeout(() => {
            linkCopied = false;
            if (state.screen === "lobby") {
                fill();
            }
        }, COPIED_MS);
    }

    main.addEventListener("click", async () => {
        if (main.getAttribute("aria-disabled") === "true") {
            return;
        }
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
            announce.note(t("screens.lobby.copy_failed"));
            return;
        }
        copyLabel(true);
        announce.polite(t("screens.lobby.copied_link"));
        clearTimeout(copiedTimer);
        copiedTimer = setTimeout(() => copyLabel(false), COPIED_MS);
    });
    share.querySelector("[data-share-qr]").addEventListener("click", openQr);
    root.querySelectorAll("[data-qr-close]").forEach((node) => node.addEventListener("click", closeQr));
    kick.addEventListener("click", async () => {
        kick.disabled = true;
        await actions.kick();
        kick.disabled = false;
        if (root.ownerDocument.activeElement === root.ownerDocument.body) {
            title.focus({ preventScroll: true });
        }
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
    const resized = () => {
        head.style.minHeight = "";
    };
    window.addEventListener("resize", resized);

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
                sound.play("join");
            }
            const active = root.ownerDocument?.activeElement;
            const held = active && root.contains(active) ? active : null;
            fill();
            if (held && (held.disabled || !held.checkVisibility())) {
                title.focus({ preventScroll: true });
            }
            if (previous) {
                tell(previous);
            }
            writeTime();
            qr();
        },
        destroy() {
            clearTimeout(timeTimer);
            clearTimeout(copiedTimer);
            clearTimeout(inviteTimer);
            clearTimeout(linkTimer);
            clearTimeout(guardTimer);
            wide.removeEventListener("change", widthChanged);
            window.removeEventListener("resize", resized);
            closeQr();
        },
    };
}
