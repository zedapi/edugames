"use strict";

const { STEPS_TO_WIN, ROPE_STEP, ROPE_LIMIT } = require("./rules.cjs");

function leadOf(hostScore, guestScore) {
  return hostScore - guestScore;
}

function ropeOf(lead) {
  return Math.max(-ROPE_LIMIT, Math.min(ROPE_LIMIT, 0 - lead * ROPE_STEP));
}

function ropeEnding(lead) {
  return Math.abs(lead) >= STEPS_TO_WIN;
}

function isDecided({ hostScore, guestScore, hostLeft, guestLeft }) {
  if (hostLeft === 0 && guestLeft === 0) return false;
  const lead = leadOf(hostScore, guestScore);
  if (lead > 0) return guestLeft < lead;
  if (lead < 0) return hostLeft < -lead;
  return false;
}

function winnerFor({ reason, hostScore, guestScore, stayed }) {
  if (reason === "forfeit" || reason === "disconnect") return stayed;
  if (reason === "unfinished") return "";
  if (hostScore === guestScore) return "draw";
  return hostScore > guestScore ? "host" : "guest";
}

module.exports = { leadOf, ropeOf, ropeEnding, isDecided, winnerFor };
