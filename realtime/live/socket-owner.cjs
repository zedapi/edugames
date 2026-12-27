"use strict";

const fs = require("node:fs");

const TABLE = "/proc/self/net/tcp";

function encodeAddress(address, port) {
  const bytes = Buffer.from(address.split(".").map(Number));
  return (bytes.reverse().toString("hex") + ":" + port.toString(16).padStart(4, "0")).toUpperCase();
}

function ownerOf(table, socket) {
  const client = encodeAddress(socket.remoteAddress, socket.remotePort);
  const server = encodeAddress(socket.localAddress, socket.localPort);
  for (const line of table.split("\n")) {
    const fields = line.trim().split(/\s+/);
    if (fields[1] === client && fields[2] === server) return fields[9] === "0" ? null : Number(fields[7]);
  }
  return null;
}

function isOwnSocket(socket) {
  try {
    return ownerOf(fs.readFileSync(TABLE, "latin1"), socket) === process.getuid();
  } catch (_) {
    return false;
  }
}

module.exports = { ownerOf, isOwnSocket };
