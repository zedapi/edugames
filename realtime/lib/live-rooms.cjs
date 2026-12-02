"use strict";

function liveRoomCount(rooms, resultSaved) {
  let count = 0;
  for (const room of rooms.values()) {
    if (!room) continue;
    if (room.status !== "finished" || !resultSaved(room)) count += 1;
  }
  return count;
}

module.exports = { liveRoomCount };
