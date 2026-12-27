"use strict";

const crypto = require("node:crypto");
const fs = require("node:fs");
const http = require("node:http");
const path = require("node:path");
const { createNonceBook, liveKey, signReply, verifyRequest } = require("../../../lib/live-signing.cjs");

const FIXTURE = path.join(__dirname, "room");
const FILES = { "/fixture/watch.js": ["watch.js", "text/javascript"] };
const COLORS = ["#c03030", "#30c030", "#3030c0"];

function createFakeRoomSite(options) {
  const { secret } = options;
  const key = liveKey(secret, "live-game:v2");
  const book = createNonceBook(() => Date.now());
  const rooms = new Map();
  const newest = new Map();
  const tickets = [];
  const seen = [];
  const calls = [];
  const strays = [];
  let slot = null;
  let beating = true;
  let broken = false;
  let delay = 0;

  function end(reason) {
    if (slot && slot.stream) {
      slot.stream.write("data: " + JSON.stringify({ closed: reason }) + "\n\n");
      setTimeout((stream) => stream.end(), 100, slot.stream);
    }
    slot = null;
  }

  function answerCall(name, body) {
    if (name === "room") return [404, { error: "room_gone" }];
    if (name === "revoke") {
      if (slot && slot.session === body.session_id) end("revoked");
      return [200, { ok: true }];
    }
    if (typeof body.room !== "string" || typeof body.people !== "string") return [400, { error: "bad_request" }];
    if (body.choice < (newest.get(body.session_id) || 0)) return [409, { error: "stale" }];
    newest.set(body.session_id, body.choice);
    const room = rooms.get(body.room);
    if (!room) return [404, { error: "room_gone" }];
    if (room.people !== body.people) return [409, { error: "people_changed" }];
    if (room.tooLong) return [409, { error: "too_long" }];
    end("replaced");
    const ticket = crypto.randomBytes(32).toString("base64url");
    tickets.push(ticket);
    slot = { ticket, session: body.session_id, choice: body.choice, mark: body.room, stream: null };
    return [200, { ticket, ttl_ms: 30000 }];
  }

  const game = http.createServer((request, response) => {
    const chunks = [];
    request.on("data", (chunk) => chunks.push(chunk));
    request.on("end", () => {
      const body = Buffer.concat(chunks);
      const call = { method: request.method, path: request.url, headers: request.headers, body };
      if (broken || !verifyRequest(key, book, call, Date.now())) {
        response.writeHead(403).end();
        return;
      }
      const name = request.url.split("/").pop();
      const fields = JSON.parse(body.toString("utf8"));
      const [status, answer] = answerCall(name, fields);
      calls.push({ at: Date.now(), name, status, choice: fields.choice });
      const bytes = Buffer.from(JSON.stringify(answer));
      response.writeHead(status, { "X-Live-Signature": signReply(key, { status, nonce: request.headers["x-live-nonce"], body: bytes }) });
      response.end(bytes);
    });
  });

  const stray = http.createServer((request, response) => {
    strays.push(request.url);
    response.end("stray");
  });

  const beats = setInterval(() => {
    if (beating && slot && slot.stream) slot.stream.write('data: {"beat":1}\n\n');
  }, 250);

  function subscribe(ticket, response) {
    if (!slot || slot.ticket !== ticket || slot.stream) {
      response.writeHead(403).end();
      return;
    }
    response.writeHead(200, { "Content-Type": "text/event-stream" });
    slot.stream = response;
    const room = rooms.get(slot.mark);
    response.write("data: " + JSON.stringify({ scene: room.scene, color: room.color, beat: 1 }) + "\n\n");
  }

  return {
    calls,
    seen,
    strays,
    tickets,
    async listen() {
      const ports = [];
      for (const server of [game, stray]) {
        await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
        ports.push(server.address().port);
      }
      return ports;
    },
    close() {
      clearInterval(beats);
      [game, stray].forEach((server) => {
        server.closeAllConnections();
        server.close();
      });
    },
    page(request, response, text) {
      const url = new URL(request.url, "http://site");
      if (url.pathname === "/fixture/stream") subscribe(url.searchParams.get("ticket"), response);
      else if (url.pathname === "/fixture/seen") {
        seen.push({ at: Date.now(), ...JSON.parse(text) });
        response.end();
      } else if (url.pathname === "/fixture/redirect") {
        response.writeHead(302, { Location: url.searchParams.get("to") }).end();
      } else if (url.pathname === "/fixture/film" && options.film) {
        response.writeHead(200, { "Content-Type": "video/webm" }).end(fs.readFileSync(options.film));
      } else if (FILES[url.pathname]) {
        const [name, type] = FILES[url.pathname];
        response.writeHead(200, { "Content-Type": type }).end(fs.readFileSync(path.join(FIXTURE, name)));
      } else if (/^\/[a-z]{2}\/games\/online\/watch$/.test(url.pathname)) {
        const send = () => response.writeHead(200, { "Content-Type": "text/html; charset=utf-8" }).end(fs.readFileSync(path.join(FIXTURE, "watch.html")));
        setTimeout(send, delay);
      } else return false;
      return true;
    },
    addRoom() {
      const mark = crypto.randomBytes(16).toString("hex");
      const people = crypto.randomBytes(16).toString("hex");
      rooms.set(mark, { people, scene: 1, color: COLORS[rooms.size % COLORS.length] });
      return { mark, people };
    },
    room: (mark) => rooms.get(mark),
    removeRoom: (mark) => rooms.delete(mark),
    tell(message) {
      if (slot && slot.stream) slot.stream.write("data: " + JSON.stringify(message) + "\n\n");
    },
    end,
    beat(value) {
      beating = value;
    },
    break(value) {
      broken = value;
    },
    slow(value) {
      delay = value;
    },
    subscribed: () => (slot && slot.stream ? slot.choice : null),
  };
}

module.exports = { createFakeRoomSite };
