"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { createBroadcast } = require("../../../live/broadcast.cjs");
const { createDirector } = require("../../../live/director.cjs");
const { createFramePool } = require("../../../live/frame-assembler.cjs");
const { FRAME_BYTES } = require("../../../live/frame-code.cjs");
const { createFramePump } = require("../../../live/frame-pump.cjs");
const { createLog } = require("../../../live/log.cjs");
const { createSessionControl } = require("../../../live/session-control.cjs");
const { loadShow } = require("../../../live/show/index.cjs");
const { createShowPlayer } = require("../../../live/show-player.cjs");
const { clipsFor } = require("../../../live/tape.cjs");
const { createClock, gameFrame, settle } = require("./fakes.cjs");

const CARD = Buffer.alloc(FRAME_BYTES, 1);
const ORDER = JSON.parse(fs.readFileSync(path.join(__dirname, "show/order.json"), "utf8"));
const MINUTE = 60000;
const show = loadShow();

function createSite(options = {}) {
  const clock = options.clock || createClock();
  const { minutes = 15, seed = ORDER.show.seed } = options;
  const site = {
    clock,
    down: false,
    deaf: false,
    reports: [],
    firstReport: null,
    counted: [],
    session: {
      ...ORDER,
      revision: 1,
      ends_at: clock.now() + minutes * MINUTE,
      sound: { music: true, effects: true },
      show: { ...ORDER.show, seed, first_frame_at: null, plan: null },
    },
    change(fields) {
      const revision = site.session.revision + 1;
      const picture = "hidden" in fields || "desired" in fields ? { picture_revision: revision } : {};
      site.session = { ...site.session, ...picture, ...fields, revision };
      return site.session;
    },
    learn(fields) {
      site.session = { ...site.session, show: { ...site.session.show, ...fields } };
    },
    take(report) {
      site.reports.push(report);
      const stored = site.session && site.session.show;
      if (site.deaf || !stored || report.session_id !== site.session.id) return;
      if (stored.first_frame_at === null && report.first_frame_at) site.learn({ first_frame_at: Math.floor(report.first_frame_at / 1000) * 1000 });
      if (stored.plan === null && report.show.plan) {
        site.plan = report.show.plan;
        site.learn({ plan: report.show.plan.version });
      }
      const { first_frame_at: first } = site.session.show;
      const over = site.plan && site.plan.champion && clock.now() >= first + site.plan.final_second * 1000;
      if (report.phase === "live" && over && !site.counted.length) site.counted.push(site.plan.champion);
      if (["ended", "failed"].includes(report.phase)) site.session = null;
    },
  };
  return site;
}

function createService(site, options = {}) {
  const { clock } = site;
  const engine = options.show || show;
  const lines = [];
  const sent = [];
  const effects = [];
  const encoders = [];
  const pages = [];
  const log = createLog({ now: clock.now, write: (line) => lines.push(JSON.parse(line)) });
  const control = createSessionControl({ ...clock, offersShow: (locale) => engine.locales().includes(locale) });
  const pool = createFramePool(5);
  const rig = {
    generation: () => 1,
    idle: () => true,
    step() {},
    want: (value, page) => pages.push(value ? page : null),
  };
  const room = { idle: () => true, step() {}, want() {}, report: () => null, generation: () => 1 };
  const guard = () => {
    if (site.down) throw new Error("unreachable");
  };
  let broadcast = null;
  const pump = createFramePump({
    pool,
    card: CARD,
    now: clock.now,
    mono: clock.mono,
    view: () => broadcast.view(),
    tape: options.tape || {
      mix: (sound, wish, cut, names) => names.forEach((name) => effects.push({ name, at: clock.now(), on: Boolean(wish && wish.effects) })),
      heard: () => null,
    },
    effectsAt: (tick) => (options.clips ? clipsFor(broadcast.effectsAt(tick), options.clips) : broadcast.effectsAt(tick)),
    onWritten: (record) => broadcast.noteWritten(record),
  });
  broadcast = createBroadcast({
    client: {
      async desired() {
        guard();
        return { enabled: true, now: clock.now(), session: site.session && { ...site.session, show: { ...site.session.show } } };
      },
      output: async () => ({ url: "rtmps://a.rtmps.youtube.com:443/live2", key: "fixture-key-0000-1111" }),
      async report(body) {
        guard();
        site.take(JSON.parse(JSON.stringify(body)));
        return 200;
      },
    },
    config: { testOutput: null },
    control,
    director: createDirector({ mono: clock.mono }),
    player: createShowPlayer({ show: engine, now: clock.now, log }),
    hasCard: true,
    log,
    mono: clock.mono,
    now: clock.now,
    pump,
    rig,
    room,
    launches: () => 1,
    forgetPreview() {},
    wait: () => new Promise(() => {}),
    startEncoder: (wiring) => {
      const encoder = {
        finished: null,
        start: async () => {},
        write: (bytes, done) => {
          sent.push({ kind: bytes === CARD ? "card" : "show", at: clock.now() });
          done();
        },
        step() {
          if (encoder.finished && !encoder.gone) encoder.leave("encoder_exit");
        },
        finish: (wish) => (encoder.finished = wish),
        kill: (reason) => encoder.leave(reason),
        leave(reason) {
          encoder.gone = true;
          wiring.onExit(reason);
        },
        live: wiring.onLive,
        stats: () => ({ fps: 30, speed: 1, dropped: 0, kbps: 8000 }),
      };
      encoders.push(encoder);
      return encoder;
    },
  });
  const page = { alive: true, last: null };
  const paint = () => {
    if (!page.alive) return;
    const state = broadcast.stageState();
    if (state.v !== 2) return;
    page.last = state;
    const slot = pool.take();
    gameFrame({ generation: state.generation, tick: state.tick, revision: state.revision, scene: state.ending ? 4 : 1 }).copy(slot.bytes);
    pump.accept(slot);
  };
  const service = {
    broadcast,
    effects,
    encoders,
    lines,
    page,
    pages,
    sent,
    pump,
    logged: (name) => lines.filter(({ event }) => event === name),
    async run(ms, length = 50) {
      for (let left = ms; left > 0; left -= length) {
        clock.pass(Math.min(left, length));
        broadcast.step();
        await settle();
        if (length <= 100) {
          paint();
          pump.step();
        }
      }
    },
    skip: (ms) => service.run(ms, 1000),
    async open() {
      await service.run(200);
      encoders.at(-1).live();
      await service.run(200);
    },
    async until(ms) {
      const start = site.session.show.first_frame_at;
      const wide = start + ms - clock.now() - 1500;
      if (wide > 0) await service.skip(Math.floor(wide / 1000) * 1000);
      await service.run(start + ms - clock.now());
    },
  };
  return service;
}

module.exports = { CARD, MINUTE, ORDER, createService, createSite, show };
