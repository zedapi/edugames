import test from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";

const pages = [
  { name: "game", file: "game-online", before: 'socket.on("connect_error"', after: 'socket.on("session:ready"' },
  { name: "quiz", file: "online-quiz", before: 'state.socket.on("connect_error"', after: 'state.socket.on("quiz:state"' },
];

for (const page of pages) {
  const source = await readFile(new URL("../../resources/" + page.file + "/script.js", import.meta.url), "utf8");
  const slice = (from, to) => {
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);
    assert.ok(start >= 0 && end > start, from);
    return source.slice(start, end);
  };

  function mount() {
    const listeners = {};
    const timers = [];
    const calls = { connects: 0, tokens: 0 };
    const socket = {
      active: false,
      connected: false,
      on: (event, handler) => { listeners[event] = handler; },
      connect: () => { calls.connects += 1; },
    };
    const state = { socket, refusedReconnectTimer: null, refusedReconnectCount: 0 };
    const scope = {
      state,
      socket,
      setTimeout: (run, delay) => timers.push({ run, delay }),
      clearTimeout: (id) => { if (id) timers[id - 1].run = () => {}; },
      Math: Object.assign(Object.create(Math), { min: Math.min, pow: Math.pow, random: () => 0 }),
      setConnectionState: () => {},
      setConnState: () => {},
      markLobbyDisconnected: () => {},
      tr: (key) => key,
      isUnauthorizedSocketError: (error) => error.message.includes("auth"),
      refreshToken: async () => { calls.tokens += 1; return ""; },
      refreshSocketToken: async () => { calls.tokens += 1; return ""; },
      showAlert: () => {},
    };
    const next = page.name === "game" ? "function requestHostSubjects(" : "function emitAck(";
    const body = slice("function clearRefusedReconnect(", next)
      + slice(page.before, page.after)
      + "return { clearRefusedReconnect };";
    const api = new Function(...Object.keys(scope), body)(...Object.values(scope));

    return { ...api, socket, state, timers, calls, refuse: (message) => listeners.connect_error(new Error(message)) };
  }

  test("the " + page.name + " page waits longer after each refused connection", async () => {
    const view = mount();
    for (let index = 0; index < 6; index += 1) {
      await view.refuse("too_many_connections");
      view.timers.at(-1).run();
    }
    assert.deepEqual(view.timers.map((timer) => timer.delay), [5000, 10000, 20000, 40000, 60000, 60000]);
    assert.deepEqual(view.calls, { connects: 6, tokens: 0 });

    view.clearRefusedReconnect();
    await view.refuse("too_many_connections");
    assert.equal(view.timers.at(-1).delay, 5000);
  });

  test("the " + page.name + " page leaves a retrying socket and a replaced socket alone", async () => {
    const view = mount();
    view.socket.active = true;
    await view.refuse("websocket error");
    assert.equal(view.timers.length, 0);

    view.socket.active = false;
    await view.refuse("too_many_connections");
    view.state.socket = null;
    view.timers.at(-1).run();
    assert.equal(view.calls.connects, 0);
  });

  test("the " + page.name + " page starts from the first delay once it is connected", () => {
    const connected = slice(page.before.replace("connect_error", "connect"), page.before.replace("connect_error", "disconnect"));
    assert.match(connected, /clearRefusedReconnect\(\);/);
  });
}
