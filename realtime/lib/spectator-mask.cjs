"use strict";

// Answer-secrecy helpers for the online tug-of-war spectator feed. Players must
// never receive the correct index / selected option / correctness of a
// shared-bank question they may not have reached yet — only spectators do.
// Extracted from the server so the masking contract can be unit-tested.

function maskSpectatorEntry(entry) {
  if (!entry || typeof entry !== "object") return entry;
  return Object.assign({}, entry, {
    correctIndex: -1,
    selectedIndex: -1,
    isCorrect: false,
  });
}

function maskSpectatorQuestions(questions) {
  if (!questions || typeof questions !== "object") return questions;
  return {
    activeSide: questions.activeSide,
    host: maskSpectatorEntry(questions.host),
    guest: maskSpectatorEntry(questions.guest),
  };
}

// Live-match spectator mask. This is the PRIMARY answer-secrecy defense for the
// spectator feed. Watch links are unauthenticated by design, so a player can
// always open one from a logged-out session (uid 0 + fresh identityId) and pass
// the player-identity check. Both sides are dealt the SAME question bank in
// different orders (lib/question-queue.cjs), so any option index leaked live is
// an answer key for a question the viewer may still face: correctIndex leaks it
// directly, and selectedIndex leaks it whenever the answer was correct. So while
// the match runs, spectators get correctness (who answered, right or wrong) but
// never the option indices. The real indices are revealed only once the room
// reaches "finished", when there is nothing left to cheat at.
function maskLiveSpectatorEntry(entry) {
  if (!entry || typeof entry !== "object") return entry;
  return Object.assign({}, entry, {
    correctIndex: -1,
    selectedIndex: -1,
  });
}

function maskLiveSpectatorQuestions(questions) {
  if (!questions || typeof questions !== "object") return questions;
  return {
    activeSide: questions.activeSide,
    host: maskLiveSpectatorEntry(questions.host),
    guest: maskLiveSpectatorEntry(questions.guest),
  };
}

module.exports = {
  maskSpectatorEntry,
  maskSpectatorQuestions,
  maskLiveSpectatorEntry,
  maskLiveSpectatorQuestions,
};
