import { test } from "node:test";
import assert from "node:assert/strict";
import { createSound, musicPlays, SETTINGS_KEY } from "../../../resources/game-online/room/sound.js";
import { initialState, reduce } from "../../../resources/game-online/room/state.js";
import { createStorage } from "./fakes.mjs";

const tracks = [
    { id: "classic", src: "/m/audio.mp3" },
    { id: "dynamic", src: "/m/audio-1.mp3" },
];

function setup({ stored, refuse = false, storage = createStorage() } = {}) {
    if (stored) {
        storage.setItem(SETTINGS_KEY, JSON.stringify(stored));
    }
    const made = [];
    const page = {
        hidden: false,
        addEventListener: (type, listener) => (page.listener = listener),
        removeEventListener: () => (page.listener = null),
    };
    const box = { refuse };
    const createAudio = (src) => {
        const clip = {
            src,
            paused: true,
            plays: 0,
            play() {
                clip.plays += 1;
                if (box.refuse) {
                    return Promise.reject(Object.assign(new Error("no"), { name: "NotAllowedError" }));
                }
                clip.paused = false;
                return Promise.resolve();
            },
            pause() {
                clip.paused = true;
            },
        };
        made.push(clip);
        return clip;
    };
    const sound = createSound({ baseUrl: "/s/", tracks, storage, createAudio, page });
    const told = [];
    sound.onChange((state) => told.push(state));
    const settings = () => JSON.parse(storage.getItem(SETTINGS_KEY));
    return { sound, made, page, told, box, settings };
}

const flush = () => new Promise((resolve) => setImmediate(resolve));

test("C-06: nothing is made before a sound is due, one element per effect with today's files and levels", () => {
    const view = setup();
    view.sound.unlock();
    assert.equal(view.made.length, 0);
    for (const kind of ["join", "right", "wrong", "win", "lose", "start", "right", "nothing"]) {
        view.sound.play(kind);
    }
    assert.deepEqual(view.made.map((clip) => [clip.src, clip.volume, clip.preload]), [
        ["/s/join.mp3", 0.7, "none"],
        ["/s/puntos.mp3", 0.65, "none"],
        ["/s/fallo.mp3", 0.65, "none"],
        ["/s/winner.mp3", 0.72, "none"],
        ["/s/game_over.mp3", 0.72, "none"],
        ["/s/intro.mp3", 0.6, "none"],
    ]);
    assert.equal(view.made[1].plays, 2);
});

test("a pause stops the music of a player, not the music on air", () => {
    const playing = (onAir) => ["waiting", "ready", "active", "paused", "active", "finished"].map((status) => musicPlays({ status }, onAir));
    assert.deepEqual(playing(false), [false, false, true, false, true, false]);
    assert.deepEqual(playing(true), [false, false, true, true, true, false]);
});

test("CR-05: a room that was left by this page is silent, and the music returns with the seat", () => {
    const state = { code: "627248", status: "active", phase: "play", players: {} };
    const after = (from, type, payload = {}) => reduce(from, { type, payload, at: 1 });
    const plays = after(after(initialState({ mySide: "host" }), "connection", { status: "online" }), "room:state", state);
    const replaced = after(plays, "seat:replaced");

    assert.equal(musicPlays(plays), true);
    assert.deepEqual([replaced, after(plays, "room:closed", { code: "server_restart" }), after(plays, "connection", { status: "session_ended" }), after(plays, "connection", { status: "updating" })].map((next) => [next.status, musicPlays(next)]), Array(4).fill(["active", false]));
    assert.equal(musicPlays(after(replaced, "room:return", { ok: true, youSide: "host", code: "627248", state })), true);
    assert.equal(musicPlays(after(replaced, "room:return", { ok: true, youSide: "host", code: "627248", state: { ...state, status: "paused", phase: null } })), false);
});

test("the opening sound waits for the first press", () => {
    const view = setup();
    view.sound.play("start");
    assert.equal(view.made.length, 0);
});

test("the stored choice of the present release is read and written in the same form", () => {
    const view = setup({ stored: { volumePercent: 30, isMuted: true, selectedMusicTrackId: "dynamic", zoomPercent: 90 } });
    assert.deepEqual(view.sound.state(), { music: 30, effects: 100, muted: true, track: "dynamic", level: 0, tracks, blocked: false });
    view.sound.set({ music: 40 });
    assert.deepEqual(view.settings(), {
        volumePercent: 40,
        isMuted: false,
        selectedMusicTrackId: "dynamic",
        zoomPercent: 90,
        effectsPercent: 100,
    });
    view.sound.set({ effects: 50, track: "unknown" });
    assert.deepEqual([view.settings().effectsPercent, view.settings().selectedMusicTrackId], [50, "classic"]);
    view.sound.play("right");
    assert.equal(view.made.at(-1).volume, 0.325);
    assert.equal(view.told.length, 2);
});

test("unreadable and blocked storage give the defaults", () => {
    const broken = createStorage();
    broken.setItem(SETTINGS_KEY, "{");
    const fail = () => {
        throw new Error("blocked");
    };
    for (const storage of [broken, { getItem: fail, setItem: fail }, null]) {
        const sound = createSound({ baseUrl: "/s", tracks, storage, createAudio: () => ({}), page: null });
        const { music, effects, muted, track } = sound.state();
        assert.deepEqual([music, effects, muted, track], [50, 100, false, "classic"]);
        sound.set({ music: 20 });
        assert.equal(sound.state().music, 20);
    }
});

test("music is loaded only after a press, in a match, when it is on, and pauses while the page is hidden", () => {
    const view = setup();
    view.sound.match(true);
    assert.equal(view.made.length, 0);
    view.sound.unlock();
    const [music] = view.made;
    assert.deepEqual([music.src, music.loop, music.preload, music.volume, music.paused], ["/m/audio.mp3", true, "none", 0.5, false]);
    view.page.hidden = true;
    view.page.listener();
    assert.equal(music.paused, true);
    view.page.hidden = false;
    view.page.listener();
    assert.equal(music.paused, false);
    view.sound.set({ track: "dynamic" });
    assert.equal(music.src, "/m/audio-1.mp3");
    view.sound.set({ muted: true });
    assert.equal(music.paused, true);
    view.sound.set({ muted: false });
    view.sound.match(false);
    assert.equal(music.paused, true);
    assert.equal(view.made.length, 1);
});

test("mute silences effects and music", () => {
    const view = setup();
    view.sound.unlock();
    view.sound.match(true);
    view.sound.play("win");
    view.sound.set({ muted: true });
    assert.deepEqual(view.made.map((clip) => clip.paused), [true, true]);
    view.sound.play("right");
    view.sound.play("win");
    assert.deepEqual(view.made.map((clip) => clip.plays), [1, 1]);
    assert.deepEqual([view.sound.state().muted, view.sound.state().level], [true, 0]);
    view.sound.set({ muted: false });
    view.sound.play("right");
    assert.equal(view.made.at(-1).src, "/s/puntos.mp3");
});

test("music at 0 leaves the effects, and does not mute", () => {
    const view = setup();
    view.sound.unlock();
    view.sound.match(true);
    view.sound.set({ music: 0 });
    view.sound.play("right");
    assert.deepEqual([view.sound.state().muted, view.settings().isMuted, view.made.at(-1).plays], [false, false, 1]);
    view.sound.set({ muted: true });
    view.sound.set({ music: 0 });
    assert.equal(view.sound.state().muted, true);
    const again = setup({ stored: view.settings() });
    assert.deepEqual([again.sound.state().muted, again.sound.state().music], [true, 0]);
});

test("an old stored object muted at 0 % is music 0, not muted", () => {
    const view = setup({ stored: { volumePercent: 0, isMuted: true } });
    assert.deepEqual([view.sound.state().muted, view.sound.state().music], [false, 0]);
    view.sound.play("right");
    assert.equal(view.made.length, 1);
    assert.equal(setup({ stored: { volumePercent: 30, isMuted: true } }).sound.state().muted, true);
});

test("U-26: a refused sound after a press is told once", async () => {
    const view = setup({ refuse: true });
    view.sound.play("join");
    await flush();
    assert.equal(view.told.length, 0);
    view.sound.unlock();
    view.sound.play("join");
    view.sound.play("right");
    await flush();
    assert.deepEqual(view.told.map((state) => state.blocked), [true]);
    view.box.refuse = false;
    view.sound.play("right");
    await flush();
    assert.deepEqual(view.told.map((state) => state.blocked), [true, false]);
});

test("destroy stops everything", () => {
    const view = setup();
    view.sound.unlock();
    view.sound.match(true);
    view.sound.play("win");
    view.sound.destroy();
    assert.deepEqual(view.made.map((clip) => clip.paused), [true, true]);
    assert.equal(view.page.listener, null);
});
