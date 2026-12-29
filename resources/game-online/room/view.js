import { attemptSpent } from "./messages.js";
import { canAnswer, initialState, reduce } from "./state.js";
import { createBackGuard } from "../routing.js";
import { trapDialogFocus } from "../../js/lib/modal-focus.js";

export const NOTE_MS = 4000;

const MATCH_STATUSES = ["active", "paused", "finished"];
const OPEN_STATUSES = ["waiting", "ready", "active", "paused"];
const UNREACHED = ["offline", "timeout"];
const DOORS = {
    room: (routing) => ["room:resolve", { code: routing.code }],
    invite: (routing) => ["invite:resolve", { token: routing.inviteToken }],
    watch: (routing) => ["room:watch:join", { token: routing.watchToken }],
};

export function inMatch(state) {
    return MATCH_STATUSES.includes(state.status);
}

export function leavingIsFree(state) {
    const finished = !!state.players?.[state.mySide]?.exhausted && (state.phase === "play" || (state.phase !== "tiebreak" && state.absenceMs === null));
    return !!state.attemptUsed || attemptSpent(state) || finished;
}

export function translate(root, t) {
    root.querySelectorAll("[data-t]").forEach((node) => {
        node.textContent = t(node.dataset.t);
    });
    root.querySelectorAll("[data-t-label]").forEach((node) => {
        node.setAttribute("aria-label", t(node.dataset.tLabel));
    });
}

export function createAnnouncer(root, { schedule = (callback, ms) => setTimeout(callback, ms), cancel = clearTimeout } = {}) {
    const region = (name) => root.querySelector(`[data-announce="${name}"]`);
    let timer = null;

    function say(name, text) {
        const node = region(name);
        const value = String(text || "");
        if (node) {
            node.textContent = node.textContent === value ? `${value}\u00a0` : value;
        }
    }

    return {
        polite: (text) => say("polite", text),
        assertive: (text) => say("assertive", text),
        note(text) {
            const node = region("note");
            if (!node || !text) {
                return;
            }
            cancel(timer);
            say("note", text);
            node.hidden = false;
            timer = schedule(() => {
                node.hidden = true;
                node.textContent = "";
            }, NOTE_MS);
        },
    };
}

export function createQuestionDialog(element, { trap = trapDialogFocus, onOpen = () => {} } = {}) {
    const part = (name) => element.querySelector(`[data-dialog-${name}]`);
    let settle = null;
    let release = null;

    function close(answer = false) {
        if (!settle) {
            return;
        }
        const done = settle;
        settle = null;
        element.hidden = true;
        release?.();
        release = null;
        done(answer);
    }

    part("confirm").addEventListener("click", () => close(true));
    part("cancel").addEventListener("click", () => close(false));
    part("backdrop").addEventListener("click", () => close(false));

    return {
        ask({ title, text, confirm, cancel }) {
            close(false);
            part("title").textContent = title;
            part("text").textContent = text;
            part("confirm").textContent = confirm;
            part("cancel").textContent = cancel;
            element.hidden = false;
            release = trap(part("panel"), { onEscape: () => close(false), initialFocus: "[data-dialog-cancel]" });
            onOpen();
            return new Promise((resolve) => {
                settle = resolve;
            });
        },
        close: () => close(false),
        isOpen: () => settle !== null,
    };
}

export function createRoomApp({
    root,
    connection,
    sound,
    routing,
    i18n,
    config,
    factories,
    announce,
    openDialog,
    openRoom,
    history,
    location,
    createId = () => globalThis.crypto?.randomUUID?.() ?? `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`,
}) {
    let state = initialState({ screen: "checking" });
    let resolving = false;
    let watching = false;
    let addressed = "";
    let lost = false;
    let overlay = null;
    const views = [];
    const viewer = routing.screen === "watch";
    const address = (DOORS[routing.screen] || DOORS.room)(routing);
    const clock = connection.clock;
    const t = (key, params) => i18n.t(key, params);
    const way = () => (addressed ? DOORS.room({ code: addressed }) : address);
    let chosenLocale = 0;

    const dialog = openDialog({ onOpen: () => guard.arm() });
    const guard = createBackGuard({
        history,
        view: backView,
        ask: () => actions.leave(),
        closeDialog: () => (dialog.isOpen() ? dialog.close() : overlay?.()),
        toEntry: () => {
            location.replace(routing.entryUrl());
        },
    });

    function backView() {
        if (dialog.isOpen() || overlay) {
            return "dialog";
        }
        if (state.closed) {
            return "result";
        }
        if (state.screen === "lobby") {
            return "lobby";
        }
        if (state.screen === "result") {
            return "result";
        }
        return state.mySide && inMatch(state) ? "match" : "";
    }

    function openOverlay(close) {
        overlay = close;
        guard.arm();
        return () => {
            if (overlay === close) {
                overlay = null;
            }
        };
    }

    function paint(previous) {
        root.dataset.state = state.screen;
        views.forEach(({ element, view }) => {
            element.hidden = !(view.shows ? view.shows(state) : view.screens.includes(state.screen));
            view.render(state, previous);
        });
    }

    function remember() {
        if (!state.mySide) {
            return;
        }
        if (state.closed || state.status === "finished") {
            openRoom.clear(state.code);
        } else if (["waiting", "ready"].includes(state.status) && state.waitDeadlineAt) {
            openRoom.write({ code: state.code, endsAt: clock.toDevice(state.waitDeadlineAt) });
        }
    }

    function dispatch(type, payload) {
        const previous = state;
        state = reduce(state, { type, payload, at: clock.now() });
        if (state === previous) {
            return;
        }
        if (state.mySide && state.code && addressed !== state.code) {
            addressed = state.code;
            routing.goToRoom(state.code);
            routing.dropShareMark();
            guard.arm();
        }
        remember();
        if (leavable(previous) !== leavable(state)) {
            dialog.close();
        }
        paint(previous);
        resolve();
    }

    function leavable(seated) {
        if (!seated.mySide || seated.closed || !OPEN_STATUSES.includes(seated.status)) {
            return "";
        }
        return inMatch(seated) ? "match" : "lobby";
    }

    function seeks() {
        return viewer
            ? !watching && !["refused", "closed"].includes(state.screen)
            : !state.status && state.screen === "checking";
    }

    async function resolve() {
        if (resolving || !seeks() || connection.status() !== "online") {
            return;
        }
        resolving = true;
        const [door, ticket] = way();
        const answer = await connection.request(door, ticket);
        resolving = false;
        watching = viewer && answer.ok;
        const kept = state.screen === "result" && !answer.ok;
        if (!kept && (!state.status || answer.error_code !== "offline")) {
            dispatch(door, answer);
        }
    }

    async function connect() {
        const answer = await connection.connect();
        if (!answer.ok && state.screen === "checking") {
            dispatch(way()[0], answer);
        }
        return answer;
    }

    function refuse(answer) {
        if (!answer.ok) {
            announce.note(i18n.refusalText(answer));
        }
        return answer;
    }

    const send = async (event, payload = {}) => refuse(await connection.request(event, payload));

    async function sit(event, payload) {
        const answer = await connection.request(event, payload);
        dispatch(event, answer);
        return answer;
    }

    const seatPayload = (name, options) => ({
        teamName: name,
        ready: true,
        ...(options.leaveOpenRoom ? { leaveOpenRoom: true } : {}),
    });

    function toPage(url) {
        if (state.screen === "result") {
            location.replace(url);
        } else {
            location.assign(url);
        }
        return { ok: true };
    }

    async function giveUpSeat() {
        const answer = await connection.request("room:leave", {});
        if (answer.ok || answer.error_code === "not_in_room") {
            openRoom.clear(state.code);
            return { ok: true };
        }
        return answer;
    }

    async function takeBack() {
        return connection.takeBack();
    }

    const actions = {
        join: (name, options = {}) =>
            sit("room:join", { code: state.code || state.offer?.code || routing.code, ...seatPayload(name, options) }),
        takeInvite: (name, options = {}) =>
            addressed
                ? actions.join(name, options)
                : sit("room:joinByInvite", { token: routing.inviteToken, ...seatPayload(name, options) }),
        start: () => send("room:start"),
        invite: () => connection.request("room:invite:create", {}),
        kick: () => send("room:kick"),
        async leave() {
            if (state.closed) {
                return toPage(routing.entryUrl());
            }
            const place = leavable(state);
            if (place) {
                const kind = place === "match" ? place : state.mySide;
                const friend = state.players?.guest;
                const named = kind === "host" && state.opponentType !== "bot" && (friend?.connected || friend?.away);
                const agreed = await dialog.ask({
                    title: t(`screens.dialogs.leave_${kind}_title`),
                    text: named
                        ? t("screens.dialogs.leave_host_text_friend", { name: friend.name })
                        : t(`screens.dialogs.leave_${kind === "match" && leavingIsFree(state) ? "finished" : kind}_text`),
                    confirm: t("screens.dialogs.leave"),
                    cancel: t("screens.dialogs.stay"),
                });
                if (!agreed) {
                    guard.stay();
                    return { ok: false, error_code: "cancelled", params: {} };
                }
            }
            if (state.mySide) {
                const answer = await giveUpSeat();
                if (!answer.ok && UNREACHED.includes(answer.error_code)) {
                    if (inMatch(state)) {
                        openRoom.clear(state.code);
                    }
                } else if (!answer.ok && state.status !== "finished") {
                    guard.stay();
                    return refuse(answer);
                }
            }
            return toPage(routing.entryUrl());
        },
        async answer(optionIndex) {
            if (!canAnswer(state, clock.now())) {
                return { ok: false, error_code: "not_now", params: {} };
            }
            const { seq } = state.question;
            const { matchId } = state;
            dispatch("answer:chosen", { optionIndex });
            const answer = await connection.request("game:answer", { matchId, seq, optionIndex, actionId: createId() });
            if (!answer.ok) {
                dispatch("answer:failed", { seq });
                if (state.status !== "finished" && !["answer_too_early", "time_over"].includes(answer.error_code)) {
                    refuse(answer);
                }
            }
            return answer;
        },
        offerRematch: () => send("room:rematch:offer"),
        acceptRematch: () => send("room:rematch:accept"),
        declineRematch: () => send("room:rematch:decline"),
        async newGame() {
            if (state.mySide && !state.closed) {
                await giveUpSeat();
            }
            return toPage(routing.createUrl());
        },
        takeSeatBack: takeBack,
        returnToSeat: takeBack,
        report: (reason) => send("room:report", { reason }),
        async setLocale(locale) {
            chosenLocale += 1;
            const own = chosenLocale;
            const read = await i18n.use(locale);
            if (own !== chosenLocale) {
                return { ok: true };
            }
            if (!read) {
                return refuse({ ok: false, error_code: "offline", params: {} });
            }
            routing.setLocale(locale);
            root.ownerDocument.documentElement.lang = locale;
            translate(root, t);
            paint(null);
            return { ok: true };
        },
        async retry() {
            dispatch("entry", { screen: "checking" });
            const answer = await connect();
            resolve();
            return answer;
        },
        toEntry: () => toPage(routing.entryUrl()),
        reload: () => location.reload(),
    };

    function mount() {
        Object.entries(factories).forEach(([name, factory]) => {
            const element = root.querySelector(`[data-view="${name}"]`);
            if (element) {
                views.push({ element, view: factory({ root: element, t, actions, clock, config, announce, routing, i18n, connection, sound, openOverlay }) });
            }
        });
        paint(null);
    }

    function start() {
        mount();
        connection.onEvent((type, payload) => {
            if (!viewer || type !== "room:sync") {
                dispatch(type, payload);
            }
        });
        connection.onStatus((status) => {
            watching = watching && status === "online";
            if (status === "reconnecting" && !lost) {
                lost = true;
                announce.assertive(t("screens.messages.reconnecting"));
            } else if (status === "online" && lost) {
                lost = false;
                announce.assertive(t("screens.messages.reconnected"));
            } else if (status === "session_ended") {
                announce.assertive(t("screens.match.session_ended"));
            }
            if (status === "online" && state.screen === "refused" && UNREACHED.includes(state.refusal?.error_code)) {
                dispatch("entry", { screen: "checking" });
            }
            dispatch("connection", { status });
            resolve();
        });
        return connect();
    }

    return {
        start,
        actions,
        dispatch,
        guard,
        state: () => state,
        roomCode: () => (state.mySide ? state.code : routing.code),
        destroy() {
            dialog.close();
            views.forEach(({ view }) => view.destroy());
            connection.disconnect();
        },
    };
}
