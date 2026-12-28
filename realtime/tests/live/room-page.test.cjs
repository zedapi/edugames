"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const vm = require("node:vm");
const { EventEmitter } = require("node:events");
const fs = require("node:fs");
const path = require("node:path");
const { PassThrough } = require("node:stream");
const { createBrowserPipe } = require("../../live/browser-pipe.cjs");
const { roomChromiumArgs, pulseArgs } = require("../../live/processes.cjs");
const { createRoomPage, handOver, stripScript } = require("../../live/room-page.cjs");
const { settle } = require("./support/fakes.cjs");

const ORIGIN = "https://example.test";
const ADDRESS = ORIGIN + "/uz/games/online/watch";
const WISH = { origin: ORIGIN, address: ADDRESS, ticket: "ticket-1", caption: null, sound: { revision: 5, music: true, effects: false }, frameCode: "", roomStrip: "", generation: 4, choice: 2 };
const rest = async () => {
  for (let index = 0; index < 120; index += 1) await settle();
};

function setup(answers = {}) {
  const child = new EventEmitter();
  child.stdio = [null, null, null, new PassThrough(), new PassThrough()];
  const sent = [];
  const faults = [];
  const state = { ready: 0 };
  let scripts = 0;
  let loads = 0;
  const replies = {
    "Target.getTargets": () => ({ targetInfos: [{ type: "page", targetId: "P" }] }),
    "Target.attachToTarget": () => ({ sessionId: "S" }),
    "Page.addScriptToEvaluateOnNewDocument": () => ({ identifier: String((scripts += 1)) }),
    "Page.navigate": () => ({ loaderId: "L" + (loads += 1) }),
    "Runtime.evaluate": () => ({ result: { value: "" } }),
    ...answers,
  };
  const say = (message) => child.stdio[4].write(JSON.stringify(message) + "\0");
  child.stdio[3].on("data", (chunk) => {
    String(chunk)
      .split("\0")
      .filter(Boolean)
      .forEach((text) => {
        const message = JSON.parse(text);
        sent.push(message);
        const reply = replies[message.method];
        const result = reply ? reply(message.params) : {};
        setImmediate(() => say({ id: message.id, result }));
      });
  });
  const page = createRoomPage({ child, onReady: () => (state.ready += 1), onFault: (kind) => faults.push(kind) });
  const event = (method, params, sessionId = "S") => say({ method, params, sessionId });
  const moved = (url, { parentId, loaderId = "L" + loads } = {}) => event("Page.frameNavigated", { frame: { url, parentId, loaderId } });
  return { child, event, faults, moved, page, say, sent, state };
}

test("the browser is made deaf and blind before it counts as ready", async () => {
  const rig = setup();
  await rest();
  const denied = rig.sent.filter(({ method }) => method === "Browser.setPermission");
  assert.equal(rig.state.ready, 1);
  assert.ok(denied.every(({ params }) => params.setting === "denied"));
  ["microphone", "camera", "notifications"].forEach((name) => assert.ok(denied.some(({ params }) => params.permission.name === name)));
  assert.deepEqual(rig.sent.find(({ method }) => method === "Browser.setDownloadBehavior").params, { behavior: "deny" });

  const child = new EventEmitter();
  child.stdio = [null, null, null, new PassThrough(), new PassThrough()];
  child.stdio[3].on("data", (chunk) => {
    const { id, method } = JSON.parse(String(chunk).slice(0, -1));
    const results = { "Target.getTargets": { targetInfos: [{ type: "page", targetId: "P" }] }, "Target.attachToTarget": { sessionId: "S" } };
    const reply = method === "Browser.setPermission" ? { id, error: { message: "unknown" } } : { id, result: results[method] || {} };
    child.stdio[4].write(JSON.stringify(reply) + "\0");
  });
  const outcome = await new Promise((resolve) => createRoomPage({ child, onReady: () => resolve("ready"), onFault: resolve }));
  assert.equal(outcome, "crashed");
});

test("strip and ticket are in place before the address and are taken away after it", async () => {
  const rig = setup();
  await rest();
  rig.sent.length = 0;
  await rig.page.open(WISH);
  assert.equal(rig.sent.shift().method, "Page.stopLoading");
  assert.deepEqual(rig.sent.map(({ method }) => method.split(".")[1]), [
    "addScriptToEvaluateOnNewDocument",
    "addScriptToEvaluateOnNewDocument",
    "navigate",
    "removeScriptToEvaluateOnNewDocument",
    "removeScriptToEvaluateOnNewDocument",
  ]);
  const [strip, hand, navigate] = rig.sent.map(({ params }) => params);
  assert.deepEqual([strip.worldName, hand.worldName, navigate.url], ["live-strip", undefined, ADDRESS]);
  assert.deepEqual([strip.source.includes("ticket-1"), hand.source.includes("ticket-1"), navigate.url.includes("ticket-1")], [false, true, false]);
});

test("an opening that is overtaken at any point leaves nothing of itself for the next page", async () => {
  for (let delay = 0; delay < 40; delay += 1) {
    const rig = setup();
    await rest();
    const first = rig.page.open({ ...WISH, ticket: "ticket-old", generation: 4 });
    for (let index = 0; index < delay; index += 1) await settle();
    await Promise.all([first, rig.page.open({ ...WISH, ticket: "ticket-new", generation: 5 })]);
    const known = new Map();
    let count = 0;
    let atLast = null;
    rig.sent.forEach(({ method, params }) => {
      if (method === "Page.addScriptToEvaluateOnNewDocument") known.set(String((count += 1)), params.source);
      if (method === "Page.removeScriptToEvaluateOnNewDocument") known.delete(params.identifier);
      if (method === "Page.navigate") atLast = [...known.values()];
    });
    assert.deepEqual([atLast.length, atLast.some((source) => source.includes("ticket-old")), known.size], [2, false, 0], String(delay));
  }
});

test("a refused address is an error and a page that goes elsewhere is a fault", async () => {
  const refused = setup({ "Page.navigate": () => ({ errorText: "net::ERR_NAME_NOT_RESOLVED" }) });
  await rest();
  await assert.rejects(refused.page.open(WISH), /page_refused/);

  const rig = setup();
  await rest();
  await rig.page.open(WISH);
  rig.moved("about:blank");
  rig.moved(ADDRESS + "?again=1");
  rig.moved("https://other.test/", { parentId: "parent" });
  await rest();
  assert.deepEqual(rig.faults, []);
  rig.moved(ORIGIN + "/uz/login");
  await rest();
  assert.deepEqual(rig.faults, ["left"]);
});

test("the mark of a closed page counts only in the document that was opened last", async () => {
  const mark = { value: "replaced" };
  let answer = null;
  const rig = setup({
    "Runtime.evaluate": () => ({ result: mark }),
    "Page.navigate": () => ({ loaderId: answer }),
  });
  await rest();
  answer = "A";
  await rig.page.open(WISH);
  rig.moved(ADDRESS, { loaderId: "A" });
  await rest();
  assert.deepEqual([await rig.page.closedReason(), await rig.page.soundMark()], ["replaced", "replaced"]);

  answer = "B";
  const opening = rig.page.open({ ...WISH, generation: 5 });
  assert.deepEqual([await rig.page.closedReason(), await rig.page.soundMark()], ["", ""]);
  await opening;
  assert.equal(await rig.page.closedReason(), "");
  rig.moved(ADDRESS, { loaderId: "A" });
  await rest();
  assert.equal(await rig.page.closedReason(), "");
  rig.moved(ADDRESS, { loaderId: "B" });
  await rest();
  assert.equal(await rig.page.closedReason(), "replaced");

  await rig.page.leave();
  assert.equal(await rig.page.closedReason(), "");
});

test("a crash is a fault, another window is closed and a dialog is dismissed", async () => {
  const rig = setup();
  await rest();
  rig.event("Target.targetCreated", { targetInfo: { type: "page", targetId: "Q" } }, undefined);
  rig.event("Target.targetCreated", { targetInfo: { type: "page", targetId: "P" } }, undefined);
  rig.event("Page.javascriptDialogOpening", {});
  await rest();
  assert.deepEqual(rig.sent.filter(({ method }) => method === "Target.closeTarget").map(({ params }) => params.targetId), ["Q"]);
  assert.deepEqual(rig.sent.at(-1).params, { accept: false });
  rig.event("Inspector.targetCrashed", {});
  await rest();
  assert.deepEqual(rig.faults, ["crashed"]);
});

test("a caption is sent as text, whatever it holds", async () => {
  const rig = setup();
  await rest();
  const heard = [];
  await rig.page.caption('"}); document.title = `x`; </script>\u2028');
  const document = { dispatchEvent: (event) => heard.push(event), title: "" };
  class CustomEvent {
    constructor(type, { detail }) {
      Object.assign(this, { type, detail });
    }
  }
  vm.runInNewContext(rig.sent.at(-1).params.expression, { document, CustomEvent });
  await rig.page.sound(WISH.sound);
  vm.runInNewContext(rig.sent.at(-1).params.expression, { document, CustomEvent });
  assert.deepEqual([heard[1].type, JSON.parse(JSON.stringify(heard[1].detail))], ["live:sound", WISH.sound]);
  assert.deepEqual([heard[0].type, heard[0].detail, document.title], ["live:caption", '"}); document.title = `x`; </script>\u2028', ""]);
});

function runIn(source, { top = true, origin = ORIGIN } = {}) {
  const window = {};
  window.top = top ? window : {};
  const world = { window, location: { origin }, made: [] };
  vm.runInNewContext(source, world);
  return world;
}

test("ticket and strip exist only in the top frame of the site", () => {
  const frameCode = fs.readFileSync(path.join(__dirname, "../../live/stage/frame-code.js"), "utf8");
  const roomStrip = "made.push(LIVE_STRIP.generation, LIVE_STRIP.choice, encodeFrameCode({ generation: 1, tick: 2, scene: 1, revision: 3 }).length);";
  const strip = stripScript({ ...WISH, frameCode, roomStrip });
  const hand = handOver({ ...WISH, caption: "7-A" });
  assert.deepEqual(Array.from(runIn(strip).made), [4, 2, 15]);
  assert.deepEqual(JSON.parse(JSON.stringify(runIn(hand).window.__LIVE_BROADCAST__)), { version: 2, ticket: "ticket-1", caption: "7-A", sound: WISH.sound });
  for (const place of [{ top: false }, { origin: "https://other.test" }, { origin: "null" }]) {
    assert.deepEqual([runIn(strip, place).made.length, runIn(hand, place).window.__LIVE_BROADCAST__], [0, undefined]);
  }
});

test("the strip is drawn when it changes and not for every frame of the screen", () => {
  const stage = (name) => fs.readFileSync(path.join(__dirname, "../../live/stage", name), "utf8");
  const root = { dataset: {}, append: (node) => (node.parentNode = root) };
  let frame = null;
  let filled = 0;
  const canvas = {
    getContext: () => ({ fillRect: () => (filled += 1) }),
    showPopover() {},
    style: { setProperty() {} },
  };
  const world = {
    document: { createElement: () => canvas, documentElement: root, elementFromPoint: () => canvas },
    location: { origin: ORIGIN },
    requestAnimationFrame: (run) => (frame = run),
  };
  world.window = { top: null };
  world.window.top = world.window;
  vm.runInNewContext(stripScript({ ...WISH, frameCode: stage("frame-code.js"), roomStrip: stage("room-strip.js") }), world);
  const draws = () => {
    filled = 0;
    for (let index = 0; index < 10; index += 1) frame();
    return filled / 120;
  };
  assert.equal(filled, 120);
  assert.equal(draws(), 0);
  Object.assign(root.dataset, { liveBeat: "1798400000000", liveScene: "1" });
  assert.equal(draws(), 1);
  root.dataset.liveBeat = "1798400000250";
  assert.equal(draws(), 1);
  root.dataset.liveScene = "2";
  assert.equal(draws(), 1);
  canvas.parentNode = null;
  frame();
  assert.equal(canvas.parentNode, root);
});

test("the pipe joins cut messages, gives up on silence and breaks on nonsense", async (t) => {
  t.mock.timers.enable({ apis: ["setTimeout"] });
  const [input, output] = [new PassThrough(), new PassThrough()];
  const seen = [];
  const pipe = createBrowserPipe({ input, output, onEvent: (event) => seen.push(event.method), onBroken: () => seen.push("broken") });
  const first = pipe.send("One");
  const second = pipe.send("Two");
  output.write('{"id":1,"res');
  output.write('ult":{"a":1}}\0{"method":"E');
  output.write('v"}\0');
  assert.deepEqual(await first, { a: 1 });
  const silent = assert.rejects(second, /browser_silent/);
  t.mock.timers.tick(5000);
  await silent;
  const third = assert.rejects(pipe.send("Three"), /browser_gone/);
  output.write("nonsense\0");
  await third;
  assert.deepEqual(seen, ["Ev", "broken"]);
  await assert.rejects(pipe.send("Four"), /browser_gone/);
});

test("the room's browser has a pipe and no port, sound, one name and nothing else", () => {
  const args = roomChromiumArgs({ host: "example.test", port: 443, hosts: ["cdn.example.test"], profileDir: "/p" });
  const rules = args.filter((value) => value.startsWith("--host-resolver-rules="));
  assert.deepEqual(rules, ["--host-resolver-rules=MAP example.test:443 127.0.0.1:443, MAP * ~NOTFOUND, EXCLUDE cdn.example.test"]);
  assert.deepEqual([args.indexOf("about:blank") - args.indexOf("--kiosk"), args.includes("--remote-debugging-pipe")], [1, true]);
  assert.equal(args.some((value) => /^--(app|mute-audio|no-sandbox|remote-debugging-port|remote-allow)/.test(value)), false);
  assert.ok(args.some((value) => value.startsWith("--user-agent=") && value.includes("EduGamesLiveBot")));
  assert.ok(args.includes("--force-webrtc-ip-handling-policy=disable_non_proxied_udp"));
});

test("the sound server loads two modules and listens on one socket only", () => {
  const args = pulseArgs("/run/live/pulse/native");
  const modules = args.filter((_, index) => args[index - 1] === "-L").map((value) => value.split(" ")[0]);
  assert.deepEqual([args[0], modules], ["-n", ["module-null-sink", "module-native-protocol-unix"]]);
  assert.ok(args.at(-1).endsWith("socket=/run/live/pulse/native"));
  ["--disallow-module-loading=yes", "--disable-shm=yes", "--realtime=no", "--exit-idle-time=-1"].forEach((value) => assert.ok(args.includes(value)));
});
