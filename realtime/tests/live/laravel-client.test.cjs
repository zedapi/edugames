"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const http = require("node:http");
const { createLaravelClient } = require("../../live/laravel-client.cjs");

const SECRET = "fixture-secret";
const SESSION = { id: 12, revision: 5, desired: "on", hidden: false, source: "demo", locale: "uz", ends_at: 1798353600000 };
const DESIRED = { enabled: true, now: 1798350000000, session: SESSION };

function answering(status, body) {
  const requests = [];
  const client = createLaravelClient({
    appUrl: "https://example.test/",
    secret: SECRET,
    fetch: async (url, options) => {
      requests.push({ url, ...options });
      return new Response(typeof body === "string" ? body : JSON.stringify(body), { status });
    },
  });
  return { client, requests };
}

test("the desired state is read with the secret in a header and redirects refused", async () => {
  const { client, requests } = answering(200, { ...DESIRED, extra: 1 });
  assert.deepEqual(await client.desired(), DESIRED);
  assert.equal(requests[0].url, "https://example.test/api/live/internal/desired");
  assert.equal(requests[0].headers["X-Live-Secret"], SECRET);
  assert.equal(requests[0].redirect, "error");
});

test("anything but a well formed 200 is no good answer", async () => {
  const without = (name) => ({ ...DESIRED, session: { ...SESSION, [name]: undefined } });
  const bodies = ["", "<html>", "null", {}, { ...DESIRED, session: undefined }, { ...DESIRED, enabled: 1 }];
  Object.keys(SESSION).forEach((name) => bodies.push(without(name)));
  bodies.push({ ...DESIRED, session: { ...SESSION, hidden: 0 } }, { ...DESIRED, session: { ...SESSION, desired: "ON" } });
  for (const body of bodies) await assert.rejects(answering(200, body).client.desired(), /malformed/, JSON.stringify(body));
  await assert.rejects(answering(500, DESIRED).client.desired(), /status_500/);
  await assert.rejects(answering(201, DESIRED).client.desired(), /status_201/);
});

test("a late answer is given up", async (t) => {
  const server = http.createServer(() => {});
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => {
    server.closeAllConnections();
    server.close();
  });
  const appUrl = "http://127.0.0.1:" + server.address().port;
  const from = performance.now();
  await assert.rejects(createLaravelClient({ appUrl, secret: SECRET, timeoutMs: 50 }).desired(), /unreachable/);
  assert.ok(performance.now() - from < 1500);
  await assert.rejects(createLaravelClient({ appUrl, secret: SECRET }).desired(), /unreachable/);
  assert.ok(performance.now() - from < 2800);
});

test("a refused output names only the status", async () => {
  const { client, requests } = answering(409, { url: "rtmps://x", key: "fixture-key" });
  await assert.rejects(client.output(12), (error) => error.message === "status_409");
  assert.equal(requests[0].url, "https://example.test/api/live/internal/sessions/12/output");
});

test("a report answers with its status", async () => {
  const { client, requests } = answering(409, {});
  assert.equal(await client.report({ phase: "idle" }), 409);
  assert.equal(requests[0].body, '{"phase":"idle"}');
});

test("a room is read with its known fields and a broken one is no good answer", async () => {
  const room = { choice: 2, mark: "a".repeat(32), people: "b".repeat(32), caption: "7-A" };
  const read = (value, source = "room") => answering(200, { ...DESIRED, session: { ...SESSION, source, room: value } }).client.desired();
  assert.deepEqual((await read({ ...room, pin: "123456" })).session.room, room);
  assert.deepEqual((await read({ choice: 0 })).session.room, { choice: 0, mark: null, people: null, caption: null });
  assert.equal("room" in (await read(room, "demo")).session, false);
  const hear = (sound, source = "room") => answering(200, { ...DESIRED, session: { ...SESSION, source, room, sound } }).client.desired();
  assert.deepEqual((await hear(undefined)).session.sound, { music: true, effects: true });
  assert.deepEqual((await hear({ music: false, effects: true, more: 1 })).session.sound, { music: false, effects: true });
  assert.equal("sound" in (await hear({ music: false, effects: true }, "demo")).session, false);
  for (const sound of [null, true, "on", {}, [], { music: true }, { music: 1, effects: 0 }]) {
    await assert.rejects(hear(sound), /malformed/, JSON.stringify(sound));
  }
  const wrong = [null, undefined, {}, { ...room, choice: -1 }, { ...room, mark: null }, { ...room, people: "x" }, { ...room, caption: "x".repeat(61) }];
  for (const value of wrong) await assert.rejects(read(value), /malformed/, JSON.stringify(value));
});
