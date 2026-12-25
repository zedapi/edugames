"use strict";

const DEFAULT_SOCKETS_PER_IDENTITY = 60;
const MAX_SOCKETS_PER_IDENTITY = 1000;
const TOO_MANY_CONNECTIONS = "too_many_connections";

function resolveSocketsPerIdentity(value) {
  const text = String(value == null ? "" : value).trim();
  const parsed = /^[0-9]+$/.test(text) ? Number(text) : 0;
  if (parsed < 1) return DEFAULT_SOCKETS_PER_IDENTITY;

  return Math.min(parsed, MAX_SOCKETS_PER_IDENTITY);
}

function identityRoom(claims) {
  const uid = Number(claims && claims.uid) || 0;
  if (uid > 0) return "identity:u:" + uid;

  const gid = String(claims && claims.gid ? claims.gid : "").trim();
  if (gid) return "identity:g:" + gid;

  return "identity:s:" + String(claims && claims.sid ? claims.sid : "").trim();
}

function admitSocket(io, socket, claims, limit) {
  const room = identityRoom(claims);
  const members = io.sockets.adapter.rooms.get(room);
  const others = members ? members.size - (members.has(socket.id) ? 1 : 0) : 0;
  if (others >= limit) return false;

  socket.join(room);

  return true;
}

module.exports = {
  DEFAULT_SOCKETS_PER_IDENTITY,
  MAX_SOCKETS_PER_IDENTITY,
  TOO_MANY_CONNECTIONS,
  admitSocket,
  resolveSocketsPerIdentity,
};
