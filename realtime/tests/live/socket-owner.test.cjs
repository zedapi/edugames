"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { isOwnSocket, ownerOf } = require("../../live/socket-owner.cjs");

const SOCKET = { remoteAddress: "127.0.0.1", remotePort: 51234, localAddress: "127.0.0.1", localPort: 40000 };
const row = (client, server, uid, inode) =>
  "   1: " + client + " " + server + " 01 00000000:00000000 00:00000000 00000000 " + uid + " 0 " + inode + " 1 0 20 4 30 10 -1";
const HEAD = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode";
const CLIENT = "0100007F:C822";
const SERVER = "0100007F:9C40";

test("the owner is read from the row of the client, not of the accepting side", () => {
  const table = [HEAD, row(SERVER, CLIENT, 990, 11), row(CLIENT, SERVER, 1001, 12), ""].join("\n");
  assert.equal(ownerOf(table, SOCKET), 1001);
});

test("a connection that is absent or has no owner any more belongs to nobody", () => {
  assert.equal(ownerOf([HEAD, row(CLIENT, "0100007F:9C41", 0, 12)].join("\n"), SOCKET), null);
  assert.equal(ownerOf([HEAD, row(CLIENT, SERVER, 0, 0)].join("\n"), SOCKET), null);
  assert.equal(ownerOf("", SOCKET), null);
});

test("a socket that has already left is nobody's", () => {
  assert.equal(isOwnSocket({}), false);
  assert.equal(isOwnSocket(SOCKET), false);
});
