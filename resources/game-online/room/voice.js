const ICE_SERVERS = [{ urls: "stun:stun.l.google.com:19302" }, { urls: "stun:stun1.l.google.com:19302" }];
const MICROPHONE = {
    audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
    video: false,
};

const defaultPeer = globalThis.RTCPeerConnection
    ? (config) => new globalThis.RTCPeerConnection(config)
    : null;

export function createVoice({
    connection,
    mySide,
    mediaDevices = globalThis.navigator?.mediaDevices,
    createPeer = defaultPeer,
    audioElement = null,
    onChange = () => {},
}) {
    const supported = !!mediaDevices?.getUserMedia && !!createPeer;
    let allowed = false;
    let enabled = false;
    let busy = false;
    let peerEnabled = false;
    let failure = "";
    let error = "";
    let peer = null;
    let stream = null;
    let remote = null;
    let described = false;
    let offering = false;
    let players = null;
    let matchStatus = "";
    let epoch = 0;
    let shown = "";

    const side = () => (typeof mySide === "function" ? mySide() : mySide);
    const playerSide = () => side() === "host" || side() === "guest";
    const otherSide = () => (side() === "host" ? "guest" : "host");

    function status() {
        if (!supported) {
            return "unsupported";
        }
        if (busy) {
            return "busy";
        }
        if (!enabled) {
            return failure || "off";
        }
        return peerEnabled ? "on" : "waiting";
    }

    const state = () => ({
        allowed,
        enabled,
        status: status(),
        remote: !!remote && peer?.connectionState === "connected",
        error,
    });

    function tell() {
        const next = JSON.stringify(state());
        if (next !== shown) {
            shown = next;
            onChange(state());
        }
    }

    function clearRemote() {
        remote = null;
        described = false;
        if (audioElement) {
            audioElement.pause?.();
            audioElement.srcObject = null;
        }
    }

    function stopPeer() {
        const held = peer;
        peer = null;
        offering = false;
        if (held) {
            held.onicecandidate = null;
            held.ontrack = null;
            held.onconnectionstatechange = null;
            held.close();
        }
        clearRemote();
    }

    const stopTracks = (target) => target?.getTracks().forEach((track) => track.stop());

    function stop(notify) {
        const held = enabled || busy;
        epoch += 1;
        enabled = false;
        busy = false;
        peerEnabled = false;
        players = null;
        stopPeer();
        stopTracks(stream);
        stream = null;
        if (notify && held) {
            connection.request("voice:toggle", { enabled: false });
        }
    }

    const sendSignal = (data) => connection.request("voice:signal", { data });

    function ensurePeer() {
        if (peer) {
            return peer;
        }
        const made = createPeer({ iceServers: ICE_SERVERS });
        made.onicecandidate = (event) => {
            if (!event?.candidate) {
                return;
            }
            sendSignal({
                candidate: {
                    candidate: String(event.candidate.candidate || ""),
                    sdpMid: String(event.candidate.sdpMid || ""),
                    sdpMLineIndex: Number(event.candidate.sdpMLineIndex || 0),
                },
            });
        };
        made.ontrack = (event) => {
            const incoming = event?.streams?.[0];
            if (!incoming) {
                return;
            }
            remote = incoming;
            if (audioElement) {
                audioElement.srcObject = incoming;
                audioElement.play?.()?.catch(() => {});
            }
            tell();
        };
        made.onconnectionstatechange = () => {
            if (peer !== made) {
                return;
            }
            if (["failed", "closed", "disconnected"].includes(made.connectionState)) {
                clearRemote();
            }
            tell();
        };
        peer = made;
        stream?.getTracks().forEach((track) => made.addTrack(track, stream));
        return made;
    }

    async function offer() {
        if (!enabled || !peerEnabled || side() !== "host") {
            return;
        }
        const own = ensurePeer();
        const linked = own.connectionState === "connecting" || own.connectionState === "connected";
        if (offering || own.signalingState !== "stable" || (linked && described)) {
            return;
        }
        offering = true;
        try {
            const description = await own.createOffer({ offerToReceiveAudio: true });
            await own.setLocalDescription(description);
            sendSignal({ description: { type: String(description.type || "offer"), sdp: String(description.sdp || "") } });
        } catch (_) {
            return;
        } finally {
            offering = false;
            tell();
        }
    }

    async function signal(payload) {
        const data = payload?.data;
        if (!data || !enabled || !playerSide()) {
            return;
        }
        const own = ensurePeer();
        try {
            if (data.description) {
                const type = String(data.description.type || "").toLowerCase();
                const sdp = String(data.description.sdp || "");
                if (!sdp || (type !== "offer" && type !== "answer")) {
                    return;
                }
                await own.setRemoteDescription({ type, sdp });
                described = true;
                if (type === "offer") {
                    const answer = await own.createAnswer();
                    await own.setLocalDescription(answer);
                    sendSignal({ description: { type: String(answer.type || "answer"), sdp: String(answer.sdp || "") } });
                }
            } else if (data.candidate?.candidate) {
                await own.addIceCandidate({
                    candidate: String(data.candidate.candidate),
                    sdpMid: String(data.candidate.sdpMid || ""),
                    sdpMLineIndex: Number(data.candidate.sdpMLineIndex || 0),
                });
            }
        } catch (_) {
            return;
        }
        tell();
    }

    function followPeer(next) {
        peerEnabled = next;
        if (!enabled) {
            return;
        }
        if (peerEnabled) {
            offer();
        } else {
            stopPeer();
        }
    }

    function presence(payload) {
        if (!payload || !playerSide()) {
            return;
        }
        followPeer(!!payload[otherSide()]);
        tell();
    }

    function roomChanged(room) {
        const self = room.players?.[side()];
        const gone = !!room.replaced || !!room.closed;
        const ended = room.status === "finished" && !!matchStatus && matchStatus !== "finished";
        const online = room.connection === "online";
        matchStatus = room.status || "";
        allowed = playerSide() && !!room.voiceAllowed && !gone;
        if (!allowed || !online || !self?.connected || ended) {
            stop(ended && online && !gone);
        } else if (room.players !== players) {
            players = room.players;
            const other = room.players[otherSide()];
            if (enabled && !self.voiceEnabled) {
                connection.request("voice:toggle", { enabled: true });
            }
            followPeer(!!(other?.connected && other.voiceEnabled));
        }
        tell();
    }

    function refuse(code) {
        failure = "failed";
        error = code || "";
    }

    async function enable() {
        if (busy || enabled || !supported || !allowed) {
            tell();
            return;
        }
        epoch += 1;
        const own = epoch;
        busy = true;
        failure = "";
        error = "";
        tell();
        try {
            const permission = await connection.request("voice:toggle", { enabled: false });
            if (own !== epoch) {
                return;
            }
            if (!permission.ok) {
                refuse(permission.error_code);
                return;
            }
            const granted = await mediaDevices.getUserMedia(MICROPHONE);
            if (own !== epoch) {
                stopTracks(granted);
                return;
            }
            stream = granted;
            ensurePeer();
            enabled = true;
            connection.request("voice:toggle", { enabled: true }).then((answer) => {
                if (answer.ok || own !== epoch) {
                    return;
                }
                stop(false);
                refuse(answer.error_code);
                tell();
            });
            offer();
        } catch (_) {
            if (own === epoch) {
                stop(false);
                failure = "denied";
            }
        } finally {
            if (own === epoch) {
                busy = false;
            }
            tell();
        }
    }

    function toggle() {
        if (busy) {
            return Promise.resolve();
        }
        if (enabled) {
            stop(true);
            tell();
            return Promise.resolve();
        }
        return enable();
    }

    return {
        state,
        toggle,
        presence,
        signal,
        roomChanged,
        destroy() {
            stop(true);
            allowed = false;
        },
    };
}
