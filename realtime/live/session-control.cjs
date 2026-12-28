"use strict";

const LEASE_CARD_MS = 5000;
const LEASE_STOP_MS = 60000;
const END_SCENE_MS = 5000;
const END_WAIT_MS = 1500;
const RESTART_DELAYS_MS = [2000, 4000, 8000];
const RESTART_WINDOW_MS = 600000;
const MAX_RESTARTS = 5;
const SOURCES = ["demo", "room"];
const BOTH_ON = { music: true, effects: true };
const NO_ROOM = { choice: 0, mark: null, people: null, caption: null };

function sameShow(one, other) {
  if (!one || !other) return !one && !other;
  const sameCounts = (part) => Object.keys(one[part]).every((name) => one[part][name] === other[part][name]);
  return one.seed === other.seed && ["points", "cursor"].every(sameCounts);
}

function sameOrder(left, right) {
  const [one, other] = [left.room || NO_ROOM, right.room || NO_ROOM];
  const [loud, wanted] = [left.sound || BOTH_ON, right.sound || BOTH_ON];
  return (
    ["desired", "hidden", "source", "locale"].every((name) => left[name] === right[name]) &&
    Object.keys(NO_ROOM).every((name) => one[name] === other[name]) &&
    Object.keys(BOTH_ON).every((name) => loud[name] === wanted[name]) &&
    left.picture_revision === right.picture_revision &&
    sameShow(left.show, right.show)
  );
}

function createSessionControl(options) {
  const { now, mono } = options;
  const offersShow = options.offersShow || (() => false);
  const closed = new Set();
  let current = null;

  function isFinal() {
    return current.phase === "ended" || current.phase === "failed";
  }

  function isKnown(session) {
    return session.source === "show" ? offersShow(session.locale) : SOURCES.includes(session.source);
  }

  function isDone() {
    return current.phase === "stopping" && current.stop.reason === "show_done";
  }

  function finish(phase, reason) {
    current.phase = phase;
    current.reason = reason;
    current.desired = "off";
    closed.add(current.id);
  }

  function requestStop(reason, stop = {}) {
    if (current.phase === "stopping" || isFinal()) return;
    current.desired = "off";
    current.stop = { at: mono(), reason, outcome: stop.outcome || "ended", withEnd: stop.withEnd !== false, endShown: false };
    current.reason = reason;
    current.phase = "stopping";
    if (!current.encoder) finish(current.stop.outcome, reason);
  }

  function open(session) {
    current = {
      id: session.id,
      revision: session.revision,
      order: session,
      desired: session.desired,
      hidden: session.hidden,
      source: session.source,
      locale: session.locale,
      room: session.room || NO_ROOM,
      sound: session.sound || BOTH_ON,
      pictureRevision: session.picture_revision ?? session.revision,
      show: session.show ? { ...session.show } : null,
      showEndsAt: null,
      endsAt: session.ends_at,
      deadline: mono() + (session.ends_at - now()),
      leaseAt: mono(),
      phase: "starting",
      reason: null,
      stop: null,
      encoder: null,
      attempts: 0,
      exits: [],
      restarts: 0,
      startAt: mono(),
      firstFrameAt: null,
    };
    if (session.desired === "off") requestStop("stopped");
    else if (!isKnown(session)) requestStop("source_unsupported", { outcome: "failed" });
  }

  function learn(show) {
    current.show.first_frame_at = show.first_frame_at ?? current.show.first_frame_at;
    current.show.plan = show.plan ?? current.show.plan;
  }

  function merge(command) {
    if (command.revision < current.revision || command.source !== current.source) return false;
    const newer = command.revision > current.revision;
    current.revision = command.revision;
    current.hidden = newer ? command.hidden : current.hidden || command.hidden;
    if (newer) {
      current.order = command;
      current.locale = command.locale;
      current.room = command.room || NO_ROOM;
      current.sound = command.sound || BOTH_ON;
      current.pictureRevision = command.picture_revision ?? command.revision;
    }
    if (command.show) learn(command.show);
    if (command.desired === "off") requestStop("stopped");
    return true;
  }

  function mergeSession(session) {
    if (!merge(session)) return;
    current.leaseAt = mono();
    current.endsAt = Math.min(current.endsAt, session.ends_at);
    current.deadline = Math.min(current.deadline, mono() + (session.ends_at - now()));
  }

  function tick() {
    if (!current || isFinal()) return;
    const at = mono();
    if (current.phase !== "stopping") {
      if (current.showEndsAt !== null && now() >= current.showEndsAt) requestStop("show_done", { withEnd: false });
      else if (now() >= current.endsAt || at >= current.deadline) requestStop("ends_at");
      else if (at - current.leaseAt >= LEASE_STOP_MS) requestStop("control_lost", { withEnd: false });
    }
  }

  function mustClose() {
    if (!current) return true;
    if (isFinal()) return true;
    if (current.phase !== "stopping") return false;
    const elapsed = mono() - current.stop.at;
    if (!current.stop.withEnd || current.hidden) return true;
    if (current.source === "room") return elapsed >= END_SCENE_MS;
    return elapsed >= END_SCENE_MS || (elapsed >= END_WAIT_MS && !current.stop.endShown);
  }

  function mode() {
    if (!current || isFinal() || current.hidden) return "card";
    if (mono() - current.leaseAt >= LEASE_CARD_MS) return "card";
    if (current.source === "room") return current.phase === "stopping" ? "card" : "room";
    if (current.phase !== "stopping" || isDone()) return "game";
    return current.stop.withEnd ? "end" : "card";
  }

  function owns(ticket) {
    return Boolean(current && current.encoder && current.encoder === ticket);
  }

  return {
    applyDesired(answer) {
      const session = answer.enabled ? answer.session : null;
      if (current && !isFinal() && (!session || session.id !== current.id)) {
        requestStop(!answer.enabled ? "disabled" : "session_replaced");
        return;
      }
      if (current && isFinal() && answer.session && answer.session.id === current.id) return;
      if (current && isFinal()) current = null;
      if (current) mergeSession(session);
      else if (answer.session && !closed.has(answer.session.id)) {
        open(answer.session);
        if (!answer.enabled) requestStop("disabled");
      }
      tick();
    },
    applyControl(command) {
      if (!current || isFinal() || command.id !== current.id) return false;
      if (command.revision === current.revision) {
        if (!sameOrder(command, current.order)) return false;
        if (command.show) learn(command.show);
        return true;
      }
      return merge(command) && current.desired === command.desired;
    },
    tick,
    view() {
      tick();
      return {
        mode: mode(),
        scene: current && current.phase === "stopping" && !isDone() ? "end" : current && !isFinal() ? "play" : "idle",
        sessionId: current ? current.id : null,
        revision: current ? current.revision : 0,
        pictureRevision: current ? current.pictureRevision : 0,
        locale: current ? current.locale : null,
        source: current ? current.source : null,
        room: current ? current.room : NO_ROOM,
        sound: current ? current.sound : BOTH_ON,
        show: current ? current.show : null,
        endsAt: current ? current.endsAt : null,
        hidden: Boolean(current && current.hidden),
        phase: current ? current.phase : "idle",
        reason: current ? current.reason : null,
        final: Boolean(current && isFinal()),
        firstFrameAt: current ? current.firstFrameAt : null,
        restarts: current ? current.restarts : 0,
        close: mustClose(),
      };
    },
    beginEncoder() {
      tick();
      if (!current || current.phase === "stopping" || isFinal() || current.encoder) return null;
      if (mono() < current.startAt || mono() - current.leaseAt >= LEASE_CARD_MS) return null;
      current.attempts += 1;
      current.encoder = { sessionId: current.id, revision: current.revision, attempt: current.attempts };
      return current.encoder;
    },
    mayUseOutput(ticket) {
      tick();
      return owns(ticket) && current.phase !== "stopping" && !isFinal() && ticket.revision === current.revision;
    },
    abandonEncoder(ticket) {
      if (!owns(ticket)) return;
      current.encoder = null;
      if (current.phase === "stopping") finish(current.stop.outcome, current.stop.reason);
    },
    encoderLive(ticket) {
      if (!owns(ticket) || current.phase === "stopping" || isFinal()) return;
      if (current.firstFrameAt === null) current.firstFrameAt = now();
      current.phase = "live";
      current.reason = null;
    },
    encoderExited(ticket, reason) {
      if (!owns(ticket)) return;
      current.encoder = null;
      if (current.phase === "stopping") {
        finish(current.stop.outcome, current.stop.reason);
        return;
      }
      const at = mono();
      current.exits = current.exits.filter((exit) => at - exit < RESTART_WINDOW_MS).concat(at);
      if (current.exits.length > MAX_RESTARTS) {
        finish("failed", "encoder_unstable");
        return;
      }
      current.restarts += 1;
      current.phase = "starting";
      current.reason = reason;
      current.startAt = at + RESTART_DELAYS_MS[Math.min(current.exits.length, RESTART_DELAYS_MS.length) - 1];
    },
    showEnds(at) {
      if (current) current.showEndsAt = at;
    },
    endShown() {
      if (current && current.phase === "stopping") current.stop.endShown = true;
    },
    fail(reason) {
      if (current && !isFinal()) requestStop(reason, { outcome: "failed", withEnd: false });
    },
    reportSettled(sessionId) {
      if (current && isFinal() && current.id === sessionId) current = null;
    },
  };
}

module.exports = {
  LEASE_CARD_MS,
  LEASE_STOP_MS,
  END_SCENE_MS,
  END_WAIT_MS,
  RESTART_DELAYS_MS,
  RESTART_WINDOW_MS,
  MAX_RESTARTS,
  createSessionControl,
};
