import "./arena/arena.css";
import "./css/lobby.css";
import { createOpenRoom } from "./open-room.js";
import { bindHoldGuard } from "../js/lib/hold-guard.js";
import { bindPressFeedback } from "../js/lib/press-feedback.js";
import { loadModule } from "./net/load-module.js";
import { CODE_PATTERN, storageOf } from "./shared.js";

const BOT_CHOICE_KEY = "edugames:online-tug:opponent";
const STARTED = ["active", "paused"];
const NOT_HELD = ["room_not_found", "room_finished", "room_full", "match_in_progress", "kicked"];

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

async function closeHeldRoom(connection, code) {
    const found = await connection.request("room:resolve", { code });
    if (!found.ok) {
        return NOT_HELD.includes(found.error_code) ? "closed" : "failed";
    }
    if (!found.ownSeat || found.status === "finished") {
        return "closed";
    }
    if (STARTED.includes(found.status)) {
        return "running";
    }
    const back = await connection.request("room:return", { code });
    if (!back.ok) {
        return "failed";
    }
    if (STARTED.includes(back.state?.status)) {
        return "running";
    }
    const left = await connection.request("room:leave", {});
    return left.ok || left.error_code === "not_in_room" ? "closed" : "failed";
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
    const running = line.querySelector("[data-open-running]");
    const back = line.querySelector("[data-open-return]");
    const heading = root.querySelector("h1");
    line.querySelector("[data-open-code]").textContent = `${held.code.slice(0, 3)} ${held.code.slice(3)}`;
    back.href = roomUrlOf(root)(held.code);
    line.hidden = false;

    close.addEventListener("click", async () => {
        close.disabled = true;
        error.hidden = true;
        const connection = await createEntryConnection(root);
        const connected = await connection.connect();
        const outcome = connected.ok ? await closeHeldRoom(connection, held.code) : "failed";
        connection.disconnect();
        const adrift = [document.body, close].includes(document.activeElement);
        let next = close;
        if (outcome === "running") {
            close.hidden = true;
            running.hidden = false;
            running.textContent = running.dataset.message;
            next = back;
        } else if (outcome === "closed") {
            openRoom.clear(held.code);
            line.hidden = true;
            heading.tabIndex = -1;
            next = heading;
        } else {
            close.disabled = false;
            error.hidden = false;
        }
        if (adrift) {
            next.focus({ preventScroll: true });
        }
    });
}

function mountScanner(root) {
    const button = root.querySelector("[data-scan-open]");
    const error = root.querySelector("[data-code-error]");
    const dialog = document.querySelector("[data-scan]");
    const failed = dialog.querySelector('[data-scan-state="failed"]').textContent;
    let scanner = null;

    async function prepare() {
        const { addressFromScan, createScanner } = await loadModule(() => import("./lobby/scan.js"));
        return createScanner({
            dialog,
            onText: (text) => {
                const address = addressFromScan(text, { origin: window.location.origin, roomUrl: roomUrlOf(root) });
                if (address) {
                    window.location.assign(address);
                }
                return !!address;
            },
        });
    }

    button.hidden = false;
    button.addEventListener("click", async () => {
        if (error.textContent === failed) {
            error.hidden = true;
        }
        scanner ??= prepare();
        try {
            (await scanner).start();
        } catch (_) {
            scanner = null;
            error.textContent = failed;
            error.hidden = false;
        }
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

if (setup || entry) {
    bindHoldGuard(document);
}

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
