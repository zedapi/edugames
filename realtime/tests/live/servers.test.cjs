"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const net = require("node:net");
const path = require("node:path");
const { MAX_CONNECTIONS: CONTROL_LIMIT, createControlServer } = require("../../live/control-server.cjs");
const { MAX_CONNECTIONS: STAGE_LIMIT, createStateServer } = require("../../live/state-server.cjs");
const { signedCall, signedHeaders } = require("./support/signed-call.cjs");

const SECRET = "fixture-secret";

async function open(t, server) {
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => {
    server.closeAllConnections();
    server.close();
  });
  return "http://127.0.0.1:" + server.address().port;
}

async function openControl(t, options = {}) {
  const commands = [];
  const base = await open(
    t,
    createControlServer({
      now: () => Date.now(),
      secret: SECRET,
      control: async (command) => {
        commands.push(command);
        return { status: 200, body: { version: 2, applied: true, shown: "card", revision: 6, applied_at: 1 } };
      },
      preview: async () => null,
      state: async () => ({ sound: true, game: false }),
      health: () => ({ ok: true }),
      ...options,
    }),
  );
  const send = (body, changes) =>
    signedCall(base, { secret: SECRET, method: body === undefined ? "GET" : "POST", path: "/control", body, ...changes });
  const raw = (headers, body = COMMAND) => fetch(base + "/control", { method: "POST", headers, body }).then((answer) => answer.status);
  return { base, commands, send, raw };
}

const ORDER = { id: 12, revision: 6, desired: "on", hidden: true, source: "demo", locale: "uz" };
const COMMAND = JSON.stringify({ session: { ...ORDER, ends_at: 5, extra: 1 } });
const good = (changes) => signedHeaders({ secret: SECRET, method: "POST", path: "/control", body: COMMAND, ...changes });

test("a call without a signature or with a wrong one is refused without a signed answer", async (t) => {
  const rig = await openControl(t);
  const answers = [
    {},
    good({ secret: "another-secret" }),
    good({ label: "live-game:v2" }),
    good({ path: "/preview.jpg" }),
    good({ method: "GET" }),
    good({ body: COMMAND + " " }),
    { ...good(), "X-Live-Nonce": "0".repeat(32) },
    { ...good(), "X-Live-Signature": good()["X-Live-Signature"].toUpperCase() },
    { "X-Live-Secret": SECRET, "X-Live-Control": SECRET },
  ];
  for (const headers of answers) {
    const answer = await fetch(rig.base + "/control", { method: "POST", headers, body: COMMAND });
    assert.deepEqual([answer.status, answer.headers.get("x-live-signature")], [403, null]);
  }
  for (const target of ["/preview.jpg", "/state", "/other"]) assert.equal((await fetch(rig.base + target)).status, 403);
  assert.deepEqual(rig.commands, []);
});

test("a call is good once and only close to its time", async (t) => {
  const rig = await openControl(t);
  const headers = good();
  assert.deepEqual([await rig.raw(headers), await rig.raw(headers)], [200, 403]);
  assert.equal(await rig.raw(good({ time: Date.now() - 11000 })), 403);
  assert.equal(await rig.raw(good({ time: Date.now() + 11000 })), 403);
  assert.equal(await rig.raw(good({ time: Date.now() - 8000 })), 200);
  assert.equal(rig.commands.length, 2);
});

test("a raw byte in the signature is refused and the server lives on", async (t) => {
  const rig = await openControl(t);
  const answer = await new Promise((resolve) => {
    const socket = net.connect(Number(new URL(rig.base).port), "127.0.0.1");
    let text = "";
    socket.on("data", (chunk) => (text += chunk.toString("latin1"))).on("close", () => resolve(text));
    const { "X-Live-Time": time, "X-Live-Nonce": nonce } = good({ body: "", method: "GET", path: "/state" });
    const head = "GET /state HTTP/1.1\r\nHost: x\r\nX-Live-Time: " + time + "\r\nX-Live-Nonce: " + nonce;
    socket.write(Buffer.from(head + "\r\nX-Live-Signature: " + "\u00e9".repeat(64) + "\r\n\r\n", "latin1"));
  });
  assert.match(answer, /^HTTP\/1\.1 403 /);
  assert.equal((await rig.send(COMMAND)).status, 200);
});

test("an empty configured secret refuses everything", async (t) => {
  const rig = await openControl(t, { secret: "" });
  assert.equal((await rig.send(COMMAND, { secret: "" })).status, 403);
  assert.deepEqual(rig.commands, []);
});

test("a correct command is passed on with its known fields only and answered with a signature", async (t) => {
  const rig = await openControl(t);
  const answer = await rig.send(COMMAND);
  assert.deepEqual([answer.status, answer.signed], [200, true]);
  assert.deepEqual(answer.json(), { version: 2, applied: true, shown: "card", revision: 6, applied_at: 1 });
  const room = { choice: 3, mark: "a".repeat(32), people: "b".repeat(32), caption: "7-A \u2014 7-B" };
  await rig.send(JSON.stringify({ session: { ...ORDER, source: "room", room: { ...room, pin: 1 } } }));
  assert.deepEqual(rig.commands, [ORDER, { ...ORDER, source: "room", room, sound: { music: true, effects: true } }]);
});

test("malformed and oversized commands are refused", async (t) => {
  const rig = await openControl(t);
  const room = { choice: 1, mark: "a".repeat(32), people: "b".repeat(32), caption: null };
  const wrong = [
    { id: "12" },
    { revision: -1 },
    { desired: "maybe" },
    { hidden: "false" },
    { locale: "fr" },
    { source: "room" },
    { source: "room", room: null },
    { source: "room", room: { ...room, choice: "1" } },
    { source: "room", room: { ...room, mark: null } },
    { source: "room", room: { ...room, people: "B".repeat(32) } },
    { source: "room", room: { ...room, mark: ["a".repeat(32)] } },
    { source: "room", room: { ...room, caption: "x".repeat(61) } },
    { source: "room", room: { ...room, caption: 5 } },
    { source: "room", room, sound: { music: true } },
  ].map((fields) => JSON.stringify({ session: { ...ORDER, ...fields } }));
  for (const body of ["", "null", "{", "{}", JSON.stringify(ORDER), ...wrong]) assert.equal((await rig.send(body)).status, 422, body);
  assert.equal((await rig.send(JSON.stringify({ session: ORDER, pad: "x".repeat(4096) }))).status, 413);
  assert.deepEqual(rig.commands, []);
});

test("the preview is a picture or 404, the state names the tools, and health needs no signature", async (t) => {
  let picture = null;
  const rig = await openControl(t, { preview: async () => picture });
  const preview = () => rig.send(undefined, { path: "/preview.jpg" });
  assert.equal((await preview()).status, 404);
  picture = Buffer.from([0xff, 0xd8, 0xff]);
  const answer = await preview();
  assert.deepEqual([answer.status, answer.type, answer.signed, answer.bytes.length], [200, "image/jpeg", true, 3]);
  const state = await rig.send(undefined, { path: "/state" });
  assert.deepEqual([state.signed, state.json()], [true, { version: 2, sound: true, game: false }]);
  const health = await fetch(rig.base + "/healthz");
  assert.deepEqual([health.status, (await health.text()).includes(SECRET)], [200, false]);
});

function stageDirectory(t) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), "live-stage-"));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  fs.mkdirSync(path.join(root, "stage", "art"), { recursive: true });
  fs.writeFileSync(path.join(root, "outside.js"), "outside");
  fs.writeFileSync(path.join(root, "stage", "index.html"), "<p>stage</p>");
  fs.writeFileSync(path.join(root, "stage", "art", "a.svg"), "<svg/>");
  fs.writeFileSync(path.join(root, "stage", "notes.md"), "notes");
  fs.writeFileSync(path.join(root, "stage", ".hidden.js"), "hidden");
  fs.symlinkSync(path.join(root, "outside.js"), path.join(root, "stage", "linked.js"));
  return path.join(root, "stage");
}

test("the stage server gives listed files and the state, never cached and under its own policy", async (t) => {
  const base = await open(t, createStateServer({ stageDir: stageDirectory(t), state: () => ({ v: 1 }) }));
  for (const target of ["/", "/art/a.svg", "/state"]) {
    const answer = await fetch(base + target);
    assert.equal(answer.status, 200);
    assert.equal(answer.headers.get("cache-control"), "no-store");
    assert.match(answer.headers.get("content-security-policy"), /^default-src 'none'; script-src 'self';/);
  }
  assert.deepEqual(await (await fetch(base + "/state")).json(), { v: 1 });
});

test("the stage server refuses everything outside its list", async (t) => {
  const base = await open(t, createStateServer({ stageDir: stageDirectory(t), state: () => ({}) }));
  for (const target of ["/notes.md", "/.hidden.js", "/linked.js", "/..%2foutside.js", "/art/", "/control"]) {
    assert.equal((await fetch(base + target)).status, 404, target);
  }
  assert.equal((await fetch(base + "/state", { method: "POST" })).status, 405);
});

async function crowd(t, base, limit) {
  const port = Number(new URL(base).port);
  const open = new Set();
  for (let index = 0; index < limit + 10; index += 1) {
    const socket = net.connect(port, "127.0.0.1");
    socket.on("error", () => {});
    socket.on("close", () => open.delete(socket));
    socket.resume();
    open.add(socket);
    await new Promise((resolve) => socket.once("connect", resolve));
  }
  t.after(() => open.forEach((socket) => socket.destroy()));
  await new Promise((resolve) => setTimeout(resolve, 200));
  return open;
}

test("both servers hold a limited number of connections and let silent ones go", async (t) => {
  const control = await openControl(t);
  const stage = await open(t, createStateServer({ stageDir: stageDirectory(t), state: () => ({}) }));
  const crowds = [await crowd(t, control.base, CONTROL_LIMIT), await crowd(t, stage, STAGE_LIMIT)];
  assert.deepEqual(crowds.map((sockets) => sockets.size), [CONTROL_LIMIT, STAGE_LIMIT]);
  await new Promise((resolve) => setTimeout(resolve, 7000));
  assert.deepEqual(crowds.map((sockets) => sockets.size), [0, 0]);
  assert.equal((await fetch(stage + "/state")).status, 200);
  assert.equal((await fetch(control.base + "/healthz")).status, 200);
});
