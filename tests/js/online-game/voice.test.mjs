import { test } from "node:test";
import assert from "node:assert/strict";
import { createVoice } from "../../../resources/game-online/room/voice.js";

const flush = () => new Promise((resolve) => setImmediate(resolve));

function room(over = {}, host = {}, guest = {}) {
    return {
        connection: "online",
        status: "active",
        voiceAllowed: true,
        replaced: false,
        closed: null,
        players: {
            host: { connected: true, voiceEnabled: false, ...host },
            guest: { connected: true, voiceEnabled: false, ...guest },
        },
        ...over,
    };
}

function setup({ side = "host", answer = () => ({ ok: true }), microphone, devices } = {}) {
    const log = [];
    const peers = [];
    const track = { stopped: false, stop() { this.stopped = true; } };
    const audio = { srcObject: null, played: 0, play() { this.played += 1; return Promise.resolve(); }, pause() {} };
    const connection = {
        async request(event, payload) {
            log.push(event === "voice:toggle" ? `toggle:${payload.enabled}` : `signal:${payload.data.description?.type || "candidate"}`);
            return answer(event, payload);
        },
    };
    const createPeer = (config) => {
        const peer = {
            config,
            closed: false,
            tracks: [],
            candidates: [],
            signalingState: "stable",
            connectionState: "new",
            addTrack: (added) => peer.tracks.push(added),
            createOffer: async () => ({ type: "offer", sdp: "o" }),
            createAnswer: async () => ({ type: "answer", sdp: "a" }),
            setLocalDescription: async () => {},
            setRemoteDescription: async (description) => (peer.remote = description),
            addIceCandidate: async (candidate) => peer.candidates.push(candidate),
            close: () => (peer.closed = true),
            to(state) {
                peer.connectionState = state;
                peer.onconnectionstatechange?.();
            },
        };
        peers.push(peer);
        return peer;
    };
    const mediaDevices = devices === undefined ? {
        getUserMedia: async (constraints) => {
            log.push("microphone");
            assert.equal(constraints.video, false);
            if (microphone) {
                await microphone();
            }
            return { getTracks: () => [track] };
        },
    } : devices;
    const changes = [];
    const voice = createVoice({ connection, mySide: side, mediaDevices, createPeer, audioElement: audio, onChange: (state) => changes.push(state) });
    return { voice, log, peers, track, audio, changes };
}

async function switchedOn(options, over) {
    const view = setup(options);
    view.voice.roomChanged(room(over));
    await view.voice.toggle();
    await flush();
    return view;
}

test("O-581: voice is offered only when the server allows it to this player", async () => {
    for (const [side, over, allowed] of [["host", {}, true], ["host", { voiceAllowed: false }, false], ["", {}, false], ["host", { replaced: true }, false]]) {
        const view = setup({ side });
        view.voice.roomChanged(room(over));
        assert.equal(view.voice.state().allowed, allowed);
        await view.voice.toggle();
        assert.equal(view.log.includes("microphone"), allowed);
    }
});

test("the microphone is asked for after the server allowed voice", async () => {
    const view = await switchedOn();
    assert.deepEqual(view.log, ["toggle:false", "microphone", "toggle:true"]);
    assert.deepEqual([view.voice.state().enabled, view.voice.state().status], [true, "waiting"]);
    assert.equal(view.peers[0].tracks.length, 1);
    assert.equal(view.peers[0].config.iceServers.length, 2);
    assert.deepEqual(view.changes.map((state) => state.status), ["off", "busy", "waiting"]);
});

for (const [name, reply, error] of [
    ["a refusal", { ok: false, error_code: "voice_sign_in" }, "voice_sign_in"],
    ["no answer", { ok: false, error_code: "timeout" }, "timeout"],
]) {
    test(`the microphone is not asked for after ${name}`, async () => {
        const view = await switchedOn({ answer: () => reply });
        assert.deepEqual(view.log, ["toggle:false"]);
        assert.deepEqual([view.voice.state().status, view.voice.state().error, view.voice.state().enabled], ["failed", error, false]);
    });
}

test("a refused microphone and a browser without one are named", async () => {
    const view = await switchedOn({ devices: { getUserMedia: async () => Promise.reject(new Error("no")) } });
    assert.deepEqual([view.voice.state().status, view.voice.state().enabled], ["denied", false]);
    const none = await switchedOn({ devices: null });
    assert.equal(none.voice.state().status, "unsupported");
    assert.deepEqual(none.log, []);
});

test("CR-01: the switch pressed again before the permission comes leaves no live track, and voice can start anew", async () => {
    const grants = [];
    const view = setup({ microphone: () => new Promise((resolve) => grants.push(resolve)) });
    view.voice.roomChanged(room());
    const first = view.voice.toggle();
    await flush();
    assert.equal(view.voice.state().status, "busy");
    await view.voice.toggle();
    assert.equal(view.voice.state().status, "off");
    grants[0]();
    await first;
    assert.deepEqual([view.track.stopped, view.voice.state().enabled, view.peers.length], [true, false, 0]);

    view.track.stopped = false;
    const second = view.voice.toggle();
    await flush();
    grants[1]();
    await second;
    assert.deepEqual([view.track.stopped, view.voice.state().status], [false, "waiting"]);
    await view.voice.toggle();
    assert.equal(view.track.stopped, true);
});

for (const [name, over] of [["", {}], [" while the line is lost", { connection: "offline" }]]) {
    test(`SEC-16: a permission given after the end${name} leaves no live track, also in the rematch`, async () => {
        for (const later of [{ status: "finished" }, { status: "active" }]) {
            let grant;
            const view = setup({ microphone: () => new Promise((resolve) => (grant = resolve)) });
            view.voice.roomChanged(room());
            const asked = view.voice.toggle();
            await flush();
            assert.equal(view.voice.state().status, "busy");
            view.voice.roomChanged(room({ status: "finished", ...over }));
            assert.equal(view.voice.state().status, "off");
            view.voice.roomChanged(room(later));
            grant();
            await asked;
            assert.deepEqual([view.track.stopped, view.voice.state().enabled, view.peers.length, view.log.includes("toggle:true")], [true, false, 0, false]);
        }
    });
}

test("a seat that changes while the microphone is being granted turns it off again", async () => {
    let view;
    view = setup({ microphone: async () => view.voice.roomChanged(room({ voiceAllowed: false })) });
    view.voice.roomChanged(room());
    await view.voice.toggle();
    assert.deepEqual(view.log, ["toggle:false", "microphone"]);
    assert.equal(view.track.stopped, true);
    assert.equal(view.voice.state().enabled, false);
    assert.equal(view.peers.length, 0);
});

test("the host offers when the other one has voice, the guest answers", async () => {
    const host = await switchedOn();
    host.voice.roomChanged(room({}, { voiceEnabled: true }, { voiceEnabled: true }));
    await flush();
    assert.equal(host.log.at(-1), "signal:offer");
    host.peers[0].ontrack({ streams: ["far"] });
    assert.equal(host.voice.state().remote, false);
    host.peers[0].to("connected");
    assert.deepEqual([host.voice.state().status, host.voice.state().remote, host.audio.srcObject, host.audio.played], ["on", true, "far", 1]);

    const guest = await switchedOn({ side: "guest" });
    guest.voice.presence({ host: true, guest: true });
    await flush();
    assert.equal(guest.log.includes("signal:offer"), false);
    await guest.voice.signal({ data: { description: { type: "offer", sdp: "o" } } });
    await guest.voice.signal({ data: { candidate: { candidate: "c", sdpMid: "0", sdpMLineIndex: 0 } } });
    assert.equal(guest.log.at(-1), "signal:answer");
    assert.equal(guest.peers[0].candidates.length, 1);
});

test("the peer ends when the other one switches off, the microphone stays", async () => {
    const view = await switchedOn();
    view.voice.presence({ host: true, guest: false });
    assert.equal(view.peers[0].closed, true);
    assert.equal(view.track.stopped, false);
});

for (const [name, leave, told] of [
    ["leaving", (view) => view.voice.destroy(), true],
    ["the end of the match", (view) => view.voice.roomChanged(room({ status: "finished" })), true],
    ["a replaced seat", (view) => view.voice.roomChanged(room({ replaced: true })), false],
    ["a lost connection", (view) => view.voice.roomChanged(room({ connection: "reconnecting" })), false],
    ["a seat without an account", (view) => view.voice.roomChanged(room({ voiceAllowed: false })), false],
    ["the switch", (view) => view.voice.toggle(), true],
]) {
    test(`tracks and peer end on ${name}`, async () => {
        const view = await switchedOn();
        view.log.length = 0;
        leave(view);
        assert.deepEqual([view.track.stopped, view.peers[0].closed, view.voice.state().enabled], [true, true, false]);
        assert.deepEqual(view.log, told ? ["toggle:false"] : []);
    });
}

test("on the result screen voice can be switched on again", async () => {
    const view = await switchedOn();
    view.voice.roomChanged(room({ status: "finished" }));
    await view.voice.toggle();
    view.voice.roomChanged(room({ status: "finished" }));
    assert.equal(view.voice.state().enabled, true);
});

test("voice stays off when the seat has an account again", async () => {
    const view = await switchedOn();
    view.voice.roomChanged(room({ voiceAllowed: false }));
    view.voice.roomChanged(room());
    assert.deepEqual([view.voice.state().allowed, view.voice.state().enabled], [true, false]);
});

test("a server that forgot the voice of this seat is told again", async () => {
    const view = await switchedOn();
    view.log.length = 0;
    view.voice.roomChanged(room());
    assert.deepEqual(view.log, ["toggle:true"]);
});

test("a presence heard before voice is on is remembered", async () => {
    const view = setup();
    const state = room();
    view.voice.roomChanged(state);
    view.voice.presence({ host: false, guest: true });
    await view.voice.toggle();
    await flush();
    assert.equal(view.log.at(-1), "signal:offer");
});
