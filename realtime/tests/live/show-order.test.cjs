"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { MAX_BODY_BYTES } = require("../../live/control-server.cjs");
const { readOrder, createLaravelClient } = require("../../live/laravel-client.cjs");
const { createSessionControl } = require("../../live/session-control.cjs");
const { createClock } = require("./support/fakes.cjs");
const { ORDER } = require("./support/show-host.cjs");

const { ends_at: endsAt, room, ...KNOWN } = ORDER;
const answering = (session) =>
  createLaravelClient({
    appUrl: "https://example.test",
    secret: "fixture",
    fetch: async () => new Response(JSON.stringify({ enabled: true, now: 1798417000000, session })),
  }).desired();

test("the shared order of a show is read whole, in the poll and as a command", async () => {
  assert.equal(room, null);
  assert.deepEqual((await answering({ ...ORDER, extra: 1 })).session, { ...KNOWN, ends_at: endsAt });
  assert.deepEqual(readOrder(ORDER), KNOWN);
  assert.ok(JSON.stringify({ session: ORDER }).length < MAX_BODY_BYTES);
  const { picture_revision: known, sound, ...rest } = ORDER;
  const plain = readOrder({ ...rest, show: { ...ORDER.show, first_frame_at: undefined, plan: undefined, more: 1 } });
  assert.deepEqual([plain.picture_revision, plain.sound], [3, { music: true, effects: true }]);
  assert.deepEqual(plain.show, { ...ORDER.show, first_frame_at: null, plan: null });
  assert.deepEqual([known, sound], [1, { music: true, effects: false }]);
  assert.equal("show" in readOrder({ ...ORDER, source: "demo" }), false);
});

test("a malformed show is refused", () => {
  const { sage, ...seven } = ORDER.show.points;
  const wrong = [
    null,
    undefined,
    [],
    {},
    { seed: "0123" },
    { seed: ORDER.show.seed.toUpperCase() },
    { seed: [ORDER.show.seed] },
    { points: null },
    { points: seven },
    { points: { ...seven, sage: -1 } },
    { points: { ...seven, sage: "5" } },
    { points: { ...seven, wizard: sage } },
    { points: { ...ORDER.show.points, wizard: 1 } },
    { cursor: { easy: 1 } },
    { cursor: { easy: 1, medium: 1.5 } },
    { first_frame_at: "1798417812000" },
    { first_frame_at: -1 },
    { plan: 5 },
    { plan: "" },
    { plan: "1".repeat(65) },
  ];
  wrong.forEach((fields, index) => {
    const own = fields && !Array.isArray(fields) && Object.keys(fields).length ? { ...ORDER.show, ...fields } : fields;
    assert.throws(() => readOrder({ ...ORDER, show: own }), /malformed/, String(index));
  });
  for (const revision of [null, -1, "1"]) assert.throws(() => readOrder({ ...ORDER, picture_revision: revision }), /malformed/);
  assert.throws(() => readOrder({ ...ORDER, sound: { music: true } }), /malformed/);
});

function setup() {
  const clock = createClock();
  const control = createSessionControl({ ...clock, offersShow: (locale) => locale === "uz" });
  const session = { ...KNOWN, show: { ...KNOWN.show, first_frame_at: null, plan: null }, ends_at: clock.now() + 900000 };
  const poll = (changes) => control.applyDesired({ enabled: true, now: clock.now(), session: { ...session, ...changes } });
  const command = (changes) => control.applyControl({ ...session, ...changes });
  const learned = () => [control.view().show.first_frame_at, control.view().show.plan];
  poll();
  return { clock, command, control, learned, poll, session };
}

test("one revision is one order: seed, points, cursor and picture count, the first frame and the plan do not", () => {
  const { command, learned, poll, session } = setup();
  const show = (fields) => ({ show: { ...session.show, ...fields } });
  assert.equal(command(), true);
  assert.equal(command({ picture_revision: 2 }), false);
  assert.equal(command(show({ seed: "f".repeat(32) })), false);
  assert.equal(command(show({ points: { ...session.show.points, lucky: 2 } })), false);
  assert.equal(command(show({ cursor: { easy: 46, medium: 44 } })), false);
  assert.deepEqual(learned(), [null, null]);

  assert.equal(command(show({ first_frame_at: 5000 })), true);
  assert.deepEqual(learned(), [5000, null]);
  poll(show({ first_frame_at: 5000, plan: "1-a" }));
  assert.deepEqual(learned(), [5000, "1-a"]);
  poll();
  assert.equal(command({ revision: 4 }), true);
  assert.deepEqual(learned(), [5000, "1-a"]);
});

test("a sound command raises the revision and leaves the picture its own", () => {
  const { command, control } = setup();
  const quiet = { music: false, effects: false };
  assert.equal(command({ revision: 4, sound: quiet }), true);
  assert.deepEqual([control.view().revision, control.view().pictureRevision, control.view().sound], [4, 1, quiet]);
  assert.equal(command({ revision: 5, picture_revision: 5, hidden: true }), true);
  assert.deepEqual([control.view().pictureRevision, control.view().mode], [5, "card"]);
});

test("the end of the programme closes at once and keeps the picture, unless it was hidden", () => {
  for (const hidden of [false, true]) {
    const { clock, control, poll } = setup();
    control.encoderLive(control.beginEncoder());
    control.showEnds(clock.now() + 2000);
    if (hidden) poll({ revision: 4, hidden });
    clock.pass(1999);
    assert.equal(control.view().phase, "live");
    clock.pass(1);
    const { phase, reason, close, mode, scene } = control.view();
    assert.deepEqual([phase, reason, close, mode, scene], ["stopping", "show_done", true, hidden ? "card" : "game", "play"]);
  }
});

test("without the show the service refuses its order as it always did", () => {
  const clock = createClock();
  const control = createSessionControl(clock);
  control.applyDesired({ enabled: true, now: clock.now(), session: { ...KNOWN, ends_at: clock.now() + 900000 } });
  assert.deepEqual([control.view().phase, control.view().reason], ["failed", "source_unsupported"]);
});
