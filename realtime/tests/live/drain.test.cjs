"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { execFileSync, spawn } = require("node:child_process");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const tls = require("node:tls");
const { createEncoder } = require("../../live/encoder.cjs");
const { createLog } = require("../../live/log.cjs");
const { createRelay } = require("../../live/rtmps-relay.cjs");
const { createClock, holdWrites } = require("./support/fakes.cjs");

const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-drain-"));
test.after(() => fs.rmSync(directory, { recursive: true, force: true }));
execFileSync(
  "openssl",
  "req -x509 -newkey rsa:2048 -nodes -days 1 -keyout key.pem -out cert.pem -subj /CN=live.test -addext subjectAltName=IP:127.0.0.1".split(
    " ",
  ),
  { cwd: directory, stdio: "ignore" },
);
const identity = {
  key: fs.readFileSync(path.join(directory, "key.pem")),
  cert: fs.readFileSync(path.join(directory, "cert.pem")),
};
const BODY = 100 * 1024;
const TAIL = "goodbye";
const WRITER = `
const socket = require("node:net").connect(Number(process.argv[1]), "127.0.0.1");
socket.resume();
const bytes = Buffer.concat([Buffer.alloc(${BODY}, 1), Buffer.from("${TAIL}")]);
process.stdin.resume().on("end", () => socket.end(bytes, () => process.exit(0)));
`;
const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function until(check) {
  for (let left = 400; left > 0 && !check(); left -= 1) await pause(10);
  return check();
}

async function setup(t) {
  const clock = createClock();
  const state = { received: 0, tail: "", connected: false, closed: false, exits: [], left: false };
  let release = null;
  const connect = tls.connect;
  t.mock.method(tls, "connect", (options) => {
    const output = connect(options);
    release = holdWrites(output);
    return output;
  });
  const server = tls.createServer(identity, (peer) => {
    state.connected = true;
    peer.on("data", (chunk) => {
      peer.write("answer");
      state.received += chunk.length;
      state.tail = (state.tail + chunk.toString("latin1")).slice(-TAIL.length);
    });
    peer.on("error", () => {});
    peer.on("close", () => {
      state.closed = true;
    });
  });
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const encoder = createEncoder({
    target: { kind: "relay", tls: true, host: "127.0.0.1", port: server.address().port, app: "/live2", tcUrl: "rtmps://fixture/live2" },
    key: "fixture-key-0000-1111",
    token: String(Math.random()).slice(2),
    runtimeDir: directory,
    ca: identity.cert,
    createRelay,
    fs,
    log: createLog({ now: clock.now, write() {} }),
    mono: clock.mono,
    spawn: (command, args, options) => {
      const port = new URL(args.find((value) => value.startsWith("rtmp://"))).port;
      const child = spawn(process.execPath, ["-e", WRITER, port], options);
      child.on("exit", () => {
        state.left = true;
      });
      return child;
    },
    onLive() {},
    onExit: (reason) => state.exits.push(reason),
  });
  t.after(() => {
    encoder.kill("test");
    server.close();
  });
  await encoder.start();
  assert.equal(await until(() => state.connected), true);
  return {
    clock,
    encoder,
    state,
    release: () => release(),
  };
}

test("a slow server still receives the last bytes after a requested close", async (t) => {
  const { encoder, state, release } = await setup(t);
  encoder.finish({ drain: true });
  assert.equal(await until(() => state.left), true);
  assert.deepEqual([state.received, state.exits], [0, []]);
  const from = performance.now();
  release();
  assert.equal(await until(() => state.exits.length > 0), true);
  assert.ok(performance.now() - from < 1000);
  assert.equal(await until(() => state.closed), true);
  assert.deepEqual([state.received, state.tail, state.exits], [BODY + TAIL.length, TAIL, ["encoder_exit"]]);
});

test("a kill during the drain cuts at once and ends once", async (t) => {
  const { encoder, state, release } = await setup(t);
  encoder.finish({ drain: true });
  assert.equal(await until(() => state.left), true);
  encoder.kill("shutdown");
  assert.deepEqual(state.exits, ["shutdown"]);
  release();
  assert.equal(await until(() => state.closed), true);
  assert.equal(state.received, 0);
  assert.deepEqual(state.exits, ["shutdown"]);
});
