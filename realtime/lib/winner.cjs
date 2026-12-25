"use strict";

// Winner-resolution rules for the online tug-of-war match. Extracted from the
// server so the winner contract can be unit-tested and kept internally
// consistent.
//
// Sign convention (single source of truth): the answer handler moves
// rope.position NEGATIVE when the HOST answers correctly and POSITIVE when the
// GUEST answers correctly. Therefore a rope that settles below 0 means the host
// pulled it to their side and wins; at/above 0 the guest wins. This mirrors the
// client render (host is on the left; a negative --arena-rope-offset moves the
// rope left toward the host). Do NOT flip this sign without flipping the answer
// handler and the client render together — the three layers must agree.
//
// Score-based finishes ("time" / "questions" exhaustion) fall back to the
// higher raw correct-answer count. Forced winners ("disconnect" / "forfeit")
// are decided by the caller (the present player wins) and pass straight through.

function scoreWinner(hostScore, guestScore) {
  if (hostScore === guestScore) return "draw";
  return hostScore > guestScore ? "host" : "guest";
}

function ropeWinner(ropePosition) {
  return ropePosition < 0 ? "host" : "guest";
}

function resolveWinner(params) {
  var p = params || {};
  var forced = p.forcedWinner;
  if (forced === "host" || forced === "guest") return forced;
  if (p.reason === "unfinished") return "";
  if (p.reason === "rope") return ropeWinner(p.ropePosition);
  return scoreWinner(p.hostScore, p.guestScore);
}

module.exports = { scoreWinner, ropeWinner, resolveWinner };
