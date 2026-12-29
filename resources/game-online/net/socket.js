import { createServerClock } from "./clock.js";
import { createRequester, REQUEST_TIMEOUT_MS } from "./request.js";

export const PROTOCOL = 2;
export const UPDATE_MARK_KEY = "online_game_updated";

const TOKEN_RETRY_MS = [1000, 3000, 9000, 27000];
const REFUSED_RENEWALS = 3;
const UPDATE_RETRY_MS = 5000;
const UPDATE_RETRIES = 3;
const ROTATION_LEAD_MS = 60000;
const ROTATION_MIN_MS = 5000;
const ROTATION_RETRY_MS = 20000;
const ROTATION_RETRIES = 5;
const RECONNECT_PAUSE_MS = 350;
const SYNC_RETRY_MS = 1000;
const FORCED_GAP_MS = 1000;

function defaultSchedule(callback, ms) {
    const id = setTimeout(callback, ms);
    return () => clearTimeout(id);
}

function defaultRequestId() {
    return (
        globalThis.crypto?.randomUUID?.() ??
        `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`
    );
}

function refused(code) {
    return { ok: false, error_code: code, params: {} };
}

export function createConnection({
    url,
    path = "/socket.io",
    token = "",
    tokenRefreshUrl,
    csrfToken = "",
    roomCode = () => "",
    loadIo = () => import("socket.io-client").then((module) => module.io),
    fetch: fetcher = (...args) => globalThis.fetch(...args),
    schedule = defaultSchedule,
    now = () => Date.now(),
    random = Math.random,
    createId = defaultRequestId,
    onlineTarget = null,
    storage = null,
    goToEntry = null,
}) {
    let status = "idle";
    let socket = null;
    let opening = false;
    let attempting = false;
    let forcedAt = -Infinity;
    let wanted = false;
    let standing = false;
    let stood = false;
    let updating = false;
    let session = null;
    let currentToken = String(token || "");
    let epoch = 0;
    let link = 0;
    let refusals = 0;
    let serverDrops = 0;
    let transportRefusals = 0;
    let updateMisses = 0;
    let rotationFailures = 0;
    let renewal = null;
    let wakeRenewal = null;
    let openCreate = null;
    let cancelRetry = null;
    let cancelRotation = null;
    let tokenEndsAt = 0;
    const waiters = new Set();
    const statusListeners = new Set();
    const eventListeners = new Set();
    const namedListeners = new Map();

    const requester = createRequester({ socket: () => socket, schedule });
    const request = (event, payload, options) =>
        standing ? requester.request(event, payload, options) : Promise.resolve(refused("offline"));
    const clock = createServerClock({ request, now, schedule });

    function setStatus(next) {
        if (status === next) {
            return;
        }
        status = next;
        statusListeners.forEach((listener) => listener(next));
    }

    function emit(type, payload) {
        eventListeners.forEach((listener) => listener(type, payload));
        namedListeners.get(type)?.forEach((listener) => listener(payload));
    }

    function settleWaiters(answer) {
        [...waiters].forEach((settle) => settle(answer));
    }

    function retryLater(callback, ms) {
        cancelRetry?.();
        cancelRetry = schedule(() => {
            cancelRetry = null;
            callback();
        }, ms);
    }

    function clearTimers() {
        cancelRetry?.();
        cancelRetry = null;
        cancelRotation?.();
        cancelRotation = null;
    }

    function lose() {
        standing = false;
        link += 1;
        if (socket?.sendBuffer) {
            socket.sendBuffer.length = 0;
        }
        requester.cancelAll("offline");
        clock.stop();
        cancelRotation?.();
        cancelRotation = null;
    }

    function close() {
        attempting = false;
        socket?.disconnect();
    }

    function halt(nextStatus, answer) {
        wanted = false;
        epoch += 1;
        wakeRenewal?.();
        renewal = null;
        clearTimers();
        lose();
        close();
        setStatus(nextStatus);
        settleWaiters(answer);
    }

    async function fetchToken() {
        try {
            const response = await fetcher(tokenRefreshUrl, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-TOKEN": csrfToken,
                },
                body: new URLSearchParams({ _token: csrfToken }).toString(),
            });
            if (response.status === 401 || response.status === 419) {
                return { ended: true };
            }
            const data = await response.json();
            return data?.ok && data.token ? { token: String(data.token) } : {};
        } catch (_) {
            return {};
        }
    }

    function pauseRenewal(ms) {
        return new Promise((resolve) => {
            const done = () => {
                wakeRenewal = null;
                cancel();
                resolve();
            };
            const cancel = schedule(done, ms);
            wakeRenewal = done;
        });
    }

    function renewToken() {
        if (renewal) {
            return renewal;
        }
        const own = epoch;
        const run = (async () => {
            for (let attempt = 0; own === epoch; attempt += 1) {
                const result = await fetchToken();
                if (own !== epoch) {
                    break;
                }
                if (result.token) {
                    currentToken = result.token;
                    return true;
                }
                if (result.ended) {
                    halt("session_ended", refused("unauthorized"));
                    break;
                }
                await pauseRenewal(TOKEN_RETRY_MS[Math.min(attempt, TOKEN_RETRY_MS.length - 1)]);
            }
            return false;
        })();
        renewal = run;
        run.finally(() => {
            if (renewal === run) {
                renewal = null;
            }
        });
        return run;
    }

    function connectNow() {
        if (wanted && socket && !socket.connected) {
            attempting = true;
            socket.connect();
        }
    }

    function hurry() {
        if (!wanted || updating || attempting || socket?.connected || now() - forcedAt < FORCED_GAP_MS) {
            return;
        }
        if (wakeRenewal) {
            forcedAt = now();
            wakeRenewal();
            return;
        }
        if (renewal || opening) {
            return;
        }
        forcedAt = now();
        cancelRetry?.();
        cancelRetry = null;
        if (!socket) {
            open();
            return;
        }
        close();
        connectNow();
    }

    async function renewAndConnect(delay) {
        if (await renewToken()) {
            retryLater(connectNow, delay);
        }
    }

    function scheduleRotation(expiresAtSec) {
        cancelRotation?.();
        cancelRotation = null;
        tokenEndsAt = Number(expiresAtSec || 0);
        if (tokenEndsAt > 0) {
            rotateIn(Math.max(ROTATION_MIN_MS, tokenEndsAt * 1000 - clock.now() - ROTATION_LEAD_MS));
        }
    }

    function rotateIn(ms) {
        cancelRotation?.();
        cancelRotation = schedule(rotate, ms);
    }

    async function rotate() {
        cancelRotation = null;
        if (!standing) {
            rotateIn(ROTATION_MIN_MS);
            return;
        }
        const own = link;
        if (!(await renewToken()) || own !== link) {
            return;
        }
        const answer = await request("session:refresh", { token: currentToken });
        if (own !== link) {
            return;
        }
        if (answer.ok) {
            rotationFailures = 0;
            scheduleRotation(answer.expiresAt);
            return;
        }
        rotationFailures += 1;
        if (rotationFailures <= ROTATION_RETRIES) {
            rotateIn(ROTATION_RETRY_MS);
        }
    }

    function leaveForEntryOnce() {
        try {
            if (!goToEntry || !storage || storage.getItem(UPDATE_MARK_KEY)) {
                return false;
            }
            storage.setItem(UPDATE_MARK_KEY, "1");
        } catch (_) {
            return false;
        }
        goToEntry();
        return true;
    }

    function forgetDeparture() {
        try {
            storage?.removeItem(UPDATE_MARK_KEY);
        } catch (_) {
            return false;
        }
        return true;
    }

    function meetOldServer() {
        updating = true;
        lose();
        close();
        setStatus("updating");
        updateMisses += 1;
        if (updateMisses > UPDATE_RETRIES && leaveForEntryOnce()) {
            return;
        }
        retryLater(connectNow, UPDATE_RETRY_MS);
    }

    async function sync(own) {
        const answer = await requester.request("room:sync", {});
        if (own !== link || updating) {
            return;
        }
        if (!answer.ok && (answer.error_code === "timeout" || answer.error_code === "rate_limited")) {
            retryLater(() => sync(own), SYNC_RETRY_MS);
            return;
        }
        if (!answer.ok && answer.error_code === "offline") {
            return;
        }
        standing = true;
        stood = true;
        refusals = 0;
        serverDrops = 0;
        transportRefusals = 0;
        emit("room:sync", answer);
        setStatus("online");
        clock.start(() => scheduleRotation(tokenEndsAt));
        settleWaiters({ ok: true, sync: answer });
    }

    function attach() {
        socket.io?.on("reconnect_attempt", () => {
            attempting = true;
        });
        socket.on("connect", () => {
            attempting = false;
            link += 1;
            sync(link);
        });
        socket.on("session:ready", (payload) => {
            if (payload?.proto !== PROTOCOL) {
                meetOldServer();
                return;
            }
            updating = false;
            updateMisses = 0;
            forgetDeparture();
            session = payload;
            rotationFailures = 0;
            scheduleRotation(payload.expiresAt);
            emit("session:ready", payload);
        });
        socket.on("seat:replaced", (payload) => {
            halt("replaced", refused("replaced"));
            emit("seat:replaced", payload || {});
        });
        socket.on("room:alive", (...args) => {
            const acknowledge = args.at(-1);
            if (typeof acknowledge === "function") {
                acknowledge({ ok: true });
            }
        });
        socket.onAny((type, payload) => {
            if (!updating && !["session:ready", "seat:replaced", "room:alive"].includes(type)) {
                emit(type, payload);
            }
        });
        socket.on("disconnect", (reason) => {
            attempting = false;
            lose();
            if (!wanted || updating) {
                return;
            }
            setStatus("reconnecting");
            if (reason === "io server disconnect") {
                const delay = Math.min(60000, RECONNECT_PAUSE_MS * 2 ** serverDrops);
                serverDrops += 1;
                renewAndConnect(delay);
            }
        });
        socket.on("connect_error", (error) => {
            attempting = false;
            lose();
            if (!wanted) {
                return;
            }
            if (!updating) {
                setStatus(stood ? "reconnecting" : "connecting");
            }
            if (String(error?.message || "").toLowerCase().includes("unauthorized")) {
                if (refusals >= REFUSED_RENEWALS) {
                    halt("session_ended", refused("unauthorized"));
                    return;
                }
                refusals += 1;
                renewAndConnect(RECONNECT_PAUSE_MS);
                return;
            }
            if (!socket.active) {
                const delay = Math.min(60000, 5000 * 2 ** transportRefusals);
                transportRefusals += 1;
                retryLater(connectNow, delay * (1 + random()));
            }
        });
    }

    async function open() {
        if (socket) {
            connectNow();
            return;
        }
        if (opening) {
            return;
        }
        opening = true;
        setStatus("connecting");
        let io;
        try {
            io = await loadIo();
        } catch (_) {
            opening = false;
            if (wanted) {
                retryLater(open, UPDATE_RETRY_MS);
            }
            return;
        }
        opening = false;
        if (!wanted) {
            return;
        }
        socket = io(url, {
            path,
            transports: ["polling", "websocket"],
            upgrade: true,
            rememberUpgrade: true,
            withCredentials: true,
            timeout: 15000,
            autoConnect: false,
            reconnection: true,
            reconnectionAttempts: Infinity,
            reconnectionDelay: 900,
            reconnectionDelayMax: 6000,
            randomizationFactor: 0.4,
            tryAllTransports: true,
            auth: (send) => send({ token: currentToken, roomCode: String(roomCode() || ""), proto: PROTOCOL }),
        });
        attach();
        connectNow();
    }

    function connect() {
        if (status === "session_ended") {
            return Promise.resolve(refused("unauthorized"));
        }
        if (status === "replaced") {
            return Promise.resolve(refused("replaced"));
        }
        if (standing) {
            return Promise.resolve({ ok: true });
        }
        const started = wanted;
        wanted = true;
        const answer = new Promise((resolve) => {
            let cancel = null;
            const settle = (result) => {
                if (!waiters.delete(settle)) {
                    return;
                }
                cancel?.();
                resolve(result);
            };
            waiters.add(settle);
            cancel = schedule(() => settle(refused("offline")), REQUEST_TIMEOUT_MS);
        });
        if (!started) {
            if (status === "idle") {
                setStatus("connecting");
            }
            open();
        } else {
            hurry();
        }
        return answer;
    }

    async function createRoom(payload) {
        const press = JSON.stringify(payload);
        if (openCreate?.press !== press) {
            openCreate = { press, requestId: createId() };
        }
        const { requestId } = openCreate;
        const answer = await request("room:create", { ...payload, requestId });
        const unknown = !answer.ok && ["timeout", "offline"].includes(answer.error_code);
        if (!unknown && openCreate?.requestId === requestId) {
            openCreate = null;
        }
        return answer;
    }

    async function takeBack() {
        const code = String(roomCode() || "");
        const wasReplaced = status === "replaced";
        if (wasReplaced) {
            status = "idle";
        }
        const connected = await connect();
        const answer = connected.ok ? await request("room:return", { code }) : connected;
        if (!answer.ok && wasReplaced && status !== "session_ended") {
            halt("replaced", answer);
        }
        emit("room:return", answer);
        return answer;
    }

    onlineTarget?.addEventListener("online", hurry);

    const subscribe = (set, listener) => {
        set.add(listener);
        return () => set.delete(listener);
    };

    return {
        clock,
        connect,
        disconnect: () => halt("idle", refused("offline")),
        request,
        createRoom,
        takeBack,
        status: () => status,
        session: () => session,
        onStatus: (listener) => subscribe(statusListeners, listener),
        onEvent: (listener) => subscribe(eventListeners, listener),
        on: (type, listener) => {
            if (!namedListeners.has(type)) {
                namedListeners.set(type, new Set());
            }
            return subscribe(namedListeners.get(type), listener);
        },
    };
}
