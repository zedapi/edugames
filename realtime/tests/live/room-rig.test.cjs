"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { createRoomRig } = require("../../live/room-rig.cjs");
const { createSoundQueue } = require("../../live/sound-queue.cjs");
const { createStageRig } = require("../../live/stage-rig.cjs");
const { createClock, createSpawn, settle } = require("./support/fakes.cjs");

const REPORTS = JSON.parse(fs.readFileSync(path.join(__dirname, "../../../tests/Fixtures/live/reports.json"), "utf8"));
const TICKET = "ticket-not-real-".padEnd(43, "x");
const SOUND = { revision: 5, music: true, effects: true };
const ROOM = { sessionId: 12, locale: "uz", choice: 1, mark: "a".repeat(32), people: "b".repeat(32), caption: null, sound: SOUND };
const EMPTY = { ...ROOM, choice: 0, mark: null, people: null };

function setup(t) {
  const runtimeDir = fs.mkdtempSync(path.join(os.tmpdir(), "live-room-"));
  t.after(() => fs.rmSync(runtimeDir, { recursive: true, force: true }));
  fs.mkdirSync(path.join(runtimeDir, "pulse"));
  const clock = createClock();
  const spawn = createSpawn();
  const sound = createSoundQueue(clock);
  const config = {
    runtimeDir,
    display: ":97",
    chromiumPath: "/opt/chrome",
    appUrl: "https://example.test",
    pageHosts: ["cdn.example.test"],
    stagePort: 3400,
  };
  const pages = [];
  const calls = [];
  const lines = [];
  const seen = { freshAt: null, scene: null };
  const world = { ticket: async () => ({ ticket: TICKET }), painting: false, holding: false, scene: 1, hears: true };
  const game = {
    ticket: (fields) => {
      calls.push(["ticket", fields.choice]);
      return world.ticket(fields);
    },
    revoke: async (sessionId) => {
      calls.push(["revoke", sessionId]);
    },
  };
  const shared = {
    config,
    fs,
    spawn,
    mono: clock.mono,
    log: { hide: (value, ms) => lines.push("hide " + value + " " + ms), event: (name, fields) => lines.push(JSON.stringify([name, fields])) },
    assembler: { reset() {}, push() {} },
    counter: { generation: 0 },
    onCaptureLost() {},
    signal: (child) => child.exitCode === null && child.leave(null),
  };
  const rig = createRoomRig({
    ...shared,
    game,
    holding: () => world.holding,
    scripts: { frameCode: "frame", roomStrip: "strip" },
    sound,
    strip: () => seen,
    createPage: ({ onReady, onFault }) => {
      const page = {
        opened: [],
        captions: [],
        sounds: [],
        mark: "",
        left: 0,
        closed: "",
        disposed: false,
        fault: onFault,
        open: async (wish) => page.opened.push(wish),
        leave: async () => (page.left += 1),
        caption: async (text) => page.captions.push(text),
        sound: async (told) => page.sounds.push(told),
        closedReason: async () => page.closed,
        soundMark: async () => page.mark,
        dispose: () => (page.disposed = true),
      };
      pages.push(page);
      setImmediate(onReady);
      return page;
    },
  });
  const socket = path.join(runtimeDir, "pulse", "native");
  const run = async (ms) => {
    for (let left = ms; left > 0; left -= 50) {
      clock.pass(50);
      const alive = (name) => spawn.named(name).some(({ child }) => child.exitCode === null);
      if (alive("pulseaudio")) fs.writeFileSync(socket, "");
      spawn.named("Xvfb").forEach(({ child }) => child.stdio[3].write("97\n"));
      spawn.named("ffmpeg").forEach(({ child }) => child.stdout.write("x"));
      if (world.hears) spawn.named("parec").forEach(({ child }) => child.stdout.write(Buffer.alloc(8820)));
      if (world.painting && rig.generation() !== null) Object.assign(seen, { freshAt: clock.mono(), scene: world.scene });
      rig.step();
      await settle();
      await settle();
    }
  };
  const onAir = async () => {
    rig.want(ROOM);
    world.painting = true;
    await run(500);
    assert.equal(rig.report().state, "on_air");
  };
  return { calls, clock, lines, pages, rig, run, onAir, shared, sound, spawn, world };
}

const tickets = (rig) => rig.calls.filter(([name]) => name === "ticket").length;

test("without a choice everything stands ready, nothing is opened and no ticket is asked for", async (t) => {
  const rig = setup(t);
  rig.rig.want(EMPTY);
  await rig.run(1000);
  assert.deepEqual(rig.spawn.calls.map(({ command }) => path.basename(command)).sort(), ["Xvfb", "chrome", "ffmpeg", "parec", "pulseaudio"]);
  assert.deepEqual([rig.calls, rig.pages[0].opened, rig.rig.generation()], [[], [], null]);
  const profile = rig.spawn.named("chrome")[0].args.find((value) => value.startsWith("--user-data-dir=")).split("=")[1];
  assert.equal(JSON.parse(fs.readFileSync(path.join(profile, "Default", "Preferences"), "utf8")).translate.enabled, false);
  assert.deepEqual(rig.rig.report(), { choice: 0, state: "empty" });
  rig.spawn.named("chrome")[0].child.leave(1);
  await rig.run(20000);
  assert.equal(rig.spawn.named("chrome").length, 1);
});

test("a choice opens the page with a ticket and a generation of its own", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  const [wish] = rig.pages[0].opened;
  assert.equal(rig.pages[0].opened.length, 1);
  assert.deepEqual([wish.origin, wish.address], ["https://example.test", "https://example.test/uz/games/online/watch"]);
  assert.deepEqual([wish.ticket, wish.choice, wish.generation], [TICKET, 1, rig.rig.generation()]);
  rig.rig.want({ ...ROOM, choice: 2, mark: "c".repeat(32) });
  assert.equal(rig.rig.generation(), null);
  await rig.run(100);
  assert.ok(rig.rig.generation() > wish.generation);
  assert.deepEqual([tickets(rig), rig.pages[0].opened.length], [2, 2]);
});

test("only the room's browser and the recorder get the sound socket, and no child gets the ticket", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  const holders = rig.spawn.calls.filter(({ options }) => options.env.PULSE_SERVER).map(({ command }) => path.basename(command));
  assert.deepEqual(holders.sort(), ["chrome", "parec"]);
  const [chrome] = rig.spawn.named("chrome");
  assert.ok(chrome.args.includes("--user-data-dir=" + chrome.options.env.XDG_CONFIG_HOME));
  assert.equal(chrome.options.env.PULSE_SERVER, "unix:" + path.join(rig.shared.config.runtimeDir, "pulse", "native"));
  assert.equal(JSON.stringify(rig.spawn.calls.map(({ args, options }) => [args, options.env])).includes(TICKET), false);
  assert.deepEqual(rig.lines.filter((line) => line.includes(TICKET)), ["hide " + TICKET + " 30000"]);

  const demo = createStageRig({ ...rig.shared, freshAt: () => null, missing: () => null });
  demo.want(true);
  demo.step();
  rig.spawn.named("Xvfb").at(-1).child.stdio[3].write("97\n");
  await settle();
  demo.step();
  const browser = rig.spawn.named("chrome").at(-1);
  assert.notEqual(browser, chrome);
  assert.deepEqual([browser.options.env.PULSE_SERVER, browser.args.includes("--mute-audio")], [undefined, true]);
});

test("a refused ticket is asked for again every two seconds and named", async (t) => {
  const states = { people_changed: "people_changed", room_gone: "gone", too_long: "too_long" };
  for (const [refused, state] of Object.entries(states)) {
    const rig = setup(t);
    rig.world.ticket = async () => ({ refused });
    rig.rig.want(ROOM);
    await rig.run(10300);
    assert.equal(tickets(rig), 6);
    assert.deepEqual([rig.rig.report().state, rig.rig.generation(), rig.pages[0].opened.length], [state, null, 0]);
    assert.equal(rig.lines.filter((line) => line.includes("room_refused")).length, 1);
  }
});

test("a silent game server is asked with growing pauses and named", async (t) => {
  const rig = setup(t);
  rig.world.ticket = async () => {
    throw new Error("unreachable");
  };
  rig.rig.want(ROOM);
  await rig.run(15500);
  assert.deepEqual([tickets(rig), rig.rig.report().state], [5, "game_unreachable"]);
});

test("a page that never paints is given up after 15 s and one that stops after 3 s", async (t) => {
  const rig = setup(t);
  rig.rig.want(ROOM);
  await rig.run(14900);
  assert.deepEqual([tickets(rig), rig.rig.report().state], [1, "opening"]);
  await rig.run(1500);
  assert.equal(tickets(rig), 2);

  const other = setup(t);
  await other.onAir();
  other.world.painting = false;
  await other.run(1100);
  assert.deepEqual([other.rig.report().state, tickets(other)], ["page_lost", 1]);
  await other.run(1800);
  assert.equal(tickets(other), 1);
  await other.run(1500);
  assert.equal(tickets(other), 2);
});

test("a page closed by the game server is left at once and named by its reason", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  rig.pages[0].closed = "people_changed";
  await rig.run(600);
  assert.deepEqual([rig.rig.report().state, rig.rig.generation(), rig.pages[0].left], ["people_changed", null, 1]);
  rig.pages[0].closed = "";
  await rig.run(2100);
  assert.deepEqual([tickets(rig), rig.rig.report().state], [2, "on_air"]);
  for (const reason of ["replaced", "revoked", "stale"]) {
    rig.pages[0].closed = reason;
    await rig.run(550);
    assert.equal(rig.rig.report().state, "opening", reason);
    rig.pages[0].closed = "";
    await rig.run(16000);
  }
  rig.pages[0].closed = "lost";
  await rig.run(550);
  assert.equal(rig.rig.report().state, "page_lost");
});

test("a page that leaves its address is opened again and a crashed one gets a new browser", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  rig.pages[0].fault("left");
  assert.deepEqual([rig.rig.generation(), rig.pages[0].left], [null, 1]);
  await rig.run(1100);
  assert.deepEqual([rig.pages.length, rig.pages[0].opened.length], [1, 2]);
  rig.pages[0].fault("crashed");
  assert.deepEqual([rig.rig.generation(), rig.pages[0].disposed], [null, true]);
  await rig.run(3000);
  assert.deepEqual([rig.pages.length, rig.pages[1].opened.length], [2, 1]);
});

test("another choice starts the pauses from zero", async (t) => {
  const rig = setup(t);
  rig.world.ticket = async () => {
    throw new Error("unreachable");
  };
  rig.rig.want(ROOM);
  await rig.run(9000);
  const before = tickets(rig);
  rig.rig.want({ ...ROOM, choice: 2 });
  await rig.run(1300);
  assert.equal(tickets(rig) - before, 2);
});

test("a caption reaches the open page and does not open it again", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  const generation = rig.rig.generation();
  rig.rig.want({ ...ROOM, caption: "Final" });
  await rig.run(200);
  assert.deepEqual(rig.pages[0].captions, ["Final"]);
  assert.deepEqual([rig.rig.generation(), tickets(rig)], [generation, 1]);
});

test("the first opening of a page already carries the caption of the order", async (t) => {
  const rig = setup(t);
  rig.rig.want({ ...ROOM, caption: "Final" });
  rig.world.painting = true;
  await rig.run(500);
  assert.deepEqual([rig.pages[0].opened.map(({ caption }) => caption), rig.pages[0].captions], [["Final"], []]);
});

test("a caption changed while the next page is on its way waits for that page", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  rig.world.painting = false;
  rig.rig.want({ ...ROOM, choice: 2, mark: "c".repeat(32) });
  await rig.run(100);
  rig.rig.want({ ...ROOM, choice: 2, mark: "c".repeat(32), caption: "Final" });
  await rig.run(2000);
  assert.deepEqual([rig.pages[0].opened.length, rig.pages[0].captions], [2, []]);
  rig.world.painting = true;
  await rig.run(100);
  assert.deepEqual(rig.pages[0].captions, ["Final"]);
});

test("the first sound goes with the page and counts once this page has named its number", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  assert.deepEqual([rig.pages[0].opened[0].sound, rig.rig.heard()], [SOUND, null]);
  await rig.run(3000);
  assert.deepEqual([rig.pages[0].sounds, rig.rig.heard()], [[], null]);
  rig.pages[0].mark = "4:1:1";
  await rig.run(600);
  assert.equal(rig.rig.heard(), null);
  rig.pages[0].mark = "5:1:1";
  await rig.run(600);
  assert.deepEqual(rig.rig.heard(), { music: true, effects: true });
});

test("a sound command is repeated until its own number comes back", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  rig.pages[0].mark = "5:1:1";
  await rig.run(600);
  const generation = rig.rig.generation();
  const off = { revision: 6, music: false, effects: true };
  rig.rig.want({ ...ROOM, sound: off });
  assert.equal(rig.rig.heard(), null);
  await rig.run(2200);
  assert.deepEqual([rig.pages[0].sounds, rig.rig.heard()], [[off, off, off], null]);
  rig.pages[0].mark = "6:0:1";
  await rig.run(3000);
  assert.deepEqual([rig.pages[0].sounds.length, rig.rig.heard()], [3, { music: false, effects: true }]);
  rig.rig.want({ ...ROOM, caption: "Final", sound: { ...off, revision: 7 } });
  await rig.run(1500);
  assert.deepEqual([rig.pages[0].sounds.length, rig.rig.heard(), rig.rig.generation()], [3, { music: false, effects: true }, generation]);
});

test("an answer of the page before or to an older command is dropped", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  let answer = null;
  rig.pages[0].soundMark = () => new Promise((resolve) => (answer = resolve));
  await rig.run(600);
  rig.rig.want({ ...ROOM, sound: { ...SOUND, revision: 6, music: false } });
  await rig.run(100);
  answer("5:1:1");
  await rig.run(100);
  assert.equal(rig.rig.heard(), null);

  await rig.run(500);
  const late = answer;
  rig.rig.want({ ...ROOM, choice: 2, mark: "c".repeat(32), sound: { ...SOUND, revision: 7, music: false } });
  await rig.run(200);
  late("6:0:1");
  await rig.run(200);
  assert.equal(rig.rig.heard(), null);
});

test("a late answer of the page before does not speak for the page that was opened again", async (t) => {
  for (const [name, late] of [
    ["soundMark", "5:1:1"],
    ["closedReason", "people_changed"],
  ]) {
    const rig = setup(t);
    await rig.onAir();
    const real = rig.pages[0][name];
    let answer = null;
    rig.pages[0][name] = () => new Promise((resolve) => (answer = resolve));
    await rig.run(600);
    rig.pages[0][name] = real;
    rig.pages[0].fault("left");
    await rig.run(1100);
    assert.deepEqual([rig.pages[0].opened.length, rig.pages[0].opened[1].sound], [2, SOUND]);
    answer(late);
    await rig.run(100);
    assert.deepEqual([rig.rig.heard(), rig.rig.report().state], [null, "on_air"], name);
    rig.pages[0].mark = "5:1:1";
    await rig.run(600);
    assert.deepEqual(rig.rig.heard(), { music: true, effects: true });
  }
});

test("nothing is expected without a choice, after the end and in a closed room, and at no other time", async (t) => {
  const rig = setup(t);
  assert.equal(rig.rig.rests(0), false);
  rig.rig.want(EMPTY);
  assert.deepEqual([rig.rig.rests(0), rig.rig.rests(1)], [true, false]);
  rig.rig.want(ROOM);
  assert.equal(rig.rig.rests(1), false);
  await rig.onAir();
  assert.equal(rig.rig.rests(1), false);
  rig.world.scene = 0;
  await rig.run(100);
  assert.deepEqual([rig.rig.rests(1), rig.rig.rests(2)], [true, false]);
  rig.world.hears = false;
  await rig.run(600);
  assert.equal(rig.rig.rests(1), false);
  rig.world.hears = true;
  await rig.run(1000);
  assert.equal(rig.rig.rests(1), true);
  rig.world.painting = false;
  await rig.run(1500);
  assert.equal(rig.rig.rests(1), false);

  for (const [refused, rests] of Object.entries({ room_gone: true, people_changed: false, too_long: false })) {
    const other = setup(t);
    other.world.ticket = async () => ({ refused });
    other.rig.want(ROOM);
    await other.run(5000);
    assert.equal(other.rig.rests(1), rests, refused);
  }
});

test("the room reports Laravel is tested with name the states of this rig", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  assert.deepEqual(rig.rig.report(), REPORTS.on_air.room);
  rig.world.painting = false;
  await rig.run(1500);
  assert.deepEqual(rig.rig.report(), REPORTS.waiting.room);
});

test("taking off revokes, leaves the page and keeps the browser; the end stops everything", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  rig.rig.want({ ...EMPTY, choice: 2 });
  assert.deepEqual([rig.calls.at(-1), rig.pages[0].left, rig.rig.generation()], [["revoke", 12], 1, null]);
  await rig.run(5000);
  assert.deepEqual([tickets(rig), rig.rig.idle()], [1, false]);
  rig.rig.want({ ...ROOM, choice: 3 });
  await rig.run(200);
  assert.equal(rig.pages[0].opened.length, 2);
  rig.rig.want(null);
  assert.deepEqual(rig.calls.at(-1), ["revoke", 12]);
  await rig.run(200);
  assert.deepEqual([rig.rig.idle(), rig.rig.report()], [true, null]);
});

test("a ticket that comes after the choice was taken back opens nothing", async (t) => {
  const rig = setup(t);
  let answer = null;
  rig.world.ticket = () => new Promise((resolve) => (answer = resolve));
  rig.rig.want(ROOM);
  await rig.run(300);
  rig.rig.want(EMPTY);
  answer({ ticket: TICKET });
  await rig.run(1000);
  assert.deepEqual([rig.pages[0].opened.length, rig.rig.generation()], [0, null]);
});

test("a dead sound server takes the browser with it, is named and comes back", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  rig.spawn.named("pulseaudio")[0].child.leave(1);
  rig.world.painting = false;
  assert.equal(rig.pages[0].disposed, true);
  await rig.run(50);
  assert.equal(rig.rig.report().state, "sound_lost");
  rig.world.painting = true;
  await rig.run(3000);
  assert.deepEqual([rig.spawn.named("pulseaudio").length, rig.rig.report().state], [2, "on_air"]);
});

test("a recorder without data for five seconds replaces the sound server", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  rig.world.hears = false;
  await rig.run(600);
  assert.equal(rig.rig.report().state, "sound_lost");
  await rig.run(6000);
  assert.equal(rig.spawn.named("pulseaudio").length, 2);
});

test("a finished match is named, and so is a page that is good again but still held back", async (t) => {
  const rig = setup(t);
  await rig.onAir();
  rig.world.scene = 0;
  await rig.run(100);
  assert.equal(rig.rig.report().state, "finished");
  rig.world.scene = 1;
  rig.world.painting = false;
  await rig.run(1500);
  assert.equal(rig.rig.report().state, "page_lost");
  rig.world.painting = true;
  rig.world.holding = true;
  await rig.run(200);
  assert.equal(rig.rig.report().state, "page_lost");
  rig.world.holding = false;
  assert.equal(rig.rig.report().state, "on_air");
});
