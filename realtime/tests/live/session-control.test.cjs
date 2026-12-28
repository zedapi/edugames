"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { createSessionControl } = require("../../live/session-control.cjs");
const { createClock } = require("./support/fakes.cjs");

function setup(fields = {}) {
  const clock = createClock();
  const control = createSessionControl(clock);
  const session = {
    id: 12,
    revision: 5,
    desired: "on",
    hidden: false,
    source: "demo",
    locale: "uz",
    ends_at: clock.now() + 3600000,
    ...fields,
  };
  const answer = (changes = {}) =>
    control.applyDesired({ enabled: true, now: clock.now(), session: { ...session, ...changes } });
  const pass = (ms) => {
    for (let left = ms; left > 0; left -= 1000) {
      clock.pass(Math.min(left, 1000));
      answer();
    }
  };
  const command = (changes) => control.applyControl({ ...session, ...changes });
  return { clock, control, session, answer, pass, command, view: control.view };
}

function live(rig) {
  rig.answer();
  const ticket = rig.control.beginEncoder();
  rig.control.encoderLive(ticket);
  assert.equal(rig.view().phase, "live");
  return ticket;
}

test("nothing is shown or started before the first answer", () => {
  const rig = setup();
  assert.equal(rig.view().mode, "card");
  assert.equal(rig.view().phase, "idle");
  assert.equal(rig.control.beginEncoder(), null);
});

test("a lower revision never applies", () => {
  const rig = setup();
  rig.answer({ hidden: true });
  rig.answer({ revision: 4, hidden: false });
  assert.equal(rig.view().mode, "card");
  assert.equal(rig.command({ revision: 4, hidden: false }), false);
  assert.equal(rig.view().revision, 5);
});

test("the same revision may hide but may not show again", () => {
  const rig = setup();
  rig.answer();
  assert.equal(rig.view().mode, "game");
  rig.answer({ hidden: true });
  assert.equal(rig.view().mode, "card");
  rig.answer({ hidden: false });
  assert.equal(rig.view().mode, "card");
  assert.equal(rig.command({ revision: 6, hidden: false }), true);
  assert.equal(rig.view().mode, "game");
});

test("a command for another session is refused", () => {
  const rig = setup();
  rig.answer();
  assert.equal(rig.command({ id: 13, revision: 9, desired: "off" }), false);
  assert.equal(rig.view().phase, "starting");
});

test("off is final for the session", () => {
  const rig = setup();
  const ticket = live(rig);
  assert.equal(rig.command({ revision: 6, desired: "off" }), true);
  assert.equal(rig.command({ revision: 7, desired: "on" }), false);
  rig.answer({ revision: 8, desired: "on" });
  assert.equal(rig.view().phase, "stopping");
  assert.equal(rig.view().mode, "end");
  rig.control.encoderExited(ticket, "encoder_exit");
  assert.deepEqual([rig.view().phase, rig.view().reason], ["ended", "stopped"]);
  rig.answer({ revision: 9, desired: "on" });
  assert.equal(rig.view().phase, "ended");
  rig.control.reportSettled(12);
  rig.answer({ revision: 10, desired: "on" });
  assert.equal(rig.view().phase, "idle");
  assert.equal(rig.control.beginEncoder(), null);
});

test("an output answer that arrives after a stop starts nothing", () => {
  const rig = setup();
  rig.answer();
  const ticket = rig.control.beginEncoder();
  assert.equal(rig.control.mayUseOutput(ticket), true);
  rig.command({ revision: 6, desired: "off" });
  assert.equal(rig.control.mayUseOutput(ticket), false);
  rig.control.abandonEncoder(ticket);
  assert.equal(rig.view().phase, "ended");
});

test("an output answer for an older revision is discarded without spending a restart", () => {
  const rig = setup();
  rig.answer();
  const ticket = rig.control.beginEncoder();
  rig.command({ revision: 6, hidden: true });
  assert.equal(rig.control.mayUseOutput(ticket), false);
  rig.control.abandonEncoder(ticket);
  assert.notEqual(rig.control.beginEncoder(), null);
  assert.equal(rig.view().restarts, 0);
});

test("only one encoder is opened at a time", () => {
  const rig = setup();
  rig.answer();
  assert.notEqual(rig.control.beginEncoder(), null);
  assert.equal(rig.control.beginEncoder(), null);
});

test("five seconds without an answer show the card and an answer brings the game back", () => {
  const rig = setup();
  rig.answer();
  rig.clock.pass(4999);
  assert.equal(rig.view().mode, "game");
  rig.clock.pass(1);
  assert.equal(rig.view().mode, "card");
  assert.equal(rig.control.beginEncoder(), null);
  rig.answer();
  assert.equal(rig.view().mode, "game");
});

test("a control command does not stand in for an answer", () => {
  const rig = setup();
  rig.answer();
  rig.clock.pass(4000);
  rig.command({ revision: 6 });
  rig.clock.pass(1000);
  assert.equal(rig.view().mode, "card");
});

test("sixty seconds without an answer close the encoder for good", () => {
  const rig = setup();
  const ticket = live(rig);
  rig.clock.pass(59999);
  assert.deepEqual([rig.view().phase, rig.view().close], ["live", false]);
  rig.clock.pass(1);
  assert.deepEqual([rig.view().phase, rig.view().close], ["stopping", true]);
  rig.control.encoderExited(ticket, "encoder_exit");
  assert.deepEqual([rig.view().phase, rig.view().reason], ["ended", "control_lost"]);
  rig.answer({ revision: 6 });
  assert.equal(rig.view().phase, "ended");
});

test("the deadline is taken from the local clock and is never extended", () => {
  const rig = setup();
  rig.session.ends_at = rig.clock.now() + 10000;
  live(rig);
  Object.assign(rig.session, { revision: 6, ends_at: rig.clock.now() + 90000 });
  rig.answer();
  rig.pass(9000);
  assert.equal(rig.view().phase, "live");
  rig.clock.pass(1000);
  assert.deepEqual([rig.view().phase, rig.view().reason, rig.view().mode], ["stopping", "ends_at", "end"]);
});

test("a wall clock set back does not extend the deadline", () => {
  const rig = setup();
  rig.session.ends_at = rig.clock.now() + 3000;
  live(rig);
  rig.clock.setWall(-3600000);
  rig.clock.pass(3000);
  assert.equal(rig.view().phase, "stopping");
});

test("the end scene lasts five seconds, or less when it never reached the output", () => {
  const shown = setup();
  live(shown);
  shown.command({ revision: 6, desired: "off" });
  shown.control.endShown();
  shown.clock.pass(4999);
  assert.equal(shown.view().close, false);
  shown.clock.pass(1);
  assert.equal(shown.view().close, true);

  const missing = setup();
  live(missing);
  missing.command({ revision: 6, desired: "off" });
  missing.clock.pass(1500);
  assert.equal(missing.view().close, true);
});

test("a hidden broadcast closes on the card without an end scene", () => {
  const rig = setup();
  live(rig);
  rig.command({ revision: 6, desired: "off", hidden: true });
  assert.deepEqual([rig.view().mode, rig.view().close], ["card", true]);
});

test("restarts wait 2, 4 and 8 seconds and the sixth in ten minutes fails", () => {
  const rig = setup();
  rig.answer();
  [2000, 4000, 8000, 8000, 8000].forEach((delay, index) => {
    rig.control.encoderExited(rig.control.beginEncoder(), "encoder_exit");
    assert.equal(rig.view().restarts, index + 1);
    rig.pass(delay - 1);
    assert.equal(rig.control.beginEncoder(), null);
    rig.pass(1);
  });
  rig.control.encoderExited(rig.control.beginEncoder(), "tls_refused");
  assert.deepEqual([rig.view().phase, rig.view().reason], ["failed", "encoder_unstable"]);
  rig.answer({ revision: 9 });
  assert.equal(rig.control.beginEncoder(), null);
});

test("restarts older than ten minutes leave the budget", () => {
  const rig = setup();
  rig.answer();
  for (let index = 0; index < 8; index += 1) {
    rig.control.encoderExited(rig.control.beginEncoder(), "encoder_exit");
    rig.pass(150000);
  }
  assert.equal(rig.view().phase, "starting");
  assert.equal(rig.view().restarts, 8);
});

test("an encoder restart keeps hidden, the deadline and the budget", () => {
  const rig = setup();
  const ticket = live(rig);
  rig.command({ revision: 6, hidden: true });
  rig.control.encoderExited(ticket, "encoder_exit");
  rig.session.revision = 6;
  rig.session.hidden = true;
  rig.pass(2000);
  rig.control.encoderLive(rig.control.beginEncoder());
  assert.deepEqual([rig.view().mode, rig.view().phase, rig.view().restarts], ["card", "live", 1]);
});

test("a new supervisor starts on the card and reads hidden first", () => {
  const rig = setup();
  assert.equal(rig.view().mode, "card");
  rig.answer({ revision: 9, hidden: true });
  assert.equal(rig.view().mode, "card");
  assert.notEqual(rig.control.beginEncoder(), null);
});

test("a supervisor that meets a stopped or expired session only reports its end", () => {
  const stopped = setup();
  stopped.answer({ desired: "off" });
  assert.deepEqual([stopped.view().phase, stopped.view().reason], ["ended", "stopped"]);
  const expired = setup();
  expired.answer({ ends_at: expired.clock.now() - 1 });
  assert.deepEqual([expired.view().phase, expired.view().reason], ["ended", "ends_at"]);
  assert.equal(expired.control.beginEncoder(), null);
});

test("the switch turned off, a released session and a replaced one all stop", () => {
  [
    { enabled: false, session: null },
    { enabled: true, session: null },
  ].forEach((answer) => {
    const rig = setup();
    live(rig);
    rig.control.applyDesired({ now: rig.clock.now(), ...answer });
    assert.equal(rig.view().phase, "stopping");
  });
  const replaced = setup();
  const ticket = live(replaced);
  replaced.answer({ id: 13 });
  assert.deepEqual([replaced.view().sessionId, replaced.view().phase], [12, "stopping"]);
  replaced.control.encoderExited(ticket, "encoder_exit");
  replaced.answer({ id: 13 });
  assert.deepEqual([replaced.view().sessionId, replaced.view().phase], [13, "starting"]);
});

test("a source this version does not know fails without an encoder", () => {
  const rig = setup();
  rig.answer({ source: "film" });
  assert.deepEqual([rig.view().phase, rig.view().reason], ["failed", "source_unsupported"]);
  assert.equal(rig.control.beginEncoder(), null);
});

test("the kill switch ends the session for good even when it is turned on again", () => {
  const rig = setup();
  const ticket = live(rig);
  rig.control.applyDesired({ enabled: false, now: rig.clock.now(), session: rig.session });
  assert.deepEqual([rig.view().phase, rig.view().reason, rig.view().mode], ["stopping", "disabled", "end"]);
  rig.answer({ revision: 6 });
  assert.equal(rig.view().phase, "stopping");
  rig.control.encoderExited(ticket, "encoder_exit");
  assert.deepEqual([rig.view().phase, rig.view().reason], ["ended", "disabled"]);
  rig.control.reportSettled(12);
  rig.answer({ revision: 7 });
  assert.equal(rig.view().phase, "idle");
  assert.equal(rig.control.beginEncoder(), null);
});

test("an output answer that arrives after the deadline is discarded at the same revision", () => {
  const rig = setup();
  rig.answer({ ends_at: rig.clock.now() + 1000 });
  const ticket = rig.control.beginEncoder();
  rig.clock.pass(1000);
  assert.equal(rig.control.mayUseOutput(ticket), false);
  assert.equal(rig.view().revision, ticket.revision);
});

test("a wall clock set forward ends the session at the first deadline", () => {
  const rig = setup({ revision: 5 });
  const first = rig.clock.now() + 10000;
  rig.answer({ ends_at: first });
  rig.answer({ revision: 6, ends_at: first + 80000 });
  rig.clock.setWall(9999);
  assert.equal(rig.view().phase, "starting");
  rig.clock.setWall(1);
  assert.deepEqual([rig.view().phase, rig.view().reason], ["ended", "ends_at"]);
});

test("a later deadline is ignored even when the wall clock was set back", () => {
  const rig = setup();
  const first = rig.clock.now() + 4000;
  rig.answer({ ends_at: first });
  rig.answer({ revision: 6, ends_at: first + 80000 });
  rig.clock.setWall(-60000);
  rig.clock.pass(4000);
  assert.equal(rig.view().phase, "ended");
});

test("a first picture that comes after a stop does not bring the session back to live", () => {
  const rig = setup();
  rig.answer();
  const ticket = rig.control.beginEncoder();
  rig.command({ revision: 6, desired: "off" });
  rig.control.encoderLive(ticket);
  assert.deepEqual([rig.view().phase, rig.view().firstFrameAt], ["stopping", null]);
});

const ROOM = { choice: 1, mark: "a".repeat(32), people: "b".repeat(32), caption: null };

test("a room is shown as a room and every part of an order counts", () => {
  const rig = setup({ source: "room", room: ROOM });
  rig.answer();
  assert.deepEqual([rig.view().mode, rig.view().source, rig.view().room], ["room", "room", ROOM]);
  assert.equal(rig.command(), true);
  const others = [
    { hidden: true },
    { desired: "off" },
    { locale: "en" },
    { source: "demo" },
    { room: { ...ROOM, choice: 2 } },
    { room: { ...ROOM, mark: "c".repeat(32) } },
    { room: { ...ROOM, people: "c".repeat(32) } },
    { room: { ...ROOM, caption: "Final" } },
    { sound: { music: false, effects: true } },
    { sound: { music: true, effects: false } },
  ];
  others.forEach((changes) => assert.equal(rig.command(changes), false, JSON.stringify(changes)));
  assert.deepEqual([rig.view().mode, rig.view().room, rig.view().locale], ["room", ROOM, "uz"]);
  assert.equal(rig.command({ sound: { music: true, effects: true } }), true);
  assert.equal(rig.command({ revision: 6, room: { ...ROOM, choice: 2 } }), true);
  assert.equal(rig.view().room.choice, 2);
  rig.answer();
  assert.equal(rig.view().room.choice, 2);
});

test("a command first and the poll with the same order after it change nothing twice", () => {
  const rig = setup({ source: "room", room: ROOM });
  rig.answer();
  const next = { revision: 6, room: { ...ROOM, choice: 2 } };
  assert.equal(rig.command(next), true);
  rig.answer(next);
  assert.equal(rig.command(next), true);
  assert.deepEqual([rig.view().revision, rig.view().room.choice], [6, 2]);
});

test("a session never changes its kind", () => {
  const rig = setup();
  rig.answer();
  assert.equal(rig.command({ revision: 6, source: "room", room: ROOM }), false);
  rig.answer({ revision: 7, source: "room", room: ROOM });
  assert.deepEqual([rig.view().mode, rig.view().revision], ["game", 5]);
  rig.clock.pass(5000);
  assert.equal(rig.view().mode, "card");
});

test("a stopped room shows the card for five seconds and has no end scene", () => {
  const rig = setup({ source: "room", room: ROOM });
  live(rig);
  rig.command({ revision: 6, desired: "off" });
  assert.deepEqual([rig.view().mode, rig.view().close], ["card", false]);
  rig.clock.pass(4999);
  assert.equal(rig.view().close, false);
  rig.clock.pass(1);
  assert.equal(rig.view().close, true);
});

test("a room without an answer for five seconds is the card", () => {
  const rig = setup({ source: "room", room: ROOM });
  rig.answer();
  rig.clock.pass(5000);
  assert.equal(rig.view().mode, "card");
});
