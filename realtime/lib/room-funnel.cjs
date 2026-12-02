"use strict";

const OPPONENT_HUMAN = "human";
const OPPONENT_BOT = "bot";

// A bot guest is seated at room creation and never passes a join handler, so its
// room reaches "started" with no joined_at. The absence is the truth; this is the
// signal that says so, instead of leaving it to read as a lost write.
function roomOpponentType(room) {
  return room && room.bot ? OPPONENT_BOT : OPPONENT_HUMAN;
}

const CLOSE_WAIT_TIMEOUT = "wait_timeout";
const CLOSE_HOST_DISCONNECT = "host_disconnect";
const CLOSE_HOST_LEFT = "host_left";

// Only the host can start a match, so a room that holds a guest and never starts was
// closed one of three ways. The reason shares finish_reason with the match vocabulary
// and stays disjoint from it: these are written only while started_at is still empty.
function markPreStartClose(room, reason) {
  if (!room || room.startedAt) return false;

  room.finishReason = reason;

  return true;
}

module.exports = {
  OPPONENT_HUMAN,
  OPPONENT_BOT,
  CLOSE_WAIT_TIMEOUT,
  CLOSE_HOST_DISCONNECT,
  CLOSE_HOST_LEFT,
  roomOpponentType,
  markPreStartClose,
};
