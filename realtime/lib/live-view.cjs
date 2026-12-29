"use strict";

const STATE_FIELDS = [
  "mode",
  "status",
  "winner",
  "finishReason",
  "timeLimitSec",
  "remainingSec",
  "ropePosition",
  "ropeLimit",
  "canStart",
  "opponentType",
  "phase",
  "startsAt",
  "endsAt",
  "serverNow",
  "lead",
  "stepsToWin",
];
const PLAYER_FIELDS = ["name", "score", "connected", "ready", "exhausted", "voiceEnabled", "isBot"];
const QUESTION_FIELDS = [
  "side",
  "seq",
  "question",
  "options",
  "answered",
  "selectedIndex",
  "correctIndex",
  "isCorrect",
  "playerName",
  "imageUrl",
  "imageUnavailable",
];

function pick(source, fields) {
  if (!source) return null;
  return Object.fromEntries(fields.filter((field) => field in source).map((field) => [field, source[field]]));
}

function broadcastQuestion(entry, players) {
  const question = pick(entry, QUESTION_FIELDS);
  return question && { ...question, playerName: players[entry.side].name };
}

function broadcastState(state) {
  const { players, spectatorQuestions } = state;
  return {
    ...pick(state, STATE_FIELDS),
    subject: { name: state.subject.name },
    math: pick(state.math, ["operations", "difficulty"]),
    bot: pick(state.bot, ["name", "difficulty", "difficultyLabel"]),
    players: { host: pick(players.host, PLAYER_FIELDS), guest: pick(players.guest, PLAYER_FIELDS) },
    spectatorQuestion: broadcastQuestion(state.spectatorQuestion, players),
    spectatorQuestions: {
      activeSide: spectatorQuestions.activeSide,
      host: broadcastQuestion(spectatorQuestions.host, players),
      guest: broadcastQuestion(spectatorQuestions.guest, players),
    },
  };
}

function person(player) {
  return { name: player.name, connected: Boolean(player.connected), bot: Boolean(player.isBot) };
}

function describeRoom(room, people, tooLong) {
  const { host, guest } = room.players;
  return {
    room: room.liveMark,
    people,
    status: room.status,
    mode: room.mode,
    created_at: room.createdAt,
    host: person(host),
    guest: guest.identityId ? person(guest) : null,
    subject: { id: room.subject.id, name: room.subject.name },
    question_count: room.questionBank.length,
    too_long: tooLong,
  };
}

function describeQuestions(room) {
  if (room.mode === "math") return [];
  return room.questionBank.map((question, index) => ({
    number: index + 1,
    text: question.text,
    options: question.options,
    correct: question.correct,
    image_url: question.imageUrl,
    image_unavailable: question.imageUnavailable,
  }));
}

module.exports = { broadcastState, describeRoom, describeQuestions };
