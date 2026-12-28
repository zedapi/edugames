"use strict";

const crypto = require("node:crypto");
const { fork } = require("node:child_process");
const fs = require("node:fs");
const http = require("node:http");
const net = require("node:net");
const os = require("node:os");
const path = require("node:path");
const { io: openClient } = require("socket.io-client");
const { liveKey, sameSignature, signReply, signRequest } = require("../../lib/live-signing.cjs");

const REALTIME = path.resolve(__dirname, "../..");
const TOKEN_SECRET = "s".repeat(40);
const LIVE_SECRET = "l".repeat(40);
const KEY = liveKey(LIVE_SECRET, "live-game:v2");
const PICTURE = "https://pictures.example/";

function bank(size, prefix = "Savol") {
  return Array.from({ length: size }, (_, index) => ({
    id: index + 1,
    text: prefix + " " + (index + 1),
    correct: "right-" + (index + 1),
    options: ["right-" + (index + 1), "wrong-a", "wrong-b", "wrong-c"],
    imageUrl: index === 0 ? "" : PICTURE + (index + 1) + ".png",
    ...(index === 0 ? { imageUnavailable: true } : {}),
  }));
}

function listen(server) {
  return new Promise((resolve) => server.listen(0, "127.0.0.1", () => resolve(server.address().port)));
}

async function freePort() {
  const probe = net.createServer();
  const port = await listen(probe);
  await new Promise((resolve) => probe.close(resolve));
  return port;
}

async function until(check, label, timeoutMs = 6000) {
  const deadline = Date.now() + timeoutMs;
  while (!(await check())) {
    if (Date.now() > deadline) throw new Error("timed out waiting for " + label);
    await new Promise((resolve) => setTimeout(resolve, 10));
  }
}

function pause(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function hmac(text) {
  return crypto.createHmac("sha256", TOKEN_SECRET).update(text).digest("hex");
}

function mintToken(claims) {
  const now = Math.floor(Date.now() / 1000);
  const payload = {
    uid: 0,
    uname: "",
    role: "guest",
    support_admin: false,
    sid: hmac("session-1"),
    gid: "",
    iat: now,
    exp: now + 300,
    nonce: crypto.randomBytes(8).toString("hex"),
    aud: "online-game",
    purpose: "socket-auth",
    ...claims,
  };
  const part = Buffer.from(JSON.stringify(payload)).toString("base64url");
  return part + "." + hmac(part);
}

function rawRequest(port, options, body) {
  return new Promise((resolve, reject) => {
    const req = http.request({ host: "127.0.0.1", port, agent: false, method: "POST", ...options }, (res) => {
      const chunks = [];
      res.on("data", (chunk) => chunks.push(chunk));
      res.on("end", () =>
        resolve({ status: res.statusCode, headers: res.headers, text: Buffer.concat(chunks).toString("utf8") }));
      res.on("error", reject);
    });
    req.on("error", reject);
    req.setTimeout(3000, () => req.destroy(new Error("no answer")));
    req.end(body);
  });
}

async function startGame(t, options = {}) {
  const sets = options.sets || { 3: bank(8) };
  const app = http.createServer((req, res) => {
    const id = req.url.match(/content-sets\/(\d+)/);
    res.setHeader("Content-Type", "application/json");
    res.end(JSON.stringify({ subject: { id: Number(id[1]), name: "To'plam " + id[1], language: "uz" }, questions: sets[id[1]] }));
  });
  const appPort = await listen(app);
  const port = await freePort();
  const folder = fs.mkdtempSync(path.join(os.tmpdir(), "online-live-"));
  fs.writeFileSync(path.join(folder, "empty.env"), "");
  const child = fork(path.join(options.realtime || REALTIME, "online-game-server.cjs"), [], {
    cwd: folder,
    execArgv: ["--require", path.join(__dirname, "online-live-preload.cjs")],
    env: {
      PATH: process.env.PATH,
      GAME_ONLINE_ENV: path.join(folder, "empty.env"),
      GAME_ONLINE_TOKEN_SECRET: TOKEN_SECRET,
      GAME_ONLINE_INTERNAL_SECRET: "i".repeat(40),
      GAME_ONLINE_APP_URL: "http://127.0.0.1:" + appPort,
      GAME_ONLINE_PORT: String(port),
      TEST_APP_PORT: String(appPort),
      LIVE_BROADCAST_ENABLED: "true",
      LIVE_BROADCAST_SECRET: LIVE_SECRET,
      ...options.env,
    },
    stdio: ["ignore", "pipe", "pipe", "ipc"],
  });
  const clients = [];
  const waiting = new Map();
  const game = { child, port, log: "", exited: null, codes: new Set() };
  let shift = 0;
  let asked = 0;
  child.stdout.on("data", (chunk) => (game.log += chunk));
  child.stderr.on("data", (chunk) => (game.log += chunk));
  child.on("exit", (code) => (game.exited = code));
  child.on("message", (message) => waiting.get(message.answer)(message));

  function ask(message) {
    return new Promise((resolve) => {
      asked += 1;
      waiting.set(asked, resolve);
      child.send({ ...message, id: asked });
    });
  }

  t.after(async () => {
    clients.forEach((client) => client.disconnect());
    const alive = game.exited === null && child.signalCode === null;
    const seen = alive ? await ask({}) : null;
    if (alive) {
      const ended = new Promise((resolve) => child.once("exit", resolve));
      child.kill("SIGKILL");
      await ended;
    }
    await new Promise((resolve) => app.close(resolve));
    fs.rmSync(folder, { recursive: true, force: true });
    if (!alive && !game.stopping) throw new Error("the game server stopped: " + game.log);
    if (seen && (seen.refused.length || seen.drivers)) throw new Error("a real driver or address was used");
    for (const code of game.codes) if (game.log.includes(code)) throw new Error("the log holds the code of a room");
  });

  function open(namespace, auth, transports = ["websocket"]) {
    const client = openClient("http://127.0.0.1:" + port + namespace, {
      auth: { proto: 2, ...auth },
      transports,
      reconnection: false,
      forceNew: true,
      timeout: 5000,
      extraHeaders: { origin: "http://127.0.0.1:" + appPort },
    });
    clients.push(client);
    client.on("room:alive", (answer) => answer());
    client.events = [];
    client.frames = [];
    client.onAny((name, payload) => client.events.push([name, payload]));
    client.io.engine.on("packet", (packet) => client.frames.push(String(packet.data || "")));
    client.of = (name) => client.events.filter((event) => event[0] === name).map((event) => event[1]);
    client.last = (name) => client.of(name).at(-1);
    client.ended = null;
    client.on("disconnect", (reason) => (client.ended = reason));
    client.settled = new Promise((resolve) => {
      client.once("connect", () => resolve("connected"));
      client.once("connect_error", (error) => resolve(error.message));
    });
    client.ask = (name, payload = {}) => client.timeout(3000).emitWithAck(name, payload);
    return client;
  }

  Object.assign(game, {
    ask,
    open,
    seen: () => ask({}),
    usePin: (pin) => ask({ pin }),
    async advance(ms) {
      shift += ms;
      await ask({ shift: ms });
    },
    async call(route, body, change = {}) {
      const text = change.text === undefined ? JSON.stringify(body) : change.text;
      const target = "/internal/live/v2/" + route;
      const time = change.time === undefined ? Date.now() + shift : change.time;
      const nonce = change.nonce || crypto.randomBytes(16).toString("hex");
      const signature = signRequest(change.key || KEY, { method: "POST", path: target, time, nonce, body: text });
      const reply = await rawRequest(
        port,
        {
          path: target,
          headers: { "X-Live-Time": time, "X-Live-Nonce": nonce, "X-Live-Signature": signature, ...change.headers },
        },
        change.sent === undefined ? text : change.sent,
      );
      const signed = sameSignature(
        reply.headers["x-live-signature"],
        signReply(KEY, { status: reply.status, nonce, body: reply.text }),
      );
      return { status: reply.status, signed, text: reply.text, body: signed ? JSON.parse(reply.text) : null };
    },
    raw: (requestOptions, body) => rawRequest(port, requestOptions, body),
    async player(claims, roomCode, transports) {
      const token = mintToken({ sid: hmac("session-" + (claims.session || 1)), ...claims });
      const client = open("/", roomCode ? { token, roomCode } : { token }, transports);
      if ((await client.settled) !== "connected") throw new Error("a player was refused");
      return client;
    },
    async room(host, payload = {}) {
      const created = await host.ask("room:create", {
        mode: "subject",
        subjectId: 3,
        timeLimitSec: 60,
        teamName: "Laylo",
        ...payload,
      });
      if (!created.ok) throw new Error("create refused: " + created.error);
      game.codes.add(created.code);
      return created.code;
    },
    async join(guest, code, teamName, ready = true) {
      const joined = await guest.ask("room:join", { code, teamName, ready });
      if (!joined.ok) throw new Error("join refused: " + joined.error);
    },
    async found(code) {
      return (await game.call("room", { code })).body.room;
    },
    async ticket(room, order = {}) {
      return game.call("ticket", { session_id: 1, choice: 1, room: room.room, people: room.people, ...order });
    },
    async onAir(code, order) {
      const reply = await game.ticket(await game.found(code), order);
      if (reply.status !== 200) throw new Error("no ticket: " + reply.text);
      const client = open("/live-broadcast", { ticket: reply.body.ticket });
      if ((await client.settled) !== "connected") throw new Error("the ticket was refused");
      await until(() => client.of("room:state").length > 0, "the first state");
      return client;
    },
  });
  await until(() => game.log.includes("listening") || game.exited !== null, "the server to listen");
  return game;
}

function hasNewQuestion(player) {
  const question = player.last("game:question");
  return Boolean(question) && !question.exhausted && question.matchId + ":" + question.seq !== player.answered;
}

async function answer(player, right) {
  await until(() => hasNewQuestion(player), "a question");
  const { matchId, seq, options } = player.last("game:question");
  const optionIndex = options.findIndex((option) => option.startsWith("right") === right);
  player.answered = matchId + ":" + seq;
  const reply = await player.ask("game:answer", { matchId, seq, optionIndex });
  if (!reply.ok) throw new Error("answer refused: " + reply.error);
}

async function win(player) {
  const before = player.of("game:ended").length;
  const ended = () => player.of("game:ended").length > before;
  while (!ended()) {
    await until(() => ended() || hasNewQuestion(player), "a question or the end");
    if (!ended()) await answer(player, true);
  }
}

const TIMES = ["waitDeadlineAt", "waitRemainingSec", "remainingSec", "finishedAt", "joinedAt", "serverNow", "startsAt", "endsAt", "nextAt", "pausedUntil", "matchId", "expiresAt", "rematchUntil"];

function transcript(client) {
  return client.events
    .filter(([name]) => !["session:ready", "game:tick"].includes(name))
    .map((event) => JSON.parse(JSON.stringify(event, (key, value) => (TIMES.includes(key) ? 0 : value))));
}

async function watchedMatch(game, putOnAir) {
  const host = await game.player({ uid: 7 });
  const code = await game.room(host, { timeLimitSec: 0 });
  const guest = await game.player({ gid: "first" });
  await game.join(guest, code, "Bobur");
  const live = putOnAir ? await game.onAir(code) : null;
  await host.ask("room:start");
  const viewer = await game.player({ gid: "viewer" });
  const { token } = await host.ask("room:watch:create");
  const joined = await viewer.ask("room:watch:join", { token });
  if (!joined.ok) throw new Error("watching refused: " + joined.error);
  await answer(guest, true);
  await answer(guest, false);
  await until(() => hasNewQuestion(guest), "the next question of the guest");
  await answer(host, false);
  await win(host);
  await host.ask("room:rematch:offer");
  await guest.ask("room:rematch:accept");
  await answer(host, true);
  await guest.ask("room:leave");
  await until(() => viewer.of("game:ended").length === 2, "the second end");
  await Promise.all([host, guest, viewer].map((client) => client.ask("lobby:unsubscribe")));
  return { host: transcript(host), guest: transcript(guest), viewer: transcript(viewer), live };
}

module.exports = { KEY, LIVE_SECRET, PICTURE, answer, bank, pause, startGame, until, watchedMatch, win };
