"use strict";

const path = require("node:path");
const { childEnv, pulseArgs, recorderArgs, roomChromiumArgs } = require("./processes.cjs");
const { CAPTURE_SILENT_MS, STEADY_MS, createRigUnits, retryDelay } = require("./rig-units.cjs");
const { createRoomPage } = require("./room-page.cjs");

const OPENING_MS = 15000;
const PAGE_LOST_MS = 3000;
const ASK_AGAIN_MS = 2000;
const PAGE_AGE_MS = 1000;
const CLOSED_CHECK_MS = 500;
const SOUND_AGAIN_MS = 1000;
const TICKET_MS = 30000;
const PREFERENCES = { translate: { enabled: false } };
const REFUSED = { people_changed: "people_changed", room_gone: "gone", too_long: "too_long" };

function sameChoice(left, right) {
  return ["sessionId", "choice", "mark", "people"].every((name) => left[name] === right[name]);
}

function sameSound(left, right) {
  return left.music === right.music && left.effects === right.effects;
}

function createRoomRig(options) {
  const { config, fs, spawn, mono, log, counter, game, holding, scripts, sound, strip } = options;
  const openPage = options.createPage || createRoomPage;
  const pulseDir = path.join(config.runtimeDir, "pulse");
  const pulseSocket = path.join(pulseDir, "native");
  const home = path.join(config.runtimeDir, "home");
  const client = { PULSE_SERVER: "unix:" + pulseSocket };
  const site = new URL(config.appUrl);
  let order = null;
  let page = null;
  let visit = null;
  let claimed = null;
  let refusal = null;
  let lost = null;
  let failures = 0;
  let retryAt = 0;
  let heardAt = null;

  const rig = createRigUnits({
    ...options,
    isWanted: () => order !== null,
    onDisplayLost() {
      units.browser.stop("SIGKILL");
      units.capture.stop("SIGKILL");
    },
  });
  const { units } = rig;

  function lose(state) {
    if (!visit) return;
    const steady = visit.freshAt !== null && visit.freshAt - visit.startedAt >= STEADY_MS;
    failures = steady ? 1 : failures + 1;
    retryAt = mono() + retryDelay(failures);
    lost = state === "page_lost" ? state : null;
    refusal = state === "game_unreachable" ? state : null;
    log.event("room_page_lost", { choice: visit.choice, state: state || "asked_again" });
    visit = null;
  }

  function leave() {
    if (page && page.ready) page.leave().catch(() => units.browser.stop("SIGKILL"));
  }

  function refuse(reason) {
    if (!REFUSED[reason]) {
      lose(reason === "lost" ? "page_lost" : null);
      return;
    }
    if (refusal !== REFUSED[reason]) log.event("room_refused", { choice: visit.choice, reason });
    refusal = REFUSED[reason];
    lost = null;
    visit = null;
    retryAt = mono() + ASK_AGAIN_MS;
  }

  function fault(broken, kind) {
    if (page !== broken) return;
    if (kind === "left") leave();
    else units.browser.stop("SIGKILL");
    lose("page_lost");
  }

  rig.add(
    "sound",
    () => {
      fs.mkdirSync(pulseDir, { recursive: true, mode: 0o700 });
      fs.rmSync(pulseSocket, { force: true });
      return spawn("pulseaudio", pulseArgs(pulseSocket), {
        env: childEnv({ HOME: home, PULSE_RUNTIME_PATH: pulseDir, PULSE_STATE_PATH: pulseDir }),
        stdio: "ignore",
        detached: true,
      });
    },
    () => {
      units.recorder.stop("SIGKILL");
      units.browser.stop("SIGKILL");
    },
  );

  rig.add(
    "recorder",
    () => {
      sound.reset();
      heardAt = null;
      const child = spawn("parec", recorderArgs(), {
        env: childEnv({ HOME: home, ...client }),
        stdio: ["ignore", "pipe", "ignore"],
        detached: true,
      });
      child.stdout.on("data", (chunk) => {
        if (units.recorder.child !== child) return;
        heardAt = mono();
        sound.push(chunk);
      });
      return child;
    },
    sound.reset,
  );

  rig.add(
    "browser",
    () => {
      counter.generation += 1;
      const profile = rig.profile(counter.generation);
      fs.mkdirSync(path.join(profile.directory, "Default"), { mode: 0o700 });
      fs.writeFileSync(path.join(profile.directory, "Default", "Preferences"), JSON.stringify(PREFERENCES), { mode: 0o600 });
      const child = spawn(
        config.chromiumPath,
        roomChromiumArgs({
          host: site.hostname,
          port: Number(site.port) || (site.protocol === "https:" ? 443 : 80),
          hosts: config.pageHosts,
          profileDir: profile.directory,
          noSandbox: config.noSandbox,
        }),
        { env: rig.xEnv({ ...client, XDG_CONFIG_HOME: profile.directory }), stdio: ["ignore", "ignore", "ignore", "pipe", "pipe"], detached: true },
      );
      child.on("exit", profile.forget);
      if (!child.pid) return child;
      const mine = openPage({
        child,
        onReady: () => {
          mine.ready = true;
        },
        onFault: (kind) => fault(mine, kind),
      });
      page = mine;
      return child;
    },
    () => {
      if (page) page.dispose();
      page = null;
      lose("page_lost");
    },
  );

  async function open() {
    const { sessionId, choice, mark, people, locale, caption, sound: told } = order;
    const mine = { choice, caption, told, toldAt: null, heard: null, generation: null, startedAt: null, freshAt: null, checkedAt: mono(), checking: false };
    const browser = page;
    visit = mine;
    claimed = sessionId;
    let answer = null;
    try {
      answer = await game.ticket({ session_id: sessionId, choice, room: mark, people });
    } catch (_) {
      if (visit === mine) lose("game_unreachable");
      return;
    }
    if (visit !== mine) return;
    if (answer.refused) {
      refuse(answer.refused);
      return;
    }
    log.hide(answer.ticket, TICKET_MS);
    refusal = null;
    counter.generation += 1;
    mine.generation = counter.generation;
    mine.startedAt = mono();
    try {
      await browser.open({
        ...scripts,
        origin: site.origin,
        address: config.appUrl + "/" + locale + "/games/online/watch",
        ticket: answer.ticket,
        caption,
        sound: told,
        generation: mine.generation & 0xffff,
        choice,
      });
    } catch (error) {
      if (visit !== mine) return;
      if (error.message === "page_refused") lose("page_lost");
      else fault(browser, "crashed");
    }
  }

  async function checkClosed(mine) {
    mine.checking = true;
    mine.checkedAt = mono();
    const browser = page;
    const reason = await browser.closedReason().catch(() => "");
    const mark = reason || mine.heard ? "" : await browser.soundMark().catch(() => "");
    mine.checking = false;
    if (visit !== mine) return;
    if (reason) {
      leave();
      refuse(reason);
      return;
    }
    const { revision, music, effects } = mine.told;
    if (mark === [revision, Number(music), Number(effects)].join(":")) mine.heard = { music, effects };
  }

  function tellSound() {
    const isNew = !sameSound(visit.told, order.sound);
    if (!isNew && (visit.heard || visit.toldAt === null || mono() - visit.toldAt < SOUND_AGAIN_MS)) return;
    if (isNew) {
      visit.told = order.sound;
      visit.heard = null;
    }
    visit.toldAt = mono();
    page.sound(visit.told).catch(() => {});
  }

  function watch() {
    const { freshAt } = strip();
    if (freshAt !== null && freshAt >= visit.startedAt) visit.freshAt = freshAt;
    const silent = visit.freshAt === null ? mono() - visit.startedAt >= OPENING_MS : mono() - visit.freshAt >= PAGE_LOST_MS;
    if (silent) {
      leave();
      lose("page_lost");
      return;
    }
    if (visit.freshAt !== null && visit.caption !== order.caption) {
      visit.caption = order.caption;
      page.caption(order.caption).catch(() => {});
    }
    if (visit.freshAt !== null) tellSound();
    if (!visit.checking && mono() - visit.checkedAt >= CLOSED_CHECK_MS) checkClosed(visit);
  }

  function release() {
    visit = null;
    if (claimed === null) return;
    game.revoke(claimed).catch(() => log.event("revoke_failed", {}));
    claimed = null;
  }

  function chosen() {
    return order !== null && order.mark !== null;
  }

  function stopAll() {
    ["capture", "recorder", "browser"].forEach((name) => units[name].stop("SIGTERM"));
    if (units.capture.child || units.recorder.child || units.browser.child) return;
    units.display.stop("SIGTERM");
    units.sound.stop("SIGTERM");
  }

  function keepRunning() {
    const start = (unit) => {
      if (chosen() || unit.failures === 0) unit.ensure();
    };
    start(units.display);
    start(units.sound);
    const hears = units.sound.child !== null && fs.existsSync(pulseSocket);
    if (hears) start(units.recorder);
    if (rig.displayReady()) start(units.capture);
    if (hears && rig.displayReady()) start(units.browser);
    rig.checkCapture();
    if (units.recorder.child && rig.silentSince(heardAt, units.recorder.upAt, CAPTURE_SILENT_MS)) units.sound.stop("SIGKILL");
  }

  function isHere() {
    return visit !== null && visit.freshAt !== null && mono() - strip().freshAt < PAGE_AGE_MS;
  }

  function state() {
    if (!chosen()) return "empty";
    if (refusal) return refusal;
    const seen = visit !== null && visit.freshAt !== null;
    const here = isHere();
    const heard = heardAt !== null || units.sound.failures > 0 || units.recorder.failures > 0;
    if (heard && !sound.fresh()) lost = "sound_lost";
    else if (seen && !here) lost = "page_lost";
    else if (here && strip().scene === 0) return "finished";
    else if (here && !holding()) {
      lost = null;
      return "on_air";
    }
    return lost || "opening";
  }

  return {
    want(next) {
      const before = order;
      order = next;
      if (!next) {
        if (before) release();
        return;
      }
      if (before && sameChoice(before, next)) return;
      visit = null;
      refusal = null;
      lost = null;
      failures = 0;
      retryAt = 0;
      rig.forgive();
      if (!chosen()) {
        release();
        leave();
      }
    },
    step() {
      if (!order) {
        stopAll();
        return;
      }
      keepRunning();
      if (!chosen() || !page || !page.ready) return;
      if (visit && visit.startedAt !== null) watch();
      else if (!visit && mono() >= retryAt) open();
    },
    heard: () => (visit && order && sameSound(visit.told, order.sound) ? visit.heard : null),
    rests(choice) {
      if (!order || order.choice !== choice) return false;
      if (!chosen()) return true;
      if (refusal) return refusal === "gone";
      return isHere() && strip().scene === 0 && sound.fresh();
    },
    report: () => (order ? { choice: order.choice, state: state() } : null),
    kill() {
      order = null;
      visit = null;
      rig.killAll();
    },
    idle: rig.idle,
    generation: () => (visit ? visit.generation : null),
    pids: rig.pids,
  };
}

module.exports = { OPENING_MS, PAGE_LOST_MS, ASK_AGAIN_MS, createRoomRig };
