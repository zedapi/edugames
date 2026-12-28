"use strict";

const crypto = require("node:crypto");
const { createLiveCalls } = require("./live-calls.cjs");
const { createPeopleMark, isMark } = require("./live-marks.cjs");
const { liveKey } = require("./live-signing.cjs");
const { createLiveSubscription } = require("./live-subscription.cjs");
const { broadcastState, describeQuestions, describeRoom } = require("./live-view.cjs");

const MIN_SECRET = 32;
const NAMESPACE = "/live-broadcast";
const OFF = Object.freeze({ handle: () => false, roomState() {}, event() {}, roomGone() {} });
const BAD_REQUEST = [400, { error: "bad_request" }];
const ROOM_GONE = [404, { error: "room_gone" }];

function isWhole(value, min) {
  return Number.isSafeInteger(value) && value >= min;
}

function refused(error) {
  return [409, { error }];
}

function createFitCheck(fitsBroadcast) {
  const known = new WeakMap();

  function fits(question) {
    try {
      return (
        fitsBroadcast({
          text: question.text,
          options: question.options,
          hasImage: Boolean(question.imageUrl || question.imageUnavailable),
        }) === true
      );
    } catch (_) {
      return false;
    }
  }

  return function tooLongIn(room) {
    if (room.mode === "math") return [];
    if (!known.has(room)) {
      known.set(room, room.questionBank.flatMap((question, index) => (fits(question) ? [] : [index + 1])));
    }
    return known.get(room);
  };
}

function build({ io, rooms, secret, makeState, loadFit, now, log, fail }) {
  const fitsBroadcast = loadFit();
  if (typeof fitsBroadcast !== "function") throw new Error("the check of question lengths is missing");
  const peopleOf = createPeopleMark(crypto.randomBytes(32));
  const tooLongIn = createFitCheck(fitsBroadcast);
  const subscription = createLiveSubscription({
    namespace: io.of(NAMESPACE),
    isOpen: (room) => rooms.get(room.code) === room,
    peopleOf,
    stateOf: (room) => broadcastState(makeState(room, true)),
    now,
    log,
    fail,
  });
  const describe = (room) => describeRoom(room, peopleOf(room), tooLongIn(room));
  const roomByMark = (mark) => Array.from(rooms.values()).find((room) => room.liveMark === mark);

  const answers = new Map([
    ["/internal/live/v2/rooms", ({ user_id: userId }) => {
      if (!isWhole(userId, 1)) return BAD_REQUEST;
      const own = Array.from(rooms.values()).filter(
        (room) => room.status !== "finished" && room.players.host.userId === userId,
      );
      return [200, { rooms: own.map(describe) }];
    }],
    ["/internal/live/v2/room", ({ code, room: mark }) => {
      const byCode = typeof code === "string" && /^\d{6}$/.test(code);
      if (byCode === isMark(mark)) return BAD_REQUEST;
      const room = byCode ? rooms.get(code) : roomByMark(mark);
      if (!room) return ROOM_GONE;
      return [200, { room: { ...describe(room), questions: describeQuestions(room) } }];
    }],
    ["/internal/live/v2/ticket", ({ session_id: sessionId, choice, room: mark, people }) => {
      if (!isWhole(sessionId, 1) || !isWhole(choice, 0) || !isMark(mark) || !isMark(people)) return BAD_REQUEST;
      if (subscription.isStale(sessionId, choice)) return refused("stale");
      const room = roomByMark(mark);
      if (!room) return ROOM_GONE;
      if (peopleOf(room) !== people) return refused("people_changed");
      if (tooLongIn(room).length > 0) return refused("too_long");
      return [200, subscription.issue(sessionId, choice, room, people)];
    }],
    ["/internal/live/v2/revoke", ({ session_id: sessionId }) => {
      if (!isWhole(sessionId, 1)) return BAD_REQUEST;
      subscription.revoke(sessionId);
      return [200, { ok: true }];
    }],
  ]);

  return {
    handle: createLiveCalls({ key: liveKey(secret, "live-game:v2"), now, answers, fail }),
    roomState: subscription.roomState,
    event: subscription.event,
    roomGone: subscription.roomGone,
  };
}

function openLiveGame({ enabled, secret, log, ...parts }) {
  if (!enabled) return OFF;
  const quietly = (line) => {
    try {
      log(line);
    } catch (_) {}
  };
  const fail = (error) => quietly("error: " + String((error && error.message) || error).replace(/\d/g, "#"));
  const usable = String(secret || "").trim();
  if (usable.length < MIN_SECRET) {
    quietly("off: LIVE_BROADCAST_SECRET is missing or shorter than " + MIN_SECRET + " characters");
    return OFF;
  }
  try {
    return build({ ...parts, secret: usable, log: quietly, fail });
  } catch (error) {
    fail(error);
    quietly("off: the live broadcast could not be prepared");
    return OFF;
  }
}

module.exports = { openLiveGame };
