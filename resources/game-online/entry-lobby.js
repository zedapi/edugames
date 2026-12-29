import "./arena/arena.css";
import "./css/lobby.css";
import { createOpenRoom } from "./open-room.js";
import { bindPressFeedback } from "../js/lib/press-feedback.js";
import { CODE_PATTERN, storageOf } from "./shared.js";

const BOT_CHOICE_KEY = "edugames:online-tug:opponent";
const STARTED = ["active", "paused"];

const roomUrlOf = (root) => (code) => root.dataset.roomUrl.replace("__CODE__", encodeURIComponent(code));

function remember(action) {
    try {
        action(window.sessionStorage);
    } catch (_) {
        return false;
    }
    return true;
}

async function createEntryConnection(root, code = "") {
    const { createConnection } = await import("./net/socket.js");
    return createConnection({
        url: root.dataset.socketUrl,
        path: root.dataset.socketPath,
        tokenRefreshUrl: root.dataset.tokenUrl,
        csrfToken: document.querySelector('meta[name="csrf-token"]')?.content || "",
        roomCode: () => code,
        onlineTarget: window,
        storage: storageOf("sessionStorage"),
        goToEntry: () => window.location.reload(),
    });
}

function mountCodeForm(root) {
    const form = root.querySelector("[data-code-form]");
    const field = form.querySelector("input");
    const error = form.querySelector("[data-code-error]");

    form.addEventListener("submit", (event) => {
        if (CODE_PATTERN.test(field.value.replace(/[\s\p{Pd}]+/gu, ""))) {
            return;
        }
        event.preventDefault();
        error.textContent = error.dataset.invalid;
        error.hidden = false;
        field.setAttribute("aria-invalid", "true");
        field.focus();
    });
    field.addEventListener("input", () => {
        error.hidden = true;
        field.removeAttribute("aria-invalid");
    });
}

function mountOpenRoom(root) {
    const line = root.querySelector("[data-open-room]");
    const openRoom = createOpenRoom({ storage: storageOf("localStorage") });
    const held = openRoom.read();
    if (!held) {
        return;
    }
    const close = line.querySelector("[data-open-close]");
    const error = line.querySelector("[data-open-error]");
    line.querySelector("[data-open-code]").textContent = `${held.code.slice(0, 3)} ${held.code.slice(3)}`;
    line.querySelector("[data-open-return]").href = roomUrlOf(root)(held.code);
    line.hidden = false;

    close.addEventListener("click", async () => {
        close.disabled = true;
        error.hidden = true;
        const connection = await createEntryConnection(root, held.code);
        const connected = await connection.connect();
        const started = STARTED.includes(connected.sync?.state?.status);
        const answer = connected.ok && !started ? await connection.request("room:leave", {}) : connected;
        connection.disconnect();
        if (started) {
            close.hidden = true;
            return;
        }
        if (answer.ok || answer.error_code === "not_in_room") {
            openRoom.clear(held.code);
            line.hidden = true;
            return;
        }
        close.disabled = false;
        error.hidden = false;
    });
}

function mountScanner(root) {
    const button = root.querySelector("[data-scan-open]");
    let scanner = null;
    button.hidden = false;
    button.addEventListener("click", async () => {
        scanner ??= import("./lobby/scan.js").then(({ addressFromScan, createScanner }) =>
            createScanner({
                dialog: document.querySelector("[data-scan]"),
                onText: (text) => {
                    const address = addressFromScan(text, { origin: window.location.origin, roomUrl: roomUrlOf(root) });
                    if (address) {
                        window.location.assign(address);
                    }
                    return !!address;
                },
            }),
        );
        (await scanner).start();
    });
}

async function mountPublicRooms(root) {
    const section = root.querySelector("[data-public-rooms]");
    if (!section) {
        return;
    }
    const [{ createPublicRooms }, connection] = await Promise.all([import("./lobby/public-rooms.js"), createEntryConnection(root)]);
    createPublicRooms({ section, connection, roomUrl: roomUrlOf(root) }).start();
}

function takeBotChoice() {
    let stored = "";
    remember((storage) => {
        stored = storage.getItem(BOT_CHOICE_KEY) || "";
        storage.removeItem(BOT_CHOICE_KEY);
    });
    return new URLSearchParams(window.location.search).get("opponent") === "bot" || stored === "bot" ? "bot" : "";
}

async function mountSetupScreen(root) {
    bindPressFeedback(root, "button, a[data-press]");
    const { mountSetup } = await import("./lobby/setup.js");
    mountSetup({ root, config: window.__GAME_ONLINE__, preferred: takeBotChoice() });
}

const entry = document.querySelector("[data-online-entry]");
const setup = document.querySelector("[data-online-setup]");

if (setup) {
    mountSetupScreen(setup);
}

if (entry) {
    bindPressFeedback(entry, "button, a[data-press]");
    entry.querySelector("[data-create]").addEventListener("click", () => remember((storage) => storage.removeItem(BOT_CHOICE_KEY)));
    entry.querySelector("[data-create-bot]").addEventListener("click", () => remember((storage) => storage.setItem(BOT_CHOICE_KEY, "bot")));
    mountCodeForm(entry);
    mountOpenRoom(entry);
    mountScanner(entry);
    mountPublicRooms(entry);
}
