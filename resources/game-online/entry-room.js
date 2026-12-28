import "./arena/arena.css";
import "./css/lobby.css";
import "./css/room.css";
import { createI18n } from "./i18n.js";
import { createConnection } from "./net/socket.js";
import { createOpenRoom } from "./open-room.js";
import { createRouting } from "./routing.js";
import { createSound } from "./room/sound.js";
import { createAnnouncer, createQuestionDialog, createRoomApp } from "./room/view.js";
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

if (root) {
    let app = null;
    const routing = createRouting({ config, history: window.history, location: window.location, storage: window.sessionStorage });
    const connection = createConnection({
        url: config.socketUrl,
        path: config.socketPath,
        token: config.authToken,
        tokenRefreshUrl: config.tokenRefreshUrl,
        csrfToken: config.csrfToken,
        roomCode: () => app.roomCode(),
        onlineTarget: window,
        storage: window.sessionStorage,
        goToEntry: () => window.location.replace(routing.entryUrl()),
    });

    const sound = createSound({ baseUrl: config.soundBaseUrl, tracks: config.musicTracks });

    app = createRoomApp({
        root,
        connection,
        sound,
        routing,
        i18n: createI18n({ messages: config.messages, locale: config.currentLocale, loadUrlTemplate: config.translationsUrlTemplate }),
        config,
        factories,
        announce: createAnnouncer(root),
        openDialog: (options) => createQuestionDialog(root.querySelector("[data-dialog]"), options),
        openRoom: createOpenRoom({ storage: window.localStorage }),
        history: window.history,
        location: window.location,
    });

    ["click", "keydown"].forEach((type) => window.addEventListener(type, sound.unlock, { capture: true, once: true }));
    window.addEventListener("popstate", () => app.guard.handlePopState());
    bindPressFeedback(root, "button, a[data-press]");
    app.start();
}
