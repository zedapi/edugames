"use strict";

const crypto = require("node:crypto");

const TICKET_TTL_MS = 30000;
const BEAT_MS = 250;
const TICKET = /^[A-Za-z0-9_-]{43}$/;

function hashOf(ticket) {
  return crypto.createHash("sha256").update(ticket).digest();
}

function createLiveSubscription({ namespace, isOpen, peopleOf, stateOf, now, log, fail }) {
  let slot = null;
  let latest = null;

  function drop(reason) {
    const ended = slot;
    slot = null;
    if (!ended) return;
    clearInterval(ended.beat);
    if (ended.holder) {
      log("subscription ended session=" + ended.sessionId + " choice=" + ended.choice + " reason=" + (reason || "lost"));
    }
    if (!ended.socket) return;
    try {
      if (reason) ended.socket.emit("live:closed", { reason });
    } finally {
      ended.socket.disconnect(true);
    }
  }

  function guard(work) {
    try {
      work();
    } catch (error) {
      fail(error);
      try {
        drop("");
      } catch (again) {
        fail(again);
      }
    }
  }

  function difference() {
    if (!isOpen(slot.room)) return "room_gone";
    const people = peopleOf(slot.room);
    if (people === slot.people) return "";
    const seatEmptied = people === null && slot.frozen && slot.room.status === "finished";
    return seatEmptied ? "" : "people_changed";
  }

  function send(event, payload) {
    const reason = difference();
    if (reason) drop(reason);
    else slot.socket.emit(event, payload);
    return !reason;
  }

  function sendState() {
    const own = slot;
    const finished = own.room.status === "finished";
    if (finished && own.frozen) return;
    if (send("room:state", stateOf(own.room))) own.frozen = finished;
  }

  function isWatching(room) {
    return slot !== null && slot.socket !== null && slot.room === room;
  }

  function admits(ticket) {
    if (!slot || slot.holder || now() >= slot.expiresAt) return false;
    if (typeof ticket !== "string" || !TICKET.test(ticket)) return false;
    return crypto.timingSafeEqual(hashOf(ticket), slot.hash);
  }

  namespace.use((socket, next) => {
    const { auth } = socket.handshake;
    if (!admits(auth && auth.ticket)) {
      next(new Error("unauthorized"));
      return;
    }
    slot.holder = socket.id;
    next();
  });

  function open(socket) {
    const own = slot;
    if (!own || own.holder !== socket.id) {
      socket.disconnect(true);
      return;
    }
    own.socket = socket;
    socket.on("disconnect", () => {
      own.socket = null;
      if (slot === own) drop("");
    });
    log("subscription opened session=" + own.sessionId + " choice=" + own.choice);
    sendState();
    if (slot !== own) return;
    own.beat = setInterval(() => guard(() => send("live:beat", {})), BEAT_MS);
    own.beat.unref();
  }

  namespace.on("connection", (socket) => guard(() => open(socket)));

  return {
    isStale(sessionId, choice) {
      if (latest && latest.sessionId === sessionId && choice < latest.choice) return true;
      latest = { sessionId, choice };
      return false;
    },
    issue(sessionId, choice, room, people) {
      guard(() => drop("replaced"));
      const ticket = crypto.randomBytes(32).toString("base64url");
      slot = {
        sessionId,
        choice,
        room,
        people,
        hash: hashOf(ticket),
        expiresAt: now() + TICKET_TTL_MS,
        holder: null,
        socket: null,
        beat: null,
        frozen: false,
      };
      return { ticket, ttl_ms: TICKET_TTL_MS };
    },
    revoke(sessionId) {
      if (slot && slot.sessionId === sessionId) guard(() => drop("revoked"));
    },
    roomState(room) {
      if (isWatching(room)) guard(sendState);
    },
    event(room, name, payload) {
      if (isWatching(room)) guard(() => send(name, payload));
    },
    roomGone(room) {
      if (slot && slot.room === room) guard(() => drop("room_gone"));
    },
  };
}

module.exports = { createLiveSubscription };
