"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const {
  LOBBY_TTL_MS,
  IDLE_LIMIT_MS,
  HARD_CAP_MS,
  EXPIRY_WARNING_MS,
  roomLifetimeDecision,
  lifetimeLimitMinutes,
  expiryWarningKey,
  sweepLiveRoom,
  roomsToSupersede,
  hostAwayDeadline,
  playedEveryQuestion,
} = require("../lib/quiz-room-lifetime.cjs");
const { persistedRoomStatus } = require("../lib/room-status.cjs");

const MINUTE = 60 * 1000;
const T0 = 1_000_000_000;

const lobby = (extra) => Object.assign({ status: "waiting", createdAt: T0, lastHostActionAt: T0 }, extra);
const running = (extra) =>
  Object.assign({ status: "question_result", createdAt: T0, startedAt: T0 + MINUTE, lastHostActionAt: T0 + MINUTE }, extra);

test("the limits are 30 minutes in the lobby, 20 minutes idle, 3 hours in all, warned 3 minutes ahead", () => {
  assert.equal(LOBBY_TTL_MS, 30 * MINUTE);
  assert.equal(IDLE_LIMIT_MS, 20 * MINUTE);
  assert.equal(HARD_CAP_MS, 180 * MINUTE);
  assert.equal(EXPIRY_WARNING_MS, 3 * MINUTE);
});

test("a room never started ends 30 minutes after it opened, whatever the host does", () => {
  const room = lobby({ lastHostActionAt: T0 + 29 * MINUTE });

  assert.equal(roomLifetimeDecision(room, T0 + 30 * MINUTE - 1).action, "warn");
  assert.deepEqual(roomLifetimeDecision(room, T0 + 30 * MINUTE), {
    action: "end",
    reason: "lobby_ttl",
    endsAt: T0 + 30 * MINUTE,
    minutesLeft: 0,
  });
});

test("the host is warned three minutes before the lobby closes, then minute by minute", () => {
  const room = lobby({ lastHostActionAt: T0 + 28 * MINUTE });
  const closesAt = T0 + 30 * MINUTE;

  assert.equal(roomLifetimeDecision(room, closesAt - 3 * MINUTE - 1).action, "none");
  assert.deepEqual(roomLifetimeDecision(room, closesAt - 3 * MINUTE), {
    action: "warn",
    reason: "lobby_ttl",
    endsAt: closesAt,
    minutesLeft: 3,
  });
  assert.equal(roomLifetimeDecision(room, closesAt - 90 * 1000).minutesLeft, 2);
  assert.equal(expiryWarningKey(roomLifetimeDecision(room, closesAt - 1000)), "lobby_ttl:1");
});

test("each warning names the limit it enforces in minutes", () => {
  assert.equal(lifetimeLimitMinutes("lobby_ttl"), 30);
  assert.equal(lifetimeLimitMinutes("idle_timeout"), 20);
  assert.equal(lifetimeLimitMinutes("hard_cap"), 180);
  assert.equal(lifetimeLimitMinutes("superseded"), 0);
});

test("the idle limit never ends a lobby before its own TTL", () => {
  assert.equal(roomLifetimeDecision(lobby(), T0 + 25 * MINUTE).action, "none");
});

test("a started game ends 20 minutes after the last host action", () => {
  const room = running();
  const idleAt = T0 + MINUTE + 20 * MINUTE;

  assert.equal(roomLifetimeDecision(room, idleAt - 1).action, "warn");
  assert.deepEqual(roomLifetimeDecision(room, idleAt), {
    action: "end",
    reason: "idle_timeout",
    endsAt: idleAt,
    minutesLeft: 0,
  });
});

test("the host is warned three minutes before the idle end, then minute by minute", () => {
  const room = running();
  const idleAt = T0 + MINUTE + 20 * MINUTE;

  assert.equal(roomLifetimeDecision(room, idleAt - 3 * MINUTE - 1).action, "none");
  assert.deepEqual(roomLifetimeDecision(room, idleAt - 3 * MINUTE), {
    action: "warn",
    reason: "idle_timeout",
    endsAt: idleAt,
    minutesLeft: 3,
  });
  assert.equal(roomLifetimeDecision(room, idleAt - 2.5 * MINUTE).minutesLeft, 3);
  assert.equal(roomLifetimeDecision(room, idleAt - 90 * 1000).minutesLeft, 2);
  assert.equal(roomLifetimeDecision(room, idleAt - 1000).minutesLeft, 1);
});

test("a host action moves the idle end", () => {
  const room = running({ lastHostActionAt: T0 + 30 * MINUTE });

  assert.equal(roomLifetimeDecision(room, T0 + 45 * MINUTE).action, "none");
  assert.equal(roomLifetimeDecision(room, T0 + 50 * MINUTE).reason, "idle_timeout");
  assert.equal(roomLifetimeDecision(room, T0 + 50 * MINUTE).action, "end");
});

test("a missing host action time counts from the room's opening", () => {
  const room = running({ lastHostActionAt: undefined });

  assert.equal(roomLifetimeDecision(room, T0 + 20 * MINUTE).action, "end");
  assert.equal(roomLifetimeDecision(room, T0 + 20 * MINUTE - 1).action, "warn");
});

test("an active game still ends three hours after the room opened", () => {
  const hardCapAt = T0 + 180 * MINUTE;
  const room = running({ lastHostActionAt: hardCapAt - MINUTE });

  assert.deepEqual(roomLifetimeDecision(room, hardCapAt - 3 * MINUTE + 1), {
    action: "warn",
    reason: "hard_cap",
    endsAt: hardCapAt,
    minutesLeft: 3,
  });
  assert.equal(roomLifetimeDecision(room, hardCapAt - 1).action, "warn");
  assert.deepEqual(roomLifetimeDecision(room, hardCapAt), {
    action: "end",
    reason: "hard_cap",
    endsAt: hardCapAt,
    minutesLeft: 0,
  });
});

test("the earlier of the idle end and the hard cap decides, the hard cap on a tie", () => {
  const hardCapAt = T0 + 180 * MINUTE;

  assert.equal(
    roomLifetimeDecision(running({ lastHostActionAt: hardCapAt - 20 * MINUTE }), hardCapAt).reason,
    "hard_cap",
  );
  assert.equal(
    roomLifetimeDecision(running({ lastHostActionAt: hardCapAt - 21 * MINUTE }), hardCapAt - MINUTE).reason,
    "idle_timeout",
  );
});

test("every live status is bounded and a finished room is left to the finished sweep", () => {
  for (const status of ["question", "question_result"]) {
    assert.equal(roomLifetimeDecision(running({ status }), T0 + 200 * MINUTE).action, "end", status);
  }
  assert.equal(roomLifetimeDecision(running({ status: "finished" }), T0 + 200 * MINUTE).action, "none");
});

test("each end reason fits the status column and is stored as itself", () => {
  for (const reason of ["lobby_ttl", "idle_timeout", "hard_cap"]) {
    assert.ok(reason.length <= 32, reason);
    assert.equal(persistedRoomStatus(reason), reason);
  }
});

test("the warning key changes with the reason and each minute, and is empty without a warning", () => {
  const room = running();
  const idleAt = T0 + MINUTE + 20 * MINUTE;

  assert.equal(expiryWarningKey(roomLifetimeDecision(room, idleAt - 3 * MINUTE)), "idle_timeout:3");
  assert.equal(expiryWarningKey(roomLifetimeDecision(room, idleAt - 1000)), "idle_timeout:1");
  assert.equal(expiryWarningKey(roomLifetimeDecision(room, T0 + 2 * MINUTE)), "");
  assert.equal(expiryWarningKey(roomLifetimeDecision(room, idleAt)), "");
});

test("the quiz server sweeps rooms, warns the host and records host actions through these helpers", () => {
  const source = fs.readFileSync(path.resolve(__dirname, "../online-quiz-server.cjs"), "utf8");

  assert.doesNotMatch(source, /roomTtlMs|ONLINE_QUIZ_ROOM_TTL_MS|"room_ttl"/);
  assert.match(source, /expiryWarning: isHost \? expiryWarningOf\(room\) : null,/);
  assert.match(source, /const decision = roomLifetimeDecision\(room, nowMs\(\)\);\s*if \(decision\.action !== "warn"\) return null;/);
  assert.match(source, /createdAt,\s*updatedAt: createdAt,\s*lastHostActionAt: createdAt,/);

  for (const event of [
    "quiz:host:start",
    "quiz:host:next",
    "quiz:host:kick",
    "quiz:host:settings",
    "quiz:host:media-toggle",
    "quiz:host:keep-alive",
  ]) {
    const start = source.indexOf('  on(socket, "' + event + '"');
    const end = source.indexOf("  on(socket, ", start + 1);
    assert.ok(start > 0, event);
    assert.match(source.slice(start, end), /markHostAction\(room\);/, event);
  }
});

function sweepRecorder() {
  const calls = [];
  return {
    calls,
    deps: {
      hostDisconnectGraceMs: MINUTE,
      hostDisconnectGraceWithPlayersMs: 3 * MINUTE,
      finish: (room, reason) => calls.push(["finish", reason]),
      broadcast: () => calls.push(["broadcast"]),
    },
  };
}

function playerMap(connectedCount) {
  const players = new Map();
  for (let i = 0; i < connectedCount; i++) {
    players.set("p" + String(i), { connected: true });
  }

  return players;
}

test("a room with players waits the longer host grace, an empty room only the short one", () => {
  const withPlayers = sweepRecorder();
  const classroom = running({
    host: { disconnectedAt: T0 + MINUTE },
    players: playerMap(2),
    questions: [{}, {}, {}],
    questionIndex: 0,
  });

  sweepLiveRoom(classroom, T0 + MINUTE + 2 * MINUTE, withPlayers.deps);
  assert.deepEqual(withPlayers.calls, []);

  const pastLongGrace = sweepRecorder();
  sweepLiveRoom(classroom, T0 + MINUTE + 3 * MINUTE + 1, pastLongGrace.deps);
  assert.deepEqual(pastLongGrace.calls, [["finish", "host_disconnect_timeout"]]);

  const emptyRoom = sweepRecorder();
  sweepLiveRoom(
    running({ host: { disconnectedAt: T0 + MINUTE }, players: playerMap(0), questions: [{}, {}], questionIndex: 0 }),
    T0 + MINUTE + MINUTE + 1,
    emptyRoom.deps,
  );
  assert.deepEqual(emptyRoom.calls, [["finish", "host_disconnect_timeout"]]);

  const disconnectedPlayers = sweepRecorder();
  const abandoned = running({ host: { disconnectedAt: T0 + MINUTE }, questions: [{}, {}], questionIndex: 0 });
  abandoned.players = new Map([["p0", { connected: false }]]);
  sweepLiveRoom(abandoned, T0 + MINUTE + MINUTE + 1, disconnectedPlayers.deps);
  assert.deepEqual(disconnectedPlayers.calls, [["finish", "host_disconnect_timeout"]]);
});

test("a host who closes the tab after the last question leaves a completed room, not a timeout", () => {
  const finished = sweepRecorder();
  const room = running({
    host: { disconnectedAt: T0 + MINUTE },
    players: playerMap(1),
    questions: [{}, {}],
    questionIndex: 1,
  });

  assert.equal(playedEveryQuestion(room), true);

  sweepLiveRoom(room, T0 + MINUTE + 3 * MINUTE + 1, finished.deps);
  assert.deepEqual(finished.calls, [["finish", "completed"]]);

  const midGame = sweepRecorder();
  const unfinished = running({
    host: { disconnectedAt: T0 + MINUTE },
    players: playerMap(1),
    questions: [{}, {}, {}],
    questionIndex: 1,
  });

  assert.equal(playedEveryQuestion(unfinished), false);

  sweepLiveRoom(unfinished, T0 + MINUTE + 3 * MINUTE + 1, midGame.deps);
  assert.deepEqual(midGame.calls, [["finish", "host_disconnect_timeout"]]);
});

test("the host-away deadline is the moment players stop waiting, and zero when the host is present", () => {
  const deps = { hostDisconnectGraceMs: MINUTE, hostDisconnectGraceWithPlayersMs: 3 * MINUTE };

  assert.equal(
    hostAwayDeadline(running({ host: { disconnectedAt: T0 }, players: playerMap(1) }), deps),
    T0 + 3 * MINUTE,
  );
  assert.equal(hostAwayDeadline(running({ host: { disconnectedAt: T0 }, players: playerMap(0) }), deps), T0 + MINUTE);
  assert.equal(hostAwayDeadline(running({ host: { disconnectedAt: 0 } }), deps), 0);
  assert.equal(hostAwayDeadline(running({}), deps), 0);
});

test("the live sweep ends a room whose host is gone past the grace before it judges the lifetime", () => {
  const idleAt = T0 + MINUTE + 20 * MINUTE;
  const room = running({ host: { disconnectedAt: idleAt - MINUTE - 1 } });
  const { calls, deps } = sweepRecorder();

  sweepLiveRoom(room, idleAt, deps);
  assert.deepEqual(calls, [["finish", "host_disconnect_timeout"]]);

  const atGrace = sweepRecorder();
  sweepLiveRoom(running({ host: { disconnectedAt: T0 + 2 * MINUTE } }), T0 + 3 * MINUTE, atGrace.deps);
  assert.deepEqual(atGrace.calls, []);

  const connected = sweepRecorder();
  sweepLiveRoom(running({ host: { disconnectedAt: 0 } }), T0 + 5 * MINUTE, connected.deps);
  assert.deepEqual(connected.calls, []);
});

test("the live sweep ends a room on its lifetime decision without a separate warning push", () => {
  const { calls, deps } = sweepRecorder();

  sweepLiveRoom(running({ expiryWarningKey: "idle_timeout:1" }), T0 + MINUTE + 20 * MINUTE, deps);
  assert.deepEqual(calls, [["finish", "idle_timeout"]]);
});

test("the live sweep pushes the room state only when the warning key changes", () => {
  const room = running();
  const idleAt = T0 + MINUTE + 20 * MINUTE;
  const { calls, deps } = sweepRecorder();

  sweepLiveRoom(room, idleAt - 4 * MINUTE, deps);
  assert.deepEqual(calls, []);
  sweepLiveRoom(room, idleAt - 3 * MINUTE, deps);
  sweepLiveRoom(room, idleAt - 3 * MINUTE + 5000, deps);
  assert.deepEqual(calls, [["broadcast"]]);
  assert.equal(room.expiryWarningKey, "idle_timeout:3");

  room.lastHostActionAt = idleAt - 3 * MINUTE;
  sweepLiveRoom(room, idleAt - 3 * MINUTE + 10000, deps);
  assert.deepEqual(calls, [["broadcast"], ["broadcast"]]);
  assert.equal(room.expiryWarningKey, "");
});

test("a host at the room ceiling retires the oldest live rooms, and none below it", () => {
  const a = { code: "A" };
  const b = { code: "B" };
  const c = { code: "C" };

  assert.deepEqual(roomsToSupersede([], 1), []);
  assert.deepEqual(roomsToSupersede([a], 1), [a]);
  assert.deepEqual(roomsToSupersede([a], 2), []);
  assert.deepEqual(roomsToSupersede([a, b], 2), [a]);
  assert.deepEqual(roomsToSupersede([a, b, c], 2), [a, b]);
  assert.deepEqual(roomsToSupersede([a, b], 0), [a, b]);
  assert.deepEqual(roomsToSupersede([a], undefined), [a]);
  assert.deepEqual(roomsToSupersede([a, b], "x"), [a, b]);
});

test("a superseded room is stored under a reason that fits the status column", () => {
  assert.equal(persistedRoomStatus("superseded"), "superseded");
});

test("quiz:host:create retires the previous room only after the new one exists, and saves its result", () => {
  const source = fs.readFileSync(path.resolve(__dirname, "../online-quiz-server.cjs"), "utf8");
  const start = source.indexOf('  on(socket, "quiz:host:create"');
  const handler = source.slice(start, source.indexOf("  on(socket, ", start + 1));
  const at = (needle) => {
    const index = handler.indexOf(needle);
    assert.ok(index > 0, needle);
    return index;
  };

  assert.doesNotMatch(handler, /destroyRoom\(/);
  assert.ok(at("await loadSubjectAndQuestions(") < at("if (!subjectData) {"));
  assert.ok(at("if (!subjectData) {") < at("const pin = tryReservePin();"));
  assert.ok(at("if (!pin) {") < at("const supersededRooms = roomsToSupersede("));
  assert.ok(at("roomsToSupersede(") < at("const room = makeRoom("));
  assert.ok(at("roomsByCode.set(room.code, room);") < at('finishRoom(stale, "superseded");'));
  assert.ok(at("bindSocketToParticipant(socket, room, host);") < at('finishRoom(stale, "superseded");'));
  assert.ok(at('finishRoom(stale, "superseded");') < at("ok: true,"));
  assert.match(handler, /roomsToSupersede\(\s*activeRoomsHostedBy\(uid\),\s*cfg\.maxRoomsPerIdentity,\s*\)/);
  assert.match(handler, /for \(const stale of supersededRooms\) \{\s*finishRoom\(stale, "superseded"\);\s*\}/);
  assert.match(source, /function finishRoom\(room, reason\) \{[\s\S]*?persistRoom\(room\)\.catch\(\(\) => \{\}\);\s*\}/);
});
