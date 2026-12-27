"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const childProcess = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { FRAME_BYTES } = require("../../live/frame-code.cjs");
const { PREVIEW_LIMIT_MS, PREVIEW_MS, createPreview } = require("../../live/preview.cjs");
const { createClock, createSpawn } = require("./support/fakes.cjs");

function setup(t, options = {}) {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-preview-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const file = path.join(directory, "preview.jpg");
  const clock = createClock();
  const spawn = createSpawn();
  const signals = [];
  const lines = [];
  const preview = createPreview({
    file,
    fs,
    spawn,
    mono: clock.mono,
    log: { event: (name) => lines.push(name) },
    signal: (child, name) => signals.push(name),
    ...options,
  });
  return { file, clock, calls: spawn.calls, signals, lines, preview };
}

const frame = (value) => Buffer.alloc(FRAME_BYTES, value);

async function received(child) {
  const chunks = [];
  child.stdin.on("data", (chunk) => chunks.push(chunk));
  await new Promise((resolve) => child.stdin.on("end", resolve));
  return Buffer.concat(chunks);
}

test("a picture is made every two seconds, by one process at a time", (t) => {
  const { clock, calls, preview } = setup(t);
  preview.take(frame(1));
  calls[0].child.leave(0);
  assert.equal(PREVIEW_MS, 2000);
  clock.pass(PREVIEW_MS - 1);
  preview.take(frame(1));
  assert.equal(calls.length, 1);
  clock.pass(1);
  preview.take(frame(1));
  assert.equal(calls.length, 2);
  clock.pass(PREVIEW_MS * 2);
  preview.take(frame(1));
  assert.equal(calls.length, 2);
  calls[1].child.leave(0);
  preview.take(frame(1));
  assert.equal(calls.length, 3);
});

test("the process has its own group, no variables of the supervisor and its own copy of the picture", async (t) => {
  const { calls, preview } = setup(t);
  const bytes = frame(7);
  preview.take(bytes);
  bytes.fill(9);
  const [{ child, args, options }] = calls;
  assert.deepEqual(args.filter((value, index) => args[index - 1] === "-threads"), ["1", "1"]);
  assert.deepEqual([options.detached, Object.keys(options.env).sort()], [true, ["LANG", "PATH"]]);
  const got = await received(child);
  assert.deepEqual([got.length, got.every((byte) => byte === 7)], [FRAME_BYTES, true]);
});

test("a process that hangs is killed after its time, and the next picture gets its turn", (t) => {
  t.mock.timers.enable({ apis: ["setTimeout"] });
  const { clock, calls, signals, lines, preview } = setup(t);
  preview.take(frame(1));
  t.mock.timers.tick(PREVIEW_LIMIT_MS - 1);
  assert.deepEqual(signals, []);
  t.mock.timers.tick(1);
  assert.deepEqual(signals, ["SIGKILL"]);
  calls[0].child.leave(null);
  clock.pass(PREVIEW_LIMIT_MS);
  preview.take(frame(1));
  assert.equal(calls.length, 2);
  calls[1].child.leave(0);
  t.mock.timers.tick(PREVIEW_LIMIT_MS);
  assert.deepEqual([signals, lines], [["SIGKILL"], ["preview_failed"]]);
});

test("a process that cannot start, breaks its pipe or fails is said once and tried again", (t) => {
  const { clock, calls, lines, preview } = setup(t);
  for (const fail of [
    (child) => child.emit("error", new Error("missing")),
    (child) => {
      child.stdin.emit("error", new Error("broken pipe"));
      child.leave(1);
    },
  ]) {
    preview.take(frame(1));
    fail(calls.at(-1).child);
    clock.pass(PREVIEW_MS);
  }
  assert.deepEqual([calls.length, lines], [2, ["preview_failed"]]);
  const refused = setup(t, {
    spawn: () => {
      throw new Error("no more processes");
    },
  });
  refused.preview.take(frame(1));
  refused.clock.pass(PREVIEW_MS);
  refused.preview.take(frame(1));
  assert.deepEqual(refused.lines, ["preview_failed"]);
});

test("a forgotten picture stays away, even when its process finishes late", (t) => {
  const { file, calls, signals, lines, preview } = setup(t);
  fs.writeFileSync(file, "old");
  preview.take(frame(1));
  preview.forget();
  assert.deepEqual([signals, fs.existsSync(file)], [["SIGKILL"], false]);
  fs.writeFileSync(file, "late");
  calls[0].child.leave(0);
  assert.deepEqual([fs.existsSync(file), lines], [false, []]);
  preview.take(frame(1));
  fs.writeFileSync(file, "new");
  calls[1].child.leave(0);
  assert.equal(fs.readFileSync(file, "utf8"), "new");
});

test("the real process leaves one small picture and nothing else", async (t) => {
  let child = null;
  const spawn = (...args) => (child = childProcess.spawn(...args));
  const { file, lines, preview } = setup(t, { spawn });
  preview.take(frame(128));
  await new Promise((resolve) => child.on("exit", resolve));
  const picture = fs.readFileSync(file);
  assert.deepEqual([...picture.subarray(0, 3)], [0xff, 0xd8, 0xff]);
  const size = picture.indexOf(Buffer.from([0xff, 0xc0]));
  assert.deepEqual([picture.readUInt16BE(size + 5), picture.readUInt16BE(size + 7)], [360, 640]);
  assert.deepEqual([fs.readdirSync(path.dirname(file)), lines], [["preview.jpg"], []]);
});
