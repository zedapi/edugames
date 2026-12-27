"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { createBroadcast } = require("../../live/broadcast.cjs");
const { createDemoMatch } = require("../../live/demo-source.cjs");
const { createDirector } = require("../../live/director.cjs");
const { createFramePool } = require("../../live/frame-assembler.cjs");
const { FRAME_BYTES } = require("../../live/frame-code.cjs");
const { createFramePump } = require("../../live/frame-pump.cjs");
const { createLog } = require("../../live/log.cjs");
const { readOutputUrl } = require("../../live/output-target.cjs");
const { createSessionControl } = require("../../live/session-control.cjs");
const { createFakeLaravel } = require("./support/fake-laravel.cjs");
const { createClock, gameFrame, settle } = require("./support/fakes.cjs");

const KEY = "fixture-key-0000-1111";
const CARD = Buffer.alloc(FRAME_BYTES, 1);

function setup(options = {}) {
  const clock = createClock();
  const laravel = {
    session: {
      id: 12,
      revision: 1,
      desired: "on",
      hidden: false,
      source: "demo",
      locale: "uz",
      ends_at: clock.now() + 3600000,
    },
    output: async () => ({ url: "rtmps://a.rtmps.youtube.com:443/live2", key: KEY }),
    reportStatus: 200,
    down: false,
    reports: [],
  };
  const guard = () => {
    if (laravel.down) throw new Error("unreachable");
  };
  const client = {
    desired: async () => {
      guard();
      return { enabled: true, now: clock.now(), session: laravel.session && { ...laravel.session } };
    },
    output: (id) => laravel.output(id),
    report: async (body) => {
      guard();
      laravel.reports.push(body);
      return laravel.reportStatus;
    },
  };
  const encoders = [];
  const sent = [];
  const lines = [];
  const rig = { stuck: false, wanted: null, want: (value) => (rig.wanted = value), step() {}, generation: () => 1, idle: () => true };
  const control = createSessionControl(clock);
  const pool = createFramePool(5);
  const log = createLog({ now: clock.now, write: (line) => lines.push(line) });
  let broadcast = null;
  const pump = createFramePump({
    pool,
    card: CARD,
    now: clock.now,
    mono: clock.mono,
    view: () => broadcast.view(),
    onWritten: (record) => broadcast.noteWritten(record),
  });
  broadcast = createBroadcast({
    client,
    config: { testOutput: options.testOutput || null },
    control,
    director: createDirector({ mono: clock.mono, createMatch: createDemoMatch }),
    hasCard: options.hasCard !== false,
    log,
    mono: clock.mono,
    now: clock.now,
    pump,
    rig,
    forgetPreview() {},
    wait: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
    startEncoder: (wiring) => {
      const encoder = {
        ...wiring,
        finished: false,
        start: async () => {},
        write: (bytes, done) => {
          sent.push(bytes === CARD ? "card" : "game");
          if (!rig.stuck) done();
        },
        steps: 0,
        step: () => {
          encoder.steps += 1;
        },
        finish: (wish) => {
          encoder.finished = true;
          encoder.wish = wish;
        },
        kill: (reason) => wiring.onExit(reason),
        stats: () => options.stats || { fps: 30, speed: 1, dropped: 0, kbps: 8000 },
      };
      encoders.push(encoder);
      return encoder;
    },
  });
  const run = async (ms, paint) => {
    for (let left = ms; left > 0; left -= 50) {
      clock.pass(50);
      if (paint) {
        const slot = pool.take();
        gameFrame({ tick: clock.now() % 2 ** 32, revision: control.view().revision, ...paint }).copy(slot.bytes);
        pump.accept(slot);
      }
      broadcast.step();
      await settle();
      pump.step();
    }
  };
  return { clock, laravel, encoders, sent, lines, rig, broadcast, run };
}

test("a session starts on the card, goes live and forwards the game", async () => {
  const rig = setup();
  await rig.run(200);
  assert.equal(rig.sent[0], "card");
  assert.equal(rig.rig.wanted, true);
  rig.encoders[0].onLive();
  await rig.run(200, {});
  assert.equal(rig.sent.at(-1), "game");
  await rig.run(2000, {});
  const report = rig.laravel.reports.at(-1);
  assert.deepEqual([report.session_id, report.revision, report.phase, report.shown], [12, 1, "live", "game"]);
  assert.deepEqual(Object.keys(report.encoder), ["fps", "speed", "dropped", "kbps"]);
});

test("a late output answer after a stop never reaches an encoder", async () => {
  const rig = setup();
  let answer = null;
  rig.laravel.output = () => new Promise((resolve) => (answer = resolve));
  await rig.run(200);
  rig.laravel.session = { ...rig.laravel.session, revision: 2, desired: "off" };
  const stopped = rig.broadcast.control({ session_id: 12, revision: 2, desired: "off", hidden: false });
  assert.deepEqual((await stopped).body.shown, "card");
  answer({ url: "rtmps://a.rtmps.youtube.com:443/live2", key: KEY });
  await rig.run(200);
  assert.equal(rig.encoders.length, 0);
  assert.equal(rig.laravel.reports.some((report) => report.phase === "ended" && report.reason === "stopped"), true);
});

test("an output for any other host starts no encoder and leaks nothing", async () => {
  const rig = setup();
  rig.laravel.output = async () => ({ url: "rtmps://example.test:443/live2", key: KEY });
  await rig.run(3000);
  assert.equal(rig.encoders.length, 0);
  assert.equal(rig.laravel.reports.at(-1).reason, "output_refused");
  assert.equal((rig.lines.join("") + JSON.stringify(rig.laravel.reports)).includes(KEY), false);
});

test("the fake Laravel names an output the supervisor refuses, and only a test output replaces it", async (t) => {
  const laravel = createFakeLaravel({ secret: "fixture", key: KEY });
  const base = "http://127.0.0.1:" + (await laravel.listen());
  t.after(laravel.close);
  laravel.set({ id: 12, desired: "on" });
  const answer = await fetch(base + "/api/live/internal/sessions/12/output", {
    method: "POST",
    headers: { "X-Live-Secret": "fixture" },
  });
  const output = await answer.json();
  assert.throws(() => readOutputUrl(output.url), /output_refused/);

  const plain = setup();
  plain.laravel.output = async () => output;
  await plain.run(200);
  assert.equal(plain.encoders.length, 0);

  const testOutput = { kind: "file", path: "/tmp/out.flv" };
  const manual = setup({ testOutput });
  manual.laravel.output = async () => output;
  await manual.run(200);
  assert.deepEqual(manual.encoders[0].target, testOutput);
});

test("a live report names a lost picture while it lasts, and nothing when it was hidden", async () => {
  const rig = setup();
  await rig.run(200);
  rig.encoders[0].onLive();
  await rig.run(3000, {});
  const last = () => rig.laravel.reports.at(-1);
  assert.deepEqual([last().shown, last().reason], ["game", null]);
  await rig.run(3000);
  assert.deepEqual([last().phase, last().shown, last().reason], ["live", "card", "picture_lost"]);
  rig.laravel.session = { ...rig.laravel.session, revision: 2, hidden: true };
  await rig.run(3000);
  assert.deepEqual([last().shown, last().reason], ["card", null]);
  rig.laravel.session = { ...rig.laravel.session, revision: 3, hidden: false };
  await rig.run(5000, {});
  assert.deepEqual([last().shown, last().reason], ["game", null]);
});

test("a lost picture does not replace the reason of a restart that is not over", async () => {
  const rig = setup();
  await rig.run(200);
  rig.encoders[0].onLive();
  await rig.run(1000, {});
  rig.encoders[0].onExit("output_closed");
  await rig.run(3000, {});
  assert.deepEqual([rig.encoders.length, rig.sent.at(-1)], [2, "game"]);
  await rig.run(3000);
  assert.equal(rig.sent.at(-1), "card");
  assert.deepEqual([rig.laravel.reports.at(-1).phase, rig.laravel.reports.at(-1).reason], ["starting", "output_closed"]);
});

test("a picture that never came back after a resume is named after fifteen seconds", async () => {
  const rig = setup();
  await rig.run(200);
  rig.encoders[0].onLive();
  await rig.run(12000);
  assert.equal(rig.laravel.reports.at(-1).reason, null);
  await rig.run(6000);
  assert.deepEqual([rig.laravel.reports.at(-1).phase, rig.laravel.reports.at(-1).reason], ["live", "picture_lost"]);
});

test("a failing output endpoint spends the restart budget", async () => {
  const rig = setup();
  rig.laravel.output = async () => {
    throw new Error("status_409");
  };
  await rig.run(35000);
  assert.equal(rig.encoders.length, 0);
  assert.equal(rig.laravel.reports.some((report) => report.phase === "failed" && report.reason === "encoder_unstable"), true);
});

test("hiding answers after the first card and a restart of the encoder stays hidden", async () => {
  const rig = setup();
  await rig.run(200);
  rig.encoders[0].onLive();
  await rig.run(500, {});
  rig.laravel.session = { ...rig.laravel.session, revision: 2, hidden: true };
  const answer = rig.broadcast.control({ session_id: 12, revision: 2, desired: "on", hidden: true });
  const from = rig.sent.length;
  await rig.run(200, {});
  assert.deepEqual((await answer).body.applied, true);
  assert.equal((await answer).body.shown, "card");
  assert.ok(rig.sent.slice(from).every((kind) => kind === "card"));
  rig.encoders[0].onExit("output_closed");
  await rig.run(3000, {});
  assert.equal(rig.encoders.length, 2);
  assert.ok(rig.sent.slice(from).every((kind) => kind === "card"));
});

test("a command that does not apply answers 409", async () => {
  const rig = setup();
  await rig.run(200);
  const answer = await rig.broadcast.control({ session_id: 99, revision: 2, desired: "off", hidden: false });
  assert.deepEqual([answer.status, answer.body.applied], [409, false]);
});

const command = (fields) => ({ session_id: 12, revision: 2, desired: "on", hidden: false, ...fields });

async function onAir(fields) {
  const rig = setup();
  Object.assign(rig.laravel.session, fields);
  await rig.run(200);
  rig.encoders[0].onLive();
  await rig.run(200, {});
  return rig;
}

test("a hide that cannot reach the output within its time answers 504 with what is still on it", async () => {
  const rig = await onAir();
  rig.rig.stuck = true;
  await rig.run(100, {});
  const answer = rig.broadcast.control(command({ hidden: true }));
  await rig.run(100, {});
  assert.deepEqual(await answer, { status: 504, body: { applied: true, shown: "game", applied_at: null } });
});

test("a resume answers 200 with the first game picture and 504 when none comes", async () => {
  const good = await onAir({ hidden: true });
  const answer = good.broadcast.control(command());
  await good.run(100, {});
  assert.deepEqual([(await answer).status, (await answer).body.shown], [200, "game"]);

  const bad = await onAir({ hidden: true });
  const refused = bad.broadcast.control(command());
  await bad.run(200);
  assert.deepEqual(await refused, { status: 504, body: { applied: true, shown: "card", applied_at: null } });
});

test("a resume while Laravel is out of reach answers 504, because the card stays", async () => {
  const rig = await onAir({ hidden: true });
  rig.laravel.down = true;
  await rig.run(6000, {});
  const answer = rig.broadcast.control(command());
  await rig.run(200, {});
  assert.deepEqual(await answer, { status: 504, body: { applied: true, shown: "card", applied_at: null } });
});

test("a resume before the encoder runs is applied at once and shows the card", async () => {
  const rig = setup();
  rig.laravel.session.hidden = true;
  rig.laravel.output = () => new Promise(() => {});
  await rig.run(200);
  const { status, body } = await rig.broadcast.control(command());
  assert.deepEqual([status, body.applied, body.shown], [200, true, "card"]);
  assert.equal(rig.broadcast.view().mode, "game");
});

test("a shutdown closes the encoder and the stage and waits for the encoder to leave", async () => {
  const rig = await onAir();
  const total = rig.sent.length;
  const steps = rig.encoders[0].steps;
  rig.broadcast.shutdown();
  rig.broadcast.shutdown();
  assert.deepEqual(
    [rig.encoders[0].finished, rig.encoders[0].wish, rig.encoders[0].steps - steps, rig.rig.wanted, rig.broadcast.idle()],
    [true, { drain: true }, 2, false, false],
  );
  rig.encoders[0].onExit("encoder_exit");
  assert.equal(rig.broadcast.idle(), true);
  assert.equal(rig.sent.length, total);
});

test("a shutdown keeps a late output answer from starting an encoder", async () => {
  const rig = setup();
  let answer = null;
  rig.laravel.output = () => new Promise((resolve) => (answer = resolve));
  await rig.run(200);
  rig.broadcast.shutdown();
  answer({ url: "rtmps://a.rtmps.youtube.com:443/live2", key: KEY });
  await settle();
  await settle();
  assert.equal(rig.encoders.length, 0);
});

test("a stop drains the output unless the picture is hidden", async () => {
  for (const hidden of [false, true]) {
    const rig = await onAir();
    rig.laravel.session = { ...rig.laravel.session, revision: 2, desired: "off", hidden };
    await rig.run(3000);
    assert.deepEqual(rig.encoders[0].wish, { drain: !hidden });
  }
});

test("losing Laravel gives the card, then closes, and the end is reported when it returns", async () => {
  const rig = setup();
  await rig.run(200);
  rig.encoders[0].onLive();
  await rig.run(200, {});
  rig.laravel.down = true;
  await rig.run(6000, {});
  assert.equal(rig.sent.at(-1), "card");
  assert.equal(rig.encoders[0].finished, false);
  await rig.run(55000, {});
  assert.equal(rig.encoders[0].finished, true);
  rig.encoders[0].onExit("encoder_exit");
  await rig.run(5000);
  assert.equal(rig.laravel.reports.some((report) => report.phase === "ended"), false);
  rig.laravel.down = false;
  await rig.run(3000);
  assert.equal(rig.laravel.reports.some((report) => report.phase === "ended" && report.reason === "control_lost"), true);
  assert.equal(rig.encoders.length, 1);
});

test("an ending that was not accepted is reported again", async () => {
  const rig = setup();
  rig.laravel.session.desired = "off";
  rig.laravel.reportStatus = 500;
  await rig.run(5000);
  assert.ok(rig.laravel.reports.filter((report) => report.phase === "ended").length >= 2);
});

test("after a stop the end scene is shown and then the encoder is closed", async () => {
  const rig = setup();
  await rig.run(200);
  rig.encoders[0].onLive();
  await rig.run(200, {});
  rig.laravel.session = { ...rig.laravel.session, revision: 2, desired: "off" };
  await rig.run(1200, { scene: 1 });
  assert.equal(rig.sent.at(-1), "card");
  await rig.run(1000, { scene: 4 });
  assert.equal(rig.sent.at(-1), "game");
  assert.equal(rig.encoders[0].finished, false);
  await rig.run(4000, { scene: 4 });
  assert.equal(rig.encoders[0].finished, true);
  const total = rig.sent.length;
  await rig.run(500, { scene: 4 });
  assert.equal(rig.sent.length, total);
});

test("without a card no encoder starts and the session fails", async () => {
  const rig = setup({ hasCard: false });
  await rig.run(500);
  assert.equal(rig.encoders.length, 0);
  assert.equal(rig.laravel.reports.some((report) => report.phase === "failed" && report.reason === "card_unavailable"), true);
});

test("the stage state follows the session", async () => {
  const rig = setup();
  assert.deepEqual([rig.broadcast.stageState().scene, rig.broadcast.stageState().revision], ["idle", 0]);
  await rig.run(200);
  const state = rig.broadcast.stageState();
  assert.deepEqual([state.scene, state.revision, state.generation, state.locale], ["match", 1, 1, "uz"]);
});

async function reportsOfEveryPhase() {
  const rig = setup({ stats: { fps: 30, speed: 0.98, dropped: 2, kbps: 8104 } });
  const last = (phase) => rig.laravel.reports.findLast((report) => report.phase === phase);
  const { session } = rig.laravel;
  const reports = {};
  rig.laravel.session = null;
  await rig.run(1000);
  reports.idle = last("idle");
  rig.laravel.session = session;
  await rig.run(1000);
  reports.starting = last("starting");
  rig.encoders[0].onLive();
  await rig.run(3000, {});
  reports.live = last("live");
  rig.encoders[0].onExit("output_closed");
  await rig.run(1000, {});
  reports.starting_again = last("starting");
  await rig.run(2000, {});
  rig.encoders[1].onLive();
  await rig.run(200, {});
  rig.laravel.session = { ...session, revision: 2, desired: "off" };
  await rig.run(3500, { scene: 4 });
  reports.stopping = last("stopping");
  rig.encoders[1].onExit("encoder_exit");
  await rig.run(100);
  reports.ended = last("ended");
  rig.laravel.output = async () => {
    throw new Error("status_500");
  };
  rig.laravel.session = { ...session, id: 13 };
  await rig.run(36000);
  reports.failed = last("failed");
  return reports;
}

test("the reports of every phase are the ones Laravel is tested with", async () => {
  const shared = path.join(__dirname, "../../../tests/Fixtures/live/reports.json");
  assert.deepEqual(await reportsOfEveryPhase(), JSON.parse(fs.readFileSync(shared, "utf8")));
});
