"use strict";

const RETRY_AFTER_MS = 60 * 1000;
const MAX_ROUNDS = 5;

function unsavedResultAction(room, now) {
  if (!room || room.status !== "finished") return "none";
  if (room.persisted === true || room.persisting === true || room.persistAbandoned === true) return "none";
  if (!room.persistFailedAt) return "none";
  if (now - room.persistFailedAt < RETRY_AFTER_MS) return "wait";
  return (room.persistRounds || 0) >= MAX_ROUNDS ? "abandon" : "retry";
}

function resultSettled(room) {
  return room.persisted === true || room.persistAbandoned === true;
}

function sweepFinishedRoom(room, now, finishedTtlMs, deps) {
  const action = unsavedResultAction(room, now);
  if (action === "retry") {
    deps.persist(room);
  } else if (action === "abandon") {
    room.persistAbandoned = true;
    deps.log("[online-quiz:persist] pin=" + room.pin + " result ABANDONED unsaved after " + room.persistRounds + " rounds");
    deps.deadLetter(room, "abandoned");
  }
  if (now - room.endedAt > finishedTtlMs) {
    if (room.persisted !== true) {
      deps.log("[online-quiz:persist] pin=" + room.pin + " room destroyed with its result unsaved");
      deps.deadLetter(room, "destroyed");
    }
    deps.destroy(room);
  }
}

function unsavedFinishedRooms(rooms) {
  const unsaved = [];
  for (const room of rooms) {
    if (room && room.status === "finished" && room.persisted !== true && room.deadLettered !== true) unsaved.push(room);
  }
  return unsaved;
}

module.exports = {
  RETRY_AFTER_MS,
  MAX_ROUNDS,
  unsavedResultAction,
  resultSettled,
  sweepFinishedRoom,
  unsavedFinishedRooms,
};
