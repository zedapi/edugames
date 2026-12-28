"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const net = require("node:net");
const os = require("node:os");
const path = require("node:path");
const { FRAME_BYTES } = require("../../live/frame-code.cjs");
const { startSupervisor } = require("../../live/supervisor.cjs");
const { createFakeLaravel } = require("./support/fake-laravel.cjs");
const { createSpawn } = require("./support/fakes.cjs");
const { signedCall } = require("./support/signed-call.cjs");

const SECRET = "fixture-secret-not-real-0123456789";

test("the secret never reaches the log", async (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-supervisor-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const lines = [];
  const start = startSupervisor({
    env: {
      LIVE_BROADCAST_SECRET: SECRET,
      LIVE_APP_URL: "http://127.0.0.1:9",
      LIVE_CHROMIUM_PATH: process.execPath,
      LIVE_RUNTIME_DIR: directory,
    },
    stageDir: path.join(directory, "absent"),
    spawn: () => {
      throw new Error("first " + SECRET);
    },
    write: (line) => lines.push(line),
  });
  await assert.rejects(start, /stage_missing/);
  assert.equal(JSON.parse(lines[0]).reason, "first [hidden]");
});

async function freePort() {
  const server = net.createServer();
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const { port } = server.address();
  await new Promise((resolve) => server.close(resolve));
  return String(port);
}

async function until(check) {
  const deadline = Date.now() + 5000;
  while (!check() && Date.now() < deadline) await new Promise((resolve) => setTimeout(resolve, 10));
  assert.ok(check(), "waited too long for " + check);
}

test("the preview is made of what the encoder was given, and leaves with it", async (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-supervisor-"));
  const laravel = createFakeLaravel({ secret: SECRET, key: "fixture-key-0000-1111" });
  const file = path.join(directory, "preview.jpg");
  const output = path.join(directory, "out.flv");
  const calls = createSpawn();
  const killed = [];
  const lines = [];
  const spawn = (command, args, options) => {
    const child = calls(command, args, options);
    child.kill = () => {
      killed.push(child);
      if (!args.at(-1).startsWith(output)) child.leave(null);
    };
    if (args.some((value) => value.endsWith("audio.mp3"))) setImmediate(() => child.leave(1));
    if (args.some((value) => value.endsWith("card.png"))) {
      child.stdout.on("end", () => child.leave(0));
      child.stdout.end(Buffer.alloc(FRAME_BYTES, 1));
    }
    return child;
  };
  const made = (target) => calls.calls.filter((call) => call.args.at(-1).startsWith(target)).map((call) => call.child);
  const controlPort = await freePort();
  const supervisor = await startSupervisor({
    env: {
      LIVE_BROADCAST_SECRET: SECRET,
      LIVE_APP_URL: "http://127.0.0.1:" + (await laravel.listen()),
      LIVE_CHROMIUM_PATH: process.execPath,
      LIVE_RUNTIME_DIR: directory,
      LIVE_STAGE_PORT: await freePort(),
      LIVE_CONTROL_PORT: controlPort,
      LIVE_TEST_OUTPUT: output,
    },
    waitingDir: path.join(directory, "absent"),
    spawn,
    write: (line) => lines.push(line),
  });
  assert.ok(lines.some((line) => line.includes('"tape_failed"')));
  t.after(() => {
    laravel.close();
    fs.rmSync(directory, { recursive: true, force: true });
  });
  const state = await signedCall("http://127.0.0.1:" + controlPort, { secret: SECRET, path: "/state" });
  assert.equal(state.json().sound_switches, true);
  laravel.set({ id: 12, revision: 1, desired: "on", hidden: true, source: "demo", locale: "uz", ends_at: Date.now() + 60000 });
  await until(() => made(file).length === 1);
  fs.writeFileSync(file, "picture");
  made(output)[0].leave(1);
  assert.deepEqual([killed.includes(made(file)[0]), fs.existsSync(file)], [true, false]);

  await until(() => made(file).length === 2);
  fs.writeFileSync(file, "picture");
  supervisor.kill();
  assert.deepEqual([killed.includes(made(file)[1]), fs.existsSync(file)], [true, false]);
  made(output)[1].leave(null);
  await supervisor.stop();
});

test("the music of the service reaches the encoder while no match is chosen", async (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-supervisor-"));
  const laravel = createFakeLaravel({ secret: SECRET, key: "fixture-key-0000-1111" });
  const output = path.join(directory, "out.flv");
  const calls = createSpawn();
  let loudest = 0;
  const spawn = (command, args, options) => {
    const child = calls(command, args, options);
    child.kill = () => child.leave(null);
    const answer = (bytes) => {
      child.stdout.on("end", () => child.leave(0));
      child.stdout.end(bytes);
    };
    if (args.some((value) => value.endsWith("card.png"))) answer(Buffer.alloc(FRAME_BYTES, 1));
    if (args.some((value) => value.endsWith("audio.mp3"))) answer(Buffer.alloc(6 * 44100 * 4, 0x20));
    if (args.at(-1).startsWith(output)) {
      child.stdio[4].on("data", (bytes) => {
        for (let at = 0; at + 1 < bytes.length; at += 2) loudest = Math.max(loudest, bytes.readInt16LE(at));
      });
    }
    return child;
  };
  const supervisor = await startSupervisor({
    env: {
      LIVE_BROADCAST_SECRET: SECRET,
      LIVE_APP_URL: "http://127.0.0.1:" + (await laravel.listen()),
      LIVE_CHROMIUM_PATH: process.execPath,
      LIVE_RUNTIME_DIR: directory,
      LIVE_STAGE_PORT: await freePort(),
      LIVE_CONTROL_PORT: await freePort(),
      LIVE_TEST_OUTPUT: output,
    },
    waitingDir: path.join(directory, "absent"),
    spawn,
    write() {},
  });
  t.after(async () => {
    supervisor.kill();
    await supervisor.stop();
    laravel.close();
    fs.rmSync(directory, { recursive: true, force: true });
  });
  const room = { choice: 0, mark: null, people: null, caption: null };
  laravel.set({ id: 12, revision: 1, desired: "on", hidden: false, source: "room", locale: "uz", ends_at: Date.now() + 60000, room });
  const wanted = 0x2020 * 0.16 * 10 ** (6 / 20);
  await until(() => Math.abs(loudest - wanted) <= 1);
});
