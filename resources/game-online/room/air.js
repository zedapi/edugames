import "../broadcast.css";
import { createBroadcast } from "../broadcast.js";
import { fitBroadcastQuestion } from "../broadcast-fit.js";
import { createRoomReader } from "./broadcast-room.js";

const PASSED_ON = ["game:question:spectator", "game:answer:spectator", "game:tick", "game:ended"];
const REFUSED = { ok: false, error_code: "offline", params: {} };

function createMusic(track) {
    const player = new Audio(track?.src || "");
    player.loop = true;
    player.preload = "auto";
    const settings = { music: 0, effects: 0, muted: true, track: track?.id || "", level: 0, tracks: [], blocked: false };

    return {
        setLevel(percent) {
            player.volume = percent / 100;
        },
        sound: {
            play() {},
            set() {},
            unlock() {},
            state: () => settings,
            onChange: () => () => {},
            match(active) {
                if (active) {
                    player.play().catch(() => {});
                } else {
                    player.pause();
                }
            },
            destroy: () => player.pause(),
        },
    };
}

export function createAir({ order, config, root }) {
    const listeners = new Set();
    const read = createRoomReader();
    const music = createMusic(config.musicTracks?.[0]);
    const bar = root.querySelector('[data-part="bar"]');
    const brand = root.querySelector(".game-play-topbar__logo--light").cloneNode(true);
    let socket = null;
    let offset = 0;

    brand.className = "live-brand";
    bar.append(brand);
    const broadcast = createBroadcast({
        caption: order.caption,
        topbar: bar,
        soundBaseUrl: config.soundBaseUrl,
        soundOrder: order.sound,
        setMusic: music.setLevel,
    });
    const now = () => Date.now() + offset;
    const tell = (type, payload) => listeners.forEach((listener) => listener(type, payload));

    function close(reason) {
        broadcast.close(reason);
        music.sound.destroy();
        socket?.disconnect();
    }

    function show(room) {
        if (!room) {
            return;
        }
        if (room.serverNow) {
            offset = room.serverNow - Date.now();
        }
        broadcast.applyState(room, room.winner);
        read(room).forEach(([type, payload]) => tell(type, payload));
    }

    async function connect() {
        if (config.bootError || !config.socketUrl) {
            close("lost");
            return { ok: true };
        }
        const { io } = await import("socket.io-client").catch(() => ({}));
        if (!io) {
            close("lost");
            return { ok: true };
        }
        socket = io(`${config.socketUrl.replace(/\/+$/, "")}/live-broadcast`, {
            path: config.socketPath || "/socket.io",
            transports: ["websocket"],
            reconnection: false,
            autoConnect: false,
            auth: { ticket: order.ticket },
        });
        order.ticket = "";
        socket.on("room:state", show);
        PASSED_ON.forEach((type) =>
            socket.on(type, (payload) => {
                if (type === "game:answer:spectator") {
                    broadcast.answered(payload || {});
                } else if (type === "game:ended") {
                    broadcast.endMatch(payload?.winner);
                }
                tell(type, payload || {});
            }),
        );
        socket.on("live:beat", broadcast.beat);
        socket.on("live:closed", (payload) => close(payload?.reason));
        ["disconnect", "connect_error"].forEach((event) => socket.on(event, () => close("lost")));
        socket.connect();
        return { ok: true };
    }

    return {
        sound: music.sound,
        fit: fitBroadcastQuestion,
        connection: {
            clock: {
                now,
                remaining: (at) => (at ? Math.max(0, at - now()) : 0),
                toDevice: (at) => (at ? Math.round(at - offset) : null),
            },
            status: () => "online",
            onEvent: (listener) => listeners.add(listener),
            onStatus: (listener) => listener("online"),
            on() {},
            request: async (event) => (event === "room:watch:join" ? { ok: true, youSide: "spectator" } : REFUSED),
            connect,
            disconnect: () => socket?.disconnect(),
        },
    };
}
