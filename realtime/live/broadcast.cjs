"use strict";

const { readKey, readOutputUrl } = require("./output-target.cjs");
const { IDLE_STATS } = require("./encoder.cjs");
const { PAGE_SILENT_MS } = require("./stage-rig.cjs");

const POLL_MS = 1000;
const REPORT_MS = 2000;
const CONTROL_WAIT_MS = 500;

function createBroadcast(options) {
  const { client, config, control, director, log, mono, now, pump, rig, startEncoder, forgetPreview, wait } = options;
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
    return { ...control.view(), generation: rig.generation() };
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

  function reasonOf(state) {
    if (state.phase !== "live" || state.mode !== "game") return state.reason;
    const gap = pump.missing();
    const lost = pump.holding() || (gap !== null && gap.until - gap.since >= PAGE_SILENT_MS);
    return lost ? "picture_lost" : null;
  }

  function reportBody(state) {
    const stats = encoder ? encoder.stats() : IDLE_STATS;
    return {
      session_id: state.sessionId,
      revision: state.revision,
      phase: state.phase,
      reason: reasonOf(state),
      shown: pump.shown(),
      first_frame_at: state.firstFrameAt,
      encoder: { ...stats, dropped: stats.dropped + pump.dropped() },
      restarts: state.restarts,
      supervisor_started_at: startedAt,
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
    stageState: () => director.state(view(), now()),
    noteWritten(record) {
      if (record.end) control.endShown();
    },
    step() {
      if (!options.hasCard) control.fail("card_unavailable");
      if (!polling && (polledAt === null || mono() - polledAt >= POLL_MS)) poll();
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
      rig.want(!state.final && state.sessionId !== null);
      rig.step();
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
      if (!applied) return { status: 409, body: { applied: false, shown: pump.shown(), applied_at: null } };
      const showing = command.desired === "on" && !command.hidden;
      const record = await Promise.race([pump.settled(showing ? "game" : null), wait(CONTROL_WAIT_MS)]);
      if (record) return { status: 200, body: { applied: true, shown: record.shown, applied_at: record.at } };
      return { status: 504, body: { applied: true, shown: pump.shown(), applied_at: null } };
    },
    health() {
      const state = view();
      return { ok: true, phase: state.phase, shown: pump.shown(), started_at: startedAt };
    },
    encoder: () => encoder,
    shutdown() {
      closing = true;
      if (encoder) closeEncoder();
      if (encoder) encoder.step();
      rig.want(false);
      rig.step();
    },
    idle: () => !encoder && rig.idle(),
  };
}

module.exports = { POLL_MS, REPORT_MS, CONTROL_WAIT_MS, createBroadcast };
