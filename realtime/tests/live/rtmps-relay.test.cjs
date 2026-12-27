"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { execFileSync, spawn } = require("node:child_process");
const fs = require("node:fs");
const net = require("node:net");
const os = require("node:os");
const path = require("node:path");
const tls = require("node:tls");
const { createRelay } = require("../../live/rtmps-relay.cjs");
const { holdWrites } = require("./support/fakes.cjs");

const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-relay-"));
test.after(() => fs.rmSync(directory, { recursive: true, force: true }));

function certificate(name, host) {
  const key = path.join(directory, name + ".key");
  const cert = path.join(directory, name + ".pem");
  const subject = ["-subj", "/CN=" + host, "-addext", "subjectAltName=DNS:" + host];
  execFileSync(
    "openssl",
    ["req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-keyout", key, "-out", cert, ...subject],
    { stdio: "ignore" },
  );
  return { key: fs.readFileSync(key), cert: fs.readFileSync(cert) };
}

const good = certificate("good", "live.test");
const other = certificate("other", "other.test");

function within(promise) {
  let timer = null;
  const late = new Promise((resolve) => {
    timer = setTimeout(resolve, 3000, "nothing happened");
  });
  return Promise.race([promise, late]).finally(() => clearTimeout(timer));
}

const answerTo = (client) => within(new Promise((resolve) => client.once("data", resolve)));

async function run(t, options) {
  const received = [];
  const sockets = new Set();
  const server = tls.createServer({ ...options.identity, ...options.server }, (socket) => {
    sockets.add(socket);
    socket.on("data", (chunk) => {
      received.push(chunk);
      socket.write("answer");
    });
    socket.on("error", () => {});
  });
  server.on("tlsClientError", () => {});
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  let accepted = 0;
  let relay = null;
  const closed = new Promise((resolve) => {
    relay = createRelay({
      target: { tls: true, host: "127.0.0.1", port: server.address().port },
      servername: "live.test",
      ca: options.ca,
      trusts: options.trusts,
      onAccepted: () => {
        accepted += 1;
      },
      onClosed: resolve,
    });
  });
  const port = await relay.listen();
  const client = net.connect(port, "127.0.0.1");
  client.on("error", () => {});
  client.write("first bytes");
  t.after(() => {
    client.destroy();
    relay.cut();
    sockets.forEach((socket) => socket.destroy());
    server.close();
  });
  return { relay, port, client, closed: within(closed), received, accepted: () => accepted };
}

test("a trusted server for the right name receives the bytes and answers", async (t) => {
  const rig = await run(t, { identity: good, ca: good.cert });
  const answer = await answerTo(rig.client);
  assert.equal(String(answer), "answer");
  assert.equal(Buffer.concat(rig.received).toString(), "first bytes");
  rig.client.end();
  assert.equal(await rig.closed, "encoder_closed");
});

test("an untrusted certificate is refused with nothing forwarded", async (t) => {
  const rig = await run(t, { identity: good });
  assert.equal(await rig.closed, "tls_refused");
  assert.equal(rig.relay.forwarded(), 0);
  assert.equal(rig.received.length, 0);
});

test("a trusted certificate for another host is refused with nothing forwarded", async (t) => {
  const rig = await run(t, { identity: other, ca: other.cert });
  assert.equal(await rig.closed, "tls_refused");
  assert.equal(rig.relay.forwarded(), 0);
  assert.equal(rig.received.length, 0);
});

test("a server that offers only TLS 1.1 is refused", async (t) => {
  const old = { minVersion: "TLSv1.1", maxVersion: "TLSv1.1", ciphers: "DEFAULT@SECLEVEL=0" };
  const rig = await run(t, { identity: good, ca: good.cert, server: old });
  assert.equal(await rig.closed, "tls_refused");
  assert.equal(rig.received.length, 0);
});

function bind(port) {
  const server = net.createServer();
  return new Promise((resolve) => {
    server.once("error", (error) => resolve(error.code));
    server.listen(port, "127.0.0.1", () => server.close(() => resolve("bound")));
  });
}

test("the relay keeps its port and drops a second client until it closes", async (t) => {
  const rig = await run(t, { identity: good, ca: good.cert });
  await answerTo(rig.client);
  assert.equal(await bind(rig.port), "EADDRINUSE");
  const second = net.connect(rig.port, "127.0.0.1");
  second.on("error", () => {});
  second.write("stranger");
  t.after(() => second.destroy());
  assert.equal(await within(new Promise((resolve) => second.once("close", () => resolve("dropped")))), "dropped");
  rig.client.write(" and more");
  await answerTo(rig.client);
  assert.equal(Buffer.concat(rig.received).toString(), "first bytes and more");
  assert.equal(rig.accepted(), 1);
  rig.relay.cut();
  assert.equal(await rig.closed, "cut");
  assert.equal(await bind(rig.port), "bound");
});

test("the port is still held at the moment the closing is announced", async () => {
  let taken = null;
  const relay = createRelay({
    target: { tls: true, host: "127.0.0.1", port: 9 },
    onAccepted() {},
    onClosed: () => {
      taken = execFileSync(process.execPath, [
        "-e",
        'require("net").createServer().on("error", (error) => console.log(error.code)).listen(Number(process.argv[1]), "127.0.0.1", () => { console.log("bound"); process.exit(); })',
        String(port),
      ]);
    },
  });
  const port = await relay.listen();
  relay.cut();
  assert.equal(String(taken).trim(), "EADDRINUSE");
});

test("a stranger that comes first is dropped and the encoder still gets its place", async (t) => {
  const verdicts = [false, true];
  const rig = await run(t, { identity: good, ca: good.cert, trusts: () => verdicts.shift() });
  const dropped = await within(new Promise((resolve) => rig.client.once("close", () => resolve("dropped"))));
  assert.deepEqual([dropped, rig.accepted(), rig.relay.closed()], ["dropped", 0, false]);
  const encoder = net.connect(rig.port, "127.0.0.1");
  encoder.on("error", () => {});
  t.after(() => encoder.destroy());
  encoder.write("the encoder");
  assert.equal(String(await answerTo(encoder)), "answer");
  assert.deepEqual([Buffer.concat(rig.received).toString(), rig.accepted()], ["the encoder", 1]);
});

test("a client of another user is a stranger", { skip: process.getuid() !== 0 && "needs root to change the user" }, async (t) => {
  let accepted = 0;
  const relay = createRelay({ target: { tls: true, host: "127.0.0.1", port: 9 }, onAccepted: () => (accepted += 1), onClosed() {} });
  const port = await relay.listen();
  t.after(relay.cut);
  const script = "exec 3<>/dev/tcp/127.0.0.1/" + port + "; cat <&3; echo dropped";
  const stranger = spawn("bash", ["-c", script], { uid: 65534, gid: 65534, stdio: ["ignore", "pipe", "ignore"] });
  t.after(() => stranger.kill("SIGKILL"));
  assert.equal(String(await within(new Promise((resolve) => stranger.stdout.once("data", resolve)))).trim(), "dropped");
  assert.equal(accepted, 0);
});

test("cutting the relay drops both sides at once", async (t) => {
  const rig = await run(t, { identity: good, ca: good.cert });
  await answerTo(rig.client);
  const gone = new Promise((resolve) => rig.client.once("close", resolve));
  rig.relay.cut();
  await within(gone);
  assert.equal(rig.client.destroyed, true);
});

function slowOutput(t) {
  const connect = tls.connect;
  let release = null;
  t.mock.method(tls, "connect", (options) => {
    const socket = connect(options);
    release = holdWrites(socket);
    return socket;
  });
  return () => release();
}

test("an encoder that resets its connection does not take the bytes already sent with it", async (t) => {
  const release = slowOutput(t);
  const rig = await run(t, { identity: good, ca: good.cert });
  await within(new Promise((resolve) => setInterval(() => rig.relay.forwarded() && resolve(), 10).unref()));
  rig.client.resetAndDestroy();
  await new Promise((resolve) => setTimeout(resolve, 100));
  const from = performance.now();
  release();
  assert.equal(await rig.closed, "encoder_closed");
  assert.ok(performance.now() - from < 1000);
  await new Promise((resolve) => setTimeout(resolve, 50));
  assert.equal(Buffer.concat(rig.received).toString(), "first bytes");
});

test("a server that takes nothing more is given up after two seconds", async (t) => {
  slowOutput(t);
  const rig = await run(t, { identity: good, ca: good.cert });
  await within(new Promise((resolve) => setInterval(() => rig.relay.forwarded() && resolve(), 10).unref()));
  const from = performance.now();
  rig.client.destroy();
  assert.equal(await rig.closed, "encoder_closed");
  assert.ok(performance.now() - from >= 1900);
});

test("a close asked for during the handshake keeps the answers from the encoder", async (t) => {
  const rig = await run(t, { identity: good, ca: good.cert });
  let answers = 0;
  rig.client.on("data", () => {
    answers += 1;
  });
  rig.relay.dropAnswers();
  await within(new Promise((resolve) => setInterval(() => rig.received.length && resolve(), 10).unref()));
  await new Promise((resolve) => setTimeout(resolve, 100));
  assert.deepEqual([rig.received.length, answers], [1, 0]);
});
