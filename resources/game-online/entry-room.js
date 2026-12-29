import "./arena/arena.css";
import "./css/lobby.css";
import "./css/room.css";
import { takeBroadcastOrder } from "./broadcast-order.js";
import { createI18n } from "./i18n.js";
import { createConnection } from "./net/socket.js";
import { createOpenRoom } from "./open-room.js";
import { createRouting } from "./routing.js";
import { createSound } from "./room/sound.js";
import { storageOf } from "./shared.js";
import { createAnnouncer, createQuestionDialog, createRoomApp } from "./room/view.js";
import { bindHoldGuard } from "../js/lib/hold-guard.js";
import { bindPressFeedback } from "../js/lib/press-feedback.js";

const modules = import.meta.glob(["./lobby/join.js", "./lobby/invite.js", "./room/match.js", "./room/result.js"], { eager: true });
const exported = Object.assign({}, ...Object.values(modules));
const factories = Object.fromEntries(
    [
        ["join", exported.createJoinView],
        ["lobby", exported.createLobbyView],
        ["match", exported.createMatchView],
        ["result", exported.createResultView],
    ].filter(([, factory]) => factory),
);

const config = window.__GAME_ONLINE__ || {};
const root = document.getElementById("online-game");
const order = takeBroadcastOrder();

function connectPlayers(routing, roomCode) {
    return createConnection({
        url: config.socketUrl,
        path: config.socketPath,
        token: config.authToken,
        tokenRefreshUrl: config.tokenRefreshUrl,
        csrfToken: config.csrfToken,
        roomCode,
        onlineTarget: window,
        storage: storageOf("sessionStorage"),
        goToEntry: () => window.location.replace(routing.entryUrl()),
    });
}

function start(routing, air) {
    let app = null;
    const connection = air ? air.connection : connectPlayers(routing, () => app.roomCode());
    const sound = air ? air.sound : createSound({ baseUrl: config.soundBaseUrl, tracks: config.musicTracks });

    app = createRoomApp({
        root,
        connection,
        sound,
        routing,
        i18n: createI18n({ messages: config.messages, locale: config.currentLocale, loadUrlTemplate: config.translationsUrlTemplate }),
        config: { ...config, air },
        factories,
        announce: createAnnouncer(root),
        openDialog: (options) => createQuestionDialog(root.querySelector("[data-dialog]"), options),
        openRoom: createOpenRoom({ storage: storageOf("localStorage") }),
        history: window.history,
        location: window.location,
    });

    ["click", "keydown"].forEach((type) => window.addEventListener(type, sound.unlock, { capture: true, once: true }));
    window.addEventListener("popstate", () => app.guard.handlePopState());
    bindPressFeedback(root, "button, a[data-press]");
    app.start();
}

if (root) {
    bindHoldGuard(document);
    const routing = createRouting({ config, history: window.history, location: window.location, storage: storageOf("sessionStorage") });

    if (order && routing.screen === "watch") {
        import("./room/air.js")
            .then(({ createAir }) => start(routing, createAir({ order, config, root })))
            .catch(() => {
                document.documentElement.dataset.liveClosed ??= "lost";
            });
    } else {
        start(routing, null);
    }
}
