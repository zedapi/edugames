"use strict";

const { readKey, readOutputUrl } = require("./output-target.cjs");
const { IDLE_STATS } = require("./encoder.cjs");
const { VERSION } = require("./control-server.cjs");
const { PAGE_SILENT_MS } = require("./stage-rig.cjs");

const POLL_MS = 1000;
const REPORT_MS = 2000;
const CONTROL_WAIT_MS = 500;
const SHOW_PAGE = "/show/";

function createBroadcast(options) {
  const { client, config, control, director, log, mono, now, pump, rig, room, startEncoder, forgetPreview, wait } = options;
  const player = options.player || null;
  const startedAt = now();
  let encoder = null;
  let session = null;
  let phase = null;
  let polledAt = null;
  let polling = false;
  let reporting = false;
  let reportedAt = null;
  let contact = null;
  let closing = false;

  function view() {
    const state = control.view();
    if (state.source !== "room") return { ...state, generation: rig.generation() };
    const resting = state.room.mark === null || room.rests(state.room.choice);
    return { ...state, generation: room.generation(), launches: options.launches(), heard: room.heard(), resting };
  }

  function targetFrom(output) {
    log.hide(output.key);
    const key = readKey(output.key);
    return { key, target: config.testOutput || readOutputUrl(output.url) };
  }

  async function openEncoder() {
    const ticket = control.beginEncoder();
    if (!ticket) return;
    let output = null;
    try {
      output = targetFrom(await client.output(ticket.sessionId));
    } catch (error) {
      const refused = error.message === "output_refused";
      log.event("output_unavailable", { reason: error.message });
      control.encoderExited(ticket, refused ? "output_refused" : "output_unavailable");
      return;
    }
    if (closing || !control.mayUseOutput(ticket)) {
      control.abandonEncoder(ticket);
      return;
    }
    const mine = startEncoder({
      ...output,
      ticket,
      onLive: () => control.encoderLive(ticket),
      onExit: (reason) => {
        if (encoder === mine) {
          encoder = null;
          pump.detach();
          forgetPreview();
        }
        log.event("encoder_closed", { reason });
        control.encoderExited(ticket, reason);
      },
    });
    encoder = mine;
    try {
      await mine.start();
      if (encoder === mine) pump.attach(mine);
    } catch (_) {
      mine.kill("encoder_missing");
    }
  }

  function closeEncoder() {
    pump.detach();
    encoder.finish({ drain: !control.view().hidden });
  }

  async function poll() {
    polling = true;
    polledAt = mono();
    let result = "ok";
    try {
      control.applyDesired(await client.desired());
    } catch (error) {
      result = error.message;
    }
    if (contact !== result) log.event("control_contact", { result });
    contact = result;
    polling = false;
  }

  function stepRigs(state) {
    const open = !state.final && state.sessionId !== null;
    const inRoom = state.source === "room";
    const order = open && inRoom && state.phase !== "stopping" && rig.idle();
    rig.want(open && !inRoom && room.idle(), state.source === "show" ? SHOW_PAGE : "/");
    const sound = { revision: state.revision, ...state.sound };
    room.want(order ? { ...state.room, sound, sessionId: state.sessionId, locale: state.locale } : null);
    rig.step();
    room.step();
  }

  function stepShow() {
    const state = control.view();
    if (!player || state.source !== "show" || state.final) return;
    try {
      player.follow(state);
    } catch (error) {
      log.event("show_failed", { reason: error.message });
      control.fail("source_unsupported");
      return;
    }
    control.showEnds(player.endsAt());
    if (player.finalPassed()) reportedAt = null;
  }

  function stageState() {
    const state = view();
    const at = now();
    if (state.source !== "show") return director.state(state, at);
    const scene = player && !state.final ? player.scene(state.sessionId, at) : null;
    if (!scene) return director.state({ ...state, scene: "idle" }, at);
    return { v: 2, generation: state.generation, tick: at % 2 ** 32, revision: state.pictureRevision, locale: state.locale, ...scene };
  }

  function answer(status, applied, record) {
    const known = record || { shown: pump.shown(), revision: pump.writtenRevision() ?? view().revision, at: null, sound: pump.heard() };
    const { shown, revision, at, sound } = known;
    return { status, body: { version: VERSION, applied, shown, revision, applied_at: at, sound } };
  }

  function reasonOf(state) {
    if (state.phase !== "live" || state.mode !== "game") return state.reason;
    const gap = pump.missing();
    const lost = pump.holding() || (gap !== null && gap.until - gap.since >= PAGE_SILENT_MS);
    return lost ? "picture_lost" : null;
  }

  function reportBody(state) {
    const stats = encoder ? encoder.stats() : IDLE_STATS;
    return {
      version: VERSION,
      session_id: state.sessionId,
      revision: pump.writtenRevision() ?? state.revision,
      phase: state.phase,
      reason: reasonOf(state),
      shown: pump.shown(),
      sound: pump.heard(),
      first_frame_at: state.firstFrameAt,
      encoder: { ...stats, dropped: stats.dropped + pump.dropped() },
      restarts: state.restarts,
      room: state.source === "room" ? room.report() || { choice: state.room.choice, state: "empty" } : null,
      supervisor_started_at: startedAt,
      ...(state.source === "show" ? { show: { plan: player ? player.plan(state) : null } } : {}),
    };
  }

  async function report(state) {
    reporting = true;
    reportedAt = mono();
    try {
      const status = await client.report(reportBody(state));
      if (state.final && status >= 200 && status < 300) control.reportSettled(state.sessionId);
    } catch (error) {
      log.event("report_failed", { reason: error.message });
    }
    reporting = false;
  }

  return {
    view,
    stageState,
    effectsAt: (tick) => (player ? player.effectsAt(tick) : []),
    noteWritten(record) {
      if (record.end) control.endShown();
    },
    step() {
      if (!options.hasCard) control.fail("card_unavailable");
      if (!polling && (polledAt === null || mono() - polledAt >= POLL_MS)) poll();
      stepShow();
      const state = view();
      if (state.sessionId !== session) {
        session = state.sessionId;
        director.reset();
      }
      if (state.phase !== phase) {
        phase = state.phase;
        reportedAt = null;
        log.event("phase", { session: state.sessionId, phase, reason: state.reason });
      }
      stepRigs(state);
      if (encoder) {
        encoder.step();
        if (state.close && encoder) closeEncoder();
      } else if (state.phase === "starting") {
        openEncoder();
      }
      if (!reporting && (reportedAt === null || mono() - reportedAt >= REPORT_MS)) report(state);
    },
    async control(command) {
      const applied = control.applyControl(command);
      if (!applied) return answer(409, false);
      const showing = command.source !== "room" && command.desired === "on" && !command.hidden;
      const record = await Promise.race([pump.settled(showing ? "game" : null), wait(CONTROL_WAIT_MS)]);
      return record ? answer(200, true, record) : answer(504, true);
    },
    health() {
      const state = view();
      return { ok: true, version: VERSION, phase: state.phase, shown: pump.shown(), started_at: startedAt };
    },
    encoder: () => encoder,
    shutdown() {
      closing = true;
      if (encoder) closeEncoder();
      if (encoder) encoder.step();
      rig.want(false);
      room.want(null);
      rig.step();
      room.step();
    },
    idle: () => !encoder && rig.idle() && room.idle(),
  };
}

module.exports = { POLL_MS, REPORT_MS, CONTROL_WAIT_MS, createBroadcast };
