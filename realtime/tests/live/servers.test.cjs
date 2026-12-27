"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const fs = require("node:fs");
const os = require("node:os");
const net = require("node:net");
const path = require("node:path");
const { MAX_CONNECTIONS: CONTROL_LIMIT, controlToken, createControlServer } = require("../../live/control-server.cjs");
const { MAX_CONNECTIONS: STAGE_LIMIT, createStateServer } = require("../../live/state-server.cjs");

const SECRET = "fixture-secret";
const TOKEN = controlToken(SECRET);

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
      secret: SECRET,
      control: async (command) => {
        commands.push(command);
        return { status: 200, body: { applied: true, shown: "card", applied_at: 1 } };
      },
      preview: async () => null,
      health: () => ({ ok: true }),
      ...options,
    }),
  );
  const send = (body, token, target = "/control") =>
    fetch(base + target, {
      method: body === undefined ? "GET" : "POST",
      headers: token === undefined ? {} : { "X-Live-Control": token },
      body,
    });
  return { base, commands, send };
}

const COMMAND = JSON.stringify({ session_id: 12, revision: 6, desired: "on", hidden: true, extra: 1 });

test("control without a secret or with a wrong one is refused", async (t) => {
  const rig = await openControl(t);
  assert.equal((await rig.send(COMMAND)).status, 403);
  assert.equal((await rig.send(COMMAND, TOKEN.toUpperCase())).status, 403);
  assert.equal((await rig.send(COMMAND, "")).status, 403);
  assert.equal((await rig.send(undefined, undefined, "/preview.jpg")).status, 403);
  assert.deepEqual(rig.commands, []);
});

test("the control value is the one of the contract", () => {
  assert.equal(controlToken("a".repeat(32)), "f1ebed030f5336bebeb62026031833654547dd336192a46899777b718605fff7");
});

test("the raw secret opens nothing on the control port, under either name", async (t) => {
  const rig = await openControl(t);
  assert.equal((await rig.send(COMMAND, SECRET)).status, 403);
  for (const value of [SECRET, TOKEN]) {
    const answer = await fetch(rig.base + "/control", { method: "POST", headers: { "X-Live-Secret": value }, body: COMMAND });
    assert.equal(answer.status, 403);
  }
  assert.deepEqual(rig.commands, []);
});

test("an empty configured secret refuses everything", async (t) => {
  const rig = await openControl(t, { secret: "" });
  const guess = crypto.createHmac("sha256", "").update("live-control:v1").digest("hex");
  for (const value of ["", guess]) assert.equal((await rig.send(COMMAND, value)).status, 403);
  assert.deepEqual(rig.commands, []);
});

test("a correct command is passed on with its known fields only", async (t) => {
  const rig = await openControl(t);
  const answer = await rig.send(COMMAND, TOKEN);
  assert.deepEqual([answer.status, await answer.json()], [200, { applied: true, shown: "card", applied_at: 1 }]);
  assert.deepEqual(rig.commands, [{ session_id: 12, revision: 6, desired: "on", hidden: true }]);
});

test("malformed and oversized commands are refused", async (t) => {
  const rig = await openControl(t);
  const bodies = [
    "",
    "null",
    "{",
    JSON.stringify({ session_id: "12", revision: 6, desired: "on", hidden: true }),
    JSON.stringify({ session_id: 12, revision: -1, desired: "on", hidden: true }),
    JSON.stringify({ session_id: 12, revision: 6, desired: "maybe", hidden: true }),
    JSON.stringify({ session_id: 12, revision: 6, desired: "on", hidden: "false" }),
  ];
  for (const body of bodies) assert.equal((await rig.send(body, TOKEN)).status, 422);
  const large = JSON.stringify({ ...JSON.parse(COMMAND), pad: "x".repeat(4096) });
  assert.equal((await rig.send(large, TOKEN)).status, 413);
  assert.deepEqual(rig.commands, []);
});

test("the preview is a picture or 404, and health needs no secret", async (t) => {
  let picture = null;
  const rig = await openControl(t, { preview: async () => picture });
  assert.equal((await rig.send(undefined, TOKEN, "/preview.jpg")).status, 404);
  picture = Buffer.from([0xff, 0xd8, 0xff]);
  const answer = await rig.send(undefined, TOKEN, "/preview.jpg");
  assert.deepEqual([answer.status, answer.headers.get("content-type")], [200, "image/jpeg"]);
  const health = await rig.send(undefined, undefined, "/healthz");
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
