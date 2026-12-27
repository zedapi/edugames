"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { FINISH_MS, STALL_MS, createEncoder } = require("../../live/encoder.cjs");
const { createLog } = require("../../live/log.cjs");
const { readOutputUrl } = require("../../live/output-target.cjs");
const { createClock, createSpawn, settle } = require("./support/fakes.cjs");

const KEY = "fixture-key-0000-1111";

async function setup(t, target = readOutputUrl("rtmps://a.rtmps.youtube.com:443/live2")) {
  const runtimeDir = fs.mkdtempSync(path.join(os.tmpdir(), "live-encoder-"));
  t.after(() => fs.rmSync(runtimeDir, { recursive: true, force: true }));
  const clock = createClock();
  const spawn = createSpawn();
  const lines = [];
  const log = createLog({ now: clock.now, write: (line) => lines.push(line) });
  const events = [];
  const signals = [];
  let relay = null;
  log.hide(KEY);
  const encoder = createEncoder({
    target,
    key: KEY,
    token: "one",
    runtimeDir,
    fs,
    spawn,
    mono: clock.mono,
    log,
    signal: (child, name) => signals.push(name),
    createRelay: (options) => {
      relay = { ...options, listen: async () => 45678, closed: () => relay.shut, dropAnswers() {}, cut: () => events.push("cut") };
      return relay;
    },
    onLive: () => events.push("live"),
    onExit: (reason) => events.push("exit:" + reason),
  });
  await encoder.start();
  if (relay) relay.shut = false;
  const call = spawn.calls[0];
  const progress = (frame) =>
    call.child.stdio[3].write(
      "frame=" + frame + "\nfps=29.97\nbitrate=8100.4kbits/s\ndrop_frames=2\nspeed=1.004x\nprogress=continue\n",
    );
  return { runtimeDir, clock, call, lines, events, signals, relay, encoder, progress, presets: () => fs.readdirSync(runtimeDir) };
}

test("the log forgets a ticket when it is dead and keeps the key", () => {
  const clock = createClock();
  const lines = [];
  const log = createLog({ now: clock.now, write: (line) => lines.push(line) });
  log.hide(KEY);
  log.hide("ticket-one", 30000);
  const say = () => {
    log.event("said", { text: KEY + " ticket-one" });
    return JSON.parse(lines.at(-1)).text;
  };
  clock.pass(29999);
  assert.equal(say(), "[hidden] [hidden]");
  clock.pass(1);
  assert.equal(say(), "[hidden] ticket-one");
  clock.pass(86400000);
  assert.equal(say(), "[hidden] ticket-one");
});

test("the key travels in a private file only and leaves with the first connection", async (t) => {
  const rig = await setup(t);
  const [name] = rig.presets();
  const file = path.join(rig.runtimeDir, name);
  assert.equal(fs.readFileSync(file, "utf8"), "rtmp_playpath=" + KEY + "\n");
  assert.equal(fs.statSync(file).mode & 0o777, 0o600);
  assert.equal(rig.call.args[rig.call.args.indexOf("-fpre") + 1], file);
  assert.equal(JSON.stringify([rig.call.args, rig.call.options.env]).includes(KEY), false);
  rig.relay.onAccepted();
  assert.deepEqual(rig.presets(), []);
});

test("the key file also leaves when the encoder dies before connecting", async (t) => {
  const rig = await setup(t);
  rig.call.child.leave(1);
  assert.deepEqual(rig.presets(), []);
  assert.deepEqual(rig.events, ["cut", "exit:encoder_exit"]);
});

test("the key is hidden from what the encoder prints", async (t) => {
  const rig = await setup(t);
  rig.call.child.stderr.write("Invalid value " + KEY.slice(0, 9));
  rig.call.child.stderr.write(KEY.slice(9) + " here\n");
  await settle();
  assert.equal(rig.lines.length, 1);
  assert.match(rig.lines[0], /Invalid value \[hidden\] here/);
});

test("children receive no variables of the supervisor", async (t) => {
  const rig = await setup(t);
  assert.deepEqual(Object.keys(rig.call.options.env).sort(), ["LANG", "PATH"]);
});

test("the encoder talks to the loopback relay and names the real server", async (t) => {
  const { args } = (await setup(t)).call;
  assert.ok(args.includes("rtmp://127.0.0.1:45678/live2"));
  assert.equal(args[args.indexOf("-rtmp_tcurl") + 1], "rtmps://a.rtmps.youtube.com:443/live2");
  assert.deepEqual(
    ["-g", "-sc_threshold", "-bf", "-tune", "-profile:v", "-b:v", "-maxrate", "-nal-hrd", "-colorspace"].map((name) => args[args.lastIndexOf(name) + 1]),
    ["60", "0", "0", "zerolatency", "high", "8M", "8M", "cbr", "bt709"],
  );
});

test("the encoder has one output, because a second one holds the picture back", async (t) => {
  for (const target of [undefined, { kind: "file", path: "/tmp/out.flv" }]) {
    const { args } = (await setup(t, target)).call;
    assert.deepEqual(args.filter((value, index) => args[index - 1] === "-map"), ["0:v", "1:a"]);
    assert.equal(args.at(-2), "flv");
    assert.equal(args.join(" ").includes("preview"), false);
  }
});

test("progress is read into numbers and the first frame is announced once", async (t) => {
  const rig = await setup(t);
  rig.progress(0);
  await settle();
  assert.deepEqual(rig.events, []);
  rig.progress(30);
  rig.progress(60);
  await settle();
  assert.deepEqual(rig.events, ["live"]);
  assert.deepEqual(rig.encoder.stats(), { fps: 30, speed: 1, dropped: 2, kbps: 8100 });
});

test("a refused certificate kills the encoder and names the reason", async (t) => {
  const rig = await setup(t);
  rig.relay.onClosed("tls_refused");
  assert.deepEqual(rig.signals, ["SIGKILL"]);
  rig.call.child.leave(1);
  assert.equal(rig.events.at(-1), "exit:tls_refused");
});

test("the encoder is killed before its relay gives up the port", async (t) => {
  const rig = await setup(t);
  rig.signals.push = (name) => rig.events.push(name);
  rig.encoder.kill("encoder_stalled");
  assert.deepEqual(rig.events, ["SIGKILL", "cut"]);
});

test("an encoder without progress is killed", async (t) => {
  const rig = await setup(t);
  rig.progress(30);
  await settle();
  rig.clock.pass(STALL_MS - 1);
  rig.encoder.step();
  assert.deepEqual(rig.signals, []);
  rig.clock.pass(1);
  rig.encoder.step();
  assert.deepEqual(rig.signals, ["SIGKILL"]);
});

test("after a requested close the encoder waits for the relay, once", async (t) => {
  const rig = await setup(t);
  rig.encoder.finish({ drain: true });
  rig.call.child.leave(0);
  assert.deepEqual([rig.events, rig.encoder.pid()], [[], null]);
  rig.relay.onClosed("encoder_closed");
  rig.encoder.finish({ drain: true });
  rig.encoder.kill("shutdown");
  assert.deepEqual(rig.events.filter((event) => event.startsWith("exit")), ["exit:encoder_exit"]);
});

test("nothing is waited for when the relay is already closed or there is none", async (t) => {
  const closed = await setup(t);
  closed.encoder.finish({ drain: true });
  closed.relay.shut = true;
  closed.relay.onClosed("encoder_closed");
  closed.call.child.leave(0);
  assert.equal(closed.events.at(-1), "exit:encoder_exit");
  const file = await setup(t, { kind: "file", path: "/tmp/out.flv" });
  file.encoder.finish({ drain: true });
  file.call.child.leave(0);
  assert.deepEqual(file.events, ["exit:encoder_exit"]);
});

test("a relay that never drains is cut at the same limit as the encoder", async (t) => {
  const rig = await setup(t);
  rig.encoder.finish({ drain: true });
  rig.clock.pass(2000);
  rig.call.child.leave(0);
  rig.clock.pass(FINISH_MS - 2001);
  rig.encoder.step();
  assert.deepEqual(rig.events, []);
  rig.clock.pass(1);
  rig.encoder.step();
  assert.deepEqual([rig.events, rig.signals], [["cut", "cut", "exit:finish_timeout"], []]);
});

test("a hidden broadcast does not wait for the relay, also when it is hidden during the wait", async (t) => {
  const before = await setup(t);
  before.encoder.finish({ drain: false });
  before.call.child.leave(0);
  assert.deepEqual(before.events, ["cut", "exit:encoder_exit"]);
  const during = await setup(t);
  during.encoder.finish({ drain: true });
  during.call.child.leave(0);
  during.encoder.finish({ drain: false });
  assert.deepEqual(during.events, ["cut", "exit:encoder_exit"]);
});

test("closing ends the input and cuts the relay when the encoder does not leave", async (t) => {
  const rig = await setup(t);
  rig.encoder.finish({ drain: true });
  assert.equal(rig.call.child.stdin.writableEnded, true);
  rig.clock.pass(FINISH_MS - 1);
  rig.encoder.step();
  assert.deepEqual(rig.events, []);
  rig.clock.pass(1);
  rig.encoder.step();
  assert.deepEqual([rig.events, rig.signals], [["cut"], ["SIGKILL"]]);
});
