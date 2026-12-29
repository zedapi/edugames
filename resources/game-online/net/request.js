export const REQUEST_TIMEOUT_MS = 8000;

function defaultSchedule(callback, ms) {
    const id = setTimeout(callback, ms);
    return () => clearTimeout(id);
}

function refused(code) {
    return { ok: false, error_code: code, params: {} };
}

function normalise(answer) {
    if (answer?.ok) {
        return answer;
    }
    if (!answer || typeof answer !== "object") {
        return refused("server_error");
    }
    return {
        ...answer,
        ok: false,
        error_code: String(answer.error_code || ""),
        params: answer.params || {},
    };
}

export function createRequester({ socket: currentSocket, schedule = defaultSchedule }) {
    const pending = new Set();

    function request(event, payload = {}, { timeoutMs = REQUEST_TIMEOUT_MS } = {}) {
        const socket = currentSocket();
        if (!socket || !socket.connected) {
            return Promise.resolve(refused("offline"));
        }
        return new Promise((resolve) => {
            let cancel = null;
            const settle = (answer) => {
                if (!pending.delete(settle)) {
                    return;
                }
                cancel?.();
                resolve(answer);
            };
            pending.add(settle);
            cancel = schedule(() => settle(refused("timeout")), timeoutMs);
            socket.emit(event, payload, (answer) => settle(normalise(answer)));
        });
    }

    function cancelAll(code = "offline") {
        [...pending].forEach((settle) => settle(refused(code)));
    }

    return { request, cancelAll };
}
