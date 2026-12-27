"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const childProcess = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { buildCard } = require("../../live/card.cjs");
const { FRAME_BYTES, GROUND, LUMA_BYTES } = require("../../live/frame-code.cjs");
const { createLog } = require("../../live/log.cjs");
const { createNotify } = require("../../live/notify.cjs");
const { chromiumArgs, encoderArgs, signalGroup } = require("../../live/processes.cjs");
const { CAPTURE_SILENT_MS, PAGE_SILENT_MS, createStageRig } = require("../../live/stage-rig.cjs");
const { createChild, createClock, createSpawn, settle } = require("./support/fakes.cjs");

function setup(t, config = {}) {
  const runtimeDir = fs.mkdtempSync(path.join(os.tmpdir(), "live-rig-"));
  t.after(() => fs.rmSync(runtimeDir, { recursive: true, force: true }));
  const clock = createClock();
  const spawn = createSpawn();
  const killed = [];
  const events = [];
  let freshAt = null;
  let gap = null;
  const rig = createStageRig({
    config: { runtimeDir, display: ":97", chromiumPath: "/opt/chrome", stagePort: 3400, noSandbox: false, ...config },
    fs,
    spawn,
    mono: clock.mono,
    log: createLog({ now: clock.now, write() {} }),
    assembler: { reset() {}, push: () => events.push("push") },
    freshAt: () => freshAt,
    missing: () => gap,
    onCaptureLost: () => events.push("lost"),
    signal: (child, signal) => {
      killed.push(spawn.calls.find((call) => call.child === child).command + ":" + signal);
      if (signal === "SIGKILL") child.leave(1);
    },
  });
  const ready = async () => {
    rig.want(true);
    rig.step();
    spawn.named("Xvfb").at(-1).child.stdio[3].write("97\n");
    await settle();
    rig.step();
  };
  return { runtimeDir, clock, spawn, killed, events, rig, ready, fresh: () => (freshAt = clock.mono()), miss: (value) => (gap = value) };
}

test("the display is closed to the network and each start has a new cookie", async (t) => {
  const { rig, spawn, runtimeDir, clock, ready } = setup(t);
  await ready();
  const { args } = spawn.named("Xvfb")[0];
  assert.deepEqual(args.slice(0, 8), [":97", "-screen", "0", "1921x1081x24", "-nolisten", "tcp", "-nolisten", "local"]);
  const file = path.join(runtimeDir, "xauthority");
  assert.equal(args[args.indexOf("-auth") + 1], file);
  assert.equal(fs.statSync(file).mode & 0o777, 0o600);
  const first = fs.readFileSync(file);
  assert.equal(args.join(" ").includes(first.subarray(-16).toString("hex")), false);
  spawn.named("Xvfb")[0].child.leave(1);
  clock.pass(1000);
  rig.step();
  assert.equal(spawn.named("Xvfb").length, 2);
  assert.notDeepEqual(fs.readFileSync(file), first);
});

test("the browser waits for the display and runs sandboxed from a fresh profile", async (t) => {
  const { rig, spawn, runtimeDir, clock, ready } = setup(t);
  rig.want(true);
  rig.step();
  rig.step();
  assert.equal(spawn.named("chrome").length, 0);
  await ready();
  const { args, options } = spawn.named("chrome")[0];
  assert.ok(args.includes("--kiosk") && args.includes("--app=http://127.0.0.1:3400/"));
  assert.equal(args.includes("--no-sandbox"), false);
  assert.ok(args.includes("--user-data-dir=" + path.join(runtimeDir, "profile-1")));
  assert.deepEqual(Object.keys(options.env).sort(), ["DISPLAY", "HOME", "LANG", "PATH", "XAUTHORITY"]);
  assert.equal(rig.generation(), 1);
  spawn.named("chrome")[0].child.leave(1);
  clock.pass(1000);
  rig.step();
  assert.equal(rig.generation(), 2);
  assert.ok(spawn.named("chrome")[1].args.includes("--user-data-dir=" + path.join(runtimeDir, "profile-2")));
  assert.equal(spawn.named("ffmpeg").length, 1);
});

test("the sandbox leaves only with the test hook", () => {
  assert.equal(chromiumArgs({ stagePort: 1, profileDir: "/p", noSandbox: true }).includes("--no-sandbox"), true);
});

test("a page that paints no fresh code for long is relaunched", async (t) => {
  const { rig, clock, killed, ready, fresh, spawn } = setup(t);
  await ready();
  clock.pass(10000);
  fresh();
  spawn.named("ffmpeg")[0].child.stdout.write("x");
  await settle();
  clock.pass(PAGE_SILENT_MS - 1);
  spawn.named("ffmpeg")[0].child.stdout.write("x");
  await settle();
  rig.step();
  assert.deepEqual(killed, []);
  clock.pass(1);
  rig.step();
  assert.deepEqual(killed, ["/opt/chrome:SIGKILL"]);
});

test("a page whose fresh frames never become the game is relaunched, no faster than a silent one", async (t) => {
  const { rig, clock, killed, ready, fresh, miss, spawn } = setup(t);
  await ready();
  const from = clock.mono();
  const starts = [];
  const pass = async (ms, missing) => {
    for (let left = ms; left > 0; left -= 500) {
      clock.pass(500);
      fresh();
      spawn.named("ffmpeg").at(-1).child.stdout.write("x");
      await settle();
      miss(missing ? { since: from, until: clock.mono() } : null);
      const before = spawn.named("chrome").length;
      rig.step();
      if (spawn.named("chrome").length > before) starts.push(clock.mono() - from);
    }
  };
  await pass(60000, false);
  miss({ since: clock.mono() - PAGE_SILENT_MS + 1, until: clock.mono() });
  rig.step();
  assert.deepEqual(killed, []);
  miss({ since: clock.mono() - PAGE_SILENT_MS, until: clock.mono() });
  rig.step();
  assert.deepEqual(killed, ["/opt/chrome:SIGKILL"]);
  await pass(120000, true);
  assert.deepEqual(
    starts.map((at, index) => at - (starts[index - 1] || 60000)),
    [1000, 17000, 19000, 23000, 30000, 30000],
  );
});

test("a capture that stops delivering is dropped and started again", async (t) => {
  const { rig, clock, killed, events, ready, spawn } = setup(t);
  await ready();
  clock.pass(CAPTURE_SILENT_MS);
  rig.step();
  assert.deepEqual(killed, ["ffmpeg:SIGKILL"]);
  assert.deepEqual(events, ["lost"]);
  spawn.named("ffmpeg")[0].child.stdout.write("late");
  await settle();
  assert.deepEqual(events, ["lost"]);
  clock.pass(1000);
  rig.step();
  assert.equal(spawn.named("ffmpeg").length, 2);
});

test("an ended session stops the browser and the capture before the display", async (t) => {
  const { rig, killed, ready, spawn } = setup(t);
  await ready();
  rig.want(false);
  rig.step();
  rig.step();
  assert.deepEqual(killed, ["ffmpeg:SIGTERM", "/opt/chrome:SIGTERM"]);
  spawn.named("ffmpeg")[0].child.leave(0);
  spawn.named("chrome")[0].child.leave(0);
  rig.step();
  assert.equal(killed.at(-1), "Xvfb:SIGTERM");
  spawn.named("Xvfb")[0].child.leave(0);
  assert.equal(rig.idle(), true);
  assert.equal(spawn.calls.length, 3);
});

test("the committed card becomes one picture on the ground colour without a code", async () => {
  const card = await buildCard({ spawn: childProcess.spawn, source: path.join(__dirname, "../../live/card.png") });
  assert.equal(card.length, FRAME_BYTES);
  assert.deepEqual([card[0], card[LUMA_BYTES], card[LUMA_BYTES * 1.25]], [GROUND.y, GROUND.u, GROUND.v]);
  assert.ok(card.subarray(0, LUMA_BYTES).includes(235));
  assert.equal(card[LUMA_BYTES - 1], GROUND.y);
});

test("a card of the wrong size or from a failed run is refused", async () => {
  for (const [sizes, code] of [
    [[FRAME_BYTES, 1], 0],
    [[FRAME_BYTES - 1], 0],
    [[FRAME_BYTES], 1],
  ]) {
    const child = createChild(1);
    const card = buildCard({ spawn: () => child, source: "card.png" });
    for (const size of sizes) {
      child.stdout.write(Buffer.alloc(size));
      await settle();
    }
    child.leave(code);
    await assert.rejects(card, /card_unavailable/);
  }
});

test("systemd hears a heartbeat only while the steps keep coming", () => {
  const clock = createClock();
  const spawn = createSpawn();
  const notify = createNotify({ spawn, mono: clock.mono, socket: "/run/notify" });
  notify.ready();
  for (let index = 0; index < 100; index += 1) {
    clock.pass(50);
    notify.beat();
  }
  const sent = spawn.calls.map((call) => call.args[0]);
  assert.deepEqual(sent, ["READY=1", "WATCHDOG=1", "WATCHDOG=1"]);
  assert.deepEqual(Object.keys(spawn.calls[0].options.env), ["NOTIFY_SOCKET"]);
  clock.pass(9000);
  notify.beat();
  assert.equal(spawn.calls.length, 3);
  createNotify({ spawn, mono: clock.mono }).ready();
  assert.equal(spawn.calls.length, 3);
});

async function displayAnswers(t, chunks) {
  const rig = setup(t);
  rig.rig.want(true);
  rig.rig.step();
  for (const chunk of chunks) {
    const [call] = rig.spawn.named("Xvfb");
    call.child.stdio[3].write(chunk);
    await settle();
  }
  rig.rig.step();
  return { killed: rig.killed, browsers: rig.spawn.named("chrome").length };
}

test("the display number is read whole, however it is cut into pieces", async (t) => {
  for (const chunks of [["97", "\n"], ["9", "7", "\n"], ["97\n", "\n"]]) {
    assert.deepEqual(await displayAnswers(t, chunks), { killed: [], browsers: 1 }, JSON.stringify(chunks));
  }
  assert.deepEqual(await displayAnswers(t, ["97"]), { killed: [], browsers: 0 });
});

test("another display number, or an answer without an end, stops the display", async (t) => {
  for (const chunks of [["98", "\n"], ["97", "1\n"], ["9".repeat(17)]]) {
    assert.deepEqual(await displayAnswers(t, chunks), { killed: ["Xvfb:SIGKILL"], browsers: 0 }, JSON.stringify(chunks));
  }
});

function alive(pid) {
  try {
    return fs.readFileSync("/proc/" + pid + "/stat", "utf8").split(") ")[1][0] !== "Z";
  } catch (_) {
    return false;
  }
}

async function eventually(check) {
  for (let left = 100; left > 0 && !check(); left -= 1) await new Promise((resolve) => setTimeout(resolve, 20));
  return check();
}

test("a signal reaches the leader and its child, and a group that has left gets none", async (t) => {
  const leader = childProcess.spawn("sh", ["-c", "sleep 30 & echo $!; wait"], {
    detached: true,
    stdio: ["ignore", "pipe", "ignore"],
  });
  const left = new Promise((resolve) => leader.once("exit", (code, signal) => resolve(signal)));
  const child = Number(await new Promise((resolve) => leader.stdout.once("data", resolve)));
  t.after(() => alive(child) && process.kill(child, "SIGKILL"));
  assert.deepEqual([alive(leader.pid), alive(child)], [true, true]);
  signalGroup(leader, "SIGKILL");
  assert.equal(await left, "SIGKILL");
  assert.equal(await eventually(() => !alive(child)), true);
  const kill = t.mock.method(process, "kill", () => true);
  signalGroup(leader, "SIGKILL");
  assert.equal(kill.mock.callCount(), 0);
});

test("the encoder takes its sound from the second pipe for every kind of broadcast", () => {
  const args = encoderArgs({ file: "/tmp/out.flv" }).join(" ");
  assert.ok(args.includes("-i pipe:0 -probesize 32 -analyzeduration 0 -f s16le -ar 44100 -ac 2 -i pipe:4"));
  assert.equal(args.includes("lavfi"), false);
  assert.match(args, /-preset veryfast -threads 1 -tune zerolatency/);
});
