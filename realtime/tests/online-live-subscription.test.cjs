"use strict";

const assert = require("node:assert/strict");
const { EventEmitter } = require("node:events");
const test = require("node:test");
const { createLiveSubscription } = require("../lib/live-subscription.cjs");

function start(t) {
  const state = { people: "p", isOpen: true, stateOf: (room) => room, now: 1000 };
  const failures = [];
  let admit = null;
  let connect = null;
  t.mock.timers.enable({ apis: ["setInterval"] });
  const live = createLiveSubscription({
    namespace: { use: (handler) => (admit = handler), on: (_name, handler) => (connect = handler) },
    isOpen: () => state.isOpen,
    peopleOf: () => state.people,
    stateOf: (room) => ({ status: state.stateOf(room).status }),
    now: () => state.now,
    log() {},
    fail: (error) => failures.push(error.message),
  });
  const room = { status: "ready" };

  function socketFor(ticket) {
    const socket = new EventEmitter();
    const sent = [];
    Object.assign(socket, {
      id: "socket-" + ticket,
      sent,
      ended: false,
      handshake: { auth: { ticket } },
      emit: (name, payload) => sent.push([name, payload]),
      disconnect() {
        socket.ended = true;
        EventEmitter.prototype.emit.call(socket, "disconnect");
      },
    });
    return socket;
  }

  function onAir() {
    const { ticket } = live.issue(1, 1, room, "p");
    const socket = socketFor(ticket);
    let refusal;
    admit(socket, (error) => (refusal = error));
    assert.equal(refusal, undefined);
    connect(socket);
    return socket;
  }

  return { state, live, room, failures, onAir, beat: () => t.mock.timers.tick(250) };
}

test("an emptied seat after the end is no change until a new match starts", (t) => {
  const { state, live, room, onAir, beat } = start(t);
  const socket = onAir();
  room.status = "finished";
  live.roomState(room);
  state.people = null;
  live.roomState(room);
  beat();
  beat();
  assert.deepEqual(socket.sent, [
    ["room:state", { status: "ready" }],
    ["room:state", { status: "finished" }],
    ["live:beat", {}],
    ["live:beat", {}],
  ]);
  room.status = "active";
  live.roomState(room);
  assert.deepEqual(socket.sent.at(-1), ["live:closed", { reason: "people_changed" }]);
  assert.equal(socket.ended, true);
});

test("another person after the end, and an empty seat before it, end the subscription", (t) => {
  for (const [status, people] of [["finished", "other"], ["ready", null], ["active", null]]) {
    const { state, live, room, onAir } = start(t);
    const socket = onAir();
    room.status = status;
    if (status === "finished") live.roomState(room);
    state.people = people;
    live.event(room, "game:tick", {});
    assert.deepEqual(socket.sent.at(-1), ["live:closed", { reason: "people_changed" }], status);
    t.mock.timers.reset();
  }
});

test("a beat alone finds a room that is gone or people who changed", (t) => {
  for (const [change, reason] of [[{ isOpen: false }, "room_gone"], [{ people: "other" }, "people_changed"]]) {
    const { state, onAir, beat } = start(t);
    const socket = onAir();
    Object.assign(state, change);
    beat();
    beat();
    assert.deepEqual(socket.sent.slice(1), [["live:closed", { reason }]]);
    t.mock.timers.reset();
  }
});

test("an error on the way to the broadcast ends the broadcast and nothing else", (t) => {
  const { state, live, room, failures, onAir, beat } = start(t);
  const first = onAir();
  state.stateOf = () => {
    throw new Error("no state");
  };
  live.roomState(room);
  assert.deepEqual([first.ended, failures], [true, ["no state"]]);
  beat();
  live.event(room, "game:tick", {});
  assert.equal(first.sent.length, 1);

  const second = onAir();
  assert.deepEqual([second.ended, second.sent, failures.length], [true, [], 2]);

  state.stateOf = (value) => value;
  const third = onAir();
  third.emit = () => {
    throw new Error("no wire");
  };
  beat();
  assert.deepEqual([third.ended, failures.at(-1)], [true, "no wire"]);
  assert.doesNotThrow(() => live.revoke(1));
  const fourth = onAir();
  fourth.emit = third.emit;
  assert.match(live.issue(1, 2, room, "p").ticket, /^.{43}$/);
  assert.equal(fourth.ended, true);
});
