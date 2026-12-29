import assert from "node:assert/strict";
import { test } from "node:test";
import { createRoomReader } from "../../../resources/game-online/room/broadcast-room.js";

const room = (status, more = {}) => ({
    status,
    phase: status === "active" ? "play" : null,
    startsAt: null,
    players: { host: { name: "Anvar", connected: true }, guest: { name: "Malika", connected: true } },
    ...more,
});
const counting = (startsAt) => room("active", { phase: "countdown", startsAt });
const countdowns = (events) => events.filter(([type]) => type === "match:countdown").map(([, payload]) => payload);
const idOf = (events) => events[0][1].matchId;

test("tells each countdown once and why it runs", () => {
    const read = createRoomReader();
    read(room("ready"));
    assert.deepEqual(countdowns(read(counting(100))), [{ matchId: "live-1", startsAt: 100, why: "start" }]);
    assert.deepEqual(countdowns(read(counting(100))), []);
    read(room("active"));
    read(room("paused"));
    assert.equal(countdowns(read(counting(200)))[0].why, "resume");
    read(room("active"));
    read(room("finished"));
    assert.deepEqual(countdowns(read(counting(300))), [{ matchId: "live-2", startsAt: 300, why: "rematch" }]);
});

test("counts nothing down in the deciding question or outside a match", () => {
    const read = createRoomReader();
    assert.deepEqual(countdowns(read(room("active", { phase: "tiebreak", startsAt: 100 }))), []);
    assert.deepEqual(countdowns(read(room("waiting"))), []);
    assert.deepEqual(countdowns(read(room("finished"))), []);
});

test("names a new match only after an ended one", () => {
    const read = createRoomReader();
    const ids = ["ready", "active", "paused", "active", "finished", "finished", "ready", "active", "finished"].map((status) => idOf(read(room(status))));
    assert.deepEqual(ids, ["live-1", "live-1", "live-1", "live-1", "live-1", "live-1", "live-2", "live-2", "live-2"]);
});

test("takes a player for away only while the match is paused", () => {
    const read = createRoomReader();
    const players = { host: { name: "Anvar", connected: true }, guest: { name: "Malika", connected: false } };
    const away = (status) => Object.values(read(room(status, { players }))[0][1].players).map((player) => player.away);
    assert.deepEqual(away("active"), [false, false]);
    assert.deepEqual(away("paused"), [false, true]);
    assert.deepEqual(players, { host: { name: "Anvar", connected: true }, guest: { name: "Malika", connected: false } });
});
