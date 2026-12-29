"use strict";

const { refusal } = require("./online-match/codes.cjs");

function createRoomReportHandler(dependencies) {
  return async function handleRoomReport(payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    var socket = dependencies.socket;
    var session = dependencies.session;

    if (dependencies.hitRateLimit(socket, "room:report", reply)) return;

    var reporterUserId = dependencies.toInt(session.uid, 0, 0);
    if (!session.authenticated || reporterUserId <= 0) {
      reply(refusal("report_sign_in"));
      return;
    }

    var presence = dependencies.socketPresence.get(socket.id);
    if (!presence || presence.side === "spectator") {
      reply(refusal("report_not_in_room"));
      return;
    }

    var room = dependencies.rooms.get(presence.roomCode);
    if (!room || !dependencies.isRoomPublic(room)) {
      reply(refusal("report_not_public"));
      return;
    }

    var reason = dependencies.roomReport.normalizeReasonCode(
      payload && payload.reason,
    );
    if (!reason) {
      reply(refusal("report_reason"));
      return;
    }

    var otherSide = presence.side === "host" ? "guest" : "host";
    var other = room.players[otherSide];
    var reportedUserId = other
      ? dependencies.toInt(other.userId, 0, 0)
      : 0;
    if (reportedUserId <= 0) {
      reply(refusal("report_nobody"));
      return;
    }

    if (reporterUserId === reportedUserId) {
      reply(refusal("report_self"));
      return;
    }

    var connection = null;
    try {
      await dependencies.assertTablesReady();
      connection = await dependencies.dbPool.getConnection();
      await dependencies.roomReport.storeRoomReport(connection, {
        reporter_user_id: reporterUserId,
        reported_user_id: reportedUserId,
        room_code: room.code,
        reason_code: reason,
        created_at: new Date(),
      });
      reply({ ok: true });
    } catch (err) {
      dependencies.logServerError("room:report", err);
      reply(refusal("report_failed"));
    } finally {
      if (connection) connection.release();
    }
  };
}

module.exports = { createRoomReportHandler };
