"use strict";

// Width of `online_quiz_rooms.status`. A longer value makes the whole insert
// fail on MySQL, which loses the finished session for good, so the reason is
// dropped in favour of the neutral status rather than the row.
const ROOM_STATUS_MAX_LENGTH = 32;
const ROOM_STATUS_FALLBACK = "finished";

function persistedRoomStatus(reason) {
  const value = String(reason == null ? "" : reason).trim();

  if (value === "" || value.length > ROOM_STATUS_MAX_LENGTH) {
    return ROOM_STATUS_FALLBACK;
  }

  return value;
}

module.exports = {
  ROOM_STATUS_MAX_LENGTH,
  ROOM_STATUS_FALLBACK,
  persistedRoomStatus,
};
