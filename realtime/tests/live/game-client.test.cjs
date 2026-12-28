"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const http = require("node:http");
const { createGameClient } = require("../../live/game-client.cjs");
const { createNonceBook, liveKey, signReply, verifyRequest } = require("../../lib/live-signing.cjs");

const SECRET = "fixture-secret";
const TICKET = "t".repeat(43);
const WISH = { session_id: 12, choice: 3, room: "a".repeat(32), people: "b".repeat(32) };

async function setup(t, answer) {
  const calls = [];
  const key = liveKey(SECRET, "live-game:v2");
  const book = createNonceBook(Date.now);
  const server = http.createServer((request, response) => {
    const chunks = [];
    request.on("data", (chunk) => chunks.push(chunk));
    request.on("end", async () => {
      const body = Buffer.concat(chunks);
      const good = verifyRequest(key, book, { method: request.method, path: request.url, headers: request.headers, body }, Date.now());
      calls.push({ path: request.url, good, body: JSON.parse(body.toString("utf8")) });
      const { status, reply, signature, headers = {}, delay = 0 } = await answer(calls.at(-1), calls.length);
      const bytes = Buffer.from(typeof reply === "string" ? reply : JSON.stringify(reply));
      const signed = signReply(key, { status, nonce: request.headers["x-live-nonce"], body: bytes });
      setTimeout(() => {
        response.writeHead(status, { "X-Live-Signature": signature === undefined ? signed : signature, ...headers });
        response.end(bytes);
      }, delay);
    });
  });
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => {
    server.closeAllConnections();
    server.close();
  });
  const client = createGameClient({ now: Date.now, port: server.address().port, secret: SECRET });
  return { calls, client };
}

test("a ticket is asked for with a signature and handed over", async (t) => {
  const { calls, client } = await setup(t, () => ({ status: 200, reply: { ticket: TICKET, ttl_ms: 30000 } }));
  assert.deepEqual(await client.ticket(WISH), { ticket: TICKET });
  assert.deepEqual(calls, [{ path: "/internal/live/v2/ticket", good: true, body: WISH }]);
});

test("a named refusal is passed on", async (t) => {
  const refusals = [
    [404, "room_gone"],
    [409, "people_changed"],
    [409, "too_long"],
    [409, "stale"],
  ];
  const { client } = await setup(t, (_, count) => ({ status: refusals[count - 1][0], reply: { error: refusals[count - 1][1] } }));
  for (const [, refused] of refusals) assert.deepEqual(await client.ticket(WISH), { refused });
});

test("an answer without the right signature, or of another form, is no answer", async (t) => {
  const answers = [
    { status: 200, reply: { ticket: TICKET }, signature: "" },
    { status: 200, reply: { ticket: TICKET }, signature: "0".repeat(64) },
    { status: 409, reply: { error: "people_changed" }, signature: "" },
    { status: 200, reply: { ticket: "short" } },
    { status: 200, reply: "not json" },
    { status: 500, reply: { error: "failed" } },
    { status: 302, reply: {}, headers: { Location: "/internal/live/v2/other" } },
  ];
  const { calls, client } = await setup(t, (_, count) => answers[count - 1]);
  for (const answer of answers) await assert.rejects(client.ticket(WISH), /^Error: unreachable$/, JSON.stringify(answer));
  assert.equal(calls.length, answers.length);
});

test("a revoke waits for the ticket before it, so the last word is the revoke", async (t) => {
  const order = [];
  const { client } = await setup(t, ({ path }) => {
    order.push(path.split("/").pop());
    return path.endsWith("ticket") ? { status: 200, reply: { ticket: TICKET }, delay: 100 } : { status: 200, reply: { ok: true } };
  });
  const ticket = client.ticket(WISH).then(() => order.push("ticket answered"));
  await Promise.all([ticket, client.revoke(12)]);
  assert.deepEqual(order, ["ticket", "ticket answered", "revoke"]);
});

test("the game server answers only with a signed 404 for a room nobody has", async (t) => {
  const answers = [
    { status: 404, reply: { error: "room_gone" } },
    { status: 404, reply: { error: "room_gone" }, signature: "" },
    { status: 200, reply: { room: {} } },
  ];
  const { calls, client } = await setup(t, (_, count) => answers[count - 1]);
  assert.deepEqual([await client.answers(), await client.answers(), await client.answers()], [true, false, false]);
  assert.deepEqual(calls[0].body, { room: "0".repeat(32) });
  assert.equal(await createGameClient({ now: Date.now, port: 0, secret: SECRET }).answers(), false);
});
