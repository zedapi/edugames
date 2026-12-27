"use strict";

const crypto = require("node:crypto");

const MARK = /^[0-9a-f]{32}$/;

function newMark() {
  return crypto.randomBytes(16).toString("hex");
}

function isMark(value) {
  return typeof value === "string" && MARK.test(value);
}

function seatOf(player) {
  if (player.isBot) return "bot";
  return player.userId > 0 ? "u:" + player.userId : player.identityId;
}

function createPeopleMark(key) {
  return function peopleOf(room) {
    const { host, guest } = room.players;
    if (!guest.identityId) return null;
    const people = JSON.stringify([room.liveMark, seatOf(host), host.name, seatOf(guest), guest.name]);
    return crypto.createHmac("sha256", key).update(people).digest("hex").slice(0, 32);
  };
}

module.exports = { newMark, isMark, createPeopleMark };
