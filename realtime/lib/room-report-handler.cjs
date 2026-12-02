"use strict";

function createRoomReportHandler(dependencies) {
  return async function handleRoomReport(payload, ack) {
    var reply = typeof ack === "function" ? ack : function () {};
    var socket = dependencies.socket;
    var session = dependencies.session;

    if (dependencies.hitRateLimit(socket, "room:report", reply)) return;

    var reporterUserId = dependencies.toInt(session.uid, 0, 0);
    if (!session.authenticated || reporterUserId <= 0) {
      reply({
        ok: false,
        error: "Ochiq roomda shikoyat uchun tizimga kiring.",
      });
      return;
    }

    var presence = dependencies.socketPresence.get(socket.id);
    if (!presence || presence.side === "spectator") {
      reply({
        ok: false,
        error: "Shikoyat faqat o'yin xonasida beriladi.",
      });
      return;
    }

    var room = dependencies.rooms.get(presence.roomCode);
    if (!room || !dependencies.isRoomPublic(room)) {
      reply({
        ok: false,
        error: "Shikoyat faqat ochiq roomda beriladi.",
      });
      return;
    }

    var reason = dependencies.roomReport.normalizeReasonCode(
      payload && payload.reason,
    );
    if (!reason) {
      reply({ ok: false, error: "Shikoyat sababi noto'g'ri." });
      return;
    }

    var otherSide = presence.side === "host" ? "guest" : "host";
    var other = room.players[otherSide];
    var reportedUserId = other
      ? dependencies.toInt(other.userId, 0, 0)
      : 0;
    if (reportedUserId <= 0) {
      reply({
        ok: false,
        error: "Shikoyat qilinadigan o'yinchi yo'q.",
      });
      return;
    }

    if (reporterUserId === reportedUserId) {
      reply({ ok: false, error: "O'zingizga shikoyat qilib bo'lmaydi." });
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
      reply({ ok: false, error: "Shikoyatni saqlab bo'lmadi." });
    } finally {
      if (connection) connection.release();
    }
  };
}

module.exports = { createRoomReportHandler };
