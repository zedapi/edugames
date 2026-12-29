export function createTimers(start = 0) {
    let time = start;
    let tasks = [];
    let order = 0;
    const flush = () => new Promise((resolve) => setImmediate(resolve));
    return {
        now: () => time,
        schedule(callback, ms) {
            const task = { at: time + ms, callback, order: (order += 1), ms };
            tasks.push(task);
            return () => {
                tasks = tasks.filter((other) => other !== task);
            };
        },
        waits: () => tasks.map((task) => task.at - time).sort((a, b) => a - b),
        async advance(ms) {
            const end = time + ms;
            await flush();
            for (;;) {
                const [next] = tasks.filter((task) => task.at <= end).sort((a, b) => a.at - b.at || a.order - b.order);
                if (!next) {
                    break;
                }
                tasks = tasks.filter((task) => task !== next);
                time = next.at;
                next.callback();
                await flush();
            }
            time = end;
        },
        flush,
    };
}

export function createFakeServer({ proto = 2 } = {}) {
    const server = {
        proto,
        expiresAt: 0,
        sockets: [],
        log: [],
        auths: [],
        answers: {
            "room:sync": () => ({ ok: false, error_code: "not_in_room" }),
        },
        refuse: null,
        io(url, options) {
            const handlers = new Map();
            const managerHandlers = new Map();
            let any = null;
            const socket = {
                url,
                options,
                connected: false,
                active: false,
                sendBuffer: [],
                io: {
                    on: (type, handler) => managerHandlers.set(type, handler),
                    reconnectAttempt: () => managerHandlers.get("reconnect_attempt")?.(),
                },
                on(type, handler) {
                    handlers.set(type, handler);
                },
                onAny(handler) {
                    any = handler;
                },
                connect() {
                    socket.active = true;
                    options.auth((auth) => {
                        server.auths.push(auth);
                        queueMicrotask(() => socket.open());
                    });
                },
                open() {
                    if (server.refuse) {
                        socket.active = server.refuse.active;
                        handlers.get("connect_error")?.(new Error(server.refuse.message));
                        return;
                    }
                    socket.connected = true;
                    handlers.get("connect")?.();
                    socket.receive("session:ready", { expiresAt: server.expiresAt, ...(server.proto ? { proto: server.proto } : {}) });
                },
                disconnect() {
                    socket.active = false;
                    if (socket.connected) {
                        socket.connected = false;
                        handlers.get("disconnect")?.("io client disconnect");
                    }
                },
                drop(reason = "transport close") {
                    socket.connected = false;
                    socket.active = reason !== "io server disconnect";
                    handlers.get("disconnect")?.(reason);
                },
                receive(type, ...args) {
                    any?.(type, ...args);
                    handlers.get(type)?.(...args);
                },
                emit(type, payload, ack) {
                    server.log.push([type, payload]);
                    const answer = server.answers[type]?.(payload);
                    if (answer !== undefined) {
                        queueMicrotask(() => ack(answer));
                    }
                },
            };
            server.sockets.push(socket);
            return socket;
        },
        socket: () => server.sockets.at(-1),
        sent: () => server.log.map(([type]) => type),
    };
    return server;
}

export function createStorage() {
    const items = new Map();
    return {
        getItem: (key) => (items.has(key) ? items.get(key) : null),
        setItem: (key, value) => items.set(key, String(value)),
        removeItem: (key) => items.delete(key),
    };
}
